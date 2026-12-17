<?php
require_once __DIR__ . '/../includes/db.php';
requireLogin();

$db = Database::connect();
$uid = $_SESSION['user_id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'save_signature') {
        $signature = $_POST['signature'] ?? '';
        $stmt = $db->prepare("UPDATE users SET signature = ? WHERE id = ?");
        $stmt->execute([$signature, $uid]);
        setFlash('success', 'Signature saved. Use ${signature} in your templates to insert it.');
        header('Location: settings.php'); exit;
    }

    if ($action === 'update_profile') {
        $name = trim($_POST['name'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $timezone = trim($_POST['timezone'] ?? 'UTC');
        
        // Validate timezone
        $validTimezones = timezone_identifiers_list();
        if (!in_array($timezone, $validTimezones)) {
            $timezone = 'UTC';
        }
        
        if (!$name || !$email) { setFlash('error', 'Name and email are required.'); }
        elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) { setFlash('error', 'Invalid email address.'); }
        else {
            $check = $db->prepare("SELECT id FROM users WHERE email = ? AND id != ?");
            $check->execute([$email, $uid]);
            if ($check->fetch()) { setFlash('error', 'That email is already taken by another account.'); }
            else {
                $db->prepare("UPDATE users SET name = ?, email = ?, timezone = ? WHERE id = ?")->execute([$name, $email, $timezone, $uid]);
                setFlash('success', 'Profile updated.');
            }
        }
        header('Location: settings.php'); exit;
    }

    if ($action === 'change_password') {
        $current = $_POST['current_password'] ?? '';
        $newPass = $_POST['new_password'] ?? '';
        $confirm = $_POST['confirm_password'] ?? '';
        $stmt = $db->prepare("SELECT password FROM users WHERE id = ?");
        $stmt->execute([$uid]);
        $row = $stmt->fetch();
        if (!password_verify($current, $row['password'])) { 
            setFlash('error', 'Current password is incorrect.'); 
        } elseif (($strengthError = verifyPasswordStrength($newPass)) !== null) { 
            setFlash('error', $strengthError); 
        } elseif ($newPass !== $confirm) { 
            setFlash('error', 'New passwords do not match.'); 
        } else {
            $hash = securePasswordHash($newPass);
            $db->prepare("UPDATE users SET password = ? WHERE id = ?")->execute([$hash, $uid]);
            setFlash('success', 'Password changed.');
        }
        header('Location: settings.php'); exit;
    }
}

$pageTitle = 'Settings';
require_once __DIR__ . '/templates/header.php';

try {
    $stmt = $db->prepare("SELECT id, name, email, signature, timezone FROM users WHERE id = ?");
    $stmt->execute([$uid]);
    $userData = $stmt->fetch();
} catch (PDOException $e) {
    $stmt = $db->prepare("SELECT id, name, email FROM users WHERE id = ?");
    $stmt->execute([$uid]);
    $userData = $stmt->fetch();
    $userData['signature'] = '';
    $userData['timezone'] = 'UTC';
    try { $db->exec("ALTER TABLE users ADD COLUMN signature LONGTEXT DEFAULT NULL"); } catch (PDOException $ignore) {}
    try { $db->exec("ALTER TABLE users ADD COLUMN timezone VARCHAR(60) DEFAULT 'UTC'"); } catch (PDOException $ignore) {}
}

if (empty($userData['timezone'])) $userData['timezone'] = 'UTC';
?>

<script src="<?= "https://cdn.tiny.cloud/1/" . TINYMCE_API_KEY . "/tinymce/6/tinymce.min.js" ?>" referrerpolicy="origin"></script>

<div class="page-header">
    <div>
        <h1>Settings</h1>
        <p>Manage your profile, signature, and available tags</p>
    </div>
</div>

