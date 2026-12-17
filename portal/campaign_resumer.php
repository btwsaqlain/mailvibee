<?php
/**
 * Campaign Resumer - Safety Net for Stalled Campaigns
 * Works in BOTH browser AND cron (CLI) mode
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/worker_auth.php';

if (PHP_SAPI !== 'cli') { requireSiteAdmin(); requireWorkerPost(); }
// Update heartbeat
try {
    $_db = Database::connect();
    $_db->prepare("INSERT INTO cron_heartbeat (cron_type, last_run, last_success, status) VALUES ('campaign_resumer', NOW(), NOW(), 'ok') ON DUPLICATE KEY UPDATE last_run = NOW(), last_success = NOW(), status = 'ok'")->execute();
} catch (Exception $e) { /* ignore */ }
@file_put_contents(__DIR__ . '/send_worker.lock', time());

try {
    $db = Database::connect();
    
    // Only the locked worker can recover interrupted sends.
    // Find campaigns marked "running"
    $stmt = $db->query("
        SELECT 
            c.id, 
            c.user_id,
            c.sent_count,
            c.failed_count,
            (SELECT MAX(sent_at) FROM campaign_emails WHERE campaign_id = c.id) as last_sent,
            (SELECT COUNT(*) FROM campaign_email_steps ces JOIN campaign_emails ce ON ces.campaign_email_id = ce.id WHERE ce.campaign_id = c.id AND ces.status IN ('pending', 'retry') AND (ces.scheduled_at IS NULL OR ces.scheduled_at <= NOW())) as pending
        FROM campaigns c
        WHERE c.status = 'running'
    ");
    
    $stalled = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $camp) {
        if ($camp['pending'] == 0) continue;
        
        $lockFile = __DIR__ . "/../uploads/campaign_{$camp['id']}.lock";
        $isStalled = false;
        
        if (file_exists($lockFile)) {
            $lockAge = time() - filemtime($lockFile);
            if ($lockAge > 120) { // 2 minutes (was 10)
                $isStalled = true;
                @unlink($lockFile);
            }
        } else {
            $isStalled = true;
        }
        
        if ($isStalled) {
            $stalled[] = $camp['id'];
        }
    }
    
    $baseUrl = rtrim(APP_URL, '/');
    $output = "Base URL: $baseUrl\n";
    $isCli = (php_sapi_name() === 'cli');
    
    foreach ($stalled as $campaignId) {
        if ($isCli) {
            // Bypass cURL completely when running via CLI
            $phpBinary = defined('PHP_BINARY') && PHP_BINARY ? PHP_BINARY : 'php';
            $script = __DIR__ . '/send_worker.php';
            $cmd = escapeshellarg($phpBinary) . " " . escapeshellarg($script) . " --campaign_id=" . escapeshellarg($campaignId) . " --resume=1 > /dev/null 2>&1 &";
            exec($cmd);
            $output .= "Restarted campaign $campaignId via CLI async\n";
        } else {
            // Fallback for web cron HTTP requests
            $url = $baseUrl . '/portal/send_worker.php?campaign_id=' . $campaignId . '&resume=1';
            
            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_TIMEOUT_MS, 1500);
            curl_setopt($ch, CURLOPT_NOSIGNAL, 1);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
            curl_setopt($ch, CURLOPT_HTTPHEADER, workerHeaders($campaignId));
            curl_setopt($ch, CURLOPT_POST, true);
            curl_exec($ch);
            curl_close($ch);
            
            $output .= "Restarted campaign $campaignId via cURL\n";
        }
    }
    
    if (empty($stalled)) {
        $output .= "OK - No stalled campaigns\n";
    }
    
    echo $output;
    
    // Also log to file for cron debugging
    @file_put_contents(__DIR__ . '/../uploads/cron_resumer.log', 
        '[' . date('Y-m-d H:i:s') . '] ' . $output . "\n", 
        FILE_APPEND
    );
    
} catch (Exception $e) {
    echo "Error: " . $e->getMessage() . "\n";
    @file_put_contents(__DIR__ . '/../uploads/cron_resumer.log', 
        '[' . date('Y-m-d H:i:s') . '] ERROR: ' . $e->getMessage() . "\n", 
        FILE_APPEND
    );
}
