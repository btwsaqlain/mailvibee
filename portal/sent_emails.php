<?php
// Handle AJAX preview request BEFORE any HTML output
if (isset($_GET['ajax_preview'])) {
    require_once __DIR__ . '/../includes/db.php';
    if (empty($_SESSION['user_id'])) { http_response_code(401); exit; }
    $uid = $_SESSION['user_id'];
    $db = Database::connect();
    $logId = (int)$_GET['ajax_preview'];
    $previewStmt = $db->prepare("SELECT sl.resolved_body, sl.resolved_subject, sl.recipient_email 
                                  FROM sent_emails_log sl 
                                  JOIN campaigns c ON c.id = sl.campaign_id 
                                  WHERE sl.id = ? AND c.user_id = ?");
    $previewStmt->execute([$logId, $uid]);
    $preview = $previewStmt->fetch();
    header('Content-Type: application/json');
    if ($preview) {
        echo json_encode($preview);
    } else {
        http_response_code(404);
        echo json_encode(['error' => 'Not found']);
    }
    exit;
}

$pageTitle = 'Sent Email Previews';
require_once __DIR__ . '/templates/header.php';

$db = Database::connect();
$uid = $_SESSION['user_id'];

// Load user timezone
$userTimezone = 'UTC';
try {
    $tzStmt = $db->prepare("SELECT timezone FROM users WHERE id = ?");
    $tzStmt->execute([$uid]);
    $userTimezone = $tzStmt->fetchColumn() ?: 'UTC';
} catch (Exception $e) {}

// Helper: format UTC time → user timezone
function sentTzFormat($utcTime, $userTz, $format = 'M j, g:i A') {
    if (!$utcTime) return '—';
    try {
        $dt = new DateTime($utcTime, new DateTimeZone('UTC'));
        $dt->setTimezone(new DateTimeZone($userTz));
        return $dt->format($format);
    } catch (Exception $e) {
        return date($format, strtotime($utcTime));
    }
}

// Filter by campaign if specified
$campaignId = (int)($_GET['campaign_id'] ?? 0);
$search = trim($_GET['search'] ?? '');
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 25;
$offset = ($page - 1) * $perPage;

// Build query
$where = "WHERE c.user_id = ?";
$params = [$uid];

if ($campaignId) {
    $where .= " AND sl.campaign_id = ?";
    $params[] = $campaignId;
}

if ($search) {
    $where .= " AND (sl.recipient_email LIKE ? OR sl.resolved_subject LIKE ?)";
    $params[] = "%$search%";
    $params[] = "%$search%";
}

// Get total count
$countSql = "SELECT COUNT(*) FROM sent_emails_log sl JOIN campaigns c ON c.id = sl.campaign_id $where";
$countStmt = $db->prepare($countSql);
$countStmt->execute($params);
$totalRows = (int)$countStmt->fetchColumn();
$totalPages = max(1, ceil($totalRows / $perPage));

// Get logs
$sql = "SELECT sl.*, c.name as campaign_name, c.subject as campaign_subject 
        FROM sent_emails_log sl 
        JOIN campaigns c ON c.id = sl.campaign_id 
        $where 
        ORDER BY sl.sent_at DESC 
        LIMIT $perPage OFFSET $offset";
$stmt = $db->prepare($sql);
$stmt->execute($params);
$logs = $stmt->fetchAll();

// Get campaigns for filter dropdown
$campStmt = $db->prepare("SELECT id, name FROM campaigns WHERE user_id = ? ORDER BY created_at DESC");
$campStmt->execute([$uid]);
$campaigns = $campStmt->fetchAll();
?>

<div class="page-header">
    <div>
        <h1>
            <svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8" style="vertical-align: -3px;margin-right:6px;">
                <path stroke-linecap="round" stroke-linejoin="round" d="M21.75 9v.906a2.25 2.25 0 01-1.183 1.981l-6.478 3.488M2.25 9v.906a2.25 2.25 0 001.183 1.981l6.478 3.488m8.839 2.51l-4.66-2.51m0 0l-1.023-.55a2.25 2.25 0 00-2.134 0l-1.022.55m0 0l-4.661 2.51m0 0A2.25 2.25 0 013 16.875V7.5a2.25 2.25 0 012.25-2.25h13.5A2.25 2.25 0 0121 7.5v9.375c0 .621-.504 1.125-1.125 1.125H4.125A1.125 1.125 0 013 16.875z"/>
            </svg>
            Sent Email Previews
        </h1>
        <p>View the exact email each recipient received — with all dynamic tags resolved</p>
    </div>
    <?php if ($campaignId): ?>
        <a href="campaign_view.php?id=<?= $campaignId ?>" class="btn">
            <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M10.5 19.5L3 12m0 0l7.5-7.5M3 12h18"/></svg>
            Back to Campaign
        </a>
    <?php endif; ?>
</div>

<!-- Filters and Stats in a premium dashboard layout -->
<div style="display:flex; flex-direction:column; gap:24px; margin-bottom:24px;">
    
    <!-- Stats Row -->
    <div class="stats-grid" style="grid-template-columns: repeat(<?= $campaignId ? '3' : '1' ?>, 1fr);">
        <div class="stat-card" style="display:flex; flex-direction:column; justify-content:center; align-items:center; text-align:center;">
            <div class="stat-value" style="color:var(--success); font-size:32px;"><?= number_format($totalRows) ?></div>
            <div class="stat-label" style="margin-top:8px;">Recorded Emails</div>
        </div>
        <?php if ($campaignId): 
            $campInfo = $db->prepare("SELECT name, total_count, sent_count FROM campaigns WHERE id = ? AND user_id = ?");
            $campInfo->execute([$campaignId, $uid]);
            $campInfo = $campInfo->fetch();
            if ($campInfo): ?>
        <div class="stat-card" style="display:flex; flex-direction:column; justify-content:center; align-items:center; text-align:center;">
            <div class="stat-value" style="font-size:20px; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; max-width:100%;"><?= sanitize($campInfo['name']) ?></div>
            <div class="stat-label" style="margin-top:8px;">Active Campaign</div>
        </div>
        <div class="stat-card" style="display:flex; flex-direction:column; justify-content:center; align-items:center; text-align:center;">
            <div class="stat-value" style="color:var(--brand); font-size:28px;"><?= number_format($campInfo['sent_count']) ?> <span style="font-size:16px;color:var(--text-muted)">/ <?= number_format($campInfo['total_count']) ?></span></div>
            <div class="stat-label" style="margin-top:8px;">Sent / Total Contacts</div>
        </div>
        <?php endif; endif; ?>
    </div>

    <!-- Filters Row -->
    <div class="card" style="margin-bottom:0; box-shadow:0 4px 12px rgba(0,0,0,0.03); border:1px solid var(--border);">
        <form method="GET" style="display:flex; gap:16px; align-items:flex-end; flex-wrap:wrap; padding:4px;">
            <div style="flex:1; min-width:240px;">
                <label class="form-label" for="campaign_filter" style="font-weight:600; color:var(--text-secondary); margin-bottom:8px;">Filter by Campaign</label>
                <select name="campaign_id" id="campaign_filter" class="form-control" style="height:42px; background-color:var(--surface-sunken);">
                    <option value="">All Campaigns</option>
                    <?php foreach ($campaigns as $camp): ?>
                        <option value="<?= $camp['id'] ?>" <?= $campaignId == $camp['id'] ? 'selected' : '' ?>>
                            <?= sanitize($camp['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div style="flex:2; min-width:240px;">
                <label class="form-label" for="search_filter" style="font-weight:600; color:var(--text-secondary); margin-bottom:8px;">Search Records</label>
                <div style="position:relative;">
                    <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" style="position:absolute; left:12px; top:13px; color:var(--text-muted);"><path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-5.197-5.197m0 0A7.5 7.5 0 105.196 5.196a7.5 7.5 0 0010.607 10.607z"/></svg>
                    <input type="text" name="search" id="search_filter" class="form-control" placeholder="Search by recipient email or subject line..." value="<?= sanitize($search) ?>" style="height:42px; padding-left:36px; background-color:var(--surface-sunken);">
                </div>
            </div>
            <div style="display:flex; gap:8px;">
                <button type="submit" class="btn btn-primary" style="height:42px; padding:0 24px;">
                    Apply Filters
                </button>
                <?php if ($campaignId || $search): ?>
                    <a href="sent_emails.php" class="btn" style="height:42px; display:flex; align-items:center; padding:0 16px;">Reset</a>
                <?php endif; ?>
            </div>
        </form>
    </div>

</div>


<!-- Email Log Table -->
<div class="card" style="box-shadow:0 4px 12px rgba(0,0,0,0.03); border:1px solid var(--border);">
    <div class="card-header" style="padding-bottom:20px; border-bottom:1px solid var(--border); margin-bottom:0;">
        <div class="card-title" style="font-size:18px;">
            <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M8.25 6.75h12M8.25 12h12m-12 5.25h12M3.75 6.75h.007v.008H3.75V6.75zm.375 0a.375.375 0 11-.75 0 .375.375 0 01.75 0zM3.75 12h.007v.008H3.75V12zm.375 0a.375.375 0 11-.75 0 .375.375 0 01.75 0zm-.375 5.25h.007v.008H3.75v-.008zm.375 0a.375.375 0 11-.75 0 .375.375 0 01.75 0z"/></svg>
            Email Log Records
        </div>
        <span class="badge badge-gray">Page <?= $page ?> of <?= $totalPages ?></span>
    </div>

    <?php if (empty($logs)): ?>
        <div style="text-align:center;padding:40px 20px;color:var(--text-muted);">
            <svg xmlns="http://www.w3.org/2000/svg" width="48" height="48" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1" style="opacity:0.3;margin-bottom:12px;">
                <path stroke-linecap="round" stroke-linejoin="round" d="M21.75 9v.906a2.25 2.25 0 01-1.183 1.981l-6.478 3.488M2.25 9v.906a2.25 2.25 0 001.183 1.981l6.478 3.488m8.839 2.51l-4.66-2.51m0 0l-1.023-.55a2.25 2.25 0 00-2.134 0l-1.022.55m0 0l-4.661 2.51"/>
            </svg>
            <p style="font-size:15px;">No sent email previews recorded yet.</p>
            <p style="font-size:13px;">Previews are recorded automatically when campaigns send emails.</p>
        </div>
    <?php else: ?>
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Recipient</th>
                        <th>Resolved Subject</th>
                        <?php if (!$campaignId): ?><th>Campaign</th><?php endif; ?>
                        <th>Sent Via</th>
                        <th>Sent At</th>
                        <th>Preview</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($logs as $idx => $log): ?>
                    <tr>
                        <td class="mono"><?= $offset + $idx + 1 ?></td>
                        <td>
                            <span class="mono" style="font-size:12px;"><?= sanitize($log['recipient_email']) ?></span>
                        </td>
                        <td style="max-width:300px;">
                            <span style="font-size:13px;"><?= sanitize($log['resolved_subject']) ?></span>
                            <?php
                            // Check for unresolved tags in subject
                            if (preg_match('/\$\{[^}]+\}/', $log['resolved_subject'])) {
                                echo '<div style="margin-top:3px;"><span class="badge badge-yellow" style="font-size:10px;">⚠ Unresolved tags</span></div>';
                            }
                            ?>
                        </td>
                        <?php if (!$campaignId): ?>
                        <td>
                            <a href="sent_emails.php?campaign_id=<?= $log['campaign_id'] ?>" style="font-size:12px;color:var(--brand);">
                                <?= sanitize($log['campaign_name']) ?>
                            </a>
                        </td>
                        <?php endif; ?>
                        <td>
                            <span class="mono" style="font-size:11px;background:rgba(108,92,231,0.1);padding:2px 6px;border-radius:3px;">
                                <?= sanitize($log['smtp_email'] ?? '—') ?>
                            </span>
                        </td>
                        <td class="text-muted text-sm"><?= sentTzFormat($log['sent_at'], $userTimezone) ?></td>
                        <td>
                            <button class="btn btn-sm" onclick="showPreview(<?= $log['id'] ?>, this)" style="white-space:nowrap;">
                                <svg xmlns="http://www.w3.org/2000/svg" width="13" height="13" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M2.036 12.322a1.012 1.012 0 010-.639C3.423 7.51 7.36 4.5 12 4.5c4.638 0 8.573 3.007 9.963 7.178.07.207.07.431 0 .639C20.577 16.49 16.64 19.5 12 19.5c-4.638 0-8.573-3.007-9.963-7.178z"/><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/></svg>
                                View
                            </button>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <!-- Pagination -->
        <?php if ($totalPages > 1): ?>
        <div style="display:flex;justify-content:center;gap:6px;padding:16px 0;">
            <?php
            $queryParams = $_GET;
            unset($queryParams['page']);
            $baseQuery = http_build_query($queryParams);
            ?>
            <?php if ($page > 1): ?>
                <a href="?<?= $baseQuery ?>&page=<?= $page - 1 ?>" class="btn btn-sm">← Prev</a>
            <?php endif; ?>
            
            <?php
            $start = max(1, $page - 2);
            $end = min($totalPages, $page + 2);
            for ($p = $start; $p <= $end; $p++): ?>
                <a href="?<?= $baseQuery ?>&page=<?= $p ?>" class="btn btn-sm" style="<?= $p == $page ? 'background:var(--brand);color:white;' : '' ?>">
                    <?= $p ?>
                </a>
            <?php endfor; ?>
            
            <?php if ($page < $totalPages): ?>
                <a href="?<?= $baseQuery ?>&page=<?= $page + 1 ?>" class="btn btn-sm">Next →</a>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    <?php endif; ?>
</div>

<!-- Preview Modal -->
<div id="previewModal" style="display:none;position:fixed;top:0;left:0;width:100%;height:100%;z-index:9999;background:rgba(0,0,0,0.7);backdrop-filter:blur(4px);">
    <div style="position:absolute;top:50%;left:50%;transform:translate(-50%,-50%);width:90%;max-width:800px;max-height:90vh;background:var(--surface);border-radius:12px;overflow:hidden;box-shadow:0 25px 50px rgba(0,0,0,0.5);display:flex;flex-direction:column;">
        <!-- Modal Header -->
        <div style="display:flex;justify-content:space-between;align-items:center;padding:16px 20px;border-bottom:1px solid var(--border);flex-shrink:0;">
            <div>
                <div style="font-weight:600;font-size:15px;" id="previewModalTitle">Email Preview</div>
                <div class="text-muted text-sm" id="previewModalRecipient"></div>
            </div>
            <button onclick="closePreview()" style="background:none;border:none;color:var(--text-muted);cursor:pointer;padding:8px;border-radius:6px;transition:background 0.2s;" onmouseover="this.style.background='var(--surface-hover)'" onmouseout="this.style.background='none'">
                <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
            </button>
        </div>
        <!-- Modal Subject -->
        <div style="padding:12px 20px;border-bottom:1px solid var(--border);background:var(--surface-sunken);flex-shrink:0;">
            <span class="text-muted text-sm" style="margin-right:6px;">Subject:</span>
            <strong id="previewModalSubject" style="font-size:14px;"></strong>
        </div>
        <!-- Modal Body -->
        <div style="flex:1;overflow-y:auto;padding:0;">
            <div id="previewLoading" style="text-align:center;padding:40px;color:var(--text-muted);">
                Loading preview...
            </div>
            <iframe id="previewFrame" style="width:100%;height:500px;border:none;display:none;background:white;"></iframe>
        </div>
    </div>
</div>

<script>
function showPreview(logId, btn) {
    var modal = document.getElementById('previewModal');
    var frame = document.getElementById('previewFrame');
    var loading = document.getElementById('previewLoading');
    
    modal.style.display = 'block';
    frame.style.display = 'none';
    loading.style.display = 'block';
    document.body.style.overflow = 'hidden';
    
    fetch('sent_emails.php?ajax_preview=' + logId)
        .then(function(r) { return r.json(); })
        .then(function(data) {
            document.getElementById('previewModalTitle').textContent = 'Email Preview';
            document.getElementById('previewModalRecipient').textContent = 'To: ' + data.recipient_email;
            document.getElementById('previewModalSubject').textContent = data.resolved_subject;
            
            loading.style.display = 'none';
            frame.style.display = 'block';
            
            // Write HTML into iframe for safe, isolated rendering
            var doc = frame.contentDocument || frame.contentWindow.document;
            doc.open();
            doc.write('<!DOCTYPE html><html><head><meta charset="utf-8"><style>body{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;margin:16px;color:#333;line-height:1.6;}</style></head><body>' + data.resolved_body + '</body></html>');
            doc.close();
        })
        .catch(function(err) {
            loading.textContent = 'Failed to load preview.';
        });
}

function closePreview() {
    document.getElementById('previewModal').style.display = 'none';
    document.body.style.overflow = '';
    var frame = document.getElementById('previewFrame');
    var doc = frame.contentDocument || frame.contentWindow.document;
    doc.open();
    doc.write('');
    doc.close();
}

// Close on ESC or clicking backdrop
document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') closePreview();
});
document.getElementById('previewModal').addEventListener('click', function(e) {
    if (e.target === this) closePreview();
});
</script>

<?php require_once __DIR__ . '/templates/footer.php'; ?>
