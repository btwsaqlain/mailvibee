<?php
// Handle POST actions before any HTML output to avoid header issues
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_once __DIR__ . '/../includes/db.php';
    if (empty($_SESSION['user_id'])) { header('Location: login.php'); exit; }
    
    verifyCsrf();
    $postAction = $_POST['action'] ?? '';
    if ($postAction === 'pause') {
        $db = Database::connect();
        $campaignId = (int)($_GET['id'] ?? 0);
        $uid = $_SESSION['user_id'];
        $db->prepare("UPDATE campaigns SET status = 'paused' WHERE id = ? AND user_id = ?")->execute([$campaignId, $uid]);

        setFlash('success', 'Campaign paused. The worker will stop after the current email.');
        header("Location: campaign_view.php?id=$campaignId");
        exit;
    } elseif ($postAction === 'add_followup') {
        $db = Database::connect();
        $campaignId = (int)($_GET['id'] ?? 0);
        $uid = $_SESSION['user_id'];
        
        $subject = trim($_POST['subject'] ?? '');
        $bodyHtml = $_POST['body_html'] ?? '';
        
        $sendType = $_POST['send_type'] ?? 'delay';
        $delayDays = 0;
        if ($sendType === 'delay') {
            $delayDays = max(1, (int)($_POST['delay_days'] ?? 2));
        }
        
        if (empty($subject) || empty($bodyHtml)) {
            setFlash('error', 'Subject and Body are required.');
            header("Location: campaign_view.php?id=$campaignId");
            exit;
        }
        
        // Verify ownership and get status
        $cStmt = $db->prepare("SELECT status FROM campaigns WHERE id = ? AND user_id = ?");
        $cStmt->execute([$campaignId, $uid]);
        $c = $cStmt->fetch();
        if (!$c) { header('Location: campaigns.php'); exit; }
        
        // Find next step number
        $stepStmt = $db->prepare("SELECT MAX(step_number) FROM campaign_steps WHERE campaign_id = ?");
        $stepStmt->execute([$campaignId]);
        $nextStep = ((int)$stepStmt->fetchColumn()) + 1;
        
        $db->beginTransaction();
        try {
            // Insert new step
            $insStep = $db->prepare("INSERT INTO campaign_steps (campaign_id, step_number, subject, body_html, delay_days) VALUES (?, ?, ?, ?, ?)");
            $insStep->execute([$campaignId, $nextStep, $subject, $bodyHtml, $delayDays]);
            $newStepId = $db->lastInsertId();
            
            // Queue emails for this new step
            // We ONLY queue for emails that haven't permanently failed and haven't replied.
            $insQueue = $db->prepare("
                INSERT INTO campaign_email_steps (campaign_email_id, campaign_step_id, status, scheduled_at)
                SELECT id, ?, 'pending', DATE_ADD(NOW(), INTERVAL ? DAY)
                FROM campaign_emails
                WHERE campaign_id = ? AND is_replied = 0 AND status != 'failed'
            ");
            $insQueue->execute([$newStepId, $delayDays, $campaignId]);
            $queuedCount = $insQueue->rowCount();
            
            // Set campaign to running so it resumes automatically without requiring user to click start
            $db->prepare("UPDATE campaigns SET status = 'running' WHERE id = ?")->execute([$campaignId]);
            
            $db->commit();
            $msgDelay = $delayDays == 0 ? "instantly" : "in {$delayDays} days";
            setFlash('success', "Follow-up Step {$nextStep} added! {$queuedCount} recipients queued. It will automatically send {$msgDelay}.");
        } catch (Exception $e) {
            $db->rollBack();
            setFlash('error', 'Error adding follow-up: ' . $e->getMessage());
        }
        
        header("Location: campaign_view.php?id=$campaignId");
        exit;
    }
}

$pageTitle = 'Campaign';
require_once __DIR__ . '/templates/header.php';

// Helper: format UTC time to user timezone (defined as global function)
function tzFormat($utcTime, $userTz, $format = 'M j, g:i:s A') {
    if (!$utcTime) return '—';
    try {
        $dt = new DateTime($utcTime, new DateTimeZone('UTC'));
        $dt->setTimezone(new DateTimeZone($userTz));
        return $dt->format($format);
    } catch (Exception $e) {
        return date($format, strtotime($utcTime));
    }
}

$db = Database::connect();
$uid = $_SESSION['user_id'];
$campaignId = (int)($_GET['id'] ?? 0);

// Load user timezone (now that $db and $uid are available)
$userTimezone = 'UTC';
try {
    $tzStmt = $db->prepare("SELECT timezone FROM users WHERE id = ?");
    $tzStmt->execute([$uid]);
    $userTimezone = $tzStmt->fetchColumn() ?: 'UTC';
} catch (Exception $e) {}

if (!$campaignId) { header('Location: campaigns.php'); exit; }

$stmt = $db->prepare("SELECT * FROM campaigns WHERE id = ? AND user_id = ?");
$stmt->execute([$campaignId, $uid]);
$campaign = $stmt->fetch();

if (!$campaign) { header('Location: campaigns.php'); exit; }

$campaign['track_opens'] = $campaign['track_opens'] ?? 0;
$campaign['attachment_path'] = $campaign['attachment_path'] ?? null;
$campaign['attachment_name'] = $campaign['attachment_name'] ?? null;


$sendToken = csrfToken();

// Get max steps
$stepCountStmt = $db->prepare("SELECT MAX(step_number) FROM campaign_steps WHERE campaign_id = ?");
$stepCountStmt->execute([$campaignId]);
$maxSteps = (int)$stepCountStmt->fetchColumn() ?: 1;

// Pagination
$page = max(1, (int)($_GET['page'] ?? 1));
$limit = 100;
$offset = ($page - 1) * $limit;
$totalPages = ceil($campaign['total_count'] / $limit);

