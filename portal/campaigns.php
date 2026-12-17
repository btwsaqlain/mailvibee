<?php
// ── Handle POST actions BEFORE any output ──
ini_set('display_errors', 0);
error_reporting(E_ALL);
require_once __DIR__ . '/../includes/db.php';
requireLogin();

$db = Database::connect();
$uid = $_SESSION['user_id'];
$action = $_GET['action'] ?? 'list';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $postAction = $_POST['action'] ?? '';

    if ($postAction === 'create') {
        $name         = trim($_POST['name'] ?? '');
        $templateId   = (int)($_POST['template_id'] ?? 0);
        $subject      = trim($_POST['subject'] ?? '');
        $bodyHtml     = $_POST['body_html'] ?? ($_POST['steps'][1]['body_html'] ?? '');
        $delaySeconds = max(1, (int)($_POST['delay_seconds'] ?? 35));
        $trackOpens   = isset($_POST['track_opens']) ? 1 : 0;
        $trackClicks  = isset($_POST['track_clicks']) ? 1 : 0;
        $smartSend    = isset($_POST['smart_send']) ? 1 : 0;
        
        $abTestEnabled = isset($_POST['ab_test_enabled']) ? 1 : 0;
        $abWaitHours   = max(1, (int)($_POST['ab_wait_hours'] ?? 24));
        $abVariants    = [];
        if ($abTestEnabled && !empty($_POST['ab_variants']) && is_array($_POST['ab_variants'])) {
            foreach ($_POST['ab_variants'] as $k => $v) {
                if (trim($v)) $abVariants[$k] = trim($v);
            }
            if (empty($abVariants)) {
                $abTestEnabled = 0;
            } else {
                $subject = "A/B Test"; // Default subject when A/B testing is on
            }
        }
        $abVariantsJson = $abTestEnabled ? json_encode($abVariants) : null;
        
        // Get user timezone
        $userTz = 'UTC';
        try {
            $tzStmt = $db->prepare("SELECT timezone FROM users WHERE id = ?");
            $tzStmt->execute([$uid]);
            $userTz = $tzStmt->fetchColumn() ?: 'UTC';
        } catch (Exception $e) {}
        
        // Handle scheduled send time (convert from user TZ → UTC for storage)
        $scheduledSendTime = null;
        if (isset($_POST['schedule_send']) && $_POST['schedule_send']) {
            $scheduleDate = trim($_POST['schedule_date'] ?? '');
            $scheduleTime = trim($_POST['schedule_time'] ?? '');
            if ($scheduleDate && $scheduleTime) {
                try {
                    // Parse in user's timezone
                    $userDateTime = new DateTime($scheduleDate . ' ' . $scheduleTime, new DateTimeZone($userTz));
                    // Convert to UTC for storage
                    $userDateTime->setTimezone(new DateTimeZone('UTC'));
                    $scheduledSendTime = $userDateTime->format('Y-m-d H:i:s');
                    
                    // Must be in future
                    if (strtotime($scheduledSendTime . ' UTC') <= time()) {
                        setFlash('error', 'Scheduled time must be in the future (in your timezone: ' . $userTz . ').');
                        header('Location: campaigns.php?action=new');
                        exit;
                    }
                } catch (Exception $e) {
                    setFlash('error', 'Invalid schedule time: ' . $e->getMessage());
                    header('Location: campaigns.php?action=new');
                    exit;
                }
            }
        }

        if ($templateId > 0) {
            $tpl = $db->prepare("SELECT subject, body_html FROM email_templates WHERE id = ? AND user_id = ?");
            $tpl->execute([$templateId, $uid]);
            $tplData = $tpl->fetch();
            if ($tplData) {
                $subject  = $subject ?: $tplData['subject'];
                $bodyHtml = $bodyHtml ?: $tplData['body_html'];
            }
        }

        if (!$name || !$subject || !$bodyHtml) {
            setFlash('error', 'Campaign name, subject, and body are required.');
            header('Location: campaigns.php?action=new');
            exit;
        }

        if (empty($_FILES['csv_file']['tmp_name'])) {
            setFlash('error', 'Please upload a contacts CSV file.');
            header('Location: campaigns.php?action=new');
            exit;
        }

        // Handle attachment upload
        $attachmentPath = null;
        $attachmentName = null;
        if (!empty($_FILES['attachment']['tmp_name']) && $_FILES['attachment']['error'] === UPLOAD_ERR_OK) {
            // ── Attachment Security ──
            $maxSize = 10 * 1024 * 1024; // 10MB
            $allowedExts = ['pdf', 'docx', 'xlsx', 'png', 'jpg', 'jpeg', 'gif', 'csv', 'txt'];
            $blockedExts = ['exe', 'bat', 'js', 'php', 'sh', 'cmd', 'vbs', 'ps1', 'msi', 'com', 'scr', 'pif', 'jar', 'py', 'rb', 'pl'];
            
            $attachmentName = basename($_FILES['attachment']['name']);
            $ext = strtolower(pathinfo($attachmentName, PATHINFO_EXTENSION));
            
            if ($_FILES['attachment']['size'] > $maxSize) {
                setFlash('error', 'Attachment too large. Maximum file size is 10MB.');
                header('Location: campaigns.php?action=new');
                exit;
            }
            
            if (in_array($ext, $blockedExts)) {
                setFlash('error', 'Dangerous file type detected (' . strtoupper($ext) . '). Upload rejected for security.');
                header('Location: campaigns.php?action=new');
                exit;
            }
            
            if (!in_array($ext, $allowedExts)) {
                setFlash('error', 'Unsupported file type (.' . $ext . '). Allowed: ' . implode(', ', array_map(fn($e) => '.' . $e, $allowedExts)));
                header('Location: campaigns.php?action=new');
                exit;
            }
            
            $uploadDir = __DIR__ . '/../uploads';
            if (!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);
            $safeFilename = bin2hex(random_bytes(8)) . '_' . time() . '.' . $ext;
            $attachmentPath = $uploadDir . '/' . $safeFilename;
            if (!move_uploaded_file($_FILES['attachment']['tmp_name'], $attachmentPath)) {
                setFlash('error', 'Failed to upload attachment.');
                header('Location: campaigns.php?action=new');
                exit;
            }
        }

        // ── CSV Import via CsvImporter (stream-based) ──
        require_once __DIR__ . '/../includes/CsvImporter.php';

        $isDraft = !empty($_POST['save_draft']);
        $hasCsv = !empty($_FILES['csv_file']['tmp_name']);

        if (!$isDraft || $hasCsv) {
            // Step 1: Validate file before anything else
            $tempImporter = new CsvImporter($db, $uid, 0); // campaignId=0 for validation only
            $validationError = $tempImporter->validateFile($_FILES['csv_file']);
            if ($validationError) {
                setFlash('error', $validationError);
                header('Location: campaigns.php?action=new');
                exit;
            }
        }

        // Step 2: Create campaign record
        try {
            $stmt = $db->prepare("INSERT INTO campaigns (user_id, name, template_id, subject, body_html, delay_seconds, track_opens, track_clicks, attachment_path, attachment_name, scheduled_send_time, status, total_count, ab_test_enabled, ab_variants, ab_wait_hours, smart_send) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'draft', 0, ?, ?, ?, ?)");
            $stmt->execute([$uid, $name, $templateId ?: null, $subject, $bodyHtml, $delaySeconds, $trackOpens, $trackClicks, $attachmentPath, $attachmentName, $scheduledSendTime, $abTestEnabled, $abVariantsJson, $abWaitHours, $smartSend]);
        } catch (PDOException $e) {
            $stmt = $db->prepare("INSERT INTO campaigns (user_id, name, template_id, subject, body_html, delay_seconds, scheduled_send_time, status, total_count, ab_test_enabled, ab_variants, ab_wait_hours, smart_send) VALUES (?, ?, ?, ?, ?, ?, ?, 'draft', 0, ?, ?, ?, ?)");
            $stmt->execute([$uid, $name, $templateId ?: null, $subject, $bodyHtml, $delaySeconds, $scheduledSendTime, $abTestEnabled, $abVariantsJson, $abWaitHours, $smartSend]);
        }
        $campaignId = $db->lastInsertId();

        // Step 2b: Save campaign steps (follow-up sequence)
        $steps = $_POST['steps'] ?? [];
        ksort($steps);
        $stepNumber = 0;
        foreach ($steps as $key => $stepData) {
            $stepNumber++;
            $stepSubject = ($stepNumber === 1) ? $subject : trim($stepData['subject'] ?? '');
            $stepBody = trim($stepData['body_html'] ?? '');
            $stepDelay = max(0, (int)($stepData['delay_days'] ?? 0));
            
            if (empty($stepSubject) || empty($stepBody)) continue;
            
            try {
                $db->prepare("INSERT INTO campaign_steps (campaign_id, step_number, subject, body_html, delay_days) VALUES (?, ?, ?, ?, ?)")
                   ->execute([$campaignId, $stepNumber, $stepSubject, $stepBody, $stepDelay]);
            } catch (PDOException $e) { /* table may not exist on old installs */ }
        }

        if ($hasCsv) {
            // Step 3: Run stream import with dedup settings
            $importer = new CsvImporter($db, $uid, $campaignId);
            $importer->setCsvDedupMode($_POST['csv_dedup_mode'] ?? 'skip');
            $importer->setCrossDedupMode($_POST['cross_dedup_mode'] ?? 'skip');

            $result = $importer->import($_FILES['csv_file']['tmp_name']);

            if (!$result['success']) {
                // Fatal import error — delete the empty campaign
                $db->prepare("DELETE FROM campaigns WHERE id = ?")->execute([$campaignId]);
                setFlash('error', 'CSV Import Failed: ' . $result['error']);
                header('Location: campaigns.php?action=new');
                exit;
            }

            // Step 4: Build detailed stats flash
            $stats = [];
            $stats[] = "Uploaded: {$result['total_rows']} rows";
            $stats[] = "Imported: {$result['imported']} contacts";
            if ($result['csv_duplicates'] > 0) {
                $stats[] = "CSV Duplicates: {$result['csv_duplicates']}";
            }
            if ($result['cross_duplicates'] > 0) {
                $stats[] = "Previously Contacted: {$result['cross_duplicates']}";
            }
            if ($result['invalid'] > 0) {
                $stats[] = "Invalid Emails: {$result['invalid']}";
            }
            if ($result['disposable'] > 0) {
                $stats[] = "Disposable Emails (Skipped): {$result['disposable']}";
            }
            if ($result['invalid_domain'] > 0) {
                $stats[] = "Invalid Domains (Skipped): {$result['invalid_domain']}";
            }
            if ($result['skipped'] > 0) {
                $stats[] = "Skipped: {$result['skipped']}";
            }
            $flashMsg = "Campaign created! " . implode(' · ', $stats);
            if (!empty($result['errors'])) {
                $flashMsg .= " ⚠ " . implode('; ', $result['errors']);
            }
            setFlash('success', $flashMsg);
            header("Location: campaign_view.php?id=$campaignId");
        } else {
            setFlash('success', 'Draft saved successfully.');
            header("Location: campaigns.php");
        }
        exit;
    }

    if ($postAction === 'update') {
        $id = (int)($_POST['id'] ?? 0);
        
        $check = $db->prepare("SELECT status FROM campaigns WHERE id = ? AND user_id = ?");
        $check->execute([$id, $uid]);
        $camp = $check->fetch();
        if (!$camp || !in_array(trim(strtolower($camp['status'])), ['draft', 'paused', 'completed'])) {
            setFlash('error', 'Only draft, paused, or completed campaigns can be edited. Status: ' . htmlspecialchars($camp['status'] ?? 'unknown'));
            header("Location: campaign_view.php?id=$id");
            exit;
        }

        $name         = trim($_POST['name'] ?? '');
        $subject      = trim($_POST['subject'] ?? '');
        $bodyHtml     = $_POST['body_html'] ?? ($_POST['steps'][1]['body_html'] ?? '');
        $delaySeconds = max(15, (int)($_POST['delay_seconds'] ?? 35));
        $trackOpens   = isset($_POST['track_opens']) ? 1 : 0;
        $trackClicks  = isset($_POST['track_clicks']) ? 1 : 0;
        $smartSend    = isset($_POST['smart_send']) ? 1 : 0;
        
        $abTestEnabled = isset($_POST['ab_test_enabled']) ? 1 : 0;
        $abWaitHours   = max(1, (int)($_POST['ab_wait_hours'] ?? 24));
        $abVariants    = [];
        if ($abTestEnabled && !empty($_POST['ab_variants']) && is_array($_POST['ab_variants'])) {
            foreach ($_POST['ab_variants'] as $k => $v) {
                if (trim($v)) $abVariants[$k] = trim($v);
            }
            if (empty($abVariants)) {
                $abTestEnabled = 0;
            } else {
                $subject = "A/B Test";
            }
        }
        $abVariantsJson = $abTestEnabled ? json_encode($abVariants) : null;
        
        $userTz = 'UTC';
        try {
            $tzStmt = $db->prepare("SELECT timezone FROM users WHERE id = ?");
            $tzStmt->execute([$uid]);
            $userTz = $tzStmt->fetchColumn() ?: 'UTC';
        } catch (Exception $e) {}

        $scheduledSendTime = null;
        if (isset($_POST['schedule_send']) && $_POST['schedule_send']) {
            $scheduleDate = trim($_POST['schedule_date'] ?? '');
            $scheduleTime = trim($_POST['schedule_time'] ?? '');
            if ($scheduleDate && $scheduleTime) {
                try {
                    $userDateTime = new DateTime($scheduleDate . ' ' . $scheduleTime, new DateTimeZone($userTz));
                    $userDateTime->setTimezone(new DateTimeZone('UTC'));
                    $scheduledSendTime = $userDateTime->format('Y-m-d H:i:s');
                    if (strtotime($scheduledSendTime . ' UTC') <= time()) {
                        setFlash('error', 'Scheduled time must be in the future.');
                        header("Location: campaigns.php?action=edit&id=$id");
                        exit;
                    }
                } catch (Exception $e) {}
            }
        }

        if (!$name || !$subject || !$bodyHtml) {
            setFlash('error', 'Campaign name, subject, and body are required.');
            header("Location: campaigns.php?action=edit&id=$id");
            exit;
        }

        try {
            $db->prepare("UPDATE campaigns SET name=?, template_id=?, subject=?, body_html=?, delay_seconds=?, track_opens=?, track_clicks=?, scheduled_send_time=?, ab_test_enabled=?, ab_variants=?, ab_wait_hours=?, smart_send=? WHERE id=? AND user_id=?")
               ->execute([$name, $templateId ?: null, $subject, $bodyHtml, $delaySeconds, $trackOpens, $trackClicks, $scheduledSendTime, $abTestEnabled, $abVariantsJson, $abWaitHours, $smartSend, $id, $uid]);
        } catch (PDOException $e) {
            $stmt = $db->prepare("UPDATE campaigns SET name = ?, subject = ?, body_html = ?, delay_seconds = ?, scheduled_send_time = ?, ab_test_enabled = ?, ab_variants = ?, ab_wait_hours = ?, smart_send = ? WHERE id = ? AND user_id = ?");
            $stmt->execute([$name, $subject, $bodyHtml, $delaySeconds, $scheduledSendTime, $abTestEnabled, $abVariantsJson, $abWaitHours, $smartSend, $id, $uid]);
        }
        
        // Update campaign steps
        try {
            $db->prepare("DELETE FROM campaign_steps WHERE campaign_id = ?")->execute([$id]);
            $steps = $_POST['steps'] ?? [];
            ksort($steps);
            $stepNumber = 0;
            foreach ($steps as $key => $stepData) {
                $stepNumber++;
                $stepSubject = ($stepNumber === 1) ? $subject : trim($stepData['subject'] ?? '');
                $stepBody = trim($stepData['body_html'] ?? '');
                $stepDelay = max(0, (int)($stepData['delay_days'] ?? 0));
                
                if (empty($stepSubject) || empty($stepBody)) continue;
                
                $db->prepare("INSERT INTO campaign_steps (campaign_id, step_number, subject, body_html, delay_days) VALUES (?, ?, ?, ?, ?)")
                   ->execute([$id, $stepNumber, $stepSubject, $stepBody, $stepDelay]);
            }
        } catch (PDOException $e) { /* table may not exist on old installs */ }
        
        setFlash('success', 'Campaign updated successfully.');
        header("Location: campaign_view.php?id=$id");
        exit;
    }

    if ($postAction === 'delete') {
        $camp = $db->prepare("SELECT attachment_path FROM campaigns WHERE id = ? AND user_id = ?");
        $camp->execute([(int)$_POST['id'], $uid]);
        $campData = $camp->fetch();
        if ($campData && $campData['attachment_path'] && file_exists($campData['attachment_path'])) { unlink($campData['attachment_path']); }

        $id = (int)($_POST['id'] ?? 0);
        $stmt = $db->prepare("DELETE FROM campaigns WHERE id = ? AND user_id = ?");
        $stmt->execute([$id, $uid]);
        setFlash('success', 'Campaign deleted.');
        header('Location: campaigns.php');
        exit;
    }
}

