<?php
$pageTitle = 'Dashboard';
require_once __DIR__ . '/templates/header.php';

$db = Database::connect();
$uid = $_SESSION['user_id'];

// Stats
$smtpCount = $db->prepare("SELECT COUNT(*) FROM smtp_accounts WHERE user_id = ?");
$smtpCount->execute([$uid]);
$smtpTotal = $smtpCount->fetchColumn();

$templateCount = $db->prepare("SELECT COUNT(*) FROM email_templates WHERE user_id = ?");
$templateCount->execute([$uid]);
$templateTotal = $templateCount->fetchColumn();

$campaignCount = $db->prepare("SELECT COUNT(*) FROM campaigns WHERE user_id = ?");
$campaignCount->execute([$uid]);
$campaignTotal = $campaignCount->fetchColumn();

$sentCount = $db->prepare("SELECT COALESCE(SUM(sent_count), 0) FROM campaigns WHERE user_id = ?");
$sentCount->execute([$uid]);
$sentTotal = $sentCount->fetchColumn();

try {
    $opensCount = $db->prepare("
        SELECT COUNT(*) FROM campaign_emails ce
        JOIN campaigns c ON c.id = ce.campaign_id
        WHERE c.user_id = ? AND ce.open_count > 0
    ");
    $opensCount->execute([$uid]);
    $opensTotal = $opensCount->fetchColumn();
} catch (PDOException $e) {
    $opensTotal = 0;
}

// Recent campaigns
try {
    $recentCampaigns = $db->prepare("
        SELECT id, name, status, track_opens, total_count, sent_count, failed_count, created_at
        FROM campaigns WHERE user_id = ? ORDER BY created_at DESC LIMIT 5
    ");
    $recentCampaigns->execute([$uid]);
} catch (PDOException $e) {
    $recentCampaigns = $db->prepare("
        SELECT id, name, status, 0 as track_opens, total_count, sent_count, failed_count, created_at
        FROM campaigns WHERE user_id = ? ORDER BY created_at DESC LIMIT 5
    ");
    $recentCampaigns->execute([$uid]);
}
$campaigns = $recentCampaigns->fetchAll();
?>

<div class="page-header">
    <div>
        <h1>Dashboard</h1>
        <p>Welcome back, <?= sanitize($user['name']) ?></p>
    </div>
    <a href="campaigns.php?action=new" class="btn btn-primary">
        <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15"/></svg>
        New Campaign
    </a>
</div>

<div class="stats-grid dashboard-totals">
    <?php foreach ([
        ['SMTP accounts', $smtpTotal, 'smtp_accounts.php'],
        ['Templates', $templateTotal, 'email_templates.php'],
        ['Campaigns', $campaignTotal, 'campaigns.php'],
        ['Emails sent', $sentTotal, 'sent_emails.php'],
        ['Emails opened', $opensTotal, 'campaigns.php'],
    ] as [$label, $total, $url]): ?>
        <a class="stat-card" href="<?= $url ?>">
            <span class="stat-value"><?= number_format((int)$total) ?></span>
            <span class="stat-label"><?= $label ?> ↗</span>
        </a>
    <?php endforeach; ?>
</div>

<div class="card">
    <div class="card-header">
        <div class="card-title">
            <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M8.25 6.75h12M8.25 12h12m-12 5.25h12M3.75 6.75h.007v.008H3.75V6.75zm.375 0a.375.375 0 11-.75 0 .375.375 0 01.75 0zM3.75 12h.007v.008H3.75V12zm.375 0a.375.375 0 11-.75 0 .375.375 0 01.75 0zm-.375 5.25h.007v.008H3.75v-.008zm.375 0a.375.375 0 11-.75 0 .375.375 0 01.75 0z"/></svg>
            Recent Campaigns
        </div>
        <a href="campaigns.php" class="btn btn-sm">View All</a>
    </div>

    <?php if (empty($campaigns)): ?>
        <div class="empty-state">
            <div class="icon">
                <svg xmlns="http://www.w3.org/2000/svg" width="40" height="40" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.2" style="color:var(--text-tertiary)"><path stroke-linecap="round" stroke-linejoin="round" d="M15.59 14.37a6 6 0 01-5.84 7.38v-4.8m5.84-2.58a14.98 14.98 0 006.16-12.12A14.98 14.98 0 009.631 8.41m5.96 5.96a14.926 14.926 0 01-5.841 2.58m-.119-8.54a6 6 0 00-7.381 5.84h4.8m2.581-5.84a14.927 14.927 0 00-2.58 5.841m2.699 2.7c-.103.021-.207.041-.311.06a15.09 15.09 0 01-2.448-2.448 14.9 14.9 0 01.06-.312m-2.24 2.39a4.493 4.493 0 00-1.757 4.306 4.493 4.493 0 004.306-1.758M16.5 9a1.5 1.5 0 11-3 0 1.5 1.5 0 013 0z"/></svg>
            </div>
            <p>No campaigns yet. Create your first one to get started.</p>
            <a href="campaigns.php?action=new" class="btn btn-primary btn-sm">Create Campaign</a>
        </div>
    <?php else: ?>
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Name</th>
                        <th>Status</th>
                        <th>Sent</th>
                        <th>Failed</th>
                        <th>Date</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($campaigns as $c): ?>
                    <tr>
                        <td style="font-weight:600;"><?= sanitize($c['name']) ?></td>
                        <td>
                            <?php
                            $badgeClass = match($c['status']) {
                                'completed' => 'badge-green',
                                'running'   => 'badge-accent',
                                'failed'    => 'badge-red',
                                'paused'    => 'badge-yellow',
                                default     => 'badge-muted',
                            };
                            ?>
                            <span class="badge <?= $badgeClass ?>"><?= sanitize(ucfirst($c['status'])) ?></span>
                        </td>
                        <td><span class="mono"><?= $c['sent_count'] ?>/<?= $c['total_count'] ?></span></td>
                        <td><span class="mono"><?= $c['failed_count'] ?></span></td>
                        <td class="text-muted text-sm"><?= date('M j, Y', strtotime($c['created_at'])) ?></td>
                        <td><a href="campaign_view.php?id=<?= $c['id'] ?>" class="btn btn-sm">View</a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<?php require_once __DIR__ . '/templates/footer.php'; ?>