// Load emails with SMTP account info
try {
    $emailStmt = $db->prepare("SELECT e.*, 
        (SELECT scheduled_at FROM campaign_email_steps WHERE campaign_email_id = e.id AND status IN ('pending', 'retry') ORDER BY scheduled_at ASC LIMIT 1) as next_scheduled_at,
        (SELECT cs.step_number FROM campaign_email_steps ces JOIN campaign_steps cs ON ces.campaign_step_id = cs.id WHERE ces.campaign_email_id = e.id AND ces.status IN ('pending', 'retry') ORDER BY ces.scheduled_at ASC LIMIT 1) as next_step_number,
        a.email as smtp_email, a.label as smtp_label
        FROM campaign_emails e
        LEFT JOIN smtp_accounts a ON e.smtp_account_id = a.id
        WHERE e.campaign_id = ? 
        ORDER BY e.id ASC
        LIMIT $limit OFFSET $offset");
    $emailStmt->execute([$campaignId]);
    $emails = $emailStmt->fetchAll();
    
    $stepEmails = [];
    for ($i = 1; $i <= $maxSteps; $i++) {
        $stepEmails[$i] = [];
    }

    if (!empty($emails)) {
        $emailIds = array_column($emails, 'id');
        $inClause = implode(',', array_fill(0, count($emailIds), '?'));
        
        $stepsStmt = $db->prepare("
            SELECT ces.*, cs.step_number 
            FROM campaign_email_steps ces 
            JOIN campaign_steps cs ON ces.campaign_step_id = cs.id
            WHERE ces.campaign_email_id IN ($inClause)
            ORDER BY cs.step_number ASC
        ");
        $stepsStmt->execute($emailIds);
        $allSteps = $stepsStmt->fetchAll(PDO::FETCH_ASSOC);
        
        // Group step details by campaign_email_id
        $stepsByEmail = [];
        foreach ($allSteps as $st) {
            $stepsByEmail[$st['campaign_email_id']][$st['step_number']] = $st;
        }

        // Now populate $stepEmails
        foreach ($emails as $e) {
            $eid = $e['id'];
            if (isset($stepsByEmail[$eid])) {
                foreach ($stepsByEmail[$eid] as $stepNum => $stepData) {
                    $stepEmails[$stepNum][] = [
                        'email' => $e,
                        'step' => $stepData
                    ];
                }
            }
        }
    }
} catch (PDOException $e) {
    $emails = [];
    $stepEmails = [];
    @file_put_contents('pdo_error.log', $e->getMessage() . "\n", FILE_APPEND);
    
    // Fallback query if the main one fails
    $emailStmt = $db->prepare("
        SELECT 
            id, 
            recipient_email, 
            recipient_name, 
            status, 
            error_message, 
            sent_at, 
            NULL as opened_at, 
            0 as open_count,
            0 as click_count,
            NULL as next_scheduled_at,
            NULL as bounce_type,
            NULL as smtp_account_id,
            NULL as smtp_email,
            NULL as smtp_label
        FROM campaign_emails 
        WHERE campaign_id = ? 
        ORDER BY id
        LIMIT $limit OFFSET $offset
    ");
    $emailStmt->execute([$campaignId]);
}
$emails = $emailStmt->fetchAll();  $openCountStmt = $db->prepare("SELECT COUNT(*) FROM campaign_emails WHERE campaign_id = ? AND open_count > 0");
  $openCountStmt->execute([$campaignId]);
  $openedCount = (int)$openCountStmt->fetchColumn();
  
  $repliedCountStmt = $db->prepare("SELECT COUNT(*) FROM campaign_emails WHERE campaign_id = ? AND is_replied = 1");
  $repliedCountStmt->execute([$campaignId]);
  $repliedCount = (int)$repliedCountStmt->fetchColumn();

  $bouncedCountStmt = $db->prepare("SELECT COUNT(*) FROM campaign_emails WHERE campaign_id = ? AND bounce_type IS NOT NULL AND status = 'failed'");
  $bouncedCountStmt->execute([$campaignId]);
  $bouncedCount = (int)$bouncedCountStmt->fetchColumn();

  $bouncedEmailsStmt = $db->prepare("SELECT * FROM campaign_emails WHERE campaign_id = ? AND bounce_type IS NOT NULL AND status = 'failed' ORDER BY id ASC");
  $bouncedEmailsStmt->execute([$campaignId]);
  $bouncedEmailsList = $bouncedEmailsStmt->fetchAll();

  // Pending count including follow-ups
  $pendingCount = $campaign['total_count'] - $campaign['sent_count'] - $campaign['failed_count'];

$smtpStmt = $db->prepare("SELECT id, email, label FROM smtp_accounts WHERE user_id = ? AND is_active = 1");
$smtpStmt->execute([$uid]);
$smtpAccounts = $smtpStmt->fetchAll();

$lockFile = __DIR__ . "/../uploads/campaign_{$campaignId}.lock";
$workerRunning = false;
if (file_exists($lockFile)) {
    $lockTime = (int)file_get_contents($lockFile);
    $workerRunning = (time() - $lockTime < 300);
}

$stmt->execute([$campaignId, $uid]);
$campaign = $stmt->fetch();

// ── Insights ──
$insights = ['best_time' => null, 'best_variant' => null, 'best_smtp' => null];
try {
    $timeStmt = $db->prepare("SELECT HOUR(opened_at) as h, COUNT(*) as c FROM email_opens eo JOIN campaign_emails ce ON eo.email_id = ce.id WHERE ce.campaign_id = ? GROUP BY h ORDER BY c DESC LIMIT 1");
    $timeStmt->execute([$campaignId]);
    $insights['best_time'] = $timeStmt->fetch();

    if ($campaign['ab_test_enabled']) {
        $varStmt = $db->prepare("SELECT variant, SUM(open_count) as opens FROM campaign_emails WHERE campaign_id = ? AND variant IN ('A','B','C') GROUP BY variant ORDER BY opens DESC LIMIT 1");
        $varStmt->execute([$campaignId]);
        $insights['best_variant'] = $varStmt->fetch();
    }

    $smtpStmt = $db->prepare("SELECT sa.email, SUM(ce.open_count) as opens FROM campaign_emails ce JOIN smtp_accounts sa ON ce.smtp_account_id = sa.id WHERE ce.campaign_id = ? GROUP BY sa.email ORDER BY opens DESC LIMIT 1");
    $smtpStmt->execute([$campaignId]);
    $insights['best_smtp'] = $smtpStmt->fetch();
} catch (Exception $e) {}
?>

<div class="page-header">
    <div>
        <h1><?= sanitize($campaign['name']) ?></h1>
        <p>Created <?= tzFormat($campaign['created_at'], $userTimezone, 'M j, Y g:i:s A') ?> <span class="text-muted">(<?= htmlspecialchars($userTimezone) ?>)</span></p>
    </div>
    <div style="display:flex;gap:8px;">
        <?php if (in_array($campaign['status'], ['draft', 'paused', 'completed'])): ?>
            <a href="campaigns.php?action=edit&id=<?= $campaign['id'] ?>" class="btn">
                <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z" /></svg>
                Edit
            </a>
        <?php endif; ?>
        <button type="button" class="btn" style="background:var(--surface-sunken);color:var(--text);border:1px solid var(--border);" onclick="document.getElementById('exportModal').style.display='flex'">
            <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/></svg>
            Export Analytics
        </button>
        <a href="campaigns.php" class="btn">
            <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M10.5 19.5L3 12m0 0l7.5-7.5M3 12h18"/></svg>
            Back
        </a>
    </div>
</div>

<!-- Stats -->
<div class="stats-grid" style="grid-template-columns: repeat(7, 1fr);" id="statsGrid">
    <div class="stat-card">
        <div class="stat-value" id="statTotal"><?= $campaign['total_count'] ?></div>
        <div class="stat-label">Total</div>
    </div>
    <div class="stat-card">
        <div class="stat-value" style="color:var(--success)" id="statSent"><?= $campaign['sent_count'] ?></div>
        <div class="stat-label">Sent</div>
    </div>
    <div class="stat-card">
        <div class="stat-value" style="color:var(--error)" id="statFailed"><?= $campaign['failed_count'] ?></div>
        <div class="stat-label">Failed</div>
    </div>
    <div class="stat-card">
        <div class="stat-value" style="color:#d84315" id="statBounced"><?= $bouncedCount ?></div>
        <div class="stat-label">Bounced</div>
    </div>
    <div class="stat-card">
        <div class="stat-value" style="color:var(--warning)" id="statPending"><?= $campaign['total_count'] - $campaign['sent_count'] - $campaign['failed_count'] ?></div>
        <div class="stat-label">Pending</div>
    </div>
    <div class="stat-card">
        <div class="stat-value" style="color:var(--brand)" id="statOpened"><?= $openedCount ?></div>
        <div class="stat-label"><?= $campaign['track_opens'] ? 'Opened' : 'Tracking Off' ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-value" style="color:var(--success)" id="statReplied"><?= $repliedCount ?></div>
        <div class="stat-label">Replied</div>
    </div>
</div>

<?php if ($campaign['track_opens'] && $campaign['sent_count'] > 0): ?>
<div class="card">
    <div class="card-title">
        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M3 13.125C3 12.504 3.504 12 4.125 12h2.25c.621 0 1.125.504 1.125 1.125v6.75C7.5 20.496 6.996 21 6.375 21h-2.25A1.125 1.125 0 013 19.875v-6.75zM9.75 8.625c0-.621.504-1.125 1.125-1.125h2.25c.621 0 1.125.504 1.125 1.125v11.25c0 .621-.504 1.125-1.125 1.125h-2.25a1.125 1.125 0 01-1.125-1.125V8.625zM16.5 4.125c0-.621.504-1.125 1.125-1.125h2.25C20.496 3 21 3.504 21 4.125v15.75c0 .621-.504 1.125-1.125 1.125h-2.25a1.125 1.125 0 01-1.125-1.125V4.125z"/></svg>
        Open Rate
    </div>
    <div style="display:flex;align-items:center;gap:16px;margin-top:8px;">
        <?php $openRate = $campaign['sent_count'] > 0 ? round(($openedCount / $campaign['sent_count']) * 100) : 0; ?>
        <div style="flex:1;height:10px;background:var(--surface-sunken);border-radius:6px;overflow:hidden;">
            <div id="openRateBar" style="height:100%;width:<?= $openRate ?>%;background:var(--brand);border-radius:6px;transition:width 0.5s;"></div>
        </div>
        <span id="openRateText" class="mono" style="font-size:16px;font-weight:700;color:var(--brand);min-width:50px;"><?= $openRate ?>%</span>
    </div>
    <p class="text-muted text-sm mt-8"><?= $openedCount ?> out of <?= $campaign['sent_count'] ?> sent emails were opened</p>
</div>
<?php endif; ?>

<?php if ($campaign['sent_count'] > 0): ?>
<div class="card" style="margin-top: 16px;">
    <div class="card-title">
        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M3.75 3v11.25A2.25 2.25 0 006 16.5h2.25M3.75 3h-1.5m1.5 0h16.5m0 0h1.5m-1.5 0v11.25A2.25 2.25 0 0118 16.5h-2.25m-7.5 0h7.5m-7.5 0l-1 3m8.5-3l1 3m0 0l.5 1.5m-.5-1.5h-9.5m0 0l-.5 1.5m.75-9l3-3 2.148 2.148A12.061 12.061 0 0116.5 7.605"/></svg>
        Campaign Insights
    </div>
    <div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:16px;margin-top:12px;">
        <div style="background:var(--surface-sunken);padding:12px;border-radius:var(--radius-sm);border:1px solid var(--border);">
            <div style="font-size:12px;color:var(--text-muted);font-weight:600;text-transform:uppercase;">Best Send Time</div>
            <div style="font-size:16px;font-weight:600;margin-top:4px;">
                <?= $insights['best_time'] ? sprintf('%02d:00 - %02d:00', $insights['best_time']['h'], $insights['best_time']['h']+1) : 'Not enough data' ?>
            </div>
            <div style="font-size:12px;color:var(--text-muted);margin-top:2px;">Based on open rates</div>
        </div>
        
        <?php if ($campaign['ab_test_enabled']): ?>
        <div style="background:var(--surface-sunken);padding:12px;border-radius:var(--radius-sm);border:1px solid var(--border);">
            <div style="font-size:12px;color:var(--text-muted);font-weight:600;text-transform:uppercase;">Winning Subject</div>
            <div style="font-size:16px;font-weight:600;margin-top:4px;color:var(--brand);">
                Variant <?= $insights['best_variant'] ? htmlspecialchars($insights['best_variant']['variant']) : 'N/A' ?>
            </div>
            <div style="font-size:12px;color:var(--text-muted);margin-top:2px;">
                <?= $insights['best_variant'] ? $insights['best_variant']['opens'] . ' opens' : 'No data yet' ?>
            </div>
        </div>
        <?php endif; ?>

        <div style="background:var(--surface-sunken);padding:12px;border-radius:var(--radius-sm);border:1px solid var(--border);">
            <div style="font-size:12px;color:var(--text-muted);font-weight:600;text-transform:uppercase;">Top Performing SMTP</div>
            <div style="font-size:14px;font-weight:600;margin-top:4px;word-break:break-all;">
                <?= $insights['best_smtp'] ? htmlspecialchars($insights['best_smtp']['email']) : 'Not enough data' ?>
            </div>
            <div style="font-size:12px;color:var(--text-muted);margin-top:2px;">Based on delivery/opens</div>
        </div>
    </div>
</div>
<?php endif; ?>

<?php if ($campaign['attachment_name']): ?>
    <div class="alert alert-info">
        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M18.375 12.739l-7.693 7.693a4.5 4.5 0 01-6.364-6.364l10.94-10.94A3 3 0 1119.5 7.372L8.552 18.32"/></svg>
        Attachment: <strong><?= sanitize($campaign['attachment_name']) ?></strong>
    </div>
<?php endif; ?>

<?php if (!empty($campaign['ab_test_enabled'])): ?>
<div class="card mt-16" style="margin-top:16px;">
    <div class="card-title">
        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M19.5 12c0-1.232-.046-2.453-.138-3.662a4.006 4.006 0 00-3.7-3.7 48.678 48.678 0 00-7.324 0 4.006 4.006 0 00-3.7 3.7c-.017.22-.032.441-.046.662M19.5 12l3-3m-3 3l-3-3m-12 3c0 1.232.046 2.453.138 3.662a4.006 4.006 0 003.7 3.7 48.656 48.656 0 007.324 0 4.006 4.006 0 003.7-3.7c.017-.22.032-.441.046-.662M4.5 12l3 3m-3-3l-3 3" /></svg>
        A/B Test Results
    </div>
    <div style="margin-top:12px;display:flex;flex-direction:column;gap:12px;">
        <?php
        $abVariants = json_decode($campaign['ab_variants'] ?? '{}', true) ?: [];
        $varStats = [];
        foreach (['A','B','C'] as $v) {
            if (isset($abVariants[$v])) {
                $statStmt = $db->prepare("SELECT COUNT(*) as sent, SUM(open_count) as opens FROM campaign_emails WHERE campaign_id = ? AND variant = ? AND status = 'sent'");
                $statStmt->execute([$campaignId, $v]);
                $varStats[$v] = $statStmt->fetch();
            }
        }
        foreach ($varStats as $v => $stat):
            $s = $stat['sent'] ?: 0;
            $o = $stat['opens'] ?: 0;
            $rate = $s > 0 ? round(($o / $s) * 100) : 0;
            $isWinner = ($campaign['ab_winner'] === $v);
        ?>
            <div style="padding:12px;border:1px solid <?= $isWinner ? 'var(--brand)' : 'var(--border)' ?>;border-radius:var(--radius-sm);background:<?= $isWinner ? '#f0f9ff' : 'var(--surface-sunken)' ?>;">
                <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;">
                    <strong style="font-size:14px;"><?= $isWinner ? '👑 WINNER: ' : '' ?>Variant <?= $v ?></strong>
                    <span class="mono" style="font-size:13px;color:var(--text-secondary);"><?= $rate ?>% Open Rate</span>
                </div>
                <div style="font-size:13px;color:var(--text);margin-bottom:8px;">"<?= sanitize($abVariants[$v]) ?>"</div>
                <div style="display:flex;align-items:center;gap:8px;">
                    <div style="flex:1;height:6px;background:#e5e7eb;border-radius:3px;overflow:hidden;">
                        <div style="height:100%;width:<?= $rate ?>%;background:var(--brand);border-radius:3px;"></div>
                    </div>
                    <span style="font-size:12px;color:var(--text-muted);"><?= $o ?>/<?= $s ?> opens</span>
                </div>
            </div>
        <?php endforeach; ?>
        
        <?php
        $waitStmt = $db->prepare("SELECT COUNT(*) FROM campaign_emails WHERE campaign_id = ? AND status = 'pending_winner'");
        $waitStmt->execute([$campaignId]);
        $waitCount = (int)$waitStmt->fetchColumn();
        if ($waitCount > 0 && empty($campaign['ab_winner'])): ?>
            <div class="alert alert-warning" style="margin-top:8px;">
                Waiting for wait time to elapse (<?= $campaign['ab_wait_hours'] ?>h). <?= $waitCount ?> emails are paused until the winner is selected.
            </div>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>

<!-- Send Controls -->
<?php
$pendingCount = $campaign['total_count'] - $campaign['sent_count'] - $campaign['failed_count'];
$statusBadge = match($campaign['status']) {
    'completed' => 'badge-green', 'running' => 'badge-accent', 'failed' => 'badge-red', 'paused' => 'badge-yellow', default => 'badge-muted',
};
?>

<div class="card" id="controlsCard">
    <div class="card-header">
        <div class="card-title">
            <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M10.5 6h9.75M10.5 6a1.5 1.5 0 11-3 0m3 0a1.5 1.5 0 10-3 0M3.75 6H7.5m3 12h9.75m-9.75 0a1.5 1.5 0 01-3 0m3 0a1.5 1.5 0 00-3 0m-3.75 0H7.5m9-6h3.75m-3.75 0a1.5 1.5 0 01-3 0m3 0a1.5 1.5 0 00-3 0m-9.75 0h9.75"/></svg>
            Campaign Controls
        </div>
        <span class="badge <?= $statusBadge ?>" id="statusBadge"><?= ucfirst($campaign['status']) ?></span>
    </div>

    <?php if (empty($smtpAccounts)): ?>
        <div class="alert alert-warning">No SMTP accounts configured. <a href="smtp_accounts.php">Add one here</a>.</div>
    <?php endif; ?>

    <div id="sendingProgress" style="display:<?= ($campaign['status'] === 'running' || $workerRunning) ? 'block' : 'none' ?>;margin-bottom:16px;">
        <div class="alert alert-info" style="border:none;">
            <div style="width:100%;">
                <div style="display:flex;justify-content:space-between;margin-bottom:8px;">
                    <span id="progressLabel">Sending emails in background...</span>
                    <span id="progressCount" class="mono"><?= $campaign['sent_count'] ?>/<?= $campaign['total_count'] ?></span>
                </div>
                <div style="height:8px;background:var(--surface-sunken);border-radius:4px;overflow:hidden;">
                    <?php $pct = $campaign['total_count'] > 0 ? round(($campaign['sent_count'] + $campaign['failed_count']) / $campaign['total_count'] * 100) : 0; ?>
                    <div id="progressBar" style="height:100%;width:<?= $pct ?>%;background:var(--success);border-radius:4px;transition:width 0.5s;"></div>
                </div>
                <p class="text-muted text-xs mt-4" id="progressNote">You can close this tab — emails will keep sending in the background.</p>
            </div>
        </div>
        <form method="POST" style="display:inline;">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="pause">
            <button type="submit" class="btn btn-sm" style="margin-top:4px;" onclick="return confirm('Pause sending? Current email will finish first.')">
                <svg xmlns="http://www.w3.org/2000/svg" width="13" height="13" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M15.75 5.25v13.5m-7.5-13.5v13.5"/></svg>
                Pause Campaign
            </button>
        </form>
    </div>

    <?php if ($pendingCount > 0 && !empty($smtpAccounts) && $campaign['status'] !== 'running' && !$workerRunning): ?>
        <div class="alert alert-info">
            <?= $pendingCount ?> emails pending. Using <?= count($smtpAccounts) ?> SMTP account(s) with <?= $campaign['delay_seconds'] ?>s delay.
            <?= $campaign['track_opens'] ? 'Open tracking is ON.' : '' ?>
        </div>
        <button type="button" class="btn btn-primary" id="startSendBtn" onclick="startSending()">
            <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 12L3.269 3.126A59.768 59.768 0 0121.485 12 59.77 59.77 0 013.27 20.876L5.999 12zm0 0h7.5"/></svg>
            Start Sending (<?= $pendingCount ?> emails)
        </button>
        <p class="help-text mt-8">Emails will send in the background — you can close the tab safely.</p>
    <?php elseif ($pendingCount === 0 && $campaign['status'] !== 'running'): ?>
        <p class="text-muted">All emails have been processed.</p>
        
        <?php if ($campaign['status'] === 'completed'): ?>
        <button type="button" class="btn btn-outline" style="margin-top:16px;" onclick="document.getElementById('followupModal').style.display='flex'">
            <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15"/></svg>
            Add Follow-up Step
        </button>
        <?php endif; ?>
    <?php endif; ?>
</div>

<!-- Email Log -->
<style>
.step-tabs { display: flex; border-bottom: 1px solid var(--border); overflow-x: auto; background: var(--surface); border-radius: var(--radius-md) var(--radius-md) 0 0; }
.step-tab { padding: 14px 20px; cursor: pointer; border-bottom: 2px solid transparent; color: var(--text-muted); font-weight: 500; font-size: 14px; white-space: nowrap; transition: all 0.2s; }
.step-tab:hover { color: var(--text); background: rgba(0,0,0,0.02); }
.step-tab.active { border-bottom-color: var(--brand); color: var(--brand); background: rgba(108,92,231,0.05); }
.step-pane { display: none; }
.step-pane.active { display: block; }
</style>

<div class="card" style="padding:20px; overflow:hidden;">
    <div class="card-header" style="border-bottom: none; padding: 0 0 16px 0;">
        <div class="card-title">
            <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M8.25 6.75h12M8.25 12h12m-12 5.25h12M3.75 6.75h.007v.008H3.75V6.75zm.375 0a.375.375 0 11-.75 0 .375.375 0 01.75 0zM3.75 12h.007v.008H3.75V12zm.375 0a.375.375 0 11-.75 0 .375.375 0 01.75 0zm-.375 5.25h.007v.008H3.75v-.008zm.375 0a.375.375 0 11-.75 0 .375.375 0 01.75 0z"/></svg>
            Email Log
        </div>
        <div style="display:flex;gap:8px;">
            <a href="sent_emails.php?campaign_id=<?= $campaignId ?>" class="btn btn-sm" style="background:rgba(108,92,231,0.15);color:var(--brand);">
                <svg xmlns="http://www.w3.org/2000/svg" width="13" height="13" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M2.036 12.322a1.012 1.012 0 010-.639C3.423 7.51 7.36 4.5 12 4.5c4.638 0 8.573 3.007 9.963 7.178.07.207.07.431 0 .639C20.577 16.49 16.64 19.5 12 19.5c-4.638 0-8.573-3.007-9.963-7.178z"/><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/></svg>
                Sent Previews
            </a>
            <button class="btn btn-sm" onclick="location.reload()">
                <svg xmlns="http://www.w3.org/2000/svg" width="13" height="13" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M16.023 9.348h4.992v-.001M2.985 19.644v-4.992m0 0h4.992m-4.993 0l3.181 3.183a8.25 8.25 0 0013.803-3.7M4.031 9.865a8.25 8.25 0 0113.803-3.7l3.181 3.182"/></svg>
                Refresh
            </button>
        </div>
    </div>
    
    <div class="step-tabs">
        <?php for ($i = 1; $i <= $maxSteps; $i++): ?>
            <div class="step-tab <?= $i === 1 ? 'active' : '' ?>" onclick="switchStepTab(<?= $i ?>)" id="tab-btn-<?= $i ?>">
                Step <?= $i ?> <?= $i === 1 ? '(Original Email)' : 'Follow-up' ?> (<span id="logCount-<?= $i ?>"><?= count($stepEmails[$i] ?? []) ?></span>)
            </div>
        <?php endfor; ?>
        <div class="step-tab" onclick="switchStepTab('Bounced')" id="tab-btn-Bounced">
            Bounced (<?= $bouncedCount ?>)
        </div>
    </div>

    <?php for ($i = 1; $i <= $maxSteps; $i++): ?>
    <div class="step-pane <?= $i === 1 ? 'active' : '' ?>" id="tab-pane-<?= $i ?>">
        <div class="table-wrap" style="border-radius:0;">
            <table>
                <thead><tr><th>#</th><th>Recipient</th><th>Name</th><th>Sent From</th><th>Status</th><th>Sent At</th><?php if ($campaign['track_opens']): ?><th>Opened</th><?php endif; ?><?php if ($campaign['track_clicks']): ?><th>Clicked</th><?php endif; ?><th>Replied</th><th>Error</th></tr></thead>
                <tbody id="emailLog-<?= $i ?>">
                <?php if (empty($stepEmails[$i])): ?>
                    <tr><td colspan="10" class="text-center text-muted" style="padding: 24px;">No recipients reached this step yet.</td></tr>
                <?php else: ?>
                    <?php foreach ($stepEmails[$i] as $idx => $item): 
                        $e = $item['email'];
                        $st = $item['step'];
                    ?>
                    <tr>
                        <td class="mono"><?= $idx + 1 ?></td>
                        <td class="mono"><?= sanitize($e['recipient_email']) ?></td>
                        <td><?= sanitize($e['recipient_name']) ?></td>
                        <td class="text-sm">
                            <?php if ($e['smtp_email']): ?>
                                <span class="mono" style="font-size:11px;background:rgba(108,92,231,0.1);padding:2px 6px;border-radius:3px;">
                                    <?= sanitize($e['smtp_label'] ?? $e['smtp_email']) ?>
                                </span>
                                <div class="text-muted text-xs" style="margin-top:2px;"><?= sanitize($e['smtp_email']) ?></div>
                            <?php else: ?>
                                <span class="text-muted">—</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php 
                            $displayStatus = ucfirst($st['status']);
                            if ($st['status'] === 'pending' && !empty($st['scheduled_at'])) {
                                $displayStatus = 'Pending';
                            } elseif ($st['status'] === 'skipped' && !empty($e['is_replied'])) {
                                $displayStatus = 'Skipped (Replied)';
                            }
                            $sb = match($st['status']) { 'sent' => 'badge-green', 'failed' => 'badge-red', default => 'badge-muted' }; 
                            ?>
                            <span class="badge <?= $sb ?>"><?= $displayStatus ?></span>
                            <?php if (!empty($st['bounce_type'])): ?>
                                <div class="text-muted text-xs" style="margin-top:2px;">Bounce: <?= ucfirst($st['bounce_type']) ?></div>
                            <?php endif; ?>
                            <?php if ($st['status'] === 'pending' && !empty($st['scheduled_at'])): ?>
                                <div class="text-muted text-xs" style="margin-top:2px;">
                                    Scheduled: <?= tzFormat($st['scheduled_at'], $userTimezone) ?>
                                </div>
                            <?php endif; ?>
                            <?php if (!empty($e['next_scheduled_at']) && $i < $maxSteps && $st['status'] === 'sent'): ?>
                                <div class="text-muted text-xs" style="margin-top:2px; color: var(--brand);">
                                    Next Step <?= $e['next_step_number'] ?>: <?= tzFormat($e['next_scheduled_at'], $userTimezone) ?>
                                </div>
                            <?php endif; ?>
                        </td>
                        <td class="text-muted text-sm"><?= tzFormat($st['sent_at'], $userTimezone) ?></td>
                        <?php if ($campaign['track_opens']): ?>
                        <td>
                            <?php if ($e['open_count'] > 0): ?>
                                <span class="badge badge-green"><?= $e['open_count'] ?>x</span>
                            <?php elseif ($st['status'] === 'sent'): ?>
                                <span class="badge badge-muted">Not yet</span>
                            <?php else: ?>—<?php endif; ?>
                        </td>
                        <?php endif; ?>
                        <?php if ($campaign['track_clicks']): ?>
                        <td>
                            <?php if ($e['click_count'] > 0): ?>
                                <span class="badge badge-accent"><?= $e['click_count'] ?>x</span>
                            <?php elseif ($st['status'] === 'sent'): ?>
                                <span class="badge badge-muted">Not yet</span>
                            <?php else: ?>—<?php endif; ?>
                        </td>
                        <?php endif; ?>
                        <td>
                            <?php if ($e['is_replied']): ?>
                                <span class="badge badge-green">Yes</span>
                            <?php elseif ($st['status'] === 'sent'): ?>
                                <span class="badge badge-muted">Not yet</span>
                            <?php else: ?>—<?php endif; ?>
                        </td>
                        <td class="text-sm" style="color:var(--error);max-width:200px;overflow:hidden;text-overflow:ellipsis;"><?= sanitize($st['error_message'] ?? '') ?></td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php endfor; ?>

    <div class="step-pane" id="tab-pane-Bounced">
        <div class="table-wrap" style="border-radius:0;">
            <table>
                <thead><tr><th>#</th><th>Recipient</th><th>Name</th><th>Bounce Type</th><th>Error Message</th><th>Failed At</th></tr></thead>
                <tbody id="emailLog-Bounced">
                <?php if (empty($bouncedEmailsList)): ?>
                    <tr><td colspan="6" class="text-center text-muted" style="padding: 24px;">No bounced emails.</td></tr>
                <?php else: ?>
                    <?php foreach ($bouncedEmailsList as $idx => $e): ?>
                    <tr>
                        <td class="mono"><?= $idx + 1 ?></td>
                        <td class="mono"><?= sanitize($e['recipient_email']) ?></td>
                        <td><?= sanitize($e['recipient_name']) ?></td>
                        <td><span class="badge badge-red"><?= ucfirst(sanitize($e['bounce_type'])) ?></span></td>
                        <td class="text-sm" style="color:var(--error);max-width:300px;overflow:hidden;text-overflow:ellipsis;"><?= sanitize($e['error_message']) ?></td>
                        <td class="text-muted text-sm"><?= tzFormat($e['sent_at'], $userTimezone) ?></td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <?php if ($totalPages > 1): ?>
        <div style="padding:16px;border-top:1px solid var(--border);display:flex;justify-content:space-between;align-items:center;">
            <div class="text-muted text-sm">
                Showing page <?= $page ?> of <?= $totalPages ?> (Applies to all tabs)
            </div>
            <div style="display:flex;gap:8px;">
                <?php if ($page > 1): ?>
                    <a href="?id=<?= $campaignId ?>&page=<?= $page - 1 ?>" class="btn btn-sm btn-outline">Previous</a>
                <?php else: ?>
                    <button class="btn btn-sm btn-outline" disabled>Previous</button>
                <?php endif; ?>
                
                <?php if ($page < $totalPages): ?>
                    <a href="?id=<?= $campaignId ?>&page=<?= $page + 1 ?>" class="btn btn-sm btn-outline">Next</a>
                <?php else: ?>
                    <button class="btn btn-sm btn-outline" disabled>Next</button>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>
    </div>
</div>

<script>
function switchStepTab(stepNum) {
    document.querySelectorAll('.step-tab').forEach(function(el) { el.classList.remove('active'); });
    document.querySelectorAll('.step-pane').forEach(function(el) { el.classList.remove('active'); });
    document.getElementById('tab-btn-' + stepNum).classList.add('active');
    document.getElementById('tab-pane-' + stepNum).classList.add('active');
}
</script>

<!-- Template Preview -->
<div class="card">
    <div class="card-title">
        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M19.5 14.25v-2.625a3.375 3.375 0 00-3.375-3.375h-1.5A1.125 1.125 0 0113.5 7.125v-1.5a3.375 3.375 0 00-3.375-3.375H8.25m0 12.75h7.5m-7.5 3H12M10.5 2.25H5.625c-.621 0-1.125.504-1.125 1.125v17.25c0 .621.504 1.125 1.125 1.125h12.75c.621 0 1.125-.504 1.125-1.125V11.25a9 9 0 00-9-9z"/></svg>
        Email Template Used
    </div>
    <p class="mb-12"><strong>Subject:</strong> <?= sanitize($campaign['subject']) ?></p>
    <div class="template-preview"><?= $campaign['body_html'] ?></div>
</div>

<script>
var campaignId = <?= $campaignId ?>;
var sendToken = '<?= $sendToken ?>';
var isRunning = <?= ($campaign['status'] === 'running' || $workerRunning) ? 'true' : 'false' ?>;
var pollTimer = null;

function startSending() {
    var btn = document.getElementById('startSendBtn');
    btn.disabled = true;
    btn.innerHTML = '<svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6h4.5m4.5 0a9 9 0 11-18 0 9 9 0 0118 0z"/></svg> Starting...';
    fetch('send_worker.php?campaign_id=' + campaignId, {method:'POST', body:new URLSearchParams({csrf_token:sendToken}), headers:{Accept:'application/json'}})
        .then(function(r) { return r.text(); })
        .then(function(text) {
            if (text === 'started' || text === 'already_running') {
                btn.style.display = 'none';
                document.getElementById('sendingProgress').style.display = 'block';
                document.getElementById('statusBadge').textContent = 'Running';
                document.getElementById('statusBadge').className = 'badge badge-accent';
                isRunning = true;
                startPolling();
            } else { btn.disabled = false; btn.innerHTML = 'Start Sending'; alert('Failed to start: ' + text); }
        })
        .catch(function(err) { btn.disabled = false; btn.innerHTML = 'Start Sending'; alert('Error: ' + err.message); });
}

function startPolling() { if (pollTimer) clearInterval(pollTimer); pollTimer = setInterval(pollStatus, 5000); }

function pollStatus() {
    fetch('campaign_status.php?id=' + campaignId)
        .then(function(r) { return r.json(); })
        .then(function(d) {
            document.getElementById('statSent').textContent = d.sent_count;
            document.getElementById('statFailed').textContent = d.failed_count;
            document.getElementById('statBounced').textContent = d.bounced_count;
            document.getElementById('statPending').textContent = d.pending;
            document.getElementById('progressCount').textContent = (d.sent_count + d.failed_count) + '/' + d.total_count;
            var pct = d.total_count > 0 ? Math.round((d.sent_count + d.failed_count) / d.total_count * 100) : 0;
            document.getElementById('progressBar').style.width = pct + '%';
            if (d.status !== 'running') {
                clearInterval(pollTimer);
                document.getElementById('progressLabel').textContent = d.status === 'completed' ? 'Campaign complete!' : 'Campaign ' + d.status;
                document.getElementById('progressNote').textContent = d.sent_count + ' sent, ' + d.failed_count + ' failed.';
                document.getElementById('statusBadge').textContent = d.status.charAt(0).toUpperCase() + d.status.slice(1);
                document.getElementById('statusBadge').className = 'badge ' + (d.status === 'completed' ? 'badge-green' : d.status === 'paused' ? 'badge-yellow' : 'badge-red');
            }
        })
        .catch(function() {});
}

if (isRunning) startPolling();
</script>

<!-- Export Modal -->
<div id="exportModal" style="display:none;position:fixed;top:0;left:0;right:0;bottom:0;background:rgba(0,0,0,0.5);z-index:999;align-items:center;justify-content:center;display:flex;" onclick="if(event.target===this)this.style.display='none'">
    <div style="background:var(--surface);width:400px;border-radius:var(--radius-lg);padding:24px;box-shadow:var(--shadow-lg);">
        <h2 style="margin:0 0 16px 0;font-size:18px;">Export Analytics</h2>
        <form action="export_campaign.php" method="GET">
            <input type="hidden" name="id" value="<?= $campaignId ?>">
            
            <div class="form-group" style="margin-bottom:16px;">
                <label>Filter by Step</label>
                <select name="step" class="form-control">
                    <option value="all">All Steps</option>
                    <?php for ($i = 1; $i <= $maxSteps; $i++): ?>
                        <option value="<?= $i ?>">Step <?= $i ?> <?= $i == 1 ? '(Main Email)' : '(Follow-up)' ?></option>
                    <?php endfor; ?>
                </select>
            </div>
            
            <div class="form-group" style="margin-bottom:24px;">
                <label>Filter by Status</label>
                <select name="status" class="form-control">
                    <option value="all">All Statuses</option>
                    <option value="sent">Sent</option>
                    <option value="opened">Opened</option>
                    <option value="clicked">Clicked</option>
                    <option value="replied">Replied</option>
                    <option value="pending">Pending</option>
                    <option value="bounced">Bounced</option>
                    <option value="failed">Failed</option>
                </select>
            </div>
            
            <div style="display:flex;justify-content:flex-end;gap:12px;">
                <button type="button" class="btn btn-outline" onclick="document.getElementById('exportModal').style.display='none'">Cancel</button>
                <button type="submit" class="btn btn-primary" onclick="document.getElementById('exportModal').style.display='none'">Download CSV</button>
            </div>
        </form>
    </div>
</div>
<script>document.getElementById('exportModal').style.display = 'none';</script>

<!-- Add Follow-up Modal -->
<link href="https://cdn.quilljs.com/1.3.6/quill.snow.css" rel="stylesheet">
<script src="https://cdn.quilljs.com/1.3.6/quill.min.js"></script>

<div id="followupModal" style="display:none;position:fixed;top:0;left:0;right:0;bottom:0;background:rgba(0,0,0,0.5);z-index:999;align-items:center;justify-content:center;" onclick="if(event.target===this)this.style.display='none'">
    <div style="background:var(--surface);width:700px;max-width:90vw;border-radius:var(--radius-lg);padding:24px;box-shadow:var(--shadow-lg);max-height:90vh;overflow-y:auto;">
        <h2 style="margin:0 0 16px 0;font-size:18px;">Add Follow-up Step</h2>
        <p class="text-muted text-sm" style="margin-bottom:24px;">
            This follow-up email will be queued for all recipients who have NOT replied and have NOT permanently bounced.
        </p>
        <form action="campaign_view.php?id=<?= $campaignId ?>" method="POST" id="followupForm">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="add_followup">
            
            <div class="form-group" style="margin-bottom:16px;">
                <label>Subject Line <span class="text-error">*</span></label>
                <input type="text" name="subject" class="form-control" required placeholder="e.g. Just checking in...">
                <div class="help-text">You can use variables like {FirstName}, {Company}, etc.</div>
            </div>
            
            <div class="form-group" style="margin-bottom:16px;">
                <label>When should this send? <span class="text-error">*</span></label>
                <div style="display:flex;gap:16px;margin-top:8px;">
                    <label style="display:flex;align-items:center;gap:6px;font-weight:normal;">
                        <input type="radio" name="send_type" value="now" onclick="document.getElementById('delayWrapper').style.display='none'">
                        Send Immediately
                    </label>
                    <label style="display:flex;align-items:center;gap:6px;font-weight:normal;">
                        <input type="radio" name="send_type" value="delay" checked onclick="document.getElementById('delayWrapper').style.display='block'">
                        Schedule for later
                    </label>
                </div>
            </div>
            
            <div class="form-group" style="margin-bottom:16px;" id="delayWrapper">
                <label>Delay Days <span class="text-error">*</span></label>
                <input type="number" name="delay_days" class="form-control" value="2" min="1">
                <div class="help-text">Send this many days from TODAY.</div>
            </div>
            
            <div class="form-group" style="margin-bottom:24px;">
                <label>Email Body <span class="text-error">*</span></label>
                <textarea id="followupEditor" name="body_html" class="tinymce-editor" rows="10" placeholder="Write your follow-up email..."></textarea>
            </div>
            
            <div style="display:flex;justify-content:flex-end;gap:12px;">
                <button type="button" class="btn btn-outline" onclick="document.getElementById('followupModal').style.display='none'">Cancel</button>
                <button type="submit" class="btn btn-primary" onclick="return saveFollowup()">Add Follow-up Step</button>
            </div>
        </form>
    </div>
</div>

<script src="<?= "https://cdn.tiny.cloud/1/" . TINYMCE_API_KEY . "/tinymce/6/tinymce.min.js" ?>" referrerpolicy="origin"></script>
<script>
tinymce.init({
    selector: '#followupEditor',
    plugins: 'anchor autolink charmap codesample emoticons image link lists media searchreplace table visualblocks wordcount code',
    toolbar: 'undo redo | blocks fontfamily fontsize | bold italic underline strikethrough | link image media table | align lineheight | numlist bullist indent outdent | emoticons charmap | removeformat code',
    height: 300,
    branding: false,
    menubar: false,
    content_style: "body { font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; font-size: 14px; }"
});

function saveFollowup() {
    tinymce.triggerSave();
    var html = document.getElementById('followupEditor').value;
    if (!html.trim()) {
        alert('Please enter an email body.');
        return false;
    }
    return true;
}
</script>

<?php require_once __DIR__ . '/templates/footer.php'; ?>