// ── All POST actions complete, now load page ──
$pageTitle = 'Campaigns';

// Load campaign for edit or duplicate
$editCampaign = null;
if ($action === 'edit') {
    $editId = (int)($_GET['id'] ?? 0);
    $editStmt = $db->prepare("SELECT * FROM campaigns WHERE id = ? AND user_id = ?");
    $editStmt->execute([$editId, $uid]);
    $editCampaign = $editStmt->fetch();
    if (!$editCampaign || !in_array(trim(strtolower($editCampaign['status'])), ['draft', 'paused', 'completed'])) {
        setFlash('error', 'Campaign not found or cannot be edited. Status: ' . htmlspecialchars($editCampaign['status'] ?? 'unknown'));
        header("Location: campaigns.php");
        exit;
    }
} elseif ($action === 'new' && isset($_GET['duplicate_id'])) {
    $dupId = (int)$_GET['duplicate_id'];
    $dupStmt = $db->prepare("SELECT * FROM campaigns WHERE id = ? AND user_id = ?");
    $dupStmt->execute([$dupId, $uid]);
    $editCampaign = $dupStmt->fetch();
    if ($editCampaign) {
        $editCampaign['name'] = "Copy of " . $editCampaign['name'];
        $editCampaign['original_id'] = $editCampaign['id'];
        unset($editCampaign['id']); // Ensure it behaves as a new campaign
    }
}

