<?php
/**
 * MailPilot — Campaign Status API
 * Returns live campaign stats as JSON for the progress poller.
 */
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/worker_auth.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

if (empty($_SESSION['user_id'])) {
    jsonResponse(['error' => 'Not authenticated'], 401);
}

$uid = $_SESSION['user_id'];
$campaignId = (int)($_GET['id'] ?? 0);

if (!$campaignId) {
    jsonResponse(['error' => 'Missing id'], 400);
}

$db = Database::connect();

$stmt = $db->prepare("SELECT status, total_count, sent_count, failed_count, track_opens FROM campaigns WHERE id = ? AND user_id = ?");
$stmt->execute([$campaignId, $uid]);
$campaign = $stmt->fetch();

if (!$campaign) {
    jsonResponse(['error' => 'Not found'], 404);
}

$pending = $campaign['total_count'] - $campaign['sent_count'] - $campaign['failed_count'];

// Add pending followups
$stmtSteps = $db->prepare("SELECT COUNT(*) FROM campaign_email_steps ces JOIN campaign_emails ce ON ces.campaign_email_id = ce.id WHERE ce.campaign_id = ? AND ces.status IN ('pending', 'retry')");
$stmtSteps->execute([$campaignId]);
$pendingFollowups = (int)$stmtSteps->fetchColumn();

// If pending is 0 but there are followups queued, make sure to reflect that
if ($pendingFollowups > 0) {
    $pending += $pendingFollowups;
}
// Check if worker is alive
$lockFile = __DIR__ . "/../uploads/campaign_{$campaignId}.lock";
$workerAlive = false;
if (file_exists($lockFile)) {
    $lockTime = (int)file_get_contents($lockFile);
    $workerAlive = (time() - $lockTime < 300);
}

// If worker dead and pending emails exist — AUTO-RESUME the campaign
$autoResumed = false;
if ($campaign['status'] === 'running' && !$workerAlive && $pending > 0) {
    $baseUrl = defined('APP_URL') ? rtrim(APP_URL, '/') : '';

    if ($baseUrl) {

        @unlink($lockFile);
        $url = $baseUrl . '/portal/send_worker.php?campaign_id=' . $campaignId . '&resume=1';
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_HTTPHEADER => workerHeaders($campaignId),
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 3,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_NOSIGNAL => 1,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        curl_exec($ch);
        curl_close($ch);
        $autoResumed = true;
    }
}

// Get open count if tracking
$openedCount = 0;
if ($campaign['track_opens']) {
    $openStmt = $db->prepare("SELECT COUNT(*) FROM campaign_emails WHERE campaign_id = ? AND open_count > 0");
    $openStmt->execute([$campaignId]);
    $openedCount = (int)$openStmt->fetchColumn();
}

$bouncedCountStmt = $db->prepare("SELECT COUNT(*) FROM campaign_emails WHERE campaign_id = ? AND bounce_type IS NOT NULL AND status = 'failed'");
$bouncedCountStmt->execute([$campaignId]);
$bouncedCount = (int)$bouncedCountStmt->fetchColumn();

jsonResponse([
    'status'       => $campaign['status'],
    'total_count'  => (int)$campaign['total_count'],
    'sent_count'   => (int)$campaign['sent_count'],
    'failed_count' => (int)$campaign['failed_count'],
    'bounced_count'=> $bouncedCount,
    'pending'      => $pending,
    'opened_count' => $openedCount,
    'worker_alive' => $workerAlive,
    'auto_resumed' => $autoResumed,
]);
