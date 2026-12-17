<?php
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/Logger.php';

Logger::init(Database::connect());

if (isLoggedIn()) { header('Location: dashboard.php'); exit; }

$error = '';
$success = '';
$token = $_GET['token'] ?? $_POST['token'] ?? '';

if (!$token) {
    header('Location: login.php');
    exit;
}

$db = Database::connect();
$tokenHash = hash('sha256', $token);

// Validate token
$stmt = $db->prepare("
    SELECT email 
    FROM password_resets 
    WHERE token_hash = ? AND expires_at > NOW()
");
$stmt->execute([$tokenHash]);
$resetReq = $stmt->fetch();

if (!$resetReq) {
    $error = 'This password reset link is invalid or has expired (links expire in 15 minutes).';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $resetReq) {
    verifyCsrf();
    $password = $_POST['password'] ?? '';
    $confirm  = $_POST['confirm'] ?? '';

    if (!$password) {
        $error = 'Password is required.';
    } elseif (($strengthError = verifyPasswordStrength($password)) !== null) {
        $error = $strengthError;
    } elseif ($password !== $confirm) {
        $error = 'Passwords do not match.';
    } else {
        $email = $resetReq['email'];
        $hash = securePasswordHash($password);

        // Update password
        $updStmt = $db->prepare("UPDATE users SET password = ? WHERE email = ?");
        $updStmt->execute([$hash, $email]);

        // Clean up reset token
        $delStmt = $db->prepare("DELETE FROM password_resets WHERE email = ?");
        $delStmt->execute([$email]);

        // Delete any failed login attempts to unblock user
        $delAttempts = $db->prepare("DELETE FROM login_attempts WHERE email = ?");
        $delAttempts->execute([$email]);

        Logger::info("Password reset successfully for $email");

        setFlash('success', 'Your password has been reset! Please sign in with your new password.');
        header('Location: login.php');
        exit;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reset Password — MailVibee</title>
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
        <h1>Reset Password</h1>
        <p class="subtitle">Set your new password below</p>

        <?php if ($error): ?>
            <div class="alert alert-error"><?= sanitize($error) ?></div>
        <?php endif; ?>

        <?php if ($resetReq && !$success): ?>
            <form method="POST">
                <?= csrfField() ?>
                <input type="hidden" name="token" value="<?= sanitize($token) ?>">
                
                <div class="form-group">
                    <label>New Password</label>
                    <input type="password" id="reset-password" name="password" placeholder="Min 12 characters" required autofocus oninput="checkStrength(this.value)">
                    <div id="strength-meter-container" style="margin-top:8px; display:none;">
                        <div style="height:6px; background:rgba(128,128,128,0.2); border-radius:3px; overflow:hidden;">
                            <div id="strength-bar" style="height:100%; width:0%; background:#ef4444; transition:width 0.3s ease;"></div>
                        </div>
                        <div id="strength-text" style="font-size:12px; margin-top:4px; font-weight:600; color:#ef4444;">Weak</div>
                    </div>
                </div>
                
                <div class="form-group">
                    <label>Confirm Password</label>
                    <input type="password" name="confirm" placeholder="Confirm new password" required>
                </div>
                
                <button type="submit" class="btn btn-primary btn-block">Reset Password</button>
            </form>
        <?php endif; ?>

        <div class="auth-footer">
            <a href="login.php">Back to Sign In</a>
        </div>
    </div>
</div>

<script>
function checkStrength(password) {
    var meter = document.getElementById('strength-meter-container');
    var bar = document.getElementById('strength-bar');
    var text = document.getElementById('strength-text');
    
    if (password.length === 0) {
        meter.style.display = 'none';
        return;
    }
    
    meter.style.display = 'block';
    
    var score = 0;
    if (password.length >= 12) score++;
    if (/[A-Z]/.test(password)) score++;
    if (/[a-z]/.test(password)) score++;
    if (/[0-9]/.test(password)) score++;
    if (/[^A-Za-z0-9]/.test(password)) score++;
    
    var pct = (score / 5) * 100;
    bar.style.width = pct + '%';
    
    if (score <= 2) {
        bar.style.background = '#ef4444';
        text.textContent = 'Weak (Must be 12+ chars with mixed case/number/symbol)';
        text.style.color = '#ef4444';
    } else if (score <= 4) {
        bar.style.background = '#f59e0b';
        text.textContent = 'Medium (Try adding more variety)';
        text.style.color = '#f59e0b';
    } else {
        bar.style.background = '#10b981';
        text.textContent = 'Strong ✓';
        text.style.color = '#10b981';
    }
}
</script>
</body>
</html>
