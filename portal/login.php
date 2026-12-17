<?php
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/Logger.php';

Logger::init(Database::connect());

if (isLoggedIn()) { header('Location: dashboard.php'); exit; }

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $email    = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';

    if (!$email || !$password) {
        $error = 'Email and password are required.';
    } else {
        $db = Database::connect();
        $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
        
        // 1. Check if blocked due to 5+ failed attempts in the last 15 minutes
        $lockStmt = $db->prepare("
            SELECT COUNT(*) 
            FROM login_attempts 
            WHERE email = ? AND ip_address = ? AND is_failed = 1 AND attempted_at > DATE_SUB(NOW(), INTERVAL 15 MINUTE)
        ");
        $lockStmt->execute([$email, $ip]);
        $failedAttempts = (int)$lockStmt->fetchColumn();

        if ($failedAttempts >= 5) {
            Logger::warn("Rate Limit Lockout: $email from IP $ip blocked due to too many failed attempts.");
            $error = 'Too many failed login attempts. This account is locked for 15 minutes.';
        } else {
            // 2. Apply progressive delay (1s -> 5s -> 15s)
            if ($failedAttempts === 1) {
                sleep(1);
            } elseif ($failedAttempts === 2) {
                sleep(5);
            } elseif ($failedAttempts >= 3) {
                sleep(15);
            }

            // 3. Find user
            $stmt = $db->prepare("SELECT id, password, email_verified FROM users WHERE email = ?");
            $stmt->execute([$email]);
            $user = $stmt->fetch();

            if ($user && password_verify($password, $user['password'])) {
                if ($user['email_verified'] == 0) {
                    $error = 'Please verify your email address before logging in. Check your inbox.';
                } else {
                    // Update rehash if password hash settings changed
                    if (defined('PASSWORD_ARGON2ID') && password_needs_rehash($user['password'], PASSWORD_ARGON2ID)) {
                        $newHash = securePasswordHash($password);
                        $db->prepare("UPDATE users SET password = ? WHERE id = ?")->execute([$newHash, $user['id']]);
                    }

                    // Delete failed attempts for this Email + IP on success
                    $delStmt = $db->prepare("DELETE FROM login_attempts WHERE email = ? AND ip_address = ?");
                    $delStmt->execute([$email, $ip]);

                    session_regenerate_id(true);
                    $_SESSION['user_id'] = $user['id'];
                    header('Location: dashboard.php');
                    exit;
                }
            } else {
                // Log failed attempt
                $logAttempt = $db->prepare("INSERT INTO login_attempts (email, ip_address, is_failed) VALUES (?, ?, 1)");
                $logAttempt->execute([$email, $ip]);

                Logger::warn("Failed login attempt for $email from IP $ip");
                $error = 'Invalid email or password.';
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sign In — MailVibee</title>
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
        <h1>Welcome back</h1>
        <p class="subtitle">Sign in to your campaign dashboard</p>

        <?php if ($error): ?>
            <div class="alert alert-error"><?= sanitize($error) ?></div>
        <?php endif; ?>

        <form method="POST">
            <?= csrfField() ?>
            <div class="form-group">
                <label for="login-email">Email address</label>
                <input type="email" id="login-email" autocomplete="username" name="email" value="<?= sanitize($email ?? '') ?>" placeholder="you@company.com" required autofocus>
            </div>
            <div class="form-group">
                <label for="login-password">Password</label>
                <input type="password" id="login-password" autocomplete="current-password" name="password" placeholder="Your password" required>
            </div>
            <button type="submit" class="btn btn-primary btn-block">Sign In</button>
        </form>

        <div class="auth-footer" style="display: flex; flex-direction: column; gap: 8px; align-items: center; margin-top: 16px;">
            <div>Don't have an account? <a href="register.php">Create one free</a></div>
            <div><a href="forgot_password.php" style="font-size: 13px; color: var(--text-muted, #888); text-decoration: underline;">Forgot your password?</a></div>
        </div>
    </div>
</div>
</body>
</html>
