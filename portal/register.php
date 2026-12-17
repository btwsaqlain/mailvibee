<?php
require_once __DIR__ . '/../includes/db.php';

if (isLoggedIn()) { header('Location: dashboard.php'); exit; }

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $name     = trim($_POST['name'] ?? '');
    $email    = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';
    $confirm  = $_POST['confirm'] ?? '';

    if (!$name || !$email || !$password) {
        $error = 'All fields are required.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Invalid email address.';
    } elseif (($strengthError = verifyPasswordStrength($password)) !== null) {
        $error = $strengthError;
    } elseif ($password !== $confirm) {
        $error = 'Passwords do not match.';
    } else {
        $db = Database::connect();
        $stmt = $db->prepare("SELECT id FROM users WHERE email = ?");
        $stmt->execute([$email]);

        if ($stmt->fetch()) {
            $error = 'An account with this email already exists.';
        } else {
            $hash = securePasswordHash($password);
            $token = bin2hex(random_bytes(32));
            
            $stmt = $db->prepare("INSERT INTO users (name, email, password, email_verified, verification_token) VALUES (?, ?, ?, 0, ?)");
            $stmt->execute([$name, $email, $hash, $token]);

            $baseUrl = defined('APP_URL') ? rtrim(APP_URL, '/') : '';
            if (!$baseUrl && isset($_SERVER['HTTP_HOST'])) {
                $proto = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
                $baseUrl = $proto . '://' . $_SERVER['HTTP_HOST'];
            }
            
            require_once __DIR__ . '/../includes/SMTPHelper.php';
            
            // 1. Send Verification Email to User
            $verifyLink = $baseUrl . "/portal/verify_email.php?token=" . $token;
            $userSubject = "Verify your MailVibee Account";
            $userBody = "Hello $name,\r\n\r\nWelcome to MailVibee! Please click the link below to verify your email address and activate your account:\r\n\r\n$verifyLink\r\n\r\nThanks,\r\nThe MailVibee Team";
            sendSystemEmail($email, $userSubject, $userBody);

            // 2. Send Notification to Admin
            $adminEmail = defined('ADMIN_EMAIL') ? ADMIN_EMAIL : 'admin@mailvibee.com';
            $adminSubject = "New User Registration: $name";
            $adminBody = "A new user has just registered on MailVibee.\r\n\r\nName: $name\r\nEmail: $email\r\nDate: " . date('Y-m-d H:i:s');
            sendSystemEmail($adminEmail, $adminSubject, $adminBody);

            header('Location: register.php?success=1');
            exit;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Create Account — MailVibee</title>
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
        <h1>Create your account</h1>
        <p class="subtitle">Start sending campaigns in under 5 minutes</p>

        <?php if ($error): ?>
            <div class="alert alert-error"><?= sanitize($error) ?></div>
        <?php endif; ?>

        <?php if (isset($_GET['success'])): ?>
            <div class="alert alert-success">
                <strong>Account created successfully!</strong><br><br>
                We've sent a verification link to your email address. Please check your inbox (and spam folder) and click the link to activate your account.
            </div>
            <div style="margin-top: 20px;">
                <a href="login.php" class="btn btn-primary btn-block">Go to Login</a>
            </div>
        <?php else: ?>
        <form method="POST">
            <?= csrfField() ?>
            <div class="form-group">
                <label>Full Name</label>
                <input type="text" name="name" value="<?= sanitize($name ?? '') ?>" placeholder="Jane Smith" required autofocus>
            </div>
            <div class="form-group">
                <label>Email Address</label>
                <input type="email" name="email" value="<?= sanitize($email ?? '') ?>" placeholder="you@company.com" required>
            </div>
            <div class="form-group">
                <label>Password</label>
                <input type="password" id="reg-password" name="password" placeholder="Min 12 characters" required oninput="checkStrength(this.value)">
                <div id="strength-meter-container" style="margin-top:8px; display:none;">
                    <div style="height:6px; background:rgba(128,128,128,0.2); border-radius:3px; overflow:hidden;">
                        <div id="strength-bar" style="height:100%; width:0%; background:#ef4444; transition:width 0.3s ease;"></div>
                    </div>
                    <div id="strength-text" style="font-size:12px; margin-top:4px; font-weight:600; color:#ef4444;">Weak</div>
                </div>
            </div>
            <div class="form-group">
                <label>Confirm Password</label>
                <input type="password" name="confirm" placeholder="Re-enter password" required>
            </div>
            <button type="submit" class="btn btn-primary btn-block">Create Account</button>
        </form>
        <?php endif; ?>

        <div class="auth-footer">
            Already have an account? <a href="login.php">Sign in</a>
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