// Load user timezone for schedule display
$userTimezone = 'UTC';
try {
    $tzStmt = $db->prepare("SELECT timezone FROM users WHERE id = ?");
    $tzStmt->execute([$uid]);
    $userTimezone = $tzStmt->fetchColumn() ?: 'UTC';
} catch (Exception $e) {}

// Load SMTP accounts for test email
$smtpStmt = $db->prepare("SELECT id, email FROM smtp_accounts WHERE user_id = ? AND is_active = 1");
$smtpStmt->execute([$uid]);
$smtpAccounts = $smtpStmt->fetchAll();

require_once __DIR__ . '/templates/header.php';

// Load templates for dropdown
$tplStmt = $db->prepare("SELECT id, name, subject FROM email_templates WHERE user_id = ? ORDER BY name");
$tplStmt->execute([$uid]);
$templates = $tplStmt->fetchAll();

// Load campaigns
try {
    $campStmt = $db->prepare("SELECT id, name, status, track_opens, track_clicks, scheduled_send_time, total_count, sent_count, failed_count, created_at FROM campaigns WHERE user_id = ? ORDER BY created_at DESC");
    $campStmt->execute([$uid]);
} catch (PDOException $e) {
    try {
        $campStmt = $db->prepare("SELECT id, name, status, 0 as track_opens, 0 as track_clicks, NULL as scheduled_send_time, total_count, sent_count, failed_count, created_at FROM campaigns WHERE user_id = ? ORDER BY created_at DESC");
        $campStmt->execute([$uid]);
    } catch (PDOException $e2) {
        $campStmt = $db->prepare("SELECT id, name, status, 0 as track_opens, 0 as track_clicks, NULL as scheduled_send_time, 0 as total_count, 0 as sent_count, 0 as failed_count, created_at FROM campaigns WHERE user_id = ? ORDER BY created_at DESC");
        $campStmt->execute([$uid]);
    }
}
$campaigns = $campStmt->fetchAll();
?>

<div class="page-header">
    <div>
        <h1>Campaigns</h1>
        <p>Create and manage email campaigns</p>
    </div>
    <?php if ($action === 'list'): ?>
        <a href="campaigns.php?action=new" class="btn btn-primary">
            <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15"/></svg>
            New Campaign
        </a>
    <?php else: ?>
        <a href="campaigns.php" class="btn">
            <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M10.5 19.5L3 12m0 0l7.5-7.5M3 12h18"/></svg>
            Back to List
        </a>
    <?php endif; ?>
</div>

