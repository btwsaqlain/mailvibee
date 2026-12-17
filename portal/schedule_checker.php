<?php
/**
 * Scheduled Send Checker
 * Run every 5 min via cron, OR triggered manually
 * 
 * Picks up campaigns whose scheduled_send_time (stored in UTC) has passed,
 * and triggers send_worker.php for them.
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/worker_auth.php';

if (PHP_SAPI !== 'cli') requireWorkerPost();
// Update heartbeat
try {
    $_db = Database::connect();
    $_db->prepare("INSERT INTO cron_heartbeat (cron_type, last_run, last_success, status) 
                   VALUES ('schedule_checker', NOW(), NOW(), 'ok') 
                   ON DUPLICATE KEY UPDATE last_run = NOW(), last_success = NOW(), status = 'ok'")->execute();
} catch (Exception $e) { /* ignore */ }

try {
    $db = Database::connect();

    // IMPORTANT: scheduled_send_time stored as UTC. Compare against UTC_TIMESTAMP()
    $stmt = $db->prepare("
        SELECT id, user_id, name, scheduled_send_time 
        FROM campaigns 
        WHERE status = 'draft'
        AND scheduled_send_time IS NOT NULL
        AND scheduled_send_time <= UTC_TIMESTAMP()
        AND (? = 0 OR user_id = ?)
        LIMIT 10
    ");
    $scope = PHP_SAPI === 'cli' ? 0 : (int)$_SESSION['user_id'];
    $stmt->execute([$scope, $scope]);
    $campaigns = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $baseUrl = defined('APP_URL') ? rtrim(APP_URL, '/') : '';


    $isCli = (php_sapi_name() === 'cli');
    $triggered = 0;
    foreach ($campaigns as $camp) {
        if ($isCli) {
            // Bypass cURL completely when running via CLI
            $phpBinary = defined('PHP_BINARY') && PHP_BINARY ? PHP_BINARY : 'php';
            $script = __DIR__ . '/send_worker.php';
            $cmd = escapeshellarg($phpBinary) . " " . escapeshellarg($script) . " --campaign_id=" . escapeshellarg($camp['id']) . " --resume=1 > /dev/null 2>&1 &";
            exec($cmd);
            echo "Started campaign {$camp['id']} via CLI async\n";
            $triggered++;
        } else {
            if (!$baseUrl) {
                echo "ERROR: APP_URL not set in config.php\n";
                break;
            }
            
            $url = $baseUrl . '/portal/send_worker.php?campaign_id=' . $camp['id'] . '&resume=1';
            
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_HTTPHEADER => workerHeaders($camp['id']),
                CURLOPT_POST => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 3,
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_NOSIGNAL       => 1,
                CURLOPT_FOLLOWLOCATION => false,
            ]);
            curl_exec($ch);
            curl_close($ch);
            
            echo "Started campaign {$camp['id']} via cURL\n";
            $triggered++;
        }
    }

    if ($triggered === 0) {
        echo "OK - No scheduled campaigns ready\n";
    } else {
        echo "OK - Triggered $triggered scheduled campaign(s)\n";
    }

    // Log
    @file_put_contents(__DIR__ . '/../uploads/cron_scheduler.log', 
        '[' . date('Y-m-d H:i:s') . '] Triggered: ' . $triggered . "\n", 
        FILE_APPEND
    );

} catch (Exception $e) {
    echo "Error: " . $e->getMessage() . "\n";
}
