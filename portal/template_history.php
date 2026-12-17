<?php
$pageTitle = 'Template History';
require_once __DIR__ . '/templates/header.php';

$db = Database::connect();
$uid = $_SESSION['user_id'];
$id = (int)($_GET['id'] ?? 0);

if (!$id) { header('Location: email_templates.php'); exit; }

$stmt = $db->prepare("
    SELECT th.*, et.name as template_name
    FROM template_history th
    JOIN email_templates et ON et.id = th.template_id
    WHERE th.id = ? AND th.user_id = ?
");
$stmt->execute([$id, $uid]);
$version = $stmt->fetch();

if (!$version) { header('Location: email_templates.php'); exit; }
?>

<div class="page-header">
    <div>
        <h1>Version History</h1>
        <p>Template: <?= sanitize($version['template_name']) ?> — Saved <?= date('M j, Y g:i A', strtotime($version['created_at'])) ?></p>
    </div>
    <a href="email_templates.php?action=edit&id=<?= $version['template_id'] ?>" class="btn">
        <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M10.5 19.5L3 12m0 0l7.5-7.5M3 12h18"/></svg>
        Back to Template
    </a>
</div>

<div class="card">
    <div class="card-title">
        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M7.5 8.25h9m-9 3H12m-9.75 1.51c0 1.6 1.123 2.994 2.707 3.227 1.087.16 2.185.283 3.293.369V21l4.076-4.076a1.526 1.526 0 011.037-.443 48.282 48.282 0 005.68-.494c1.584-.233 2.707-1.626 2.707-3.228V6.741c0-1.602-1.123-2.995-2.707-3.228A48.394 48.394 0 0012 3c-2.392 0-4.744.175-7.043.513C3.373 3.746 2.25 5.14 2.25 6.741v6.018z"/></svg>
        Subject at this version
    </div>
    <p style="padding:10px 14px;background:var(--surface-sunken);border-radius:var(--radius-sm);font-family:'JetBrains Mono',monospace;font-size:13px;">
        <?= sanitize($version['subject']) ?>
    </p>
</div>

<div class="card">
    <div class="card-title">
        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M19.5 14.25v-2.625a3.375 3.375 0 00-3.375-3.375h-1.5A1.125 1.125 0 0113.5 7.125v-1.5a3.375 3.375 0 00-3.375-3.375H8.25m0 12.75h7.5m-7.5 3H12M10.5 2.25H5.625c-.621 0-1.125.504-1.125 1.125v17.25c0 .621.504 1.125 1.125 1.125h12.75c.621 0 1.125-.504 1.125-1.125V11.25a9 9 0 00-9-9z"/></svg>
        HTML Body at this version
    </div>
    <div class="template-preview">
        <?= $version['body_html'] ?>
    </div>
</div>

<div class="card">
    <div class="card-title">
        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M17.25 6.75L22.5 12l-5.25 5.25m-10.5 0L1.5 12l5.25-5.25m7.5-3l-4.5 16.5"/></svg>
        Raw HTML
    </div>
    <textarea readonly rows="20" style="cursor:default;"><?= htmlspecialchars($version['body_html']) ?></textarea>
</div>

<?php require_once __DIR__ . '/templates/footer.php'; ?>