<?php if ($action === 'new' || $action === 'edit'): ?>

    <div class="campaign-builder-container">
        <form method="POST" enctype="multipart/form-data" id="campaignForm">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="<?= $action === 'edit' ? 'update' : 'create' ?>">
            <?php if ($action === 'edit'): ?><input type="hidden" name="id" value="<?= $editCampaign['id'] ?>"><?php endif; ?>

            <div class="campaign-grid">
                <div class="campaign-grid-left">
            
            <!-- Core Details -->
            <div class="premium-card">
                <div class="premium-card-header">
                    <div class="premium-card-icon">
                        <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"/></svg>
                    </div>
                    <div>
                        <h2 class="premium-card-title">Campaign Details</h2>
                        <p class="premium-card-subtitle">Name and initial settings for your outreach</p>
                    </div>
                </div>

                <div class="form-group">
                    <label>Campaign Name</label>
                    <input type="text" name="name" placeholder="e.g. AI Engineers Outreach — May 2026" value="<?= sanitize($editCampaign['name'] ?? '') ?>" required>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label>Use Template (optional)</label>
                        <select name="template_id" id="templateSelect" onchange="loadTemplate(this.value)">
                            <option value="0">— Custom (write below) —</option>
                            <?php foreach ($templates as $t): ?>
                                <option value="<?= $t['id'] ?>" <?= ($editCampaign['template_id'] ?? 0) == $t['id'] ? 'selected' : '' ?>><?= sanitize($t['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Minimum Delay Between Emails (seconds)</label>
                        <input type="number" name="delay_seconds" value="<?= $editCampaign['delay_seconds'] ?? 35 ?>" min="25" style="padding:10px 12px;border:1px solid var(--border);border-radius:var(--radius-md);width:100%;">
                        <div class="help-text" style="font-size:12px;margin-top:6px;">We automatically add a random 0 to 40 second delay on top of this minimum to mimic human sending and prevent bans.</div>
                        <div style="margin-top:12px; display:flex; align-items:center; gap: 12px;">
                            <label class="ui-switch">
                                <input type="checkbox" name="smart_send" value="1" <?= (!empty($editCampaign['smart_send'])) ? 'checked' : '' ?>>
                                <span class="ui-slider"></span>
                            </label>
                            <span style="font-size:13px;font-weight:500;color:var(--text);">Enable Smart Predictive Send Time</span>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Subject & A/B Testing -->
            <div class="premium-card">
                <div class="premium-card-header">
                    <div class="premium-card-icon">
                        <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M19.428 15.428a2 2 0 00-1.022-.547l-2.387-.477a6 6 0 00-3.86.517l-.318.158a6 6 0 01-3.86.517L6.05 15.21a2 2 0 00-1.806.547M8 4h8l-1 1v5.172a2 2 0 00.586 1.414l5 5c1.26 1.26.367 3.414-1.415 3.414H4.828c-1.782 0-2.674-2.154-1.414-3.414l5-5A2 2 0 009 10.172V5L8 4z"/></svg>
                    </div>
                    <div style="flex:1;">
                        <h2 class="premium-card-title">Subject Line & A/B Testing</h2>
                        <p class="premium-card-subtitle">Test multiple variants to optimize open rates</p>
                    </div>
                    <div style="display:flex; align-items:center; gap: 10px;">
                        <span style="font-size:13px;font-weight:600;color:var(--text);">Enable A/B Test</span>
                        <label class="ui-switch">
                            <input type="checkbox" id="abTestToggle" name="ab_test_enabled" value="1" <?= (!empty($editCampaign['ab_test_enabled'])) ? 'checked' : '' ?> onchange="toggleAbTest(this.checked)">
                            <span class="ui-slider"></span>
                        </label>
                    </div>
                </div>
                
                <div id="standardSubjectContainer">
                    <label>Subject Line</label>
                    <input type="text" name="subject" id="subjectField" placeholder="Email subject... use ${name} for personalization" value="<?= sanitize($editCampaign['subject'] ?? '') ?>" required>
                </div>
                
                <div id="abTestContainer" class="animated-panel <?= (!empty($editCampaign['ab_test_enabled'])) ? 'open' : '' ?>">
                    <div style="display:flex;flex-direction:column;gap:12px;">
                        <div>
                            <label style="font-size:13px;">Variant A (10%)</label>
                            <input type="text" name="ab_variants[A]" id="abVariantA" placeholder="Subject A..." value="<?= sanitize(json_decode($editCampaign['ab_variants'] ?? '{}', true)['A'] ?? '') ?>">
                        </div>
                        <div>
                            <label style="font-size:13px;">Variant B (10%)</label>
                            <input type="text" name="ab_variants[B]" id="abVariantB" placeholder="Subject B..." value="<?= sanitize(json_decode($editCampaign['ab_variants'] ?? '{}', true)['B'] ?? '') ?>">
                        </div>
                        <div>
                            <label style="font-size:13px;">Variant C (10%) - Optional</label>
                            <input type="text" name="ab_variants[C]" id="abVariantC" placeholder="Subject C..." value="<?= sanitize(json_decode($editCampaign['ab_variants'] ?? '{}', true)['C'] ?? '') ?>">
                        </div>
                    </div>
                    
                    <div class="form-row" style="margin-top:16px;gap:12px;">
                        <div class="form-group" style="flex:1;margin:0;">
                            <label style="font-size:13px;">Wait Time (Hours)</label>
                            <input type="number" name="ab_wait_hours" value="<?= $editCampaign['ab_wait_hours'] ?? 24 ?>" min="1" max="168" style="padding:8px;border:1px solid var(--border);border-radius:var(--radius-sm);width:100%;">
                        </div>
                        <div class="form-group" style="flex:1;margin:0;">
                            <label style="font-size:13px;">Winning Metric</label>
                            <select disabled style="padding:8px;border:1px solid var(--border);border-radius:var(--radius-sm);width:100%;background:#f9fafb;">
                                <option>Open Rate (Replies coming soon)</option>
                            </select>
                        </div>
                    </div>
                    <p class="help-text" style="margin-top:12px;">A random 10% of contacts will receive each filled variant. The winner will be selected automatically after the wait time.</p>
                </div>
            </div>

            <!-- Content & Sequence -->
            <div class="premium-card">
                <div class="premium-card-header">
                    <div class="premium-card-icon">
                        <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M3 19v-8.93a2 2 0 01.89-1.664l7-4.666a2 2 0 012.22 0l7 4.666A2 2 0 0121 10.07V19M3 19a2 2 0 002 2h14a2 2 0 002-2M3 19l6.75-4.5M21 19l-6.75-4.5M3 10l6.75 4.5M21 10l-6.75 4.5m0 0l-1.14.76a2 2 0 01-2.22 0l-1.14-.76"/></svg>
                    </div>
                    <div>
                        <h2 class="premium-card-title">Email Sequence</h2>
                        <p class="premium-card-subtitle">Write your initial email and follow-ups</p>
                    </div>
                </div>

                <div class="form-group">
                    <label style="display:flex; justify-content:space-between; align-items:center;">
                        Step 1: Initial Email
                    </label>
                    <p class="help-text mb-8">Use tags like <code>${name}</code>, <code>${company}</code>, <code>${signature}</code> for personalization.</p>
                    <textarea name="steps[1][body_html]" id="campaignEditor" rows="14"><?= htmlspecialchars($editCampaign['body_html'] ?? '') ?></textarea>
                    <input type="hidden" name="steps[1][delay_days]" value="0">
                </div>

                <div style="border-top: 1px dashed var(--border); margin: 24px 0;"></div>
                
                <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:16px;">
                    <label style="margin:0;font-size:15px;font-weight:600;display:flex;align-items:center;gap:8px;">
                        <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M3 7.5L7.5 3m0 0L12 7.5M7.5 3v13.5m13.5 0L16.5 21m0 0L12 16.5m4.5 4.5V7.5"/></svg>
                        Follow-Up Sequence
                    </label>
                    <button type="button" class="btn" onclick="addFollowUpStep()" style="padding:6px 14px;font-size:13px;background:var(--surface-sunken);">
                        + Add Follow-Up
                    </button>
                </div>
                <p class="help-text" style="margin-bottom:16px;">Add follow-up emails that will be sent automatically after a delay. Follow-ups stop if the recipient replies or bounces.</p>
                
                <div id="followUpStepsContainer">
                    <?php
                    $existingSteps = [];
                    if ($editCampaign && !empty($editCampaign['id'] ?? $editCampaign['original_id'])) {
                        try {
                            $stepsStmt = $db->prepare("SELECT * FROM campaign_steps WHERE campaign_id = ? AND step_number > 1 ORDER BY step_number ASC");
                            $stepsStmt->execute([$editCampaign['id'] ?? $editCampaign['original_id']]);
                            $existingSteps = $stepsStmt->fetchAll(PDO::FETCH_ASSOC);
                        } catch (PDOException $e) {}
                    }
                    
                    foreach ($existingSteps as $idx => $step):
                        $stepNum = $step['step_number'];
                    ?>
                    <div class="follow-up-step" data-step="<?= $stepNum ?>" style="background:var(--surface-sunken);border:1px solid var(--border);border-radius:var(--radius-sm);padding:20px;margin-bottom:16px;position:relative;">
                        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px;">
                            <span style="font-weight:700;font-size:14px;color:var(--brand);">Follow-Up <?= $stepNum - 1 ?></span>
                            <button type="button" class="btn" onclick="this.closest('.follow-up-step').remove()" style="padding:4px 10px;font-size:12px;color:var(--danger);border-color:transparent;">Remove</button>
                        </div>
                        <div class="form-group" style="margin-bottom:12px;">
                            <label style="font-size:13px;">Wait (days after previous step)</label>
                            <input type="number" name="steps[<?= $stepNum ?>][delay_days]" value="<?= $step['delay_days'] ?>" min="1" max="90" style="width:120px;padding:8px 12px;border:1px solid var(--border);border-radius:var(--radius-sm);">
                        </div>
                        <div class="form-group" style="margin-bottom:12px;">
                            <label style="font-size:13px;">Subject</label>
                            <input type="text" name="steps[<?= $stepNum ?>][subject]" value="<?= htmlspecialchars($step['subject']) ?>" placeholder="Follow-up subject..." required>
                        </div>
                        <div class="form-group" style="margin-bottom:0;">
                            <label style="font-size:13px;">Body</label>
                            <textarea id="followup-editor-<?= $stepNum ?>" name="steps[<?= $stepNum ?>][body_html]" class="tinymce-editor" rows="8" placeholder="Write your follow-up email..."><?= htmlspecialchars($step['body_html']) ?></textarea>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
            
                </div> <!-- end left column -->
                <div class="campaign-grid-right">

            <?php if ($action === 'create' || $action === 'new'): ?>
            <!-- CSV Import -->
            <div class="premium-card">
                <div class="premium-card-header">
                    <div class="premium-card-icon">
                        <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4"/></svg>
                    </div>
                    <div>
                        <h2 class="premium-card-title">Import Contacts</h2>
                        <p class="premium-card-subtitle">Upload your recipient list and attachments</p>
                    </div>
                </div>
                
                <div class="form-row" style="margin-bottom: 16px; display:flex; gap:16px;">
                    <div class="form-group" style="flex:2;">
                        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom: 8px;">
                            <label style="margin:0; font-weight:600;">Contacts CSV File</label>
                            <a href="sample_prospects.csv" download style="font-size: 13px; text-decoration: none; color: var(--brand); font-weight:500;">
                                <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" style="vertical-align:middle; margin-right:4px;"><path stroke-linecap="round" stroke-linejoin="round" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/></svg>Sample CSV
                            </a>
                        </div>
                        <label class="file-upload-box">
                            <input type="file" name="csv_file" accept=".csv,.txt" required class="hidden-file-input" onchange="this.nextElementSibling.querySelector('.upload-title').textContent = this.files[0].name; this.parentElement.style.borderColor='var(--brand)'; this.parentElement.style.background='var(--brand-light)';">
                            <div style="display:flex; flex-direction:column; align-items:center;">
                                <svg class="upload-icon" xmlns="http://www.w3.org/2000/svg" width="24" height="24" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5"><path stroke-linecap="round" stroke-linejoin="round" d="M9 13h6m-3-3v6m5 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
                                <span class="upload-title">Click to upload CSV</span>
                                <span class="upload-desc">Must include an "email" column. Max 10MB / 100,000 rows.</span>
                            </div>
                        </label>
                    </div>
                    <div class="form-group" style="flex:1;">
                        <label style="margin-bottom: 8px; font-weight:600; display:block;">Attachment (optional)</label>
                        <label class="file-upload-box">
                            <input type="file" name="attachment" class="hidden-file-input" onchange="this.nextElementSibling.querySelector('.upload-title').textContent = this.files[0].name; this.parentElement.style.borderColor='var(--brand)'; this.parentElement.style.background='var(--brand-light)';">
                            <div style="display:flex; flex-direction:column; align-items:center;">
                                <svg class="upload-icon" style="color:var(--text-tertiary);" xmlns="http://www.w3.org/2000/svg" width="24" height="24" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5"><path stroke-linecap="round" stroke-linejoin="round" d="M15.172 7l-6.586 6.586a2 2 0 102.828 2.828l6.414-6.586a4 4 0 00-5.656-5.656l-6.415 6.585a6 6 0 108.486 8.486L20.5 13"/></svg>
                                <span class="upload-title">Add attachment</span>
                                <span class="upload-desc">Max 10MB. PDF, images, etc.</span>
                            </div>
                        </label>
                    </div>
                </div>

                <!-- Duplicate Handlers -->
                <div style="background:var(--surface-sunken); border:1px solid var(--border-light); border-radius:var(--radius-sm); padding:16px;">
                    <h3 style="font-size:14px; font-weight:600; margin:0 0 12px 0; display:flex; align-items:center; gap:8px; color:var(--text);">
                        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M8 7v8a2 2 0 002 2h6M8 7V5a2 2 0 012-2h4.586a1 1 0 01.707.293l4.414 4.414a1 1 0 01.293.707V15a2 2 0 01-2 2h-2M8 7H6a2 2 0 00-2 2v10a2 2 0 002 2h8a2 2 0 002-2v-2"/></svg>
                        Duplicate Handling
                    </h3>
                    
                    <div style="margin-bottom:16px;">
                        <div style="font-size:12px; font-weight:600; margin-bottom:8px; color:var(--text-muted); text-transform:uppercase; letter-spacing:0.5px;">Within-CSV Duplicates</div>
                        <div class="radio-card-group">
                            <label class="radio-card">
                                <input type="radio" name="csv_dedup_mode" value="skip" checked>
                                <div class="card-content">
                                    <div class="title">Skip</div>
                                    <div class="desc">Keep only the first occurrence</div>
                                </div>
                            </label>
                            <label class="radio-card">
                                <input type="radio" name="csv_dedup_mode" value="keep_first">
                                <div class="card-content">
                                    <div class="title">Keep First</div>
                                    <div class="desc">Same as skip, import first row</div>
                                </div>
                            </label>
                            <label class="radio-card">
                                <input type="radio" name="csv_dedup_mode" value="keep_latest">
                                <div class="card-content">
                                    <div class="title">Keep Latest</div>
                                    <div class="desc">Use the last occurrence found</div>
                                </div>
                            </label>
                        </div>
                    </div>
                    
                    <div>
                        <div style="font-size:12px; font-weight:600; margin-bottom:8px; color:var(--text-muted); text-transform:uppercase; letter-spacing:0.5px;">Cross-Campaign Detection</div>
                        <div class="radio-card-group">
                            <label class="radio-card">
                                <input type="radio" name="cross_dedup_mode" value="skip" checked>
                                <div class="card-content">
                                    <div class="title">Skip</div>
                                    <div class="desc">Don't import if already sent</div>
                                </div>
                            </label>
                            <label class="radio-card">
                                <input type="radio" name="cross_dedup_mode" value="import_anyway">
                                <div class="card-content">
                                    <div class="title">Import Anyway</div>
                                    <div class="desc">Send regardless of history</div>
                                </div>
                            </label>
                            <label class="radio-card">
                                <input type="radio" name="cross_dedup_mode" value="import_no_send">
                                <div class="card-content">
                                    <div class="title">Import, Don't Send</div>
                                    <div class="desc">Import for records, skip sending</div>
                                </div>
                            </label>
                        </div>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <!-- Delivery & Tracking -->
            <div class="premium-card">
                <div class="premium-card-header">
                    <div class="premium-card-icon">
                        <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 19l9 2-9-18-9 18 9-2zm0 0v-8"/></svg>
                    </div>
                    <div>
                        <h2 class="premium-card-title">Delivery & Tracking</h2>
                        <p class="premium-card-subtitle">Analytics and scheduling options</p>
                    </div>
                </div>

                <div style="display:grid;grid-template-columns:repeat(3, 1fr);gap:16px;">
                    <div class="settings-row" style="flex-direction:column; align-items:flex-start; gap:12px;">
                        <label class="ui-switch">
                            <input type="checkbox" name="track_opens" value="1" <?= (!isset($editCampaign) || !empty($editCampaign['track_opens'])) ? 'checked' : '' ?>>
                            <span class="ui-slider"></span>
                        </label>
                        <div>
                            <div style="font-size:14px;font-weight:600;margin-bottom:4px;">Track Email Opens</div>
                            <div style="font-size:13px;color:var(--text-tertiary);line-height:1.4;">Inserts an invisible pixel into emails to track open rates</div>
                        </div>
                    </div>
                    
                    <div class="settings-row" style="flex-direction:column; align-items:flex-start; gap:12px;">
                        <label class="ui-switch">
                            <input type="checkbox" name="track_clicks" value="1" <?= (!isset($editCampaign) || !empty($editCampaign['track_clicks'])) ? 'checked' : '' ?>>
                            <span class="ui-slider"></span>
                        </label>
                        <div>
                            <div style="font-size:14px;font-weight:600;margin-bottom:4px;">Track Link Clicks</div>
                            <div style="font-size:13px;color:var(--text-tertiary);line-height:1.4;">Rewrites links to provide analytics on recipient engagement</div>
                        </div>
                    </div>

                    <?php 
                    $scheduleDate = ''; $scheduleTime = ''; $hasSchedule = false;
                    if (!empty($editCampaign['scheduled_send_time'])) {
                        try {
                            $dt = new DateTime($editCampaign['scheduled_send_time'], new DateTimeZone('UTC'));
                            $dt->setTimezone(new DateTimeZone($userTimezone));
                            if ($dt->getTimestamp() > time()) {
                                $hasSchedule = true;
                                $scheduleDate = $dt->format('Y-m-d');
                                $scheduleTime = $dt->format('H:i');
                            }
                        } catch (Exception $e) {}
                    }
                    ?>
                    
                    <div class="settings-row" style="flex-direction:column; align-items:flex-start; gap:12px;">
                        <label class="ui-switch">
                            <input type="checkbox" id="scheduleToggle" name="schedule_send" value="1" <?= $hasSchedule ? 'checked' : '' ?> onchange="document.getElementById('scheduleFields').classList.toggle('open', this.checked);">
                            <span class="ui-slider"></span>
                        </label>
                        <div>
                            <div style="font-size:14px;font-weight:600;margin-bottom:4px;">Schedule Campaign</div>
                            <div style="font-size:13px;color:var(--text-tertiary);line-height:1.4;">Auto-start campaign at a specific time</div>
                        </div>
                    </div>

                    <div id="scheduleFields" class="animated-panel <?= $hasSchedule ? 'open' : '' ?>" style="grid-column: 1 / -1;">
                        <div class="form-row" style="gap:12px;background:var(--surface-sunken);padding:16px;border-radius:var(--radius-sm);">
                            <div class="form-group" style="flex:1;margin:0;">
                                <label style="font-size:13px;margin-bottom:6px;display:block;">Send Date</label>
                                <input type="date" name="schedule_date" id="scheduleDate" value="<?= $scheduleDate ?>" style="padding:10px;border:1px solid var(--border);border-radius:var(--radius-sm);width:100%;">
                            </div>
                            <div class="form-group" style="flex:1;margin:0;">
                                <label style="font-size:13px;margin-bottom:6px;display:block;">Send Time</label>
                                <input type="time" name="schedule_time" id="scheduleTime" value="<?= $scheduleTime ?>" style="padding:10px;border:1px solid var(--border);border-radius:var(--radius-sm);width:100%;">
                            </div>
                        </div>
                        <p class="text-muted text-sm" style="margin:8px 0 0 0;">Campaign timezone: <strong><?= htmlspecialchars($userTimezone) ?></strong>. <a href="settings.php" style="color:var(--brand);">Change</a></p>
                    </div>
                </div>
            <!-- Send Test Email -->
            <div class="premium-card">
                <div class="premium-card-header">
                    <div class="premium-card-icon">
                        <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/></svg>
                    </div>
                    <div>
                        <h2 class="premium-card-title">Send Test Email</h2>
                        <p class="premium-card-subtitle">Preview this campaign in your inbox</p>
                    </div>
                </div>
                <div class="form-row" style="gap:12px; margin-bottom:16px;">
                    <div class="form-group" style="flex:1; margin:0;">
                        <label style="font-size:13px; font-weight:500;">Recipient Name</label>
                        <input type="text" id="testNameAddr" placeholder="John Doe" value="<?= sanitize($user['name'] ?? '') ?>" class="form-control" style="width:100%; padding:10px; border-radius:var(--radius-sm); border:1px solid var(--border);">
                    </div>
                    <div class="form-group" style="flex:1; margin:0;">
                        <label style="font-size:13px; font-weight:500;">Email Address</label>
                        <input type="email" id="testEmailAddr" placeholder="john@example.com" value="<?= sanitize($user['email'] ?? '') ?>" class="form-control" style="width:100%; padding:10px; border-radius:var(--radius-sm); border:1px solid var(--border);">
                    </div>
                </div>
                <div class="form-group" style="margin-bottom:16px;">
                    <label style="font-size:13px; font-weight:500;">From Account</label>
                    <select id="testSmtpId" class="form-control" style="width:100%; padding:10px; border-radius:var(--radius-sm); border:1px solid var(--border);">
                        <?php foreach ($smtpAccounts as $sa): ?>
                            <option value="<?= $sa['id'] ?>"><?= sanitize($sa['email']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div id="testEmailMsg" style="margin-bottom:12px; font-size:13px; display:none; padding:10px; border-radius:var(--radius-sm); border: 1px solid var(--border-light); background: var(--surface-sunken);"></div>
                <button type="button" class="btn btn-primary" style="width: 100%; justify-content:center; padding: 10px;" onclick="sendTestEmail(this)">Send Test Email</button>
            </div>
            
                </div> <!-- end right column -->
            </div> <!-- end grid -->

            <div class="sticky-action-bar">
                <button type="submit" class="btn btn-primary" style="padding: 12px 32px; font-size: 16px; border-radius: 100px; box-shadow: 0 4px 10px rgba(108, 92, 231, 0.3);" onclick="saveCampaignEditor()">
                    <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 12L3.269 3.126A59.768 59.768 0 0121.485 12 59.77 59.77 0 013.27 20.876L5.999 12zm0 0h7.5"/></svg>
                    <?= $action === 'edit' ? 'Update Campaign' : 'Launch Campaign' ?>
                </button>
                <?php if ($action === 'new'): ?>
                <button type="submit" name="save_draft" value="1" formnovalidate class="btn" style="border-radius:100px;" onclick="saveCampaignEditor()">Save Draft</button>
                <?php endif; ?>
                <a href="campaigns.php" class="btn" style="border-radius:100px;">Cancel</a>
            </div>
        </form>
    </div>

    <script src="<?= "https://cdn.tiny.cloud/1/" . TINYMCE_API_KEY . "/tinymce/6/tinymce.min.js" ?>" referrerpolicy="origin"></script>

    <?php
    $tplData = [];
    foreach ($templates as $t) {
        $full = $db->prepare("SELECT subject, body_html FROM email_templates WHERE id = ? AND user_id = ?");
        $full->execute([$t['id'], $uid]);
        $tplData[$t['id']] = $full->fetch();
    }
    ?>

    <script>
    var templateData = <?= json_encode($tplData) ?>;

    var tinyConfig = {
        height: 400,
        menubar: false,
        branding: false,
        promotion: false,
        statusbar: true,
        elementpath: false,
        plugins: 'lists link image table code preview fullscreen hr',
        toolbar: [
            'undo redo | blocks fontfamily fontsize | bold italic underline strikethrough',
            'forecolor backcolor | alignleft aligncenter alignright alignjustify | bullist numlist | lineheight | link image table hr | code preview fullscreen'
        ].join(' | '),
        font_size_formats: '8px 9px 10px 11px 12px 13px 14px 15px 16px 18px 20px 22px 24px 28px 32px 36px 40px 48px',
        font_family_formats: 'Arial=arial,helvetica,sans-serif; Arial Black=arial black; Calibri=calibri; Comic Sans MS=comic sans ms; Courier New=courier new; Georgia=georgia; Helvetica=helvetica; Impact=impact; Lucida Sans=lucida sans unicode; Segoe UI=segoe ui; Tahoma=tahoma; Times New Roman=times new roman; Trebuchet MS=trebuchet ms; Verdana=verdana',
        line_height_formats: '1 1.1 1.2 1.3 1.4 1.5 1.6 1.8 2.0 2.5 3.0',
        content_style: 'body { font-family: Arial, sans-serif; font-size: 14px; line-height: 1.6; color: #333; padding: 16px; max-width: 600px; margin: 0 auto; background: #fff; } p { margin: 0 0 10px 0; } a { color: #1a73e8; }',
        init_instance_callback: function(editor) { editor.on('change', function() { editor.save(); }); }
    };

    document.addEventListener('DOMContentLoaded', function() {
        var conf = Object.assign({}, tinyConfig, { selector: '#campaignEditor, .tinymce-editor' });
        tinymce.init(conf);
    });

    var followUpCounter = <?= count($existingSteps) + 1 ?>;
    function addFollowUpStep() {
        followUpCounter++;
        var stepNum = followUpCounter;
        var editorId = 'followup-editor-' + stepNum;
        var html = `
        <div class="follow-up-step" data-step="${stepNum}" style="background:var(--surface);border:1px solid var(--border);border-radius:var(--radius-sm);padding:16px;margin-bottom:12px;position:relative;">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;">
                <span style="font-weight:600;font-size:14px;color:var(--brand);">Follow-Up ${stepNum - 1}</span>
                <button type="button" class="btn" onclick="this.closest('.follow-up-step').remove()" style="padding:4px 10px;font-size:12px;color:var(--danger);">Remove</button>
            </div>
            <div class="form-group" style="margin-bottom:10px;">
                <label style="font-size:13px;">Wait (days after previous step)</label>
                <input type="number" name="steps[${stepNum}][delay_days]" value="3" min="1" max="90" style="width:120px;padding:6px 10px;">
            </div>
            <div class="form-group" style="margin-bottom:10px;">
                <label style="font-size:13px;">Subject</label>
                <input type="text" name="steps[${stepNum}][subject]" placeholder="Follow-up subject..." required>
            </div>
            <div class="form-group" style="margin-bottom:0;">
                <label style="font-size:13px;">Body</label>
                <textarea id="${editorId}" name="steps[${stepNum}][body_html]" class="tinymce-editor" rows="8" placeholder="Write your follow-up email..."></textarea>
            </div>
        </div>`;
        document.getElementById('followUpStepsContainer').insertAdjacentHTML('beforeend', html);
        
        var newConf = Object.assign({}, tinyConfig, { selector: '#' + editorId });
        tinymce.init(newConf);
    }

    function loadTemplate(id) {
        if (!id || id === '0') { if (tinymce.get('campaignEditor')) tinymce.get('campaignEditor').setContent(''); document.getElementById('subjectField').value = ''; return; }
        var tpl = templateData[id];
        if (tpl) { document.getElementById('subjectField').value = tpl.subject || ''; var editor = tinymce.get('campaignEditor'); if (editor) editor.setContent(tpl.body_html || ''); else document.getElementById('campaignEditor').value = tpl.body_html || ''; }
    }

    function saveCampaignEditor() { 
        tinymce.triggerSave();
    }

    function toggleAbTest(isEnabled) {
        const abContainer = document.getElementById('abTestContainer');
        const standardContainer = document.getElementById('standardSubjectContainer');
        const subjectField = document.getElementById('subjectField');
        const abVariantA = document.getElementById('abVariantA');
        const abVariantB = document.getElementById('abVariantB');
        
        if (isEnabled) {
            abContainer.classList.add('open');
            standardContainer.style.display = 'none';
            subjectField.removeAttribute('required');
            abVariantA.setAttribute('required', 'required');
            abVariantB.setAttribute('required', 'required');
        } else {
            abContainer.classList.remove('open');
            standardContainer.style.display = 'block';
            subjectField.setAttribute('required', 'required');
            abVariantA.removeAttribute('required');
            abVariantB.removeAttribute('required');
        }
    }



    // Initialize A/B toggle on load
    window.addEventListener('DOMContentLoaded', () => {
        const abToggle = document.getElementById('abTestToggle');
        if (abToggle) toggleAbTest(abToggle.checked);
    });

    function sendTestEmail(btn) {
        var testEmail = document.getElementById('testEmailAddr').value;
        var testName = document.getElementById('testNameAddr').value;
        var smtpId = document.getElementById('testSmtpId').value;
        var subject = document.getElementById('subjectField').value;
        var msgDiv = document.getElementById('testEmailMsg');
        
        saveCampaignEditor();
        var body = document.getElementById('campaignEditor').value;

        if (!testEmail || !smtpId || !subject || !body) {
            msgDiv.style.display = 'block';
            msgDiv.style.color = 'var(--error)';
            msgDiv.textContent = 'Please fill out subject, body, and test email.';
            return;
        }

        btn.disabled = true;
        btn.textContent = 'Sending...';
        msgDiv.style.display = 'none';

        var formData = new FormData();
        formData.append('csrf_token', '<?= csrfToken() ?>');
        formData.append('test_email', testEmail);
        formData.append('test_name', testName);
        formData.append('smtp_id', smtpId);
        formData.append('subject', subject);
        formData.append('body_html', body);

        fetch('send_test.php', { method: 'POST', body: formData })
            .then(r => r.json())
            .then(data => {
                msgDiv.style.display = 'block';
                if (data.success) {
                    msgDiv.style.color = 'var(--success)';
                    msgDiv.textContent = 'Test email sent successfully!';
                } else {
                    msgDiv.style.color = 'var(--error)';
                    msgDiv.textContent = 'Error: ' + data.error;
                }
            })
            .catch(e => {
                msgDiv.style.display = 'block';
                msgDiv.style.color = 'var(--error)';
                msgDiv.textContent = 'Network error occurred.';
            })
            .finally(() => {
                btn.disabled = false;
                btn.textContent = 'Send Test';
            });
    }
    // --- PRE-FLIGHT CSV VALIDATION ---
    const campaignForm = document.getElementById('campaignForm');
    if (campaignForm) {
        campaignForm.addEventListener('submit', function(e) {
            // Only intercept if we have a CSV file to upload
            const fileInput = document.querySelector('input[name="csv_file"]');
            if (!fileInput || !fileInput.files.length) return;
            
            // If already validated and confirmed, let the form submit normally
            if (campaignForm.dataset.validated === 'true') return;

            e.preventDefault();
            const btn = campaignForm.querySelector('button[type="submit"]');
            btn.disabled = true;
            btn.textContent = 'Analyzing CSV...';

            Papa.parse(fileInput.files[0], {
                header: true,
                skipEmptyLines: true,
                complete: function(results) {
                    let missingFirstName = 0;
                    let missingCompany = 0;
                    let missingWebsite = 0;
                    let missingLinkedin = 0;
                    let roleBasedCount = 0;
                    const roleBasedPatterns = ['info@', 'sales@', 'support@', 'admin@', 'contact@'];

                    results.data.forEach(row => {
                        // Look for email column (case insensitive key search)
                        const keys = Object.keys(row);
                        let emailKey = keys.find(k => k.toLowerCase() === 'email');
                        let email = emailKey ? String(row[emailKey]).trim().toLowerCase() : '';
                        
                        if (email) {
                            for (let pattern of roleBasedPatterns) {
                                if (email.startsWith(pattern)) {
                                    roleBasedCount++;
                                    break;
                                }
                            }
                        }

                        // Enrichment missing checks (look for exact or similar headers)
                        const hasVal = (k) => k && String(row[k]).trim() !== '';
                        
                        let fnKey = keys.find(k => k.toLowerCase() === 'first name' || k.toLowerCase() === 'firstname');
                        if (!hasVal(fnKey)) missingFirstName++;

                        let coKey = keys.find(k => k.toLowerCase() === 'company');
                        if (!hasVal(coKey)) missingCompany++;

                        let webKey = keys.find(k => k.toLowerCase() === 'website');
                        if (!hasVal(webKey)) missingWebsite++;
                        
                        let linKey = keys.find(k => k.toLowerCase() === 'linkedin');
                        if (!hasVal(linKey)) missingLinkedin++;
                    });

                    btn.disabled = false;
                    btn.innerHTML = '<svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 12L3.269 3.126A59.768 59.768 0 0121.485 12 59.77 59.77 0 013.27 20.876L5.999 12zm0 0h7.5"/></svg> Create Campaign';

                    if (roleBasedCount > 0 || missingFirstName > 0 || missingCompany > 0 || missingWebsite > 0 || missingLinkedin > 0) {
                        // Show warning modal
                        showValidationModal({
                            roleBased: roleBasedCount,
                            firstName: missingFirstName,
                            company: missingCompany,
                            website: missingWebsite,
                            linkedin: missingLinkedin,
                            total: results.data.length
                        });
                    } else {
                        // No warnings, proceed
                        campaignForm.dataset.validated = 'true';
                        campaignForm.submit();
                    }
                }
            });
        });
    }

    function showValidationModal(stats) {
        let html = `<ul style="margin:0;padding-left:20px;line-height:1.6;">`;
        if (stats.roleBased > 0) html += `<li><strong style="color:var(--error)">${stats.roleBased}</strong> role-based emails (info@, sales@, etc.)</li>`;
        if (stats.firstName > 0) html += `<li><strong style="color:var(--error)">${stats.firstName}</strong> rows missing First Name</li>`;
        if (stats.company > 0) html += `<li><strong style="color:var(--error)">${stats.company}</strong> rows missing Company</li>`;
        if (stats.website > 0) html += `<li><strong style="color:var(--error)">${stats.website}</strong> rows missing Website</li>`;
        if (stats.linkedin > 0) html += `<li><strong style="color:var(--error)">${stats.linkedin}</strong> rows missing LinkedIn</li>`;
        html += `</ul>`;

        document.getElementById('csvValidationDetails').innerHTML = html;
        document.getElementById('csvValidationModal').style.display = 'flex';
    }

    function confirmValidation() {
        document.getElementById('csvValidationModal').style.display = 'none';
        campaignForm.dataset.validated = 'true';
        campaignForm.submit();
    }
    
    function cancelValidation() {
        document.getElementById('csvValidationModal').style.display = 'none';
    }
    </script>



    <!-- Modal HTML -->
    <div id="csvValidationModal" style="display:none;position:fixed;top:0;left:0;right:0;bottom:0;background:rgba(0,0,0,0.5);z-index:9999;align-items:center;justify-content:center;padding:20px;">
        <div style="background:#fff;border-radius:8px;max-width:500px;width:100%;box-shadow:0 10px 25px rgba(0,0,0,0.2);overflow:hidden;">
            <div style="padding:20px;border-bottom:1px solid #eee;">
                <h3 style="margin:0;font-size:18px;display:flex;align-items:center;gap:8px;">
                    <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" fill="none" viewBox="0 0 24 24" stroke="#f59e0b" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
                    Data Quality Warnings
                </h3>
            </div>
            <div style="padding:20px;">
                <p style="margin:0 0 16px 0;">We analyzed your CSV and found some missing data or potential issues. This might affect your campaign's performance or personalization.</p>
                <div id="csvValidationDetails" style="background:#f9fafb;padding:12px;border-radius:6px;border:1px solid #eee;"></div>
                <p style="margin:16px 0 0 0;font-size:14px;">Do you want to import anyway?</p>
            </div>
            <div style="padding:16px 20px;background:#f9fafb;border-top:1px solid #eee;display:flex;justify-content:flex-end;gap:12px;">
                <button type="button" class="btn" style="background:#fff;border:1px solid #ccc;" onclick="cancelValidation()">Cancel</button>
                <button type="button" class="btn btn-primary" onclick="confirmValidation()">Import Anyway</button>
            </div>
        </div>
    </div>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/PapaParse/5.4.1/papaparse.min.js"></script>

<?php else: ?>

    <div class="card">
        <?php if (empty($campaigns)): ?>
            <div class="empty-state">
                <div class="icon">
                    <svg xmlns="http://www.w3.org/2000/svg" width="40" height="40" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.2" style="color:var(--text-tertiary)"><path stroke-linecap="round" stroke-linejoin="round" d="M15.59 14.37a6 6 0 01-5.84 7.38v-4.8m5.84-2.58a14.98 14.98 0 006.16-12.12A14.98 14.98 0 009.631 8.41"/></svg>
                </div>
                <p>No campaigns yet. Launch your first one.</p>
                <a href="campaigns.php?action=new" class="btn btn-primary btn-sm">Create Campaign</a>
            </div>
        <?php else: ?>
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Name</th><th>Status</th><th>Scheduled</th><th>Pending</th><th>Progress</th><th>Failed</th><th>Opens</th><th>Clicks</th><th>Date</th><th></th></tr></thead>
                    <tbody>
                    <?php 
                    // Helper: convert UTC stored time to user's timezone for display
                    function tzDisplay($utcTime, $userTz, $format = 'M j, H:i:s') {
                        if (!$utcTime) return '';
                        try {
                            $dt = new DateTime($utcTime, new DateTimeZone('UTC'));
                            $dt->setTimezone(new DateTimeZone($userTz));
                            return $dt->format($format);
                        } catch (Exception $e) {
                            return date($format, strtotime($utcTime));
                        }
                    }
                    function tzIsFuture($utcTime) {
                        if (!$utcTime) return false;
                        return strtotime($utcTime . ' UTC') > time();
                    }
                    ?>
                    <?php foreach ($campaigns as $c): ?>
                        <?php
                        $stmtSteps = $db->prepare("SELECT COUNT(*) FROM campaign_email_steps ces JOIN campaign_emails ce ON ces.campaign_email_id = ce.id WHERE ce.campaign_id = ? AND ces.status IN ('pending', 'retry')");
                        $stmtSteps->execute([$c['id']]);
                        $pendingFollowups = (int)$stmtSteps->fetchColumn();
                        $pending = $c['total_count'] - $c['sent_count'] - $c['failed_count'] + $pendingFollowups;
                        ?>
                        <tr style="<?= ($c['scheduled_send_time'] && tzIsFuture($c['scheduled_send_time'])) ? 'background-color:rgba(108,92,231,0.08);' : '' ?>">
                            <td style="font-weight:600;"><?= sanitize($c['name']) ?></td>
                            <td>
                                <?php $bc = match($c['status']) { 'completed' => 'badge-green', 'running' => 'badge-accent', 'failed' => 'badge-red', 'paused' => 'badge-yellow', default => 'badge-muted' }; ?>
                                <span class="badge <?= $bc ?>"><?= ucfirst($c['status']) ?></span>
                            </td>
                            <td>
                                <?php if ($c['scheduled_send_time'] && tzIsFuture($c['scheduled_send_time'])): ?>
                                    <span class="badge" style="background:#E0E7FF;color:#3730A3;" title="<?= htmlspecialchars($userTimezone) ?>">⏰ <?= tzDisplay($c['scheduled_send_time'], $userTimezone) ?></span>
                                <?php elseif ($c['scheduled_send_time']): ?>
                                    <span class="text-muted text-sm">Sent</span>
                                <?php else: ?>
                                    <span class="text-muted text-sm">—</span>
                                <?php endif; ?>
                            </td>
                            <td><span class="mono"><?= $pending ?></span></td>
                            <td><span class="mono"><?= $c['sent_count'] ?>/<?= $c['total_count'] ?></span></td>
                            <td><span class="mono"><?= $c['failed_count'] ?></span></td>
                            <td>
                                <?php if ($c['track_opens']): ?>
                                    <span class="badge badge-accent">On</span>
                                <?php else: ?>
                                    <span class="badge badge-muted">Off</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($c['track_clicks']): ?>
                                    <span class="badge badge-accent">On</span>
                                <?php else: ?>
                                    <span class="badge badge-muted">Off</span>
                                <?php endif; ?>
                            </td>
                            <td class="text-muted text-sm"><?= date('M j, Y', strtotime($c['created_at'])) ?></td>
                            <td style="text-align:right;">
                                <div class="btn-group" style="justify-content: flex-end;">
                                    <a href="campaign_view.php?id=<?= $c['id'] ?>" class="btn btn-sm">View</a>
                                    <?php if (in_array($c['status'], ['draft', 'paused', 'completed'])): ?>
                                        <a href="campaigns.php?action=edit&id=<?= $c['id'] ?>" class="btn btn-sm">Edit</a>
                                    <?php endif; ?>
                                    <a href="campaigns.php?action=new&duplicate_id=<?= $c['id'] ?>" class="btn btn-sm" style="background:var(--surface-sunken);color:var(--text);border:1px solid var(--border);">Duplicate</a>
                                    <form method="POST" style="display:inline" onsubmit="return confirm('Delete this campaign and all its data?')">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="id" value="<?= $c['id'] ?>">
                                        <button type="submit" class="btn btn-danger btn-sm">Delete</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

<?php endif; ?>

<?php require_once __DIR__ . '/templates/footer.php'; ?>
