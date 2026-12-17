<?php
// File: portal/api_notifications.php
require_once __DIR__ . '/../includes/db.php';
if (empty($_SESSION['user_id'])) {
    http_response_code(401);
    exit;
}
header('Content-Type: application/json; charset=utf-8');
$db = Database::connect();
$uid = $_SESSION['user_id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $db->prepare("UPDATE notifications SET is_read = 1 WHERE user_id = ?")->execute([$uid]);
    echo json_encode(['status' => 'success']);
} else {
    // Get notifications
    $stmt = $db->prepare("SELECT * FROM notifications WHERE user_id = ? ORDER BY id DESC LIMIT 50");
    $stmt->execute([$uid]);
    $notifications = $stmt->fetchAll(PDO::FETCH_ASSOC);
    echo json_encode(['status' => 'success', 'data' => $notifications]);
}
