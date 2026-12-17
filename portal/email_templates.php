<?php
require_once __DIR__ . '/../includes/db.php';
requireLogin();

$db = Database::connect();
$uid = $_SESSION['user_id'];
$action = $_GET['action'] ?? 'list';
$editId = (int)($_GET['id'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $postAction = $_POST['action'] ?? '';

    if ($postAction === 'save') {
        $name     = trim($_POST['name'] ?? '');
        $subject  = trim($_POST['subject'] ?? '');
        $bodyHtml = $_POST['body_html'] ?? '';
        $id       = (int)($_POST['id'] ?? 0);

        if (!$name || !$subject || !$bodyHtml) {
            setFlash('error', 'All fields are required.');
            header('Location: email_templates.php?action=' . ($id ? "edit&id=$id" : 'new'));
            exit;
        }

        if ($id > 0) {
            $old = $db->prepare("SELECT subject, body_html FROM email_templates WHERE id = ? AND user_id = ?");
            $old->execute([$id, $uid]);
            $oldData = $old->fetch();
            if ($oldData) {
                $hist = $db->prepare("INSERT INTO template_history (template_id, user_id, subject, body_html) VALUES (?, ?, ?, ?)");
                $hist->execute([$id, $uid, $oldData['subject'], $oldData['body_html']]);
            }
            $stmt = $db->prepare("UPDATE email_templates SET name = ?, subject = ?, body_html = ? WHERE id = ? AND user_id = ?");
            $stmt->execute([$name, $subject, $bodyHtml, $id, $uid]);
            setFlash('success', 'Template updated. Previous version saved to history.');
        } else {
            $stmt = $db->prepare("INSERT INTO email_templates (user_id, name, subject, body_html) VALUES (?, ?, ?, ?)");
            $stmt->execute([$uid, $name, $subject, $bodyHtml]);
            setFlash('success', 'Template created.');
        }
        header('Location: email_templates.php');
        exit;
    }

    if ($postAction === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        $stmt = $db->prepare("DELETE FROM email_templates WHERE id = ? AND user_id = ?");
        $stmt->execute([$id, $uid]);
        setFlash('success', 'Template deleted.');
        header('Location: email_templates.php');
        exit;
    }
}

$pageTitle = 'Email Templates';
require_once __DIR__ . '/templates/header.php';

if (($action === 'edit') && $editId) {
    $stmt = $db->prepare("SELECT * FROM email_templates WHERE id = ? AND user_id = ?");
    $stmt->execute([$editId, $uid]);
    $template = $stmt->fetch();
    if (!$template) { header('Location: email_templates.php'); exit; }
    $histStmt = $db->prepare("SELECT id, subject, created_at FROM template_history WHERE template_id = ? ORDER BY created_at DESC LIMIT 10");
    $histStmt->execute([$editId]);
    $history = $histStmt->fetchAll();
}

$templates = $db->prepare("SELECT id, name, subject, created_at, updated_at FROM email_templates WHERE user_id = ? ORDER BY updated_at DESC");
$templates->execute([$uid]);
$allTemplates = $templates->fetchAll();
?>

<div class="page-header">
    <div>
        <h1>Email Templates</h1>
        <p>Create and manage reusable email templates</p>
    </div>
    <?php if ($action === 'list'): ?>
        <a href="email_templates.php?action=new" class="btn btn-primary">
            <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15"/></svg>
            New Template
        </a>
    <?php else: ?>
        <a href="email_templates.php" class="btn">
            <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M10.5 19.5L3 12m0 0l7.5-7.5M3 12h18"/></svg>
            Back to List
        </a>
    <?php endif; ?>
</div>

<?php if ($action === 'new' || $action === 'edit'): ?>

    <script src="<?= "https://cdn.tiny.cloud/1/" . TINYMCE_API_KEY . "/tinymce/6/tinymce.min.js" ?>" referrerpolicy="origin"></script>

    <div class="card">
        <div class="card-title">
            <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M16.862 4.487l1.687-1.688a1.875 1.875 0 112.652 2.652L10.582 16.07a4.5 4.5 0 01-1.897 1.13L6 18l.8-2.685a4.5 4.5 0 011.13-1.897l8.932-8.931z"/></svg>
            <?= $action === 'edit' ? 'Edit' : 'New' ?> Template
        </div>
        <form method="POST" id="templateForm">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="id" value="<?= $editId ?>">

            <div class="form-row">
                <div class="form-group">
                    <label>Template Name</label>
                    <input type="text" name="name" value="<?= sanitize($template['name'] ?? '') ?>" placeholder="e.g. Cold Outreach v1" required>
                </div>
                <div class="form-group">
                    <label>Subject Line</label>
                    <input type="text" name="subject" value="<?= sanitize($template['subject'] ?? '') ?>" placeholder="Email subject... use ${name} for personalization" required>
                </div>
            </div>

            <div class="form-group">
                <label>Email Body</label>
                <p class="help-text mb-8">Write like you would in Gmail — style your text using the toolbar. Use ${variable_name} for personalization from CSV columns.</p>
                <textarea name="body_html" id="emailEditor"><?= htmlspecialchars($template['body_html'] ?? '') ?></textarea>
            </div>

            <button type="submit" class="btn btn-primary" style="margin-top:16px;" onclick="saveEditor()">
                <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M17.593 3.322c1.1.128 1.907 1.077 1.907 2.185V21L12 17.25 4.5 21V5.507c0-1.108.806-2.057 1.907-2.185a48.507 48.507 0 0111.186 0z"/></svg>
                Save Template
            </button>
        </form>
    </div>

    <script>
    document.addEventListener('DOMContentLoaded', function() {
        tinymce.init({
            selector: '#emailEditor', height: 450, menubar: false, branding: false, promotion: false,
            statusbar: true, elementpath: false,
            plugins: 'lists link image table code preview fullscreen hr',
            toolbar: ['undo redo | blocks fontfamily fontsize | bold italic underline strikethrough',
                'forecolor backcolor | alignleft aligncenter alignright alignjustify | bullist numlist | lineheight | link image table hr | code preview fullscreen'].join(' | '),
            font_size_formats: '8px 9px 10px 11px 12px 13px 14px 15px 16px 18px 20px 22px 24px 28px 32px 36px 40px 48px',
            font_family_formats: 'Arial=arial,helvetica,sans-serif; Arial Black=arial black; Calibri=calibri; Comic Sans MS=comic sans ms; Courier New=courier new; Georgia=georgia; Helvetica=helvetica; Impact=impact; Lucida Sans=lucida sans unicode; Segoe UI=segoe ui; Tahoma=tahoma; Times New Roman=times new roman; Trebuchet MS=trebuchet ms; Verdana=verdana',
            line_height_formats: '1 1.1 1.2 1.3 1.4 1.5 1.6 1.8 2.0 2.5 3.0',
            block_formats: 'Paragraph=p; Heading 1=h1; Heading 2=h2; Heading 3=h3; Heading 4=h4; Preformatted=pre',
            content_style: 'body { font-family: Arial, Helvetica, sans-serif; font-size: 14px; line-height: 1.6; color: #333; padding: 16px; max-width: 600px; margin: 0 auto; background: #fff; } p { margin: 0 0 10px; } a { color: #1a73e8; }',
            init_instance_callback: function(editor) { editor.on('change', function() { editor.save(); }); }
        });
    });
    function saveEditor() { if (tinymce.activeEditor) tinymce.activeEditor.save(); }
    </script>

    <?php if ($action === 'edit' && !empty($history)): ?>
        <div class="card">
            <div class="card-title">
                <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6h4.5m4.5 0a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                Version History
            </div>
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Subject (at time of save)</th><th>Saved On</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($history as $h): ?>
                        <tr>
                            <td><?= sanitize($h['subject']) ?></td>
                            <td class="text-muted text-sm"><?= date('M j, Y g:i A', strtotime($h['created_at'])) ?></td>
                            <td><a href="template_history.php?id=<?= $h['id'] ?>" class="btn btn-sm">View</a></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php endif; ?>

<?php else: ?>

    <div class="card">
        <?php if (empty($allTemplates)): ?>
            <div class="empty-state">
                <div class="icon">
                    <svg xmlns="http://www.w3.org/2000/svg" width="40" height="40" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.2" style="color:var(--text-tertiary)"><path stroke-linecap="round" stroke-linejoin="round" d="M19.5 14.25v-2.625a3.375 3.375 0 00-3.375-3.375h-1.5A1.125 1.125 0 0113.5 7.125v-1.5a3.375 3.375 0 00-3.375-3.375H8.25m0 12.75h7.5m-7.5 3H12M10.5 2.25H5.625c-.621 0-1.125.504-1.125 1.125v17.25c0 .621.504 1.125 1.125 1.125h12.75c.621 0 1.125-.504 1.125-1.125V11.25a9 9 0 00-9-9z"/></svg>
                </div>
                <p>No templates yet. Create your first one.</p>
                <a href="email_templates.php?action=new" class="btn btn-primary btn-sm">Create Template</a>
            </div>
        <?php else: ?>
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Name</th><th>Subject</th><th>Last Updated</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($allTemplates as $t): ?>
                        <tr>
                            <td style="font-weight:600;"><?= sanitize($t['name']) ?></td>
                            <td class="text-muted"><?= sanitize(substr($t['subject'], 0, 60)) ?></td>
                            <td class="text-muted text-sm"><?= date('M j, Y', strtotime($t['updated_at'])) ?></td>
                            <td>
                                <div class="btn-group">
                                    <a href="email_templates.php?action=edit&id=<?= $t['id'] ?>" class="btn btn-sm">Edit</a>
                                    <form method="POST" style="display:inline" onsubmit="return confirm('Delete this template?')">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="id" value="<?= $t['id'] ?>">
                                        <button type="submit" class="btn btn-danger btn-sm">Delete</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

<?php endif; ?>

<?php require_once __DIR__ . '/templates/footer.php'; ?>