<!-- Available Tags Reference -->
<div class="card">
    <div class="card-title">
        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M9.568 3H5.25A2.25 2.25 0 003 5.25v4.318c0 .597.237 1.17.659 1.591l9.581 9.581c.699.699 1.78.872 2.607.33a18.095 18.095 0 005.223-5.223c.542-.827.369-1.908-.33-2.607L11.16 3.66A2.25 2.25 0 009.568 3z"/><path stroke-linecap="round" stroke-linejoin="round" d="M6 6h.008v.008H6V6z"/></svg>
        Available Template Tags
    </div>
    <p class="text-muted text-sm mb-12">Use these tags in your email templates or subject lines. They get replaced automatically when sending.</p>
    <div class="table-wrap">
        <table>
            <thead><tr><th>Tag</th><th>Source</th><th>Description</th></tr></thead>
            <tbody>
                <tr><td><code>${name}</code></td><td class="text-muted text-sm">CSV column</td><td class="text-sm">Recipient's full name from CSV "name" column</td></tr>
                <tr><td><code>${first_name}</code></td><td class="text-muted text-sm">CSV column</td><td class="text-sm">Recipient's first name</td></tr>
                <tr><td><code>${last_name}</code></td><td class="text-muted text-sm">CSV column</td><td class="text-sm">Recipient's last name</td></tr>
                <tr><td><code>${email}</code></td><td class="text-muted text-sm">CSV column</td><td class="text-sm">Recipient's email address</td></tr>
                <tr><td><code>${company}</code></td><td class="text-muted text-sm">CSV column</td><td class="text-sm">Recipient's company</td></tr>
                <tr><td><code>${signature}</code></td><td class="text-muted text-sm">Your settings</td><td class="text-sm">Your saved email signature (set below)</td></tr>
                <tr><td><code>${any_column}</code></td><td class="text-muted text-sm">CSV column</td><td class="text-sm">Any column header from your CSV file becomes a tag</td></tr>
            </tbody>
        </table>
    </div>
    <p class="help-text mt-8">
        <strong>CSV Example:</strong> If your CSV has columns <code>email,name,company,position</code> — then you can use <code>${name}</code>, <code>${company}</code>, <code>${position}</code> in your template.
    </p>
</div>

<!-- Email Signature -->
<div class="card">
    <div class="card-title">
        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M16.862 4.487l1.687-1.688a1.875 1.875 0 112.652 2.652L10.582 16.07a4.5 4.5 0 01-1.897 1.13L6 18l.8-2.685a4.5 4.5 0 011.13-1.897l8.932-8.931z"/></svg>
        Email Signature
    </div>
    <p class="text-muted text-sm mb-12">Design your signature here. Use <code>${signature}</code> tag in any template to insert it at the bottom of your emails.</p>
    <form method="POST" id="signatureForm">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="save_signature">
        <div class="form-group">
            <textarea name="signature" id="signatureEditor"><?= htmlspecialchars($userData['signature'] ?? '') ?></textarea>
        </div>
        <button type="submit" class="btn btn-primary" onclick="saveSignature()">Save Signature</button>
    </form>
</div>

