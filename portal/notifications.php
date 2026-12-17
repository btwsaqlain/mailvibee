<?php
require_once __DIR__ . '/../includes/db.php';

requireLogin();

$db = Database::connect();
$uid = $_SESSION['user_id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $db->prepare('UPDATE notifications SET is_read = 1 WHERE user_id = ?')->execute([$uid]);
    header('Location: notifications.php', true, 303);
    exit;
}

// Fetch all notifications with pagination or limit
$stmt = $db->prepare("SELECT * FROM notifications WHERE user_id = ? ORDER BY id DESC LIMIT 100");
$stmt->execute([$uid]);
$allNotifications = $stmt->fetchAll(PDO::FETCH_ASSOC);

$pageTitle = 'Notifications';
?>
<?php include __DIR__ . '/templates/header.php'; ?>
<style>
        .notif-card {
            padding: 16px 20px;
            border-bottom: 1px solid var(--border);
            display: flex;
            flex-direction: column;
            gap: 4px;
            transition: background-color 0.2s ease;
        }
        .notif-card:hover {
            background-color: var(--surface-sunken);
        }
        .notif-card:last-child {
            border-bottom: none;
        }
        .notif-meta {
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .notif-type {
            color: var(--brand);
            font-size: 11px;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }
        .notif-date {
            color: var(--text-muted);
            font-size: 12px;
        }
        .notif-message {
            color: var(--text);
            font-size: 14px;
            line-height: 1.5;
            margin-top: 4px;
        }
    </style>
        <header class="page-header">
            <div>
                <h1>Alerts & Notifications</h1>
                <p class="text-muted">Stay updated on your campaign activity and system events</p>
            </div>
        <form method="post"><?= csrfField() ?><button class="btn">Mark all as read</button></form>
        </header>

        <div class="card" style="padding: 0;">
            <?php if (empty($allNotifications)): ?>
                <div style="padding: 60px 40px; text-align: center; color: var(--text-muted);">
                    <svg xmlns="http://www.w3.org/2000/svg" width="48" height="48" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5" style="opacity:0.3; margin-bottom:16px;">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M14.857 17.082a23.848 23.848 0 005.454-1.31A8.967 8.967 0 0118 9.75v-.7V9A6 6 0 006 9v.75a8.967 8.967 0 01-2.312 6.022c1.733.64 3.56 1.085 5.455 1.31m5.714 0a24.255 24.255 0 01-5.714 0m5.714 0a3 3 0 11-5.714 0" />
                    </svg>
                    <p style="font-size: 16px;">You don't have any notifications yet.</p>
                </div>
            <?php else: ?>
                <div style="display:flex; flex-direction:column;">
                    <?php foreach ($allNotifications as $n): ?>
                        <div class="notif-card" style="<?= !$n['is_read'] ? 'background-color: var(--surface-sunken); border-left: 3px solid var(--brand); padding-left: 17px;' : '' ?>">
                            <div class="notif-meta">
                                <span class="notif-type">
                                    <?= sanitize($n['type']) ?>
                                </span>
                                <span class="notif-date">
                                    <?= date('M j, Y, g:i A', strtotime($n['created_at'])) ?>
                                </span>
                            </div>
                            <div class="notif-message">
                                <?= sanitize($n['message']) ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    <?php include __DIR__ . '/templates/footer.php'; ?>
