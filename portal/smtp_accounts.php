<?php
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/SMTPHelper.php';

if (empty($_SESSION['user_id'])) { header('Location: login.php'); exit; }
$uid = (int)$_SESSION['user_id'];
$db = Database::connect();

$flash = null;
$flashType = 'success';
$testResult = null;

// ─── ACTIONS ─────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $action = $_POST['action'] ?? '';
    
    if ($action === 'add') {
        $label      = trim($_POST['label'] ?? '');
        $smtpHost   = trim($_POST['smtp_host'] ?? '');
        $smtpPort   = (int)($_POST['smtp_port'] ?? 0);
        $smtpSecure = trim($_POST['smtp_secure'] ?? 'none');
        $email      = trim($_POST['email'] ?? '');
        $password   = $_POST['password'] ?? '';
        $senderName = trim($_POST['sender_name'] ?? '');
        $imapHost   = trim($_POST['imap_host'] ?? '');
        $imapPort   = (int)($_POST['imap_port'] ?? 993);
        $imapSecure = trim($_POST['imap_secure'] ?? 'ssl');
        $skipTest   = !empty($_POST['skip_test']);
        
        if (!$label || !$smtpHost || !$smtpPort || !$email || !$password) {
            $flash = 'All fields are required';
            $flashType = 'error';
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $flash = 'Invalid email address';
            $flashType = 'error';
        } else {
            // TEST SMTP CONNECTION before saving
            $testPassed = false;
            $testError = '';
            
            if (!$skipTest) {
                $smtpTest = new SMTPHelper();
                try {
                    if (!$smtpTest->connect($smtpHost, $smtpPort, $smtpSecure)) {
                        throw new Exception('Connection failed: ' . $smtpTest->lastError);
                    }
                    $smtpTest->ehlo();
                    if ($smtpPort === 587 || strtolower($smtpSecure) === 'tls') {
                        try { $smtpTest->startTLS(); } catch (Exception $e) {}
                    }
                    $smtpTest->authenticate($email, $password);
                    $smtpTest->quit();
                    $testPassed = true;
                } catch (Exception $e) {
                    $testError = $e->getMessage();
                    if (isset($smtpTest)) $smtpTest->quit();
                }
            }
            
            if (!$skipTest && !$testPassed) {
                $flash = "SMTP test failed: $testError";
                $flashType = 'error';
                $testResult = [
                    'passed' => false,
                    'debug' => $smtpTest->getDebug(),
                    'error' => $testError,
                ];
            } else {
                // Encrypt password
                $iv = openssl_random_pseudo_bytes(16);
                $encrypted = openssl_encrypt($password, 'AES-256-CBC', APP_SECRET, 0, $iv);
                $encodedPassword = base64_encode(bin2hex($iv) . '::' . $encrypted);
                
                $stmt = $db->prepare("
                    INSERT INTO smtp_accounts 
                    (user_id, label, smtp_host, smtp_port, smtp_secure, email, password, sender_name, imap_host, imap_port, imap_secure, is_active) 
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)
                ");
                $stmt->execute([$uid, $label, $smtpHost, $smtpPort, $smtpSecure, $email, $encodedPassword, $senderName, $imapHost, $imapPort, $imapSecure]);
                
                $flash = $skipTest 
                    ? 'SMTP account added (test skipped)' 
                    : 'SMTP account added and tested successfully ✓';
                $flashType = 'success';
            }
        }
    }
    elseif ($action === 'bulk_add') {
        $lines = [];
        
        // Check if file was uploaded
        if (!empty($_FILES['csv_file']['tmp_name'])) {
            $file = fopen($_FILES['csv_file']['tmp_name'], 'r');
            while (($row = fgetcsv($file)) !== false) {
                // Combine array into string to match existing logic temporarily or just skip
                if (count($row) >= 9) {
                    $lines[] = implode(',', $row);
                }
            }
            fclose($file);
        } else {
            // Fallback to text area
            $csvData = trim($_POST['csv_data'] ?? '');
            $lines = explode("\n", $csvData);
        }
        
        $successCount = 0;
        $failCount = 0;
        
        $stmt = $db->prepare("
            INSERT INTO smtp_accounts 
            (user_id, label, email, password, sender_name, smtp_host, smtp_port, smtp_secure, imap_host, imap_port, imap_secure, is_active) 
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)
        ");
        
        // Skip first line if it looks like a header
        if (count($lines) > 0 && stripos($lines[0], 'email') !== false && stripos($lines[0], 'password') !== false) {
            array_shift($lines);
        }
        
        foreach ($lines as $line) {
            $line = trim($line);
            if (empty($line)) continue;
            
            $row = str_getcsv($line);
            if (count($row) < 9) {
                $failCount++;
                continue;
            }
            
            list($email, $password, $senderName, $smtpHost, $smtpPort, $smtpSecure, $imapHost, $imapPort, $imapSecure) = $row;
            $email = trim($email);
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $failCount++;
                continue;
            }
            
            $iv = openssl_random_pseudo_bytes(16);
            $encrypted = openssl_encrypt(trim($password), 'AES-256-CBC', APP_SECRET, 0, $iv);
            $encodedPassword = base64_encode(bin2hex($iv) . '::' . $encrypted);
            
            $label = explode('@', $email)[0] . ' (Bulk)';
            
            try {
                $stmt->execute([
                    $uid, $label, $email, $encodedPassword, trim($senderName), 
                    trim($smtpHost), (int)trim($smtpPort), trim($smtpSecure), 
                    trim($imapHost), (int)trim($imapPort), trim($imapSecure)
                ]);
                $successCount++;
            } catch (Exception $e) {
                $failCount++;
            }
        }
        
        $flash = "Bulk Import Complete: $successCount accounts added, $failCount skipped/failed.";
        $flashType = $failCount > 0 && $successCount === 0 ? 'error' : 'success';
    }
    
    elseif ($action === 'edit') {
        $id = (int)($_POST['id'] ?? 0);
        $label = trim($_POST['label'] ?? '');
        $senderName = trim($_POST['sender_name'] ?? '');
        $newPassword = $_POST['new_password'] ?? '';
        
        $imapHost = trim($_POST['imap_host'] ?? '');
        $imapPort = (int)($_POST['imap_port'] ?? 993);
        $imapSecure = trim($_POST['imap_secure'] ?? 'ssl');
        
        if (!$label) {
            $flash = 'Label is required';
            $flashType = 'error';
        } else {
            // Update label + sender_name + IMAP settings
            $stmt = $db->prepare("UPDATE smtp_accounts SET label = ?, sender_name = ?, imap_host = ?, imap_port = ?, imap_secure = ? WHERE id = ? AND user_id = ?");
            $stmt->execute([$label, $senderName, $imapHost, $imapPort, $imapSecure, $id, $uid]);
            
            // Update password if provided
            if (!empty($newPassword)) {
                $iv = openssl_random_pseudo_bytes(16);
                $encrypted = openssl_encrypt($newPassword, 'AES-256-CBC', APP_SECRET, 0, $iv);
                $encodedPassword = base64_encode(bin2hex($iv) . '::' . $encrypted);
                $db->prepare("UPDATE smtp_accounts SET password = ? WHERE id = ? AND user_id = ?")
                   ->execute([$encodedPassword, $id, $uid]);
                $flash = 'Account updated (including password) ✓';
            } else {
                $flash = 'Account updated ✓';
            }
        }
    }
    
    elseif ($action === 'toggle') {
        $id = (int)($_POST['id'] ?? 0);
        $stmt = $db->prepare("UPDATE smtp_accounts SET is_active = 1 - is_active WHERE id = ? AND user_id = ?");
        $stmt->execute([$id, $uid]);
        $flash = 'Account status updated';
    }
    
    elseif ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        $stmt = $db->prepare("DELETE FROM smtp_accounts WHERE id = ? AND user_id = ?");
        $stmt->execute([$id, $uid]);
        $flash = 'Account deleted';
    }
    
    elseif ($action === 'retest') {
        $id = (int)($_POST['id'] ?? 0);
        $stmt = $db->prepare("SELECT * FROM smtp_accounts WHERE id = ? AND user_id = ?");
        $stmt->execute([$id, $uid]);
        $acc = $stmt->fetch();
        
        if ($acc) {
            // Decrypt password
            $decoded = base64_decode($acc['password']);
            $parts = explode('::', $decoded, 2);
            $pwd = (count($parts) === 2) 
                ? @openssl_decrypt($parts[1], 'AES-256-CBC', APP_SECRET, 0, hex2bin($parts[0]))
                : $acc['password'];
            
            $smtpTest = new SMTPHelper();
            try {
                if (!$smtpTest->connect($acc['smtp_host'], (int)$acc['smtp_port'], $acc['smtp_secure'])) {
                    throw new Exception('Connection failed: ' . $smtpTest->lastError);
                }
                $smtpTest->ehlo();
                if ((int)$acc['smtp_port'] === 587 || strtolower($acc['smtp_secure']) === 'tls') {
                    try { $smtpTest->startTLS(); } catch (Exception $e) {}
                }
                $smtpTest->authenticate($acc['email'], $pwd);
                $smtpTest->quit();
                $flash = "✓ Test passed for {$acc['email']} — credentials work and connection is good";
                $flashType = 'success';
            } catch (Exception $e) {
                $smtpTest->quit();
                $flash = "✗ Test failed for {$acc['email']}: " . $e->getMessage();
                $flashType = 'error';
                $testResult = ['debug' => $smtpTest->getDebug()];
            }
        }
    }
}

