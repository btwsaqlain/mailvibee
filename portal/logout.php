<?php
require_once __DIR__ . '/../includes/db.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit;
}
verifyCsrf();
$_SESSION = [];
session_destroy();
header('Location: login.php');
exit;
