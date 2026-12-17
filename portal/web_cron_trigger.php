<?php
/**
 * Web Cron Trigger
 * Returns a list of campaign IDs that are currently running and need to be resumed.
 * This allows the client browser to ping send_worker.php directly, 
 * bypassing server loopback firewall restrictions (e.g. on Hostinger).
 */
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/worker_auth.php';

header('Content-Type: application/json');

requireWorkerPost();
try {
    $db = Database::connect();
    
    // Check only this account
    $stmt = $db->prepare("
        SELECT 
            c.id, 
            (SELECT COUNT(*) FROM campaign_emails WHERE campaign_id = c.id AND status = 'pending') as pending
        FROM campaigns c
        WHERE c.status = 'running' AND c.user_id = ?
    ");
    
    $stmt->execute([$_SESSION['user_id']]);
    $stalled = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $camp) {
        if ($camp['pending'] == 0) continue;
        
        $lockFile = __DIR__ . "/../uploads/campaign_{$camp['id']}.lock";
        $isStalled = false;
        
        if (file_exists($lockFile)) {
            $lockAge = time() - filemtime($lockFile);
            if ($lockAge > 120) {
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
    
    echo json_encode(['status' => 'ok', 'resume_ids' => $stalled]);
} catch (Exception $e) {
    echo json_encode(['status' => 'error', 'message' => 'Schedule unavailable']);
}
