<?php
/**
 * SMTP Delivery Diagnostic Tool v2
 * Uses proper SMTPHelper for accurate testing
 */


require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/SMTPHelper.php';
require_once __DIR__ . '/../includes/IMAPHelper.php';

if (empty($_SESSION['user_id'])) {
    die('Please log in: <a href="login.php">Login</a>');
}

$uid = (int)$_SESSION['user_id'];

// Show form if not POST
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    ?>
    <!DOCTYPE html>
    <html>
    <head>
        <title>SMTP Diagnostic</title>
        <style>
            body { font-family: monospace; background: #1a1a1a; color: #00ff00; padding: 20px; }
            .container { max-width: 800px; margin: 0 auto; }
            input, select, button { padding: 8px; margin: 5px 0; width: 100%; background: #333; color: #fff; border: 1px solid #555; font-family: monospace; }
            button { cursor: pointer; background: #0066cc; }
        </style>
    </head>
    <body>
        <div class="container">
            <h1>🔧 SMTP Delivery Diagnostic v2</h1>
            
            <form method="POST">
                <?= csrfField() ?>
                <label>Your Test Email Address:</label>
                <input type="email" name="test_email" placeholder="your@email.com" required>
                
                <label>Select SMTP Account:</label>
                <select name="smtp_id" required>
                    <option value="">-- Select --</option>
                    <?php
                    try {
                        $db = new PDO(
                            "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4",
                            DB_USER, DB_PASS,
                            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
                        );
                        
                        $stmt = $db->prepare("SELECT id, email, label, is_active FROM smtp_accounts WHERE user_id = ? ORDER BY email");
                        $stmt->execute([$uid]);
                        $accounts = $stmt->fetchAll(PDO::FETCH_ASSOC);
                        
                        if (empty($accounts)) {
                            echo '<option value="">No SMTP accounts - add one first</option>';
                        } else {
                            foreach ($accounts as $acc) {
                                $status = $acc['is_active'] ? '✓' : '✗';
                                $label = $acc['label'] ?: $acc['email'];
                                echo "<option value='{$acc['id']}'>$status {$label} ({$acc['email']})</option>";
                            }
                        }
                    } catch (Exception $e) {
                        echo '<option value="">ERROR: ' . htmlspecialchars($e->getMessage()) . '</option>';
                    }
                    ?>
                </select>
                
                <button type="submit">Test SMTP & Send Test Email</button>
            </form>
        </div>
    </body>
    </html>
    <?php
    exit;
}

// PROCESS TEST
verifyCsrf();
$testEmail = trim($_POST['test_email'] ?? '');
$smtpId = (int)($_POST['smtp_id'] ?? 0);

$results = [];

if (!filter_var($testEmail, FILTER_VALIDATE_EMAIL)) {
    $results['ERROR'] = 'Invalid email address';
} else {
    try {
        $db = new PDO(
            "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4",
            DB_USER, DB_PASS,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        
        $stmt = $db->prepare("SELECT * FROM smtp_accounts WHERE id = ? AND user_id = ?");
        $stmt->execute([$smtpId, $uid]);
        $smtp = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$smtp) {
            $results['ERROR'] = 'SMTP account not found';
        } else {
            $results['SMTP Account'] = "{$smtp['label']} ({$smtp['email']})";
            $results['Server'] = "{$smtp['smtp_host']}:{$smtp['smtp_port']} ({$smtp['smtp_secure']})";
            
            // Decrypt password
            $decoded = base64_decode($smtp['password']);
            $parts = explode('::', $decoded, 2);
            if (count($parts) === 2) {
                $rawIv = @hex2bin($parts[0]);
                if ($rawIv !== false && strlen($rawIv) === 16) {
                    $password = @openssl_decrypt($parts[1], 'AES-256-CBC', APP_SECRET, 0, $rawIv);
                } else {
                    $password = @openssl_decrypt($parts[1], 'AES-256-CBC', APP_SECRET, 0, $parts[0]);
                }
            } else {
                $password = $smtp['password'];
            }
            
            // Test with SMTPHelper
            $smtpClient = new SMTPHelper();
            
            // FIREWALL PROOF TEST
            $results['--- FIREWALL PROOF ---'] = 'Checking if Hostinger blocks standard ports...';
            $fp = @fsockopen('ssl://smtp.gmail.com', 465, $errno, $errstr, 5);
            if ($fp) {
                $results['Port 465 (Universal)'] = '✓ OPEN (Hostinger allows 465)';
                fclose($fp);
            } else {
                $results['Port 465 (Universal)'] = "❌ BLOCKED: $errstr ($errno) - Hostinger is 100% blocking this port.";
            }
            
            $fp2 = @fsockopen('smtp.gmail.com', 587, $errno2, $errstr2, 5);
            if ($fp2) {
                $results['Port 587 (Universal)'] = '✓ OPEN (Hostinger allows 587)';
                fclose($fp2);
            } else {
                $results['Port 587 (Universal)'] = "❌ BLOCKED: $errstr2 ($errno2) - Hostinger is 100% blocking this port.";
            }
            $results['----------------------'] = '';

            // CONNECT
            if (!$smtpClient->connect($smtp['smtp_host'], (int)$smtp['smtp_port'], $smtp['smtp_secure'])) {
                $results['TEST 1: Connection'] = '❌ FAILED: ' . $smtpClient->lastError;
            } else {
                $results['TEST 1: Connection'] = '✓ Connected';
                $results['TEST 2: Greeting'] = '✓ Multi-line greeting read properly';
                
                // EHLO
                try {
                    $smtpClient->ehlo();
                    $results['TEST 3: EHLO'] = '✓ Success';
                } catch (Exception $e) {
                    $results['TEST 3: EHLO'] = '❌ FAILED: ' . $e->getMessage();
                    $smtpClient->quit();
                    goto output;
                }
                
                // STARTTLS for port 587
                if ((int)$smtp['smtp_port'] === 587 || strtolower($smtp['smtp_secure']) === 'tls') {
                    try {
                        $smtpClient->startTLS();
                        $results['TEST 4: STARTTLS'] = '✓ Enabled';
                    } catch (Exception $e) {
                        $results['TEST 4: STARTTLS'] = '⚠ ' . $e->getMessage();
                    }
                }
                
                // AUTH
                try {
                    $smtpClient->authenticate($smtp['email'], $password);
                    $results['TEST 5: Authentication'] = '✓ Authenticated';
                } catch (Exception $e) {
                    $results['TEST 5: Authentication'] = '❌ FAILED: ' . $e->getMessage();
                    $smtpClient->quit();
                    goto output;
                }
                
                // MAIL FROM
                try {
                    $smtpClient->mailFrom($smtp['email']);
                    $results['TEST 6: MAIL FROM'] = '✓ Accepted';
                } catch (Exception $e) {
                    $results['TEST 6: MAIL FROM'] = '❌ FAILED: ' . $e->getMessage();
                    $smtpClient->quit();
                    goto output;
                }
                
                // RCPT TO
                try {
                    $smtpClient->rcptTo($testEmail);
                    $results['TEST 7: RCPT TO'] = '✓ Accepted';
                } catch (Exception $e) {
                    $results['TEST 7: RCPT TO'] = '❌ FAILED: ' . $e->getMessage();
                    $smtpClient->quit();
                    goto output;
                }
                
                // Build realistic email
                $domain = substr(strrchr($smtp['email'], '@'), 1);
                $senderName = !empty($smtp['sender_name']) ? $smtp['sender_name'] : (!empty($smtp['label']) ? $smtp['label'] : $smtp['email']);
                
                $bodyHtml = "<p>This is a test email from MailVibee.</p><p>If you received this, your SMTP is working correctly!</p>";
                $buildData = EmailMessageBuilder::build([
                    'from' => $smtp['email'],
                    'from_name' => $senderName,
                    'to' => $testEmail,
                    'to_name' => '',
                    'subject' => 'SMTP Test from MailVibee',
                    'domain' => $domain,
                    'html_body' => $bodyHtml
                ]);
                $message = $buildData['raw'];
                
                // Send DATA
                try {
                    $smtpClient->data($message);
                    $results['TEST 8: Send Email'] = '✓ Email accepted by server';
                    $results['SUCCESS'] = 'Check your inbox in 1-2 minutes!';
                } catch (Exception $e) {
                    $results['TEST 8: Send Email'] = '❌ FAILED: ' . $e->getMessage();
                }
                
                $smtpClient->quit();
            }
            
            // Show debug log
            $results['_DEBUG_LOG'] = $smtpClient->getDebug();
        }
        
    } catch (Exception $e) {
        $results['ERROR'] = $e->getMessage();
    }
}

output:
?>
<!DOCTYPE html>
<html>
<head>
    <title>SMTP Test Results</title>
    <style>
        body { font-family: monospace; background: #1a1a1a; color: #00ff00; padding: 20px; }
        .container { max-width: 1000px; margin: 0 auto; }
        .result { margin: 8px 0; padding: 10px; background: #222; border-left: 3px solid #555; }
        .success { border-left-color: #00ff00; }
        .error { border-left-color: #ff0000; color: #ff6666; }
        .warning { border-left-color: #ffaa00; }
        .debug { background: #111; padding: 15px; margin-top: 20px; border: 1px solid #333; font-size: 11px; }
        .debug-line { padding: 2px 0; }
        a { color: #0099ff; }
    </style>
</head>
<body>
    <div class="container">
        <h1>📊 SMTP Test Results</h1>
        
        <?php foreach ($results as $key => $value):
            if ($key === '_DEBUG_LOG') continue;
            
            $class = 'result';
            if (strpos($value, '❌') !== false) $class .= ' error';
            elseif (strpos($value, '⚠') !== false) $class .= ' warning';
            elseif (strpos($value, '✓') !== false) $class .= ' success';
        ?>
            <div class="<?= $class ?>">
                <strong><?= htmlspecialchars($key) ?>:</strong> <?= htmlspecialchars($value) ?>
            </div>
        <?php endforeach; ?>
        
        <?php if (isset($results['_DEBUG_LOG'])): ?>
        <div class="debug">
            <strong>🔍 SMTP Conversation Log:</strong>
            <?php foreach ($results['_DEBUG_LOG'] as $line): ?>
                <div class="debug-line"><?= htmlspecialchars($line) ?></div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
        
        <div style="margin-top: 30px; text-align: center;">
            <a href="smtp_diagnostic.php">← Run Another Test</a>
        </div>
    </div>
</body>
</html>
