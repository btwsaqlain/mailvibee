<?php
/**
 * MailVibee Open Tracking Pixel
 * Logs when a recipient opens an email
 */

// Get the tracking token
$token = $_GET['t'] ?? '';

if (empty($token)) {
    // Invalid request, return 1x1 transparent pixel silently
    header('Content-Type: image/gif');
    header('Cache-Control: no-cache, no-store');
    echo base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');
    exit;
}

// Decode token: format is "email_id|user_id|hash"
$parts = explode('|', $token);
if (count($parts) !== 3) {
    header('Content-Type: image/gif');
    echo base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');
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
        date('Y-m-d H:i:s') . " | HASH MISMATCH | emailId=$emailId userId=$userId | got=$hash expected=$expectedHash\n",
        FILE_APPEND
    );
    header('Content-Type: image/gif');
    echo base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');
    exit;
}

try {
    // Connect to DB
    require_once __DIR__ . '/../includes/db.php';
    $db = Database::connect();
    
    // Log the tracking request for debugging
    @file_put_contents(__DIR__ . '/../uploads/tracking.log', 
        date('Y-m-d H:i:s') . " | Token: $token | IP: {$_SERVER['REMOTE_ADDR']} | UA: " . substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 60) . "\n",
        FILE_APPEND
    );
    
    // Get email details
    $stmt = $db->prepare("
        SELECT ce.id, ce.open_count, c.user_id, c.id as campaign_id
        FROM campaign_emails ce
        JOIN campaigns c ON c.id = ce.campaign_id
        WHERE ce.id = ? AND c.user_id = ?
        LIMIT 1
    ");
    $stmt->execute([$emailId, $userId]);
    $email = $stmt->fetch();
    
    if ($email) {
        // Log the open (increment open_count and set opened_at if not already set)
        $db->prepare("
            UPDATE campaign_emails 
            SET open_count = COALESCE(open_count, 0) + 1,
                opened_at = COALESCE(opened_at, NOW())
            WHERE id = ?
        ")->execute([$emailId]);
        
        @file_put_contents(__DIR__ . '/../uploads/tracking.log',
            date('Y-m-d H:i:s') . " | OPEN RECORDED | emailId=$emailId campaign={$email['campaign_id']} opens=" . ($email['open_count'] + 1) . "\n",
            FILE_APPEND
        );
        
        // Log open in a separate tracking table for analytics (optional but useful)
        @$db->exec("CREATE TABLE IF NOT EXISTS email_opens (
            id INT AUTO_INCREMENT PRIMARY KEY,
            email_id INT NOT NULL,
            campaign_id INT NOT NULL,
            opened_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            ip_address VARCHAR(45),
            user_agent VARCHAR(500),
            FOREIGN KEY (email_id) REFERENCES campaign_emails(id) ON DELETE CASCADE
        )");
        
        @$db->prepare("
            INSERT INTO email_opens (email_id, campaign_id, ip_address, user_agent)
            VALUES (?, ?, ?, ?)
        ")->execute([
            $emailId, 
            $email['campaign_id'],
            $_SERVER['REMOTE_ADDR'] ?? '',
            $_SERVER['HTTP_USER_AGENT'] ?? ''
        ]);
    }
} catch (Exception $e) {
    // Silently fail, don't expose errors
}

// Return 1x1 transparent pixel
header('Content-Type: image/gif');
header('Cache-Control: no-cache, no-store');
header('Pragma: no-cache');
echo base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');
exit;
