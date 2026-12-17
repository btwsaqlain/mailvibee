<?php
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/SMTPHelper.php';

if (empty($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Unauthorized']);
    exit;
}

$db = Database::connect();
$uid = $_SESSION['user_id'];

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit;
}

verifyCsrf();

$testEmail = trim($_POST['test_email'] ?? '');
$testName = trim($_POST['test_name'] ?? 'Test Recipient');
$smtpId = (int)($_POST['smtp_id'] ?? 0);
$subject = trim($_POST['subject'] ?? '');
$body = $_POST['body_html'] ?? '';

if (!$testEmail || !filter_var($testEmail, FILTER_VALIDATE_EMAIL)) {
    echo json_encode(['success' => false, 'error' => 'Invalid test email address.']);
    exit;
}

if (!$smtpId || !$subject || !$body) {
    echo json_encode(['success' => false, 'error' => 'Please fill out subject, body, and select an SMTP account.']);
    exit;
}

// Get SMTP Account
$stmt = $db->prepare("SELECT * FROM smtp_accounts WHERE id = ? AND user_id = ? AND is_active = 1");
$stmt->execute([$smtpId, $uid]);
$acc = $stmt->fetch();

if (!$acc) {
    echo json_encode(['success' => false, 'error' => 'Invalid or inactive SMTP account selected.']);
    exit;
}

// Get User Signature
$userStmt = $db->prepare("SELECT signature FROM users WHERE id = ?");
$userStmt->execute([$uid]);
$userSignature = $userStmt->fetchColumn() ?: '';

// Extract first/last name
$nameParts = explode(' ', $testName);
$firstName = $nameParts[0];
$lastName = count($nameParts) > 1 ? end($nameParts) : '';

// Replace Tags with sample data
$vars = [
    'name' => $testName,
    'first_name' => $firstName,
    'last_name' => $lastName,
    'email' => $testEmail,
    'company' => 'Sample Company',
    'signature' => $userSignature
];

foreach ($vars as $key => $val) {
    $body = str_replace('${' . $key . '}', $val, $body);
    $subject = str_replace('${' . $key . '}', $val, $subject);
}

// Setup email parameters
$accDomain = substr(strrchr($acc['email'], '@'), 1);
$senderName = trim($acc['sender_name'] ?? '');
if (empty($senderName)) {
    $localPart = explode('@', $acc['email'])[0];
    $senderName = ucwords(str_replace(['.', '_', '-'], ' ', $localPart));
}

function decryptPassword($encrypted) {
    $decoded = base64_decode($encrypted);
    $parts = explode('::', $decoded, 2);
    if (count($parts) === 2 && defined('APP_SECRET')) {
        $rawIv = @hex2bin($parts[0]);
        if ($rawIv !== false && strlen($rawIv) === 16) {
            $decrypted = @openssl_decrypt($parts[1], 'AES-256-CBC', APP_SECRET, 0, $rawIv);
            if ($decrypted !== false) return $decrypted;
        }
        $decrypted = @openssl_decrypt($parts[1], 'AES-256-CBC', APP_SECRET, 0, $parts[0]);
        if ($decrypted !== false) return $decrypted;
    }
    return $encrypted;
}

$smtpPassword = decryptPassword($acc['password']);

$message = EmailMessageBuilder::build([
    'from' => $acc['email'], 'from_name' => $senderName,
    'to' => $testEmail, 'to_name' => $testName,
    'subject' => '[TEST] ' . $subject, 'domain' => $accDomain,
    'html_body' => $body, 'attachments' => [],
    'track_opens' => false
]);

// Send
try {
    $smtp = new SMTPHelper();
    if (!$smtp->connect($acc['smtp_host'], (int)$acc['smtp_port'], $acc['smtp_secure'])) {
        $err = $smtp->lastError;
        if (strpos($err, '110') !== false || strpos(strtolower($err), 'timed out') !== false) {
            $err .= ' (This usually means your hosting provider or ISP is blocking this outbound SMTP port. Try using port 587 or 465, or ask your host to unblock outbound SMTP.)';
        }
        throw new Exception($err);
    }
    $smtp->setTimeout(10);
    $smtp->ehlo();
    if ((int)$acc['smtp_port'] === 587 || strtolower($acc['smtp_secure']) === 'tls') {
        try { $smtp->startTLS(); } catch (Exception $e) {}
    }
    if (!$smtp->authenticate($acc['email'], $smtpPassword)) throw new Exception($smtp->lastError);
    if (!$smtp->mailFrom($acc['email'])) throw new Exception($smtp->lastError);
    if (!$smtp->rcptTo($testEmail)) throw new Exception($smtp->lastError);
    if (!$smtp->data($message['raw'])) throw new Exception($smtp->lastError);
    $smtp->quit();
    
    echo json_encode(['success' => true]);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
