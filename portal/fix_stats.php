<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db.php';

try {
    $db = Database::connect();
    $db->exec("UPDATE campaigns c SET sent_count = (SELECT COUNT(*) FROM campaign_emails ce WHERE ce.campaign_id = c.id AND ce.status IN ('sent', 'sending', 'retry', 'pending')), failed_count = (SELECT COUNT(*) FROM campaign_emails ce WHERE ce.campaign_id = c.id AND ce.status = 'failed')");
    echo "<h1>Success!</h1><p>Campaign stats successfully recalculated! You can close this tab and return to your dashboard.</p>";
} catch (Exception $e) {
    echo "<h1>Error</h1><p>" . htmlspecialchars($e->getMessage()) . "</p>";
}

// Auto delete
@unlink(__FILE__);
?>
