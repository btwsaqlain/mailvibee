<?php
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/worker_auth.php';

if (empty($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

$uid = (int)$_SESSION['user_id'];
$db = Database::connect();

// ─── ACTIONS ─────────────────────────────────────────
$action = $_POST['action'] ?? '';
if ($action !== '') verifyCsrf();
$flash = null;

if ($action === 'resume' && !empty($_POST['campaign_id'])) {
    $cid = (int)$_POST['campaign_id'];
    $stmt = $db->prepare("SELECT id FROM campaigns WHERE id = ? AND user_id = ?");
    $stmt->execute([$cid, $uid]);
    if ($stmt->fetch()) {
        // Recovery runs inside the locked worker.
        $url = (defined('APP_URL') ? rtrim(APP_URL, '/') : '') . '/portal/send_worker.php?campaign_id=' . $cid . '&resume=1';
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_HTTPHEADER => workerHeaders($cid),
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 3,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_NOSIGNAL => 1,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        curl_exec($ch);
        curl_close($ch);
        $flash = "Campaign #$cid resume requested";
    }
}

if ($action === 'reset_retries' && !empty($_POST['campaign_id'])) {
    $cid = (int)$_POST['campaign_id'];
    $stmt = $db->prepare("SELECT id FROM campaigns WHERE id = ? AND user_id = ?");
    $stmt->execute([$cid, $uid]);
    if ($stmt->fetch()) {
        // Reset retry counters + sending status
        try {
            $db->prepare("UPDATE campaign_emails SET retry_count = 0, status = 'pending' WHERE campaign_id = ? AND status IN ('sending', 'failed')")->execute([$cid]);
        } catch (PDOException $e) {
            // retry_count column might not exist yet
            $db->prepare("UPDATE campaign_emails SET status = 'pending' WHERE campaign_id = ? AND status IN ('sending', 'failed')")->execute([$cid]);
        }
        // Reset campaign counts
        $db->prepare("UPDATE campaigns SET failed_count = 0, status = 'draft' WHERE id = ?")->execute([$cid]);
        $flash = "Campaign #$cid retries reset — failed emails moved back to pending";
    }
}

if ($action === 'force_complete' && !empty($_POST['campaign_id'])) {
    $cid = (int)$_POST['campaign_id'];
    $stmt = $db->prepare("UPDATE campaigns SET status = 'completed', completed_at = NOW() WHERE id = ? AND user_id = ?");
    $stmt->execute([$cid, $uid]);
    if ($stmt->rowCount()) @unlink(__DIR__ . "/../uploads/campaign_{$cid}.lock");
    $flash = "Campaign #$cid marked complete";
}

if ($action === 'clear_lock' && !empty($_POST['campaign_id'])) {
    $cid = (int)$_POST['campaign_id'];
    $stmt = $db->prepare("SELECT id FROM campaigns WHERE id = ? AND user_id = ?");
    $stmt->execute([$cid, $uid]);
    if ($stmt->fetch()) {
        @unlink(__DIR__ . "/../uploads/campaign_{$cid}.lock");
        $flash = "Lock file cleared for campaign #$cid";
    }
}

if ($action !== '') {
    if ($flash) setFlash('success', $flash);
    header('Location: diagnostics.php', true, 303);
    exit;
}

// ─── DATA: Running/Stalled Campaigns ─────────────────
$stmt = $db->prepare("
    SELECT 
        c.id, c.name, c.status, c.sent_count, c.failed_count, c.total_count,
        c.created_at, c.completed_at, c.delay_seconds,
        (SELECT COUNT(*) FROM campaign_emails WHERE campaign_id = c.id AND status = 'pending') as pending,
        (SELECT MAX(sent_at) FROM campaign_emails WHERE campaign_id = c.id) as last_sent
    FROM campaigns c
    WHERE c.user_id = ? AND c.status IN ('running', 'paused', 'draft')
    ORDER BY c.created_at DESC
");
$stmt->execute([$uid]);
$activeCampaigns = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Detect stalled
foreach ($activeCampaigns as &$c) {
    $c['is_stalled'] = false;
    $c['stall_reason'] = '';
    
    if ($c['status'] === 'running') {
        $lockFile = __DIR__ . "/../uploads/campaign_{$c['id']}.lock";
        if (file_exists($lockFile)) {
            $lockAge = time() - filemtime($lockFile);
            $c['lock_age_seconds'] = $lockAge;
            if ($lockAge > 120) {
                $c['is_stalled'] = true;
                $c['stall_reason'] = "Lock file is " . round($lockAge / 60, 1) . " min old (worker stopped responding)";
            }
        } else if ($c['pending'] > 0) {
            $c['is_stalled'] = true;
            $c['stall_reason'] = "No lock file but " . $c['pending'] . " emails still pending";
            $c['lock_age_seconds'] = null;
        }
    }
}
unset($c);

// ─── DATA: Recent Bounces ────────────────────────────
$bouncesStmt = $db->prepare("
    SELECT 
        ce.id, ce.recipient_email, ce.bounce_type, ce.error_message, ce.sent_at,
        c.id as campaign_id, c.name as campaign_name,
        sa.email as smtp_email, sa.label as smtp_label
    FROM campaign_emails ce
    JOIN campaigns c ON c.id = ce.campaign_id
    LEFT JOIN smtp_accounts sa ON sa.id = ce.smtp_account_id
    WHERE c.user_id = ? AND ce.status = 'failed' AND ce.bounce_type IS NOT NULL
    ORDER BY ce.id DESC LIMIT 50
");
$bouncesStmt->execute([$uid]);
$recentBounces = $bouncesStmt->fetchAll(PDO::FETCH_ASSOC);

// ─── DATA: SMTP Accounts ─────────────────────────────
$smtpStmt = $db->prepare("
    SELECT sa.*, 
        (SELECT COUNT(*) FROM campaign_emails ce 
         JOIN campaigns c ON c.id = ce.campaign_id 
         WHERE ce.smtp_account_id = sa.id AND ce.status = 'sent' 
         AND ce.sent_at > DATE_SUB(NOW(), INTERVAL 24 HOUR)) as sent_24h,
        (SELECT COUNT(*) FROM campaign_emails ce 
         JOIN campaigns c ON c.id = ce.campaign_id 
         WHERE ce.smtp_account_id = sa.id AND ce.status = 'failed' 
         AND ce.bounce_type = 'hard'
         AND ce.sent_at > DATE_SUB(NOW(), INTERVAL 24 HOUR)) as bounces_24h
    FROM smtp_accounts sa
    WHERE sa.user_id = ?
    ORDER BY sa.email
");
$smtpStmt->execute([$uid]);
$smtpList = $smtpStmt->fetchAll(PDO::FETCH_ASSOC);

// ─── DATA: Error Logs ────────────────────────────────
$logsDir = __DIR__ . '/../uploads/logs';
$recentLogs = [];
if (isSiteAdmin() && is_dir($logsDir)) {
    $errorFile = $logsDir . '/error-' . date('Y-m-d') . '.log';
    if (file_exists($errorFile)) {
        $lines = @file($errorFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines) {
            $recentLogs = array_slice(array_reverse($lines), 0, 30);
        }
    }
}

// ─── DATA: Worker Log + Email Activity for Selected Campaign ──────────
$selectedCampaign = null;
$workerLog = '';
$campaignEmails = [];
$emailStats = ['total' => 0, 'sent' => 0, 'failed' => 0, 'pending' => 0, 'sending' => 0];

if (!empty($_GET['campaign_id'])) {
    $cid = (int)$_GET['campaign_id'];
    $stmt = $db->prepare("SELECT id, name, status, sent_count, failed_count, total_count FROM campaigns WHERE id = ? AND user_id = ?");
    $stmt->execute([$cid, $uid]);
    $selectedCampaign = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if ($selectedCampaign) {
        // Load ALL emails from DB (source of truth)
        try {
            $emStmt = $db->prepare("
                SELECT 
                    ce.id, ce.recipient_email, ce.recipient_name, ce.status, 
                    ce.error_message, ce.bounce_type, ce.sent_at, ce.opened_at, ce.open_count,
                    ce.retry_count,
                    sa.email AS smtp_email, sa.label AS smtp_label, sa.sender_name
                FROM campaign_emails ce
                LEFT JOIN smtp_accounts sa ON sa.id = ce.smtp_account_id
                WHERE ce.campaign_id = ?
                ORDER BY ce.id ASC
            ");
            $emStmt->execute([$cid]);
            $campaignEmails = $emStmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            // retry_count column may not exist yet
            $emStmt = $db->prepare("
                SELECT 
                    ce.id, ce.recipient_email, ce.recipient_name, ce.status, 
                    ce.error_message, ce.bounce_type, ce.sent_at, ce.opened_at, ce.open_count,
                    0 AS retry_count,
                    sa.email AS smtp_email, sa.label AS smtp_label, sa.sender_name
                FROM campaign_emails ce
                LEFT JOIN smtp_accounts sa ON sa.id = ce.smtp_account_id
                WHERE ce.campaign_id = ?
                ORDER BY ce.id ASC
            ");
            $emStmt->execute([$cid]);
            $campaignEmails = $emStmt->fetchAll(PDO::FETCH_ASSOC);
        }
        
        // Compute stats
        foreach ($campaignEmails as $e) {
            $emailStats['total']++;
            $s = $e['status'];
            if (isset($emailStats[$s])) $emailStats[$s]++;
        }
        
        // Load worker log (last 500 lines instead of 200)
        $logFile = __DIR__ . "/../uploads/worker_error_{$cid}.log";
        if (file_exists($logFile)) {
            $workerLog = @file_get_contents($logFile);
            $lines = explode("\n", $workerLog);
            $totalLines = count($lines);
            if ($totalLines > 500) {
                $lines = array_slice($lines, -500);
                $workerLog = "[... showing last 500 of $totalLines lines — full file at /uploads/worker_error_{$cid}.log ...]\n" . implode("\n", $lines);
            }
        }
    }
}

$activeTab = $_GET['tab'] ?? 'campaigns';
?>
<?php $pageTitle = 'Diagnostics'; include __DIR__ . '/templates/header.php'; ?>
<style>
.diag-tabs { display: flex; gap: 4px; border-bottom: 2px solid var(--border); margin: 20px 0 0; flex-wrap: wrap; }
.diag-tab { padding: 12px 20px; cursor: pointer; border: none; background: none; color: var(--text-muted); font-size: 14px; font-weight: 500; border-bottom: 3px solid transparent; margin-bottom: -2px; }
.diag-tab.active { color: var(--brand); border-bottom-color: var(--brand); }
.diag-tab:hover { color: var(--brand); }
.diag-content { padding: 24px 0; }
.diag-card { background: var(--surface); border: 1px solid var(--border); border-radius: var(--radius); padding: 20px; margin-bottom: 16px; }
.diag-card-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px; padding-bottom: 12px; border-bottom: 1px solid var(--border); }
.diag-card-title { font-size: 16px; font-weight: 600; color: var(--text); margin: 0; }
.status-badge { display: inline-block; padding: 3px 10px; border-radius: 12px; font-size: 11px; font-weight: 600; text-transform: uppercase; }
.status-running { background: rgba(25, 118, 210, 0.1); color: #1976d2; }
.status-completed { background: rgba(46, 125, 50, 0.1); color: #4caf50; }
.status-failed { background: rgba(198, 40, 40, 0.1); color: #ef5350; }
.status-paused { background: rgba(239, 108, 0, 0.1); color: #ff9800; }
.status-stalled { background: rgba(194, 24, 91, 0.1); color: #e91e63; animation: pulse 2s infinite; }
.status-draft { background: rgba(102, 102, 102, 0.1); color: var(--text-muted); }
@keyframes pulse { 0%, 100% { opacity: 1; } 50% { opacity: 0.6; } }
.progress-wrap { background: var(--border); border-radius: 4px; height: 8px; overflow: hidden; margin: 8px 0; }
.progress-bar { height: 100%; background: linear-gradient(90deg, var(--brand), #00b894); transition: width 0.3s; }
.stat-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(140px, 1fr)); gap: 12px; margin: 12px 0; }
.stat-box { background: var(--bg-alt); padding: 12px; border-radius: var(--radius-sm); text-align: center; }
.stat-num { font-size: 24px; font-weight: 700; color: var(--text); }
.stat-label { font-size: 11px; color: var(--text-tertiary); text-transform: uppercase; margin-top: 4px; }
.action-btn { padding: 6px 12px; border: 1px solid var(--border); background: var(--surface); border-radius: var(--radius-sm); cursor: pointer; font-size: 12px; text-decoration: none; color: var(--text); display: inline-block; margin-right: 4px; }
.action-btn:hover { background: var(--bg-alt); }
.action-btn-primary { background: var(--brand); color: #fff; border-color: var(--brand); }
.action-btn-primary:hover { background: var(--brand-dark); color: #fff; }
.action-btn-danger { background: var(--surface); color: var(--error); border-color: var(--error); }
.action-btn-warning { background: var(--surface); color: #ef6c00; border-color: #ffa726; }
.alert-banner { padding: 12px 16px; border-radius: var(--radius-sm); margin-bottom: 16px; font-size: 14px; }
.alert-warning { background: rgba(255, 152, 0, 0.1); color: #ff9800; border-left: 4px solid #ff9800; }
.alert-success { background: rgba(76, 175, 80, 0.1); color: #4caf50; border-left: 4px solid #4caf50; }
.log-viewer { background: #111; color: #d4d4d4; padding: 16px; border-radius: var(--radius-sm); font-family: 'Monaco', 'Consolas', monospace; font-size: 12px; max-height: 500px; overflow-y: auto; white-space: pre-wrap; word-wrap: break-word; }
.log-viewer .log-success { color: #6dd400; }
.log-viewer .log-error { color: #ff6b6b; }
.log-viewer .log-info { color: #4fc3f7; }
.table-data { width: 100%; border-collapse: collapse; }
.table-data th { background: var(--bg-alt); padding: 10px 12px; text-align: left; font-weight: 600; font-size: 12px; color: var(--text-muted); text-transform: uppercase; border-bottom: 2px solid var(--border); }
.table-data td { padding: 12px; border-bottom: 1px solid var(--border); font-size: 13px; }
.table-data tr:hover { background: var(--bg-alt); }
.muted { color: var(--text-muted); font-size: 12px; }
.refresh-btn { padding: 8px 16px; background: var(--brand); color: #fff; border: none; border-radius: var(--radius-sm); cursor: pointer; font-size: 13px; }
.refresh-btn:hover { background: var(--brand-dark); }
.empty-state { padding: 40px; text-align: center; color: var(--text-muted); }
.empty-state svg { width: 48px; height: 48px; opacity: 0.3; margin-bottom: 12px; }
</style>

<div class="container" style="max-width: 1280px;">
    <div style="display: flex; justify-content: space-between; align-items: center; padding: 24px 0 8px;">
        <h1 style="margin: 0;">Campaign Diagnostics</h1>
        <button class="refresh-btn" onclick="location.reload()">↻ Refresh</button>
    </div>
    <p class="muted">Monitor running campaigns, troubleshoot issues, and view delivery details.</p>

    

    <div class="diag-tabs">
        <a href="?tab=campaigns" class="diag-tab <?= $activeTab === 'campaigns' ? 'active' : '' ?>">
            📊 Active Campaigns
            <?php if (count(array_filter($activeCampaigns, fn($c) => $c['is_stalled'] ?? false)) > 0): ?>
                <span style="background: #f44336; color: #fff; padding: 1px 6px; border-radius: 10px; font-size: 10px; margin-left: 4px;">!</span>
            <?php endif; ?>
        </a>
        <a href="?tab=bounces" class="diag-tab <?= $activeTab === 'bounces' ? 'active' : '' ?>">⚠ Bounces (<?= count($recentBounces) ?>)</a>
        <a href="?tab=smtp" class="diag-tab <?= $activeTab === 'smtp' ? 'active' : '' ?>">📧 SMTP Health</a>
        <?php if (isSiteAdmin()): ?><a href="?tab=logs" class="diag-tab <?= $activeTab === 'logs' ? 'active' : '' ?>">📜 System Logs</a><?php endif; ?>
        <?php if ($selectedCampaign): ?>
            <a href="?tab=worker_log&campaign_id=<?= $selectedCampaign['id'] ?>" class="diag-tab <?= $activeTab === 'worker_log' ? 'active' : '' ?>">🔍 Worker Log: #<?= $selectedCampaign['id'] ?></a>
        <?php endif; ?>
    </div>

    <div class="diag-content">

    <?php if ($activeTab === 'campaigns'): ?>
        <!-- ─── ACTIVE CAMPAIGNS TAB ─────────────────────────── -->
        
        <?php $stalled = array_filter($activeCampaigns, fn($c) => $c['is_stalled'] ?? false); ?>
        <?php if (count($stalled) > 0): ?>
            <div class="alert-banner alert-warning">
                <strong>⚠ <?= count($stalled) ?> stalled campaign(s) detected.</strong> 
                These appear running but worker has stopped. Click "Resume" to restart them.
            </div>
        <?php endif; ?>

        <?php if (empty($activeCampaigns)): ?>
            <div class="empty-state">
                <p>No active campaigns. Start one from the Campaigns page.</p>
            </div>
        <?php else: ?>
            <?php foreach ($activeCampaigns as $c): 
                $total = max(1, (int)$c['total_count']);
                $done = (int)$c['sent_count'] + (int)$c['failed_count'];
                $pct = round($done / $total * 100);
                $statusClass = $c['is_stalled'] ? 'status-stalled' : 'status-' . $c['status'];
                $statusText = $c['is_stalled'] ? 'STALLED' : strtoupper($c['status']);
            ?>
            <div class="diag-card">
                <div class="diag-card-header">
                    <div>
                        <h3 class="diag-card-title">
                            <?= htmlspecialchars($c['name']) ?> 
                            <span style="color: #999; font-weight: 400; font-size: 13px;">#<?= $c['id'] ?></span>
                        </h3>
                        <span class="status-badge <?= $statusClass ?>"><?= $statusText ?></span>
                        <?php if ($c['is_stalled']): ?>
                            <span class="muted" style="margin-left: 8px;"><?= htmlspecialchars($c['stall_reason']) ?></span>
                        <?php endif; ?>
                    </div>
                    <div>
                        <?php if ($c['status'] === 'running' || $c['is_stalled']): ?>
                            <form method="post" style="display:inline"><?= csrfField() ?><input type="hidden" name="campaign_id" value="<?= $c['id'] ?>"><button type="submit" class="action-btn action-btn-primary" name="action" value="resume">▶ Resume</button></form>
                        <?php endif; ?>
                        <a class="action-btn" href="?tab=worker_log&campaign_id=<?= $c['id'] ?>">View Log</a>
                        <a class="action-btn" href="campaign_view.php?id=<?= $c['id'] ?>">Campaign Page</a>
                        <?php if ($c['failed_count'] > 0): ?>
                            <form method="post" style="display:inline"><?= csrfField() ?><input type="hidden" name="campaign_id" value="<?= $c['id'] ?>"><button type="submit" class="action-btn action-btn-warning" name="action" value="reset_retries"
                               onclick="return confirm('This will move failed emails back to pending and reset retry counter. Continue?')">⟲ Retry Failed</button></form>
                        <?php endif; ?>
                        <?php if ($c['is_stalled'] && $c['pending'] == 0): ?>
                            <form method="post" style="display:inline"><?= csrfField() ?><input type="hidden" name="campaign_id" value="<?= $c['id'] ?>"><button type="submit" class="action-btn action-btn-warning" name="action" value="force_complete" 
                               onclick="return confirm('Force mark as completed?')">Force Complete</button></form>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="progress-wrap">
                    <div class="progress-bar" style="width: <?= $pct ?>%;"></div>
                </div>

                <div class="stat-grid">
                    <div class="stat-box">
                        <div class="stat-num"><?= $c['sent_count'] ?></div>
                        <div class="stat-label">Sent</div>
                    </div>
                    <div class="stat-box">
                        <div class="stat-num" style="color: <?= $c['failed_count'] > 0 ? '#c62828' : '#333' ?>;"><?= $c['failed_count'] ?></div>
                        <div class="stat-label">Failed</div>
                    </div>
                    <div class="stat-box">
                        <div class="stat-num"><?= $c['pending'] ?></div>
                        <div class="stat-label">Pending</div>
                    </div>
                    <div class="stat-box">
                        <div class="stat-num"><?= $c['total_count'] ?></div>
                        <div class="stat-label">Total</div>
                    </div>
                    <div class="stat-box">
                        <div class="stat-num"><?= $pct ?>%</div>
                        <div class="stat-label">Progress</div>
                    </div>
                </div>

                <div class="muted">
                    Delay: <?= $c['delay_seconds'] ?>s between emails
                    <?php if ($c['last_sent']): ?>
                        | Last sent: <?= date('M j, H:i:s', strtotime($c['last_sent'])) ?>
                    <?php endif; ?>
                    <?php if (isset($c['lock_age_seconds']) && $c['lock_age_seconds'] !== null): ?>
                        | Lock heartbeat: <?= $c['lock_age_seconds'] ?>s ago
                    <?php endif; ?>
                </div>
            </div>
            <?php endforeach; ?>
        <?php endif; ?>

    <?php elseif ($activeTab === 'bounces'): ?>
        <!-- ─── BOUNCES TAB ────────────────────────────────────── -->
        
        <div class="diag-card">
            <h3 class="diag-card-title">Recent Bounces (Last 50)</h3>
            
            <?php if (empty($recentBounces)): ?>
                <div class="empty-state">
                    <p>No bounces — your delivery is clean! 🎉</p>
                </div>
            <?php else: ?>
                <table class="table-data">
                    <thead>
                        <tr>
                            <th>Recipient</th>
                            <th>Campaign</th>
                            <th>Sent From</th>
                            <th>Bounce Type</th>
                            <th>Error Message</th>
                            <th>Date</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($recentBounces as $b): ?>
                        <tr>
                            <td><?= htmlspecialchars($b['recipient_email']) ?></td>
                            <td>
                                <a href="campaign_view.php?id=<?= $b['campaign_id'] ?>">
                                    <?= htmlspecialchars($b['campaign_name']) ?>
                                </a>
                                <br><span class="muted">#<?= $b['campaign_id'] ?></span>
                            </td>
                            <td>
                                <?php if ($b['smtp_email']): ?>
                                    <?= htmlspecialchars($b['smtp_label'] ?: $b['smtp_email']) ?>
                                    <br><span class="muted"><?= htmlspecialchars($b['smtp_email']) ?></span>
                                <?php else: ?>
                                    <span class="muted">—</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php 
                                $bClass = $b['bounce_type'] === 'hard' ? 'status-failed' : 'status-paused';
                                ?>
                                <span class="status-badge <?= $bClass ?>"><?= htmlspecialchars($b['bounce_type']) ?></span>
                            </td>
                            <td style="max-width: 400px; font-size: 12px; color: #c62828;">
                                <?= htmlspecialchars($b['error_message']) ?>
                            </td>
                            <td class="muted">
                                <?= $b['sent_at'] ? date('M j, H:i', strtotime($b['sent_at'])) : '—' ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>

    <?php elseif ($activeTab === 'smtp'): ?>
        <!-- ─── SMTP HEALTH TAB ──────────────────────────────── -->
        
        <div class="diag-card">
            <div class="diag-card-header">
                <h3 class="diag-card-title">SMTP Accounts</h3>
                <a class="action-btn action-btn-primary" href="smtp_diagnostic.php">Test SMTP →</a>
            </div>
            
            <?php if (empty($smtpList)): ?>
                <div class="empty-state">
                    <p>No SMTP accounts. <a href="smtp_accounts.php">Add one →</a></p>
                </div>
            <?php else: ?>
                <table class="table-data">
                    <thead>
                        <tr>
                            <th>Email / Label</th>
                            <th>Server</th>
                            <th>Status</th>
                            <th>Sent (24h)</th>
                            <th>Hard Bounces (24h)</th>
                            <th>Health</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($smtpList as $s): 
                            $bounceRate = $s['sent_24h'] > 0 ? round($s['bounces_24h'] / $s['sent_24h'] * 100, 1) : 0;
                            $health = $bounceRate > 5 ? 'poor' : ($bounceRate > 2 ? 'fair' : 'good');
                        ?>
                        <tr>
                            <td>
                                <strong><?= htmlspecialchars($s['email']) ?></strong>
                                <?php if ($s['label']): ?>
                                    <br><span class="muted"><?= htmlspecialchars($s['label']) ?></span>
                                <?php endif; ?>
                            </td>
                            <td class="muted" style="font-size: 12px;">
                                <?= htmlspecialchars($s['smtp_host']) ?>:<?= $s['smtp_port'] ?><br>
                                <?= htmlspecialchars($s['smtp_secure'] ?: 'none') ?>
                            </td>
                            <td>
                                <span class="status-badge <?= $s['is_active'] ? 'status-completed' : 'status-failed' ?>">
                                    <?= $s['is_active'] ? 'ACTIVE' : 'DISABLED' ?>
                                </span>
                            </td>
                            <td><strong><?= $s['sent_24h'] ?></strong></td>
                            <td style="color: <?= $s['bounces_24h'] > 0 ? '#c62828' : '#333' ?>;">
                                <strong><?= $s['bounces_24h'] ?></strong>
                                <?php if ($s['sent_24h'] > 0): ?>
                                    <br><span class="muted"><?= $bounceRate ?>%</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php 
                                $hClass = ['good' => 'status-completed', 'fair' => 'status-paused', 'poor' => 'status-failed'];
                                ?>
                                <span class="status-badge <?= $hClass[$health] ?>"><?= strtoupper($health) ?></span>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>

    <?php elseif ($activeTab === 'logs' && isSiteAdmin()): ?>
        <!-- ─── LOGS TAB ─────────────────────────────────────── -->
        
        <div class="diag-card">
            <h3 class="diag-card-title">System Errors (Today)</h3>
            
            <?php if (empty($recentLogs)): ?>
                <div class="empty-state">
                    <p>No errors logged today — clean system! ✨</p>
                </div>
            <?php else: ?>
                <div class="log-viewer"><?php
                    foreach ($recentLogs as $line) {
                        $parsed = json_decode($line, true);
                        if ($parsed) {
                            echo '[' . htmlspecialchars($parsed['timestamp']) . '] ';
                            echo '<span class="log-error">' . htmlspecialchars($parsed['level']) . '</span> ';
                            echo htmlspecialchars($parsed['message']);
                            if (!empty($parsed['context'])) {
                                echo ' ' . htmlspecialchars(json_encode($parsed['context']));
                            }
                            echo "\n";
                        } else {
                            echo htmlspecialchars($line) . "\n";
                        }
                    }
                ?></div>
            <?php endif; ?>
        </div>

    <?php elseif ($activeTab === 'worker_log' && $selectedCampaign): ?>
        <!-- ─── CAMPAIGN ACTIVITY TAB (Email-by-email + Worker Log) ──────────── -->
        
        <!-- Summary stats -->
        <div class="diag-card" style="margin-bottom:12px;">
            <div class="diag-card-header">
                <h3 class="diag-card-title">Campaign #<?= $selectedCampaign['id'] ?> — <?= htmlspecialchars($selectedCampaign['name']) ?></h3>
                <div>
                    <a class="action-btn" href="?tab=campaigns">← Back</a>
                    <?php if ($selectedCampaign['status'] === 'running'): ?>
                    <form method="post" style="display:inline"><?= csrfField() ?><input type="hidden" name="campaign_id" value="<?= $selectedCampaign['id'] ?>"><button type="submit" class="action-btn action-btn-primary" name="action" value="resume">▶ Resume</button></form>
                    <?php endif; ?>
                </div>
            </div>
            <div class="stat-grid">
                <div class="stat-box"><div class="stat-num"><?= $emailStats['total'] ?></div><div class="stat-label">Total</div></div>
                <div class="stat-box"><div class="stat-num" style="color:#4caf50;"><?= $emailStats['sent'] ?></div><div class="stat-label">Sent</div></div>
                <div class="stat-box"><div class="stat-num" style="color:var(--error);"><?= $emailStats['failed'] ?></div><div class="stat-label">Failed</div></div>
                <div class="stat-box"><div class="stat-num" style="color:var(--brand);"><?= $emailStats['sending'] ?></div><div class="stat-label">Sending</div></div>
                <div class="stat-box"><div class="stat-num" style="color:var(--text-muted);"><?= $emailStats['pending'] ?></div><div class="stat-label">Pending</div></div>
            </div>
        </div>
        
        <!-- Sub-tabs: Activity Table | Worker Log -->
        <?php $subTab = $_GET['sub'] ?? 'activity'; ?>
        <div style="display:flex;gap:4px;border-bottom:1px solid #ddd;margin-bottom:16px;">
            <a href="?tab=worker_log&campaign_id=<?= $selectedCampaign['id'] ?>&sub=activity" 
               class="diag-tab <?= $subTab === 'activity' ? 'active' : '' ?>" style="padding:8px 16px;font-size:13px;">
                📋 Email Activity (<?= $emailStats['total'] ?>)
            </a>
            <a href="?tab=worker_log&campaign_id=<?= $selectedCampaign['id'] ?>&sub=log" 
               class="diag-tab <?= $subTab === 'log' ? 'active' : '' ?>" style="padding:8px 16px;font-size:13px;">
                🔍 Worker SMTP Log
            </a>
        </div>
        
        <?php if ($subTab === 'activity'): ?>
        <!-- EMAIL ACTIVITY TABLE (from DB - source of truth) -->
        <div class="diag-card">
            <div style="display:flex;gap:8px;margin-bottom:12px;align-items:center;">
                <strong>Filter:</strong>
                <a href="?tab=worker_log&campaign_id=<?= $selectedCampaign['id'] ?>&sub=activity" class="action-btn">All</a>
                <a href="?tab=worker_log&campaign_id=<?= $selectedCampaign['id'] ?>&sub=activity&filter=sent" class="action-btn" style="<?= ($_GET['filter']??'') === 'sent' ? 'background:rgba(76, 175, 80, 0.1); color:#4caf50;' : '' ?>">Sent</a>
                <a href="?tab=worker_log&campaign_id=<?= $selectedCampaign['id'] ?>&sub=activity&filter=failed" class="action-btn" style="<?= ($_GET['filter']??'') === 'failed' ? 'background:rgba(198, 40, 40, 0.1); color:var(--error);' : '' ?>">Failed</a>
                <a href="?tab=worker_log&campaign_id=<?= $selectedCampaign['id'] ?>&sub=activity&filter=pending" class="action-btn" style="<?= ($_GET['filter']??'') === 'pending' ? 'background:rgba(239, 108, 0, 0.1); color:#ff9800;' : '' ?>">Pending</a>
                <a href="?tab=worker_log&campaign_id=<?= $selectedCampaign['id'] ?>&sub=activity&filter=sending" class="action-btn" style="<?= ($_GET['filter']??'') === 'sending' ? 'background:rgba(249, 115, 22, 0.15); color:var(--brand);' : '' ?>">Sending</a>
                <span class="muted" style="margin-left:auto;font-size:12px;">Showing live data from database</span>
            </div>
            
            <?php
            $filter = $_GET['filter'] ?? '';
            $filteredEmails = $filter ? array_filter($campaignEmails, fn($e) => $e['status'] === $filter) : $campaignEmails;
            ?>
            
            <?php if (empty($filteredEmails)): ?>
                <div class="empty-state">No emails match this filter.</div>
            <?php else: ?>
                <table class="table-data">
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>Recipient</th>
                            <th>Sent From (SMTP)</th>
                            <th>Status</th>
                            <th>Sent At</th>
                            <th>Opens</th>
                            <th>Error / Details</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($filteredEmails as $idx => $e): ?>
                        <tr>
                            <td class="muted"><?= htmlspecialchars($e['id']) ?></td>
                            <td>
                                <strong><?= htmlspecialchars($e['recipient_email']) ?></strong>
                                <?php if ($e['recipient_name']): ?>
                                    <br><span class="muted" style="font-size:11px;"><?= htmlspecialchars($e['recipient_name']) ?></span>
                                <?php endif; ?>
                            </td>
                            <td style="font-size:12px;">
                                <?php if ($e['smtp_email']): ?>
                                    <?= htmlspecialchars($e['smtp_label'] ?: $e['smtp_email']) ?>
                                    <br><span class="muted"><?= htmlspecialchars($e['smtp_email']) ?></span>
                                    <?php if ($e['sender_name']): ?>
                                        <br><span class="muted" style="font-size:11px;">"<?= htmlspecialchars($e['sender_name']) ?>"</span>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <span class="muted">—</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php 
                                $sClass = match($e['status']) {
                                    'sent' => 'status-completed',
                                    'failed' => 'status-failed',
                                    'sending' => 'status-running',
                                    'pending' => 'status-draft',
                                    default => 'status-draft',
                                };
                                ?>
                                <span class="status-badge <?= $sClass ?>"><?= strtoupper($e['status']) ?></span>
                                <?php if ($e['bounce_type'] && $e['status'] === 'failed'): ?>
                                    <br><span class="muted" style="font-size:11px;">Bounce: <?= htmlspecialchars($e['bounce_type']) ?></span>
                                <?php endif; ?>
                                <?php if ($e['retry_count'] > 1): ?>
                                    <br><span class="muted" style="font-size:11px;">Attempts: <?= $e['retry_count'] ?></span>
                                <?php endif; ?>
                            </td>
                            <td class="muted" style="font-size:12px;">
                                <?= $e['sent_at'] ? date('M j, H:i:s', strtotime($e['sent_at'])) : '—' ?>
                            </td>
                            <td>
                                <?php if ($e['open_count'] > 0): ?>
                                    <span class="status-badge status-completed"><?= $e['open_count'] ?>x</span>
                                <?php elseif ($e['status'] === 'sent'): ?>
                                    <span class="muted">Not yet</span>
                                <?php else: ?>—<?php endif; ?>
                            </td>
                            <td style="max-width:300px;font-size:12px;color:#c62828;word-break:break-word;">
                                <?= htmlspecialchars($e['error_message'] ?? '') ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
        
        <?php else: ?>
        <!-- WORKER SMTP LOG (debug log) -->
        <div class="diag-card">
            <div class="diag-card-header">
                <h3 class="diag-card-title">SMTP Conversation Log</h3>
                <span class="muted" style="font-size:11px;">Debug log — for accurate counts, use Email Activity tab</span>
            </div>
            <?php if (empty($workerLog)): ?>
                <div class="empty-state">No worker log yet. Start the campaign to see activity.</div>
            <?php else: ?>
                <div class="log-viewer"><?php
                    $lines = explode("\n", $workerLog);
                    foreach ($lines as $line) {
                        if (strpos($line, '✓ SENT') !== false) {
                            echo '<span class="log-success">' . htmlspecialchars($line) . '</span>' . "\n";
                        } elseif (strpos($line, '✗') !== false || strpos($line, 'FAILED') !== false || strpos($line, 'ERROR') !== false) {
                            echo '<span class="log-error">' . htmlspecialchars($line) . '</span>' . "\n";
                        } elseif (strpos($line, '===') !== false || strpos($line, '[BATCH]') !== false || strpos($line, 'RESUMED') !== false) {
                            echo '<span class="log-info">' . htmlspecialchars($line) . '</span>' . "\n";
                        } else {
                            echo htmlspecialchars($line) . "\n";
                        }
                    }
                ?></div>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    <?php endif; ?>

    </div>
</div>

<script>
// Auto-refresh active campaigns tab every 10 seconds if any are running
<?php if ($activeTab === 'campaigns' && !empty(array_filter($activeCampaigns, fn($c) => $c['status'] === 'running'))): ?>
setTimeout(function() {
    location.reload();
}, 10000);
<?php endif; ?>
</script>
<?php require __DIR__ . '/templates/footer.php'; ?>
