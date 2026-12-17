<?php
// Handle POST before any output
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/BackupManager.php';
requireSiteAdmin();

$db = Database::connect();
$uid = $_SESSION['user_id'];
$action = $_GET['action'] ?? 'list';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $postAction = $_POST['action'] ?? '';

    if ($postAction === 'create') {
        try {
            $bm = new BackupManager($db, $uid);
            $bm->runBackup('manual');
            setFlash('success', 'Backup created successfully.');
        } catch (Exception $e) {
            setFlash('error', 'Backup failed: ' . $e->getMessage());
        }
        header('Location: backups.php');
        exit;
    }

    if ($postAction === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        $stmt = $db->prepare("SELECT * FROM backups WHERE id = ? AND user_id = ?");
        $stmt->execute([$id, $uid]);
        $backup = $stmt->fetch();
        if ($backup) {
            if (file_exists($backup['file_path'])) unlink($backup['file_path']);
            $db->prepare("DELETE FROM backups WHERE id = ?")->execute([$id]);
            setFlash('success', 'Backup deleted.');
        }
        header('Location: backups.php');
        exit;
    }
}

// Download action (GET)
if ($action === 'download' && isset($_GET['id'])) {
    $id = (int)$_GET['id'];
    $stmt = $db->prepare("SELECT * FROM backups WHERE id = ? AND user_id = ?");
    $stmt->execute([$id, $uid]);
    $backup = $stmt->fetch();
    
    if ($backup && file_exists($backup['file_path'])) {
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . basename($backup['file_path']) . '"');
        header('Content-Length: ' . filesize($backup['file_path']));
        readfile($backup['file_path']);
        exit;
    } else {
        setFlash('error', 'Backup file not found.');
        header('Location: backups.php');
        exit;
    }
}

$pageTitle = 'Backups';
require_once __DIR__ . '/templates/header.php';

// Fetch backups
$stmt = $db->prepare("SELECT * FROM backups WHERE user_id = ? ORDER BY created_at DESC");
$stmt->execute([$uid]);
$backups = $stmt->fetchAll();

function formatBytes($bytes, $precision = 2) { 
    $units = ['B', 'KB', 'MB', 'GB', 'TB']; 
    $bytes = max($bytes, 0); 
    $pow = floor(($bytes ? log($bytes) : 0) / log(1024)); 
    $pow = min($pow, count($units) - 1); 
    $bytes /= pow(1024, $pow);
    return round($bytes, $precision) . ' ' . $units[$pow]; 
} 
?>

<div class="page-header">
    <div>
        <h1>Backups</h1>
        <p>Site-wide archives include every account and uploaded file. Store downloads securely.</p>
    </div>
    <form method="POST" style="margin:0;">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="create">
        <button type="submit" class="btn btn-primary" onclick="this.innerHTML='Creating...'; this.style.pointerEvents='none';">
            <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M8 7H5a2 2 0 00-2 2v9a2 2 0 002 2h14a2 2 0 002-2V9a2 2 0 00-2-2h-3m-1 4l-3 3m0 0l-3-3m3 3V4" /></svg>
            Run Manual Backup
        </button>
    </form>
</div>

<div class="card">
    <div class="card-title">
        Backup History
    </div>
    
    <?php if (empty($backups)): ?>
        <div class="empty-state">
            <p>No backups found. Click "Run Manual Backup" to generate one.</p>
        </div>
    <?php else: ?>
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>Type</th>
                        <th>Status</th>
                        <th>Size</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($backups as $b): ?>
                    <tr>
                        <td style="font-weight:600;"><?= date('M j, Y g:i A', strtotime($b['created_at'])) ?></td>
                        <td><span class="badge badge-accent"><?= ucfirst(sanitize($b['type'])) ?></span></td>
                        <td>
                            <?php if ($b['status'] === 'completed'): ?>
                                <span class="badge badge-green">Completed</span>
                            <?php else: ?>
                                <span class="badge badge-muted"><?= ucfirst(sanitize($b['status'])) ?></span>
                            <?php endif; ?>
                        </td>
                        <td><span class="mono"><?= formatBytes($b['size_bytes']) ?></span></td>
                        <td>
                            <div class="btn-group">
                                <a href="backups.php?action=download&id=<?= $b['id'] ?>" class="btn btn-sm">Download ZIP</a>
                                <form method="POST" style="display:inline" onsubmit="return confirm('Delete this backup permanently?')">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="id" value="<?= $b['id'] ?>">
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

<div class="alert alert-info mt-16" style="margin-top:16px;">
    <strong>Note:</strong> To restore a backup, download the ZIP file, extract it, and import the SQL files into your database using phpMyAdmin or the MySQL command line. Also copy the contents of the <code>uploads</code> folder to your server's <code>uploads</code> directory.
</div>

<?php require_once __DIR__ . '/templates/footer.php'; ?>