<!-- Profile -->
<div class="card">
    <div class="card-title">
        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M15.75 6a3.75 3.75 0 11-7.5 0 3.75 3.75 0 017.5 0zM4.501 20.118a7.5 7.5 0 0114.998 0A17.933 17.933 0 0112 21.75c-2.676 0-5.216-.584-7.499-1.632z"/></svg>
        Profile
    </div>
    <form method="POST">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="update_profile">
        <div class="form-row">
            <div class="form-group"><label>Full Name</label><input type="text" name="name" value="<?= sanitize($userData['name']) ?>" required></div>
            <div class="form-group"><label>Email Address</label><input type="email" name="email" value="<?= sanitize($userData['email']) ?>" required></div>
        </div>
        <div class="form-group">
            <label>Timezone</label>
            <select name="timezone" style="width:100%;padding:9px 12px;border:1px solid #ddd;border-radius:4px;">
                <?php 
                $currentTz = $userData['timezone'] ?? 'UTC';
                $tzGroups = [];
                foreach (timezone_identifiers_list() as $tz) {
                    $parts = explode('/', $tz, 2);
                    $tzGroups[$parts[0]][] = $tz;
                }
                ksort($tzGroups);
                foreach ($tzGroups as $region => $zones):
                ?>
                    <optgroup label="<?= htmlspecialchars($region) ?>">
                        <?php foreach ($zones as $tz): 
                            $tzObj = new DateTimeZone($tz);
                            $offset = $tzObj->getOffset(new DateTime()) / 3600;
                            $offsetStr = sprintf('%+03d:%02d', floor($offset), abs($offset - floor($offset)) * 60);
                        ?>
                            <option value="<?= htmlspecialchars($tz) ?>" <?= $tz === $currentTz ? 'selected' : '' ?>>
                                <?= htmlspecialchars($tz) ?> (UTC<?= $offsetStr ?>)
                            </option>
                        <?php endforeach; ?>
                    </optgroup>
                <?php endforeach; ?>
            </select>
            <p style="font-size:12px;color:#888;margin:4px 0 0;">All scheduled sends and reports will use this timezone.</p>
        </div>
        <button type="submit" class="btn btn-primary btn-sm">Save Profile</button>
    </form>
</div>

<!-- Change Password -->
<div class="card">
    <div class="card-title">
        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M16.5 10.5V6.75a4.5 4.5 0 10-9 0v3.75m-.75 11.25h10.5a2.25 2.25 0 002.25-2.25v-6.75a2.25 2.25 0 00-2.25-2.25H6.75a2.25 2.25 0 00-2.25 2.25v6.75a2.25 2.25 0 002.25 2.25z"/></svg>
        Change Password
    </div>
    <form method="POST">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="change_password">
        <div class="form-group"><label>Current Password</label><input type="password" name="current_password" required></div>
        <div class="form-row">
            <div class="form-group">
                <label>New Password</label>
                <input type="password" id="new-password" name="new_password" placeholder="Min 12 characters" required oninput="checkStrength(this.value)">
                <div id="strength-meter-container" style="margin-top:8px; display:none;">
                    <div style="height:6px; background:rgba(128,128,128,0.2); border-radius:3px; overflow:hidden;">
                        <div id="strength-bar" style="height:100%; width:0%; background:#ef4444; transition:width 0.3s ease;"></div>
                    </div>
                    <div id="strength-text" style="font-size:12px; margin-top:4px; font-weight:600; color:#ef4444;">Weak</div>
                </div>
            </div>
            <div class="form-group"><label>Confirm New Password</label><input type="password" name="confirm_password" required></div>
        </div>
        <button type="submit" class="btn btn-primary btn-sm">Change Password</button>
    </form>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    tinymce.init({
        selector: '#signatureEditor', height: 250, menubar: false, branding: false, promotion: false, statusbar: false,
        plugins: 'lists link image table code',
        toolbar: 'undo redo | fontfamily fontsize | bold italic underline | forecolor | alignleft aligncenter | link image | code',
        font_size_formats: '10px 11px 12px 13px 14px 16px 18px 20px 24px',
        font_family_formats: 'Arial=arial,helvetica,sans-serif; Calibri=calibri; Georgia=georgia; Helvetica=helvetica; Segoe UI=segoe ui; Tahoma=tahoma; Times New Roman=times new roman; Trebuchet MS=trebuchet ms; Verdana=verdana',
        content_style: 'body { font-family: Arial, sans-serif; font-size: 13px; line-height: 1.5; color: #333; padding: 12px; background: #fff; }',
        init_instance_callback: function(editor) { editor.on('change', function() { editor.save(); }); }
    });
});
function saveSignature() { if (tinymce.get('signatureEditor')) tinymce.get('signatureEditor').save(); }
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

<?php require_once __DIR__ . '/templates/footer.php'; ?>
