<?php
// File: portal/admin.php
$pageTitle = 'Admin Dashboard';
require_once __DIR__ . '/../includes/db.php';
requireSiteAdmin();
require_once __DIR__ . '/templates/header.php';

$db = Database::connect();
$uid = $_SESSION['user_id'];

// 1. Queue Size
$stmt = $db->query("SELECT COUNT(*) FROM campaign_email_steps WHERE status IN ('pending', 'retry')");
$queueSize = $stmt->fetchColumn();

// 2. Failed Sends (Today)
$stmt = $db->query("SELECT COUNT(*) FROM campaign_email_steps WHERE status = 'failed' AND DATE(scheduled_at) = CURDATE()");
$failedSends = $stmt->fetchColumn();

// 3. SMTP Health
$stmt = $db->query("SELECT COUNT(*) FROM smtp_accounts WHERE is_active = 0");
$failedSmtps = $stmt->fetchColumn();

// 4. Worker Health
function checkWorker($name) {
    $lockFile = __DIR__ . '/' . $name . '.lock';
    if (!file_exists($lockFile)) return false;
    $time = (int)file_get_contents($lockFile);
    return (time() - $time) < 300; // Alive if updated in last 5 minutes
}
$sendWorkerAlive = checkWorker('send_worker');
$replyWorkerAlive = checkWorker('reply_worker');
$bounceWorkerAlive = checkWorker('bounce_worker');

// 5. Recent Failed Logins
$stmt = $db->query("SELECT email, ip_address, attempted_at FROM login_attempts WHERE is_failed = 1 ORDER BY attempted_at DESC LIMIT 5");
$failedLogins = $stmt->fetchAll();

?>

<div class="page-header">
    <div>
        <h1>Admin Monitoring</h1>
        <p>System health and active background workers</p>
    </div>
</div>

<div class="stats-grid" style="grid-template-columns: repeat(4, 1fr);">
    <div class="stat-card">
        <div class="stat-value" style="color:var(--brand)"><?= $queueSize ?></div>
        <div class="stat-label">Queue Size (Pending)</div>
    </div>
    <div class="stat-card">
        <div class="stat-value" style="color:var(--error)"><?= $failedSends ?></div>
        <div class="stat-label">Failed Sends Today</div>
    </div>
    <div class="stat-card">
        <div class="stat-value" style="<?= $failedSmtps > 0 ? 'color:var(--error)' : 'color:var(--success)' ?>"><?= $failedSmtps ?></div>
        <div class="stat-label">Disconnected SMTPs</div>
    </div>
    <div class="stat-card">
        <div class="stat-value" style="color:var(--success)">
            <?= ($sendWorkerAlive ? 1 : 0) + ($replyWorkerAlive ? 1 : 0) + ($bounceWorkerAlive ? 1 : 0) ?>/3
        </div>
        <div class="stat-label">Active Workers</div>
    </div>
</div>

<div class="form-row" style="margin-top:24px;">
    <!-- Worker Status -->
    <div class="card" style="flex:1;">
        <div class="card-title">Background Workers</div>
        <div style="display:flex;flex-direction:column;gap:12px;margin-top:16px;">
            <div style="display:flex;justify-content:space-between;align-items:center;padding:12px;background:var(--surface-sunken);border:1px solid var(--border);border-radius:var(--radius-sm);">
                <div>
                    <strong>Send Worker</strong>
                    <div style="font-size:12px;color:var(--text-muted);">Processes campaign emails</div>
                </div>
                <?= $sendWorkerAlive ? '<span class="badge badge-green">Running</span>' : '<span class="badge badge-red">Offline</span>' ?>
            </div>
            <div style="display:flex;justify-content:space-between;align-items:center;padding:12px;background:var(--surface-sunken);border:1px solid var(--border);border-radius:var(--radius-sm);">
                <div>
                    <strong>Reply Worker</strong>
                    <div style="font-size:12px;color:var(--text-muted);">Checks IMAP for replies</div>
                </div>
                <div style="display:flex; align-items:center; gap:12px;">
                    <?= $replyWorkerAlive ? '<span class="badge badge-green">Running</span>' : '<span class="badge badge-red">Offline</span>' ?>
                    <?php if (!$replyWorkerAlive): ?>
                        <button class="btn btn-sm" onclick="runWorker('reply_worker.php', this)">Run Now</button>
                    <?php endif; ?>
                </div>
            </div>
            <div style="display:flex;justify-content:space-between;align-items:center;padding:12px;background:var(--surface-sunken);border:1px solid var(--border);border-radius:var(--radius-sm);">
                <div>
                    <strong>Bounce Worker</strong>
                    <div style="font-size:12px;color:var(--text-muted);">Checks for bounce emails</div>
                </div>
                <div style="display:flex; align-items:center; gap:12px;">
                    <?= $bounceWorkerAlive ? '<span class="badge badge-green">Running</span>' : '<span class="badge badge-red">Offline</span>' ?>
                    <?php if (!$bounceWorkerAlive): ?>
                        <button class="btn btn-sm" onclick="runWorker('bounce_worker.php', this)">Run Now</button>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <?php if (!$sendWorkerAlive || !$replyWorkerAlive || !$bounceWorkerAlive): ?>
            <p class="help-text" style="color:var(--error);margin-top:12px;">One or more workers are offline. Ensure your cron jobs are running properly, or trigger them manually above.</p>
        <?php endif; ?>
    </div>

<script>
function runWorker(script, btn) {
    btn.disabled = true;
    btn.innerText = 'Starting...';
    fetch(script)
        .then(() => {
            btn.innerText = 'Triggered';
            setTimeout(() => location.reload(), 2000);
        })
        .catch(() => {
            btn.innerText = 'Error';
            btn.disabled = false;
        });
}
</script>

    <!-- Security Logs -->
    <div class="card" style="flex:1;">
        <div class="card-title">Recent Failed Logins</div>
        <?php if (empty($failedLogins)): ?>
            <div class="empty-state">
                <p>No failed logins recently.</p>
            </div>
        <?php else: ?>
            <div class="table-wrap" style="margin-top:16px;">
                <table>
                    <thead>
                        <tr>
                            <th>Email</th>
                            <th>IP Address</th>
                            <th>Time</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($failedLogins as $log): ?>
                        <tr>
                            <td><?= sanitize($log['email']) ?></td>
                            <td class="mono"><?= sanitize($log['ip_address']) ?></td>
                            <td class="text-muted text-sm"><?= date('M j, Y g:i A', strtotime($log['attempted_at'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php require_once __DIR__ . '/templates/footer.php'; ?>
