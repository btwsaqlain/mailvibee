<?php
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/Logger.php';

Logger::init(Database::connect());

if (isLoggedIn()) {
    header('Location: dashboard.php');
    exit;
}

$token = $_GET['token'] ?? '';
$error = '';
$success = false;

if ($token) {
    $db = Database::connect();
    $stmt = $db->prepare("SELECT id, name, email FROM users WHERE verification_token = ? AND email_verified = 0");
    $stmt->execute([$token]);
    $user = $stmt->fetch();

    if ($user) {
        // Mark as verified and clear token
        $updateStmt = $db->prepare("UPDATE users SET email_verified = 1, verification_token = NULL WHERE id = ?");
        $updateStmt->execute([$user['id']]);

        // Auto-login
        session_regenerate_id(true);
        $_SESSION['user_id'] = $user['id'];
        
        Logger::info("Email verified for user {$user['email']}");
        $success = true;
    } else {
        $error = 'Invalid or expired verification link. Your email may have already been verified.';
    }
} else {
    $error = 'No verification token provided.';
}

if ($success) {
    setFlash('success', 'Your email has been verified! Welcome to MailVibee.');
    header('Location: dashboard.php');
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Verify Email — MailVibee</title>
    <link rel="stylesheet" href="/assets/css/app.css">
</head>
<body>
<div class="auth-wrapper">
    <div class="auth-card">
        <div class="logo">
            <div class="logo-icon">
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M21.75 6.75v10.5a2.25 2.25 0 01-2.25 2.25h-15a2.25 2.25 0 01-2.25-2.25V6.75m19.5 0A2.25 2.25 0 0019.5 4.5h-15a2.25 2.25 0 00-2.25 2.25m19.5 0l-9.75 6.093L2.25 6.75"/></svg>
            </div>
            <span>MailVibee</span>
        </div>
        <h1>Email Verification</h1>

        <?php if ($error): ?>
            <div class="alert alert-error" style="margin-top:20px;"><?= sanitize($error) ?></div>
            <div style="margin-top: 20px;">
                <a href="login.php" class="btn btn-primary btn-block">Return to Login</a>
            </div>
        <?php endif; ?>

    </div>
</div>
</body>
</html>
