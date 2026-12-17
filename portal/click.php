<?php
/**
 * MailVibee Link Click Tracking
 * Logs when a recipient clicks a link, then redirects
 */

// Get the tracking token and target URL
$token = $_GET['t'] ?? '';
$encodedUrl = $_GET['url'] ?? '';
$targetUrl = '';

if (!empty($encodedUrl)) {
    $targetUrl = base64_decode($encodedUrl);
}

if (empty($token) || empty($targetUrl)) {
    // Invalid request, just redirect safely if we have a URL, else homepage
    if ($targetUrl && filter_var($targetUrl, FILTER_VALIDATE_URL)) {
        header('Location: ' . $targetUrl, true, 302);
    } else {
        header('Location: /');
    }
    exit;
}

// Decode token: format is "email_id|user_id|hash"
$parts = explode('|', $token);
if (count($parts) !== 3) {
    header('Location: ' . $targetUrl, true, 302);
    exit;
}

$emailId = (int)$parts[0];
$userId = (int)$parts[1];
$hash = $parts[2];

// Verify hash (security check)
require_once __DIR__ . '/../includes/config.php';
$secret = defined('APP_SECRET') ? APP_SECRET : 'default-secret';
$expectedHash = hash_hmac('sha256', "$emailId|$userId", $secret);

if ($hash !== $expectedHash) {
    @file_put_contents(__DIR__ . '/../uploads/tracking.log',
        date('Y-m-d H:i:s') . " | CLICK HASH MISMATCH | emailId=$emailId userId=$userId | got=$hash expected=$expectedHash\n",
        FILE_APPEND
    );
    header('Location: ' . $targetUrl, true, 302);
    exit;
}

try {
    // Connect to DB
    require_once __DIR__ . '/../includes/db.php';
    $db = Database::connect();
    
    // Log the tracking request for debugging
    @file_put_contents(__DIR__ . '/../uploads/tracking.log', 
        date('Y-m-d H:i:s') . " | CLICK RECORDED | emailId=$emailId URL: $targetUrl\n",
        FILE_APPEND
    );
    
    // Get email details to ensure it belongs to the user
    $stmt = $db->prepare("
        SELECT ce.id
        FROM campaign_emails ce
        JOIN campaigns c ON c.id = ce.campaign_id
        WHERE ce.id = ? AND c.user_id = ?
        LIMIT 1
    ");
    $stmt->execute([$emailId, $userId]);
    $email = $stmt->fetch();
    
    if ($email) {
        // Increment click count on the recipient
        $db->prepare("
            UPDATE campaign_emails 
            SET click_count = COALESCE(click_count, 0) + 1
            WHERE id = ?
        ")->execute([$emailId]);
        
        // Log individual click event
        $stmtInsert = $db->prepare("
            INSERT INTO email_clicks (campaign_email_id, url, ip, user_agent)
            VALUES (?, ?, ?, ?)
        ");
        $stmtInsert->execute([
            $emailId,
            substr($targetUrl, 0, 2000), // Enforce schema limit
            substr($_SERVER['REMOTE_ADDR'] ?? '', 0, 45),
            substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 500)
        ]);
    }
} catch (Exception $e) {
    // Fail silently and still redirect the user
    @file_put_contents(__DIR__ . '/../uploads/tracking.log',
        date('Y-m-d H:i:s') . " | CLICK ERROR | " . $e->getMessage() . "\n",
        FILE_APPEND
    );
}

// Ensure clean redirection
header('Location: ' . $targetUrl, true, 302);
exit;