// ─── LOAD ACCOUNTS ──────────────────────────────────
$stmt = $db->prepare("
    SELECT id, label, smtp_host, smtp_port, smtp_secure, email, sender_name, is_active, created_at
    FROM smtp_accounts WHERE user_id = ? ORDER BY is_active DESC, label ASC
");
$stmt->execute([$uid]);
$accounts = $stmt->fetchAll();

$pageTitle = 'SMTP Accounts';
$currentPage = 'smtp_accounts';
include __DIR__ . '/templates/header.php';
?>
<style>
.smtp-card { background: var(--surface); border: 1px solid var(--border); border-radius: var(--radius); padding: 20px; margin-bottom: 16px; }
.smtp-form { display: grid; grid-template-columns: 1fr 1fr; gap: 16px; }
.smtp-form .full-row { grid-column: span 2; }
.form-field label { display: block; font-size: 13px; font-weight: 600; color: var(--text-muted); margin-bottom: 6px; }
.form-field input, .form-field select { width: 100%; padding: 10px 14px; border: 1px solid var(--border); border-radius: var(--radius-sm); font-size: 14px; box-sizing: border-box; background: var(--surface-sunken); color: var(--text); outline: none; transition: border-color 0.2s; }
.form-field input:focus, .form-field select:focus { border-color: var(--brand); }
.flash { padding: 14px 18px; border-radius: var(--radius-sm); margin-bottom: 20px; font-size: 14px; display: flex; align-items: center; }
.flash-success { background: rgba(76, 175, 80, 0.1); color: #4caf50; border-left: 4px solid #4caf50; }
.flash-error { background: rgba(244, 67, 54, 0.1); color: #f44336; border-left: 4px solid #f44336; }
.account-row { display: flex; align-items: center; padding: 16px 20px; border: 1px solid var(--border); border-radius: var(--radius-sm); margin-bottom: 12px; gap: 16px; background: var(--surface); transition: background-color 0.2s; }
.account-row:hover { background: var(--surface-sunken); }
.account-row.inactive { opacity: 0.6; background: var(--bg-alt); }
.account-info { flex: 1; }
.account-info .label { font-weight: 600; font-size: 15px; color: var(--text); }
.account-info .email { color: var(--text-muted); font-size: 13px; margin-top: 2px; }
.account-info .server { color: var(--text-tertiary); font-size: 12px; font-family: monospace; margin-top: 6px; }
.toggle-switch { position: relative; display: inline-block; width: 40px; height: 22px; }
.toggle-switch input { opacity: 0; width: 0; height: 0; }
.toggle-slider { position: absolute; cursor: pointer; top: 0; left: 0; right: 0; bottom: 0; background: var(--bg-alt); transition: .3s; border-radius: 24px; border: 1px solid var(--border); }
.toggle-slider:before { position: absolute; content: ""; height: 16px; width: 16px; left: 2px; bottom: 2px; background: var(--text-muted); transition: .3s; border-radius: 50%; }
.toggle-switch input:checked + .toggle-slider { background: rgba(76, 175, 80, 0.2); border-color: #4caf50; }
.toggle-switch input:checked + .toggle-slider:before { transform: translateX(18px); background: #4caf50; }
.btn-mini { padding: 6px 14px; border: 1px solid var(--border); background: var(--surface); border-radius: var(--radius-sm); cursor: pointer; font-size: 13px; font-weight: 500; color: var(--text); transition: background-color 0.2s; }
.btn-mini:hover { background: var(--bg-alt); }
.btn-danger { color: var(--error); border-color: var(--error); background: transparent; }
.btn-danger:hover { background: rgba(244, 67, 54, 0.1); }
.status-pill { padding: 4px 10px; border-radius: 12px; font-size: 11px; font-weight: 600; text-transform: uppercase; letter-spacing: 0.5px; }
.status-active { background: rgba(76, 175, 80, 0.1); color: #4caf50; }
.status-disabled { background: var(--bg-alt); color: var(--text-tertiary); }
.debug-log { background: #111; color: #d4d4d4; padding: 16px; border-radius: var(--radius-sm); font-family: monospace; font-size: 12px; max-height: 250px; overflow-y: auto; margin-top: 12px; }
.help-text { font-size: 12px; color: var(--text-tertiary); margin-top: 6px; }
.preset-buttons { display: flex; gap: 8px; flex-wrap: wrap; margin-bottom: 16px; align-items: center; }
.preset-btn { padding: 6px 12px; border: 1px solid var(--border); background: var(--surface-sunken); border-radius: var(--radius-sm); font-size: 12px; font-weight: 500; cursor: pointer; color: var(--text); transition: background-color 0.2s; }
.preset-btn:hover { background: var(--brand-light); color: var(--brand); border-color: var(--brand); }
</style>

<div class="container" style="max-width: 1100px;">
    <h1 style="padding: 24px 0 8px;">SMTP Accounts</h1>
    <p class="text-muted">Manage email accounts used for sending. New accounts are tested automatically before saving.</p>

    <?php if ($flash): ?>
        <div class="flash flash-<?= $flashType ?>"><?= htmlspecialchars($flash) ?></div>
        <?php if (!empty($testResult['debug'])): ?>
            <div class="debug-log"><?php foreach ($testResult['debug'] as $line) echo htmlspecialchars($line) . "\n"; ?></div>
        <?php endif; ?>
    <?php endif; ?>

    <!-- ADD NEW ACCOUNT -->
    <div class="smtp-card">
        <div style="display: flex; gap: 20px; border-bottom: 1px solid var(--border); margin-bottom: 16px; padding-bottom: 8px;">
            <h2 id="tab-single" style="margin: 0; font-size: 18px; cursor: pointer; color: var(--brand); border-bottom: 2px solid var(--brand); padding-bottom: 4px;" onclick="switchTab('single')">Add Single Account</h2>
            <h2 id="tab-bulk" style="margin: 0; font-size: 18px; cursor: pointer; color: var(--text-muted); padding-bottom: 4px; border-bottom: 2px solid transparent;" onclick="switchTab('bulk')">Bulk Import (CSV)</h2>
        </div>
        
        <div id="form-bulk" style="display: none;">
            <div style="background: var(--surface-sunken); border: 1px solid var(--border); padding: 12px; border-radius: 6px; margin-bottom: 16px; font-size: 13px; color: var(--text-muted);">
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px;">
                    <strong>Format:</strong>
                    <a href="download_sample_csv.php" style="color: var(--brand); text-decoration: none; font-weight: 600; display: flex; align-items: center; gap: 4px;">
                        <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4" /></svg>
                        Download Sample CSV
                    </a>
                </div>
                <code style="background: var(--surface); color: var(--text); padding: 2px 4px; border-radius: 4px; display: block; margin-bottom: 8px; overflow-x: auto;">Email, Password, Sender Name, SMTP Host, SMTP Port, SMTP Secure, IMAP Host, IMAP Port, IMAP Secure</code>
                <span style="color: var(--text-tertiary); font-size: 12px;">Example: <code>john@example.com, mypassword123, John Doe, smtp.example.com, 587, tls, imap.example.com, 993, ssl</code></span>
            </div>
            <form method="POST" enctype="multipart/form-data">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="bulk_add">
                
                <div style="margin-bottom: 16px;">
                    <label style="display: block; font-size: 13px; font-weight: 600; color: var(--text-muted); margin-bottom: 4px;">Upload CSV File:</label>
                    <input type="file" name="csv_file" accept=".csv" style="padding: 8px; border: 1px dashed var(--border); width: 100%; border-radius: var(--radius-sm); background: var(--surface-sunken); color: var(--text); font-size: 13px; transition: border-color 0.2s;">
                </div>
                
                <div style="text-align: center; color: var(--text-tertiary); font-size: 13px; margin-bottom: 16px; font-weight: 600;">OR</div>
                
                <textarea name="csv_data" rows="6" style="width: 100%; padding: 12px; border: 1px solid var(--border); background: var(--surface-sunken); color: var(--text); border-radius: var(--radius-sm); font-family: monospace; font-size: 13px; margin-bottom: 12px; box-sizing: border-box; resize: vertical;" placeholder="Paste CSV text data here..."></textarea>
                <div style="text-align: right;">
                    <button type="submit" class="btn btn-primary">Import Accounts</button>
                </div>
            </form>
        </div>
        
        <div id="form-single">
            <div class="preset-buttons">
                <span style="font-size: 12px; color: var(--text-muted); margin-right: 4px;">Quick presets:</span>
            <button type="button" class="preset-btn" onclick="usePreset('gmail')">Gmail</button>
            <button type="button" class="preset-btn" onclick="usePreset('outlook')">Outlook</button>
            <button type="button" class="preset-btn" onclick="usePreset('hostinger')">Hostinger</button>
            <button type="button" class="preset-btn" onclick="usePreset('namecheap')">Namecheap</button>
            <button type="button" class="preset-btn" onclick="usePreset('zoho')">Zoho</button>
            <button type="button" class="preset-btn" onclick="usePreset('yahoo')">Yahoo</button>
        </div>
        
        <form method="POST">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="add">
            
            <div class="smtp-form">
                <div class="form-field">
                    <label>Display Label *</label>
                    <input type="text" name="label" placeholder="e.g. Marketing Account 1" required>
                </div>
                
                <div class="form-field">
                    <label>Sender Name (shown to recipients)</label>
                    <input type="text" name="sender_name" placeholder="John Doe">
                </div>
                
                <div class="form-field full-row">
                    <label>Email Address *</label>
                    <input type="email" id="email" name="email" placeholder="user@yourdomain.com" required>
                </div>
                
                <div class="form-field full-row">
                    <label>Password *</label>
                    <input type="password" name="password" required>
                    <div class="help-text">Encrypted before storage. For Gmail, use an App Password.</div>
                </div>
                
                <div class="form-field">
                    <label>SMTP Host *</label>
                    <input type="text" id="smtp_host" name="smtp_host" placeholder="smtp.example.com" required>
                </div>
                
                <div class="form-field">
                    <label>SMTP Port *</label>
                    <input type="number" id="smtp_port" name="smtp_port" placeholder="465" required>
                </div>
                
                <div class="form-field">
                    <label>Security</label>
                    <select id="smtp_secure" name="smtp_secure">
                        <option value="ssl">SSL (port 465)</option>
                        <option value="tls">TLS / STARTTLS (port 587)</option>
                        <option value="none">None (port 25)</option>
                    </select>
                </div>
                
                <h3 style="grid-column: 1 / -1; margin: 16px 0 8px; font-size: 15px; color: var(--text-muted); border-bottom: 1px solid var(--border); padding-bottom: 4px;">IMAP Settings (For Bounce Handling)</h3>
                
                <div class="form-field">
                    <label>IMAP Host</label>
                    <input type="text" name="imap_host" placeholder="imap.example.com">
                    <div class="help-text">Leave blank if IMAP is disabled</div>
                </div>
                
                <div class="form-field" style="display:flex; gap:10px;">
                    <div style="flex:1;">
                        <label>IMAP Port</label>
                        <input type="number" name="imap_port" value="993" required>
                    </div>
                    <div style="flex:1;">
                        <label>Security</label>
                        <select name="imap_secure">
                            <option value="ssl" selected>SSL</option>
                            <option value="tls">TLS</option>
                            <option value="none">None</option>
                        </select>
                    </div>
                </div>
                
                <div class="form-field">
                    <label>Test Connection</label>
                    <label style="display: flex; align-items: center; padding-top: 8px; font-size: 13px; color: var(--text-muted); font-weight: normal;">
                        <input type="checkbox" name="skip_test" style="width: auto; margin-right: 8px; background: var(--surface);">
                        Skip test (not recommended)
                    </label>
                </div>
                
                <div class="full-row" style="display: flex; gap: 8px; margin-top: 8px;">
                    <button type="submit" class="btn-mini btn-primary" style="padding: 10px 20px;">
                        Test & Add SMTP Account
                    </button>
                    <span class="help-text" style="display: flex; align-items: center;">
                        We'll attempt to connect and authenticate before saving.
                    </span>
                </div>
            </div>
        </form>
    </div>

    <!-- EXISTING ACCOUNTS -->
    <div style="margin-top: 32px;">
        <h2 style="font-size: 18px; margin-bottom: 12px;">Your Accounts (<?= count($accounts) ?>)</h2>
        
        <?php if (empty($accounts)): ?>
            <div class="smtp-card" style="text-align: center; color: var(--text-muted);">
                No SMTP accounts yet. Add one above to start sending campaigns.
            </div>
        <?php else: ?>
            <?php foreach ($accounts as $a): ?>
                <div class="account-row <?= $a['is_active'] ? '' : 'inactive' ?>">
                    <div class="account-info">
                        <div class="label"><?= htmlspecialchars($a['label']) ?></div>
                        <div class="email">
                            <?= htmlspecialchars($a['email']) ?>
                            <?php if ($a['sender_name']): ?>
                                <span style="color: var(--text-tertiary);">— sends as "<?= htmlspecialchars($a['sender_name']) ?>"</span>
                            <?php endif; ?>
                        </div>
                        <div class="server"><?= htmlspecialchars($a['smtp_host']) ?>:<?= $a['smtp_port'] ?> (<?= htmlspecialchars($a['smtp_secure']) ?>)</div>
                    </div>
                    
                    <span class="status-pill <?= $a['is_active'] ? 'status-active' : 'status-disabled' ?>">
                        <?= $a['is_active'] ? 'Active' : 'Disabled' ?>
                    </span>
                    
                    <form method="POST" style="display: inline; margin: 0;">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="toggle">
                        <input type="hidden" name="id" value="<?= $a['id'] ?>">
                        <label class="toggle-switch" title="<?= $a['is_active'] ? 'Click to disable' : 'Click to enable' ?>">
                            <input type="checkbox" <?= $a['is_active'] ? 'checked' : '' ?> onchange="this.form.submit()">
                            <span class="toggle-slider"></span>
                        </label>
                    </form>
                    
                    <form method="POST" style="display: inline; margin: 0;">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="retest">
                        <input type="hidden" name="id" value="<?= $a['id'] ?>">
                        <button type="submit" class="btn-mini" title="Test connection">Test</button>
                    </form>
                    
                    <button type="button" class="btn-mini" onclick="openEdit(<?= $a['id'] ?>, <?= htmlspecialchars(json_encode([
                        'label' => $a['label'],
                        'email' => $a['email'],
                        'sender_name' => $a['sender_name'] ?? '',
                        'imap_host' => $a['imap_host'] ?? '',
                        'imap_port' => $a['imap_port'] ?? 993,
                        'imap_secure' => $a['imap_secure'] ?? 'ssl',
                    ]), ENT_QUOTES) ?>)" title="Edit account">Edit</button>
                    
                    <form method="POST" style="display: inline; margin: 0;" onsubmit="return confirm('Delete this SMTP account permanently? Disabling is usually safer.');">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="id" value="<?= $a['id'] ?>">
                        <button type="submit" class="btn-mini btn-danger" title="Delete permanently">Delete</button>
                    </form>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
</div>

<!-- Edit Modal -->
<div id="editModal" style="display:none;position:fixed;top:0;left:0;right:0;bottom:0;background:rgba(0,0,0,0.5);z-index:1000;justify-content:center;align-items:center;backdrop-filter:blur(4px);">
    <div style="background:var(--surface);border:1px solid var(--border);border-radius:var(--radius);padding:24px;max-width:500px;width:90%;box-shadow:var(--shadow-xl);">
        <h3 style="margin:0 0 16px;">Edit SMTP Account</h3>
        <form method="POST">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="edit">
            <input type="hidden" name="id" id="editId">
            
            <div class="form-field" style="margin-bottom:12px;">
                <label>Display Label *</label>
                <input type="text" name="label" id="editLabel" required>
            </div>
            
            <div class="form-field" style="margin-bottom:12px;">
                <label>Sender Name (shown to recipients)</label>
                <input type="text" name="sender_name" id="editSenderName" placeholder="e.g. John Doe">
                <div class="help-text">If empty, will be derived from email (e.g. john.doe@... → "John Doe")</div>
            </div>
            
            <div class="form-field" style="margin-bottom:12px;">
                <label>Email Address (read-only)</label>
                <input type="email" id="editEmail" disabled style="background:var(--bg-alt);cursor:not-allowed;">
            </div>
            
            <div class="form-field" style="margin-bottom:20px;">
                <label>New Password (leave blank to keep current)</label>
                <input type="password" name="new_password" placeholder="••••••••">
                <div class="help-text">Only fill if you want to change the password.</div>
            </div>
            
            <h3 style="margin: 16px 0 8px; font-size: 15px; color: var(--text-muted); border-bottom: 1px solid var(--border); padding-bottom: 4px;">IMAP Settings (For Bounce Handling)</h3>
                
            <div class="form-field" style="margin-bottom:12px;">
                <label>IMAP Host</label>
                <input type="text" name="imap_host" id="editImapHost" placeholder="imap.example.com">
            </div>
            
            <div class="form-field" style="display:flex; gap:10px; margin-bottom:20px;">
                <div style="flex:1;">
                    <label>IMAP Port</label>
                    <input type="number" name="imap_port" id="editImapPort" required>
                </div>
                <div style="flex:1;">
                    <label>Security</label>
                    <select name="imap_secure" id="editImapSecure">
                        <option value="ssl">SSL</option>
                        <option value="tls">TLS</option>
                        <option value="none">None</option>
                    </select>
                </div>
            </div>
            
            <div style="display:flex;gap:8px;justify-content:flex-end;">
                <button type="button" class="btn-mini" onclick="closeEdit()">Cancel</button>
                <button type="submit" class="btn-mini btn-primary">Save Changes</button>
            </div>
        </form>
    </div>
</div>

<script>
function openEdit(id, data) {
    document.getElementById('editId').value = id;
    document.getElementById('editLabel').value = data.label || '';
    document.getElementById('editSenderName').value = data.sender_name || '';
    document.getElementById('editEmail').value = data.email || '';
    document.getElementById('editImapHost').value = data.imap_host || '';
    document.getElementById('editImapPort').value = data.imap_port || 993;
    document.getElementById('editImapSecure').value = data.imap_secure || 'ssl';
    document.getElementById('editModal').style.display = 'flex';
}
function closeEdit() {
    document.getElementById('editModal').style.display = 'none';
}
document.getElementById('editModal').addEventListener('click', function(e) {
    if (e.target === this) closeEdit();
});

function usePreset(provider) {
    const presets = {
        gmail:     { host: 'smtp.gmail.com',         port: 587, secure: 'tls' },
        outlook:   { host: 'smtp.office365.com',     port: 587, secure: 'tls' },
        hostinger: { host: 'smtp.hostinger.com',     port: 465, secure: 'ssl' },
        namecheap: { host: 'mail.privateemail.com',  port: 465, secure: 'ssl' },
        zoho:      { host: 'smtp.zoho.com',          port: 587, secure: 'tls' },
        yahoo:     { host: 'smtp.mail.yahoo.com',    port: 587, secure: 'tls' },
    };
    const p = presets[provider];
    if (!p) return;
    document.getElementById('smtp_host').value = p.host;
    document.getElementById('smtp_port').value = p.port;
    document.getElementById('smtp_secure').value = p.secure;
}

// Auto-detect from email if Gmail/Outlook
document.getElementById('email').addEventListener('blur', function() {
    const email = this.value.toLowerCase();
    if (email.endsWith('@gmail.com')) usePreset('gmail');
    else if (email.endsWith('@outlook.com') || email.endsWith('@hotmail.com')) usePreset('outlook');
    else if (email.endsWith('@yahoo.com')) usePreset('yahoo');
});

function switchTab(tabName) {
    if (tabName === 'single') {
        document.getElementById('form-single').style.display = 'block';
        document.getElementById('form-bulk').style.display = 'none';
        document.getElementById('tab-single').style.color = 'var(--brand)';
        document.getElementById('tab-single').style.borderBottomColor = 'var(--brand)';
        document.getElementById('tab-bulk').style.color = 'var(--text-muted)';
        document.getElementById('tab-bulk').style.borderBottomColor = 'transparent';
    } else {
        document.getElementById('form-single').style.display = 'none';
        document.getElementById('form-bulk').style.display = 'block';
        document.getElementById('tab-bulk').style.color = 'var(--brand)';
        document.getElementById('tab-bulk').style.borderBottomColor = 'var(--brand)';
        document.getElementById('tab-single').style.color = 'var(--text-muted)';
        document.getElementById('tab-single').style.borderBottomColor = 'transparent';
    }
}
</script>

<?php include __DIR__ . '/templates/footer.php'; ?>
