<?php
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/Logger.php';

Logger::init(Database::connect());

if (isLoggedIn()) { header('Location: dashboard.php'); exit; }

$message = '';
$messageType = 'success';
$resetLink = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $email = trim($_POST['email'] ?? '');

    if (!$email || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $message = 'Please enter a valid email address.';
        $messageType = 'error';
    } else {
        $db = Database::connect();
        
        // Find user
        $stmt = $db->prepare("SELECT id FROM users WHERE email = ?");
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        // Standard security practice: Always show a success message to prevent user enumeration
        $message = 'If this email is registered, a password reset link has been sent to it.';
        $messageType = 'success';

        if ($user) {
            // Generate secure token
            $token = bin2hex(random_bytes(32));
            $tokenHash = hash('sha256', $token);
            
            // Expiration in 15 minutes
            $expiresAt = date('Y-m-d H:i:s', time() + (15 * 60));

            // Clean up any old tokens for this email first
            $delStmt = $db->prepare("DELETE FROM password_resets WHERE email = ?");
            $delStmt->execute([$email]);

            // Save new token
            $insStmt = $db->prepare("INSERT INTO password_resets (email, token_hash, expires_at) VALUES (?, ?, ?)");
            $insStmt->execute([$email, $tokenHash, $expiresAt]);

            Logger::info("Password reset requested for $email");

            $baseUrl = defined('APP_URL') ? rtrim(APP_URL, '/') : '';
            if (!$baseUrl && isset($_SERVER['HTTP_HOST'])) {
                $proto = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
                $baseUrl = $proto . '://' . $_SERVER['HTTP_HOST'];
            }
            $resetLink = $baseUrl . "/portal/reset_password.php?token=" . $token;

            $subject = "Password Reset Request - MailVibee";
            $body = "Hello,\r\n\r\nYou recently requested to reset your password for your MailVibee account.\r\n";
            $body .= "Click the link below to reset it. This link is valid for 15 minutes.\r\n\r\n";
            $body .= $resetLink . "\r\n\r\n";
            $body .= "If you did not request a password reset, please ignore this email or contact support if you have questions.\r\n\r\nThanks,\r\nThe MailVibee Team";

            require_once __DIR__ . '/../includes/SMTPHelper.php';
            sendSystemEmail($email, $subject, $body);
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Forgot Password — MailVibee</title>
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
        <h1>Forgot Password</h1>
        <p class="subtitle">Enter your email to generate a secure reset link</p>

        <?php if ($message): ?>
            <div class="alert alert-<?= $messageType ?>"><?= sanitize($message) ?></div>
        <?php endif; ?>

        <form method="POST">
            <?= csrfField() ?>
            <div class="form-group">
                <label>Email Address</label>
                <input type="email" name="email" value="<?= sanitize($email ?? '') ?>" placeholder="you@company.com" required autofocus>
            </div>
            <button type="submit" class="btn btn-primary btn-block">Generate Reset Link</button>
        </form>

        <div class="auth-footer">
            Remember your password? <a href="login.php">Sign in</a>
        </div>
    </div>
</div>
</body>
</html>
