<?php
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db.php';

if (empty($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

$uid = (int)$_SESSION['user_id'];
$db = Database::connect();

// Fetch SMTP accounts for selector
$accStmt = $db->prepare("SELECT id, email FROM smtp_accounts WHERE user_id = ? ORDER BY email ASC");
$accStmt->execute([$uid]);
$accounts = $accStmt->fetchAll(PDO::FETCH_ASSOC);

$filterAccountId = isset($_GET['account_id']) && $_GET['account_id'] !== '' ? (int)$_GET['account_id'] : '';
$whereClause = "WHERE im.user_id = ?";
$params = [$uid];

if ($filterAccountId !== '') {
    $whereClause .= " AND im.smtp_account_id = ?";
    $params[] = $filterAccountId;
}

require_once __DIR__ . '/../includes/mail_body.php';

// Fetch unique conversations
$conversations = [];

$stmt = $db->prepare("
    SELECT 
        im.id,
        COALESCE(im.campaign_email_id, 0) as thread_id,
        sa.email as my_email,
        im.from_email,
        im.to_email,
        im.from_name,
        im.subject,
        im.received_at,
        im.is_read
    FROM inbox_messages im
    JOIN smtp_accounts sa ON im.smtp_account_id = sa.id
    $whereClause
    ORDER BY im.received_at DESC
");
$stmt->execute($params);

$threadsData = [];
foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $threadId = $row['thread_id'];
    
    // Determine who the prospect is (the person not matching our SMTP account)
    $isOutbound = ($row['from_email'] === $row['my_email']);
    $prospectEmail = $isOutbound ? $row['to_email'] : $row['from_email'];
    $prospectName = $isOutbound ? '' : $row['from_name'];
    
    // Normalize subject to group replies
    $cleanSubject = trim(preg_replace('/^((re|fwd|fw|aw|reply|\[.*?\]):\s*)+/i', '', $row['subject']));
    
    $groupKey = $threadId > 0 ? "camp_" . $threadId : "manual_" . strtolower($prospectEmail) . "_" . md5(strtolower($cleanSubject));
    
    if (!isset($threadsData[$groupKey])) {
        $threadsData[$groupKey] = [
            'thread_id' => $threadId,
            'prospect_email' => $prospectEmail,
            'prospect_name' => $prospectName ?: explode('@', $prospectEmail)[0],
            'subject' => $row['subject'],
            'clean_subject' => $cleanSubject,
            'last_msg_time' => $row['received_at'],
            'unread_count' => 0,
            'latest_id' => $row['id']
        ];
    }
    
    if ($row['is_read'] == 0 && !$isOutbound) {
        $threadsData[$groupKey]['unread_count']++;
    }
    
    if ($prospectName && strpos($threadsData[$groupKey]['prospect_name'], '@') !== false) {
        $threadsData[$groupKey]['prospect_name'] = $prospectName;
    }
}
$threads = array_values($threadsData);

// Handle specific thread view
$activeThreadId = $_GET['thread_id'] ?? null;
$activeProspect = $_GET['prospect'] ?? null;
$activeSubj = $_GET['subj'] ?? null;

$threadMessages = [];
if ($activeThreadId) {
    // If we have a campaign_email_id, we can fetch the originally sent email + all replies
    
    // Mark as read
    $db->prepare("UPDATE inbox_messages SET is_read = 1 WHERE user_id = ? AND campaign_email_id = ?")->execute([$uid, $activeThreadId]);
    
    // 1. Fetch Sent Emails Log (Original outbounds)
    $sentStmt = $db->prepare("
        SELECT id, 'sent' as type, smtp_email as from_email, recipient_email as to_email, 
               resolved_subject as subject, resolved_body as body_html, sent_at as msg_time
        FROM sent_emails_log
        WHERE campaign_email_id = ?
    ");
    $sentStmt->execute([$activeThreadId]);
    foreach ($sentStmt->fetchAll() as $s) {
        $threadMessages[] = $s;
    }
    
    // 2. Fetch Inbox Messages (Inbounds)
    $inStmt = $db->prepare("
        SELECT id, 'received' as type, from_email, to_email, subject, body_html, body_text, received_at as msg_time
        FROM inbox_messages
        WHERE campaign_email_id = ? AND user_id = ?
    ");
    $inStmt->execute([$activeThreadId, $uid]);
    foreach ($inStmt->fetchAll() as $i) {
        if (empty(trim(strip_tags($i['body_html'] ?? '')))) {
            $i['body_html'] = nl2br(htmlspecialchars($i['body_text'] ?? ''));
        }
        $threadMessages[] = $i;
    }
} elseif ($activeProspect && $activeSubj) {
    // Fallback for unmatched emails (manual threads)
    // Mark inbound prospect emails as read
    $db->prepare("UPDATE inbox_messages SET is_read = 1 WHERE user_id = ? AND from_email = ? AND campaign_email_id IS NULL")->execute([$uid, $activeProspect]);
    
    $inStmt = $db->prepare("
        SELECT im.id, im.from_email, im.to_email, im.subject, im.body_html, im.body_text, im.received_at as msg_time, sa.email as my_email
        FROM inbox_messages im
        JOIN smtp_accounts sa ON im.smtp_account_id = sa.id
        WHERE im.user_id = ? AND im.campaign_email_id IS NULL
        AND (im.from_email = ? OR im.to_email = ?)
    ");
    $inStmt->execute([$uid, $activeProspect, $activeProspect]);
    foreach ($inStmt->fetchAll(PDO::FETCH_ASSOC) as $i) {
        $cleanSubj = trim(preg_replace('/^((re|fwd|fw|aw|reply|\[.*?\]):\s*)+/i', '', $i['subject']));
        if (strtolower(str_replace('_', ' ', $cleanSubj)) === strtolower(str_replace('_', ' ', $activeSubj))) {
            $isSent = ($i['from_email'] === $i['my_email']);
            $msg = $i;
            $msg['type'] = $isSent ? 'sent' : 'received';
            if (empty(trim(strip_tags($msg['body_html'] ?? '')))) {
                $msg['body_html'] = nl2br(htmlspecialchars($msg['body_text'] ?? ''));
            }
            $threadMessages[] = $msg;
        }
    }
    
    // Also fetch manual outbounds from sent_emails_log which survive SMTP account deletion
    $sentFallbackStmt = $db->prepare("
        SELECT id, 'sent' as type, smtp_email as from_email, recipient_email as to_email, 
               resolved_subject as subject, resolved_body as body_html, '' as body_text, sent_at as msg_time
        FROM sent_emails_log
        WHERE campaign_email_id IS NULL AND recipient_email = ?
        AND smtp_email IN (SELECT email FROM smtp_accounts WHERE user_id = ?)
    ");
    $sentFallbackStmt->execute([$activeProspect, $uid]);
    foreach ($sentFallbackStmt->fetchAll(PDO::FETCH_ASSOC) as $s) {
        $cleanSubj = trim(preg_replace('/^((re|fwd|fw|aw|reply|\[.*?\]):\s*)+/i', '', $s['subject']));
        if (strtolower(str_replace('_', ' ', $cleanSubj)) === strtolower(str_replace('_', ' ', $activeSubj))) {
            $threadMessages[] = $s;
        }
    }
}

// Sort thread chronologically
usort($threadMessages, function($a, $b) {
    return strtotime($a['msg_time']) - strtotime($b['msg_time']);
});

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Unibox - MailVibee</title>
    <link rel="stylesheet" href="/assets/css/app.css">
    <style>
        body { margin: 0; padding: 0; height: 100vh; display: flex; flex-direction: column; overflow: hidden; background: var(--bg); color: var(--text); font-family: Manrope, -apple-system, BlinkMacSystemFont, sans-serif; }
        .unibox-container { display: flex; flex: 1; overflow: hidden; border-top: 1px solid var(--border); }
        
        /* 1. Accounts Sidebar (Far Left) */
        .accounts-sidebar { width: 256px; background: var(--sidebar-bg); border-right: 1px solid var(--sidebar-border); display: flex; flex-direction: column; padding: 24px 0; overflow-y: auto; }
        
        .accounts-sidebar::-webkit-scrollbar { width: 6px; }
        .accounts-sidebar::-webkit-scrollbar-track { background: transparent; }
        .accounts-sidebar::-webkit-scrollbar-thumb { background: rgba(255,255,255,0.1); border-radius: 4px; }
        .accounts-sidebar::-webkit-scrollbar-thumb:hover { background: rgba(255,255,255,0.2); }

        .account-link { padding: 12px 24px; color: var(--sidebar-text); text-decoration: none; font-size: 14px; display: flex; align-items: center; gap: 12px; transition: background 0.2s, color 0.2s; border-left: 3px solid transparent; font-weight: 500; }
        .account-link:hover { background: var(--sidebar-hover); color: var(--sidebar-text-active, #fff); }
        .account-link.active { background: var(--sidebar-active-bg); color: var(--sidebar-active-text); border-left-color: var(--brand); }
        .account-link svg { width: 18px; height: 18px; opacity: 0.8; }
        .sidebar-title { font-size: 11px; text-transform: uppercase; letter-spacing: 0.05em; color: var(--sidebar-text-dim); margin: 0 24px 8px; font-weight: 700; }

        /* 2. Threads Pane (Middle) */
        .threads-pane { width: 340px; background: #1c1c24; border-right: 1px solid var(--sidebar-border); display: flex; flex-direction: column; }
        .threads-header { padding: 20px 24px; border-bottom: 1px solid var(--sidebar-border); font-weight: 600; font-size: 16px; color: #fff; display: flex; justify-content: space-between; align-items: center; }
        .thread-list { flex: 1; overflow-y: auto; }
        
        .thread-list::-webkit-scrollbar { width: 6px; }
        .thread-list::-webkit-scrollbar-track { background: transparent; }
        .thread-list::-webkit-scrollbar-thumb { background: rgba(255,255,255,0.1); border-radius: 4px; }
        .thread-list::-webkit-scrollbar-thumb:hover { background: rgba(255,255,255,0.2); }

        .thread-item { padding: 16px 24px; border-bottom: 1px solid rgba(255,255,255,0.04); cursor: pointer; text-decoration: none; display: block; color: inherit; transition: background 0.2s; }
        .thread-item:hover { background: rgba(255,255,255,0.04); }
        .thread-item.active { background: rgba(108, 92, 231, 0.15); border-left: 3px solid var(--brand); padding-left: 21px; }
        .thread-item.unread .thread-sender { font-weight: 700; color: #fff; }
        .thread-item.unread .thread-subject { font-weight: 600; color: #e2e8f0; }
        
        .thread-header { display: flex; justify-content: space-between; margin-bottom: 6px; align-items: center; }
        .thread-sender { font-size: 14px; font-weight: 500; color: #cbd5e1; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 65%; }
        .thread-time { font-size: 12px; color: #64748b; }
        .thread-subject { font-size: 13px; color: #94a3b8; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; margin-bottom: 4px; }
        
        .badge { background: var(--brand); color: white; font-size: 10px; padding: 2px 6px; border-radius: 12px; margin-left: 6px; font-weight: 600; }

        /* 3. Reading Pane (Right) */
        .main-pane { flex: 1; background: var(--bg); display: flex; flex-direction: column; position: relative; }
        .pane-header { padding: 24px 32px; border-bottom: 1px solid var(--border); background: var(--surface); }
        .pane-subject { font-size: 22px; font-weight: 600; color: var(--text); margin: 0; }
        
        .messages-area { flex: 1; overflow-y: auto; padding: 32px; }
        
        .message-bubble { background: var(--surface); border-radius: var(--radius); padding: 24px; margin-bottom: 24px; box-shadow: var(--shadow-sm); border: 1px solid var(--border-light); }
        .message-bubble.sent { background: var(--surface-raised); border-left: 4px solid var(--brand); }
        
        .msg-header { display: flex; justify-content: space-between; margin-bottom: 16px; border-bottom: 1px solid var(--border-light); padding-bottom: 12px; align-items: center; }
        .msg-sender-wrap { display: flex; align-items: center; gap: 12px; }
        .msg-avatar { width: 36px; height: 36px; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-weight: 700; font-size: 14px; color: #fff; }
        .msg-avatar.sent { background: var(--brand); }
        .msg-avatar.received { background: #10b981; }
        .msg-sender { font-weight: 600; font-size: 15px; color: var(--text); }
        .msg-sender span { font-weight: 400; color: var(--text-tertiary); font-size: 13px; margin-left: 8px; }
        .msg-date { font-size: 13px; color: var(--text-tertiary); }
        
        .msg-body { font-size: 15px; line-height: 1.6; color: var(--text-secondary); font-family: Arial, Helvetica, sans-serif; overflow-x: auto; }
        .msg-body p { margin: 1em 0; }
        .msg-body a { color: var(--brand); text-decoration: underline; }
        .msg-body blockquote { margin: 1em 0 1em 1em; padding-left: 1em; border-left: 3px solid var(--border); color: var(--text-tertiary); }
        .msg-body ul { margin: 1em 0; padding-left: 2.5em; list-style-type: disc; }
        .msg-body ol { margin: 1em 0; padding-left: 2.5em; list-style-type: decimal; }
        .msg-body li { margin-bottom: 0.5em; display: list-item; }
        .msg-body h1, .msg-body h2, .msg-body h3, .msg-body h4 { margin: 1em 0; font-weight: bold; color: var(--text); }
        .msg-body table { border-collapse: collapse; }
        .msg-body td, .msg-body th { padding: 4px; }
        
        .empty-state { flex: 1; display: flex; align-items: center; justify-content: center; color: var(--text-tertiary); flex-direction: column; }
        .empty-state svg { width: 64px; height: 64px; margin-bottom: 16px; opacity: 0.5; color: var(--brand); }
            .thread-back {display:none}
        .main-pane,.msg-sender-wrap {min-width:0}
        .pane-subject,.msg-sender,.msg-body {overflow-wrap:anywhere}
        @media(max-width:1024px){
            body {height:100dvh}
            .unibox-container.browse {flex-direction:column}
            .browse .main-pane,.reading .threads-pane,.reading .accounts-sidebar {display:none}
            .browse .accounts-sidebar {width:100%;max-height:32vh;padding:12px 0}
            .browse .threads-pane {width:100%;flex:1;min-height:0}
            .thread-back {display:inline-block;margin-bottom:10px}
            .messages-area,.pane-header,.message-bubble {padding:16px}
            .msg-header {align-items:flex-start;flex-direction:column;gap:8px}
            .reply-box-wrapper {padding:12px!important}
        }
    </style>
</head>
<body>
    
    <div class="unibox-container <?= empty($threadMessages) ? 'browse' : 'reading' ?>">
        
        <!-- 1. Accounts Sidebar (Far Left) -->
        <div class="accounts-sidebar">
            <div style="margin-bottom: 24px;">
                <a href="dashboard.php" class="account-link" style="color: var(--sidebar-text-dim);">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18" /></svg>
                    Back to Dashboard
                </a>
            </div>

            <div class="sidebar-title">Mailboxes</div>
            <a href="unibox.php" class="account-link <?= $filterAccountId === '' ? 'active' : '' ?>">
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 13V6a2 2 0 00-2-2H6a2 2 0 00-2 2v7m16 0v5a2 2 0 01-2 2H6a2 2 0 01-2-2v-5m16 0h-2.586a1 1 0 00-.707.293l-2.414 2.414a1 1 0 01-.707.293h-3.172a1 1 0 01-.707-.293l-2.414-2.414A1 1 0 006.586 13H4" /></svg>
                All Accounts (Unified)
            </a>
            
            <div style="margin-top: 20px;">
                <div class="sidebar-title">SMTP Accounts</div>
                <?php foreach ($accounts as $acc): ?>
                    <a href="unibox.php?account_id=<?= $acc['id'] ?>" class="account-link <?= $filterAccountId == $acc['id'] ? 'active' : '' ?>">
                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 12a4 4 0 10-8 0 4 4 0 008 0zm0 0v1.5a2.5 2.5 0 005 0V12a9 9 0 10-9 9m4.5-1.206a8.959 8.959 0 01-4.5 1.207" /></svg>
                        <span style="overflow: hidden; text-overflow: ellipsis; white-space: nowrap;"><?= htmlspecialchars($acc['email']) ?></span>
                    </a>
                <?php endforeach; ?>
            </div>
        </div>

        <!-- 2. Threads Pane (Middle) -->
        <div class="threads-pane">
            <div class="threads-header">
                <span>Conversations</span>
                <span style="font-size: 12px; color: var(--text-tertiary); font-weight: normal;"><?= count($threads) ?></span>
            </div>
            
            <div class="thread-list">
                <?php if (empty($threads)): ?>
                    <div style="padding: 30px 20px; color: var(--text-tertiary); text-align: center; font-size: 13px;">No messages found in this mailbox.</div>
                <?php else: ?>
                    <?php foreach ($threads as $t): 
                        $isActive = ($activeThreadId && $activeThreadId == $t['thread_id']) || 
                                    (!$activeThreadId && $activeProspect === $t['prospect_email'] && strtolower(str_replace('_', ' ', $activeSubj)) === strtolower(str_replace('_', ' ', $t['clean_subject'])));
                        $baseUrl = "?account_id={$filterAccountId}";
                        $link = $t['thread_id'] > 0 
                            ? "{$baseUrl}&thread_id={$t['thread_id']}" 
                            : "{$baseUrl}&prospect=" . urlencode($t['prospect_email']) . "&subj=" . urlencode($t['clean_subject']);
                        $isUnread = $t['unread_count'] > 0;
                    ?>
                        <a href="<?= htmlspecialchars($link, ENT_QUOTES) ?>" class="thread-item <?= $isActive ? 'active' : '' ?> <?= $isUnread ? 'unread' : '' ?>">
                            <div class="thread-header">
                                <div class="thread-sender">
                                    <?= htmlspecialchars($t['prospect_name']) ?>
                                    <?php if ($isUnread): ?>
                                        <span class="badge"><?= $t['unread_count'] ?></span>
                                    <?php endif; ?>
                                </div>
                                <div class="thread-time"><?= date('M j', strtotime($t['last_msg_time'])) ?></div>
                            </div>
                            <div class="thread-subject"><?= htmlspecialchars($t['subject'] ?: '(No Subject)') ?></div>
                        </a>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
        
        <!-- 3. Main Reading Pane (Right) -->
        <div class="main-pane">
            <?php if (empty($threadMessages)): ?>
                <div class="empty-state">
                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"></path></svg>
                    <h2>Select a conversation</h2>
                    <p style="margin-top: 8px; color: var(--text-secondary);">Read and manage incoming replies across all your accounts.</p>
                </div>
            <?php else: ?>
                <div class="pane-header">
                    <a class="thread-back" href="?account_id=<?= $filterAccountId ?>">← Conversations</a>
                    <h2 class="pane-subject"><?= htmlspecialchars(end($threadMessages)['subject'] ?: '(No Subject)') ?></h2>
                </div>
                <div class="messages-area">
                    <?php foreach ($threadMessages as $msg): ?>
                        <div class="message-bubble <?= $msg['type'] === 'sent' ? 'sent' : 'received' ?>">
                            <div class="msg-header">
                                <div class="msg-sender-wrap">
                                    <?php if ($msg['type'] === 'sent'): ?>
                                        <div class="msg-avatar sent">U</div>
                                        <div class="msg-sender">
                                            You <span>&lt;<?= htmlspecialchars($msg['from_email']) ?>&gt;</span>
                                        </div>
                                    <?php else: ?>
                                        <?php $initial = strtoupper(substr(explode('@', $msg['from_email'])[0], 0, 1)); ?>
                                        <div class="msg-avatar received"><?= htmlspecialchars($initial) ?></div>
                                        <div class="msg-sender">
                                            <?= htmlspecialchars(explode('@', $msg['from_email'])[0]) ?> <span>&lt;<?= htmlspecialchars($msg['from_email']) ?>&gt;</span>
                                        </div>
                                    <?php endif; ?>
                                </div>
                                <div class="msg-date"><?= date('M j, Y \a\t g:i A', strtotime($msg['msg_time'])) ?></div>
                            </div>
                            <div class="msg-body">
                                <?= renderMailBody((string)$msg['body_html']) ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                    
                    <div class="reply-box-wrapper" style="background: var(--surface); padding: 24px; border-radius: var(--radius); border: 1px solid var(--border); margin-top: 32px; box-shadow: var(--shadow-sm);">
                        <h3 style="margin-top: 0; font-size: 16px; font-weight: 600; color: var(--text); margin-bottom: 16px;">Reply</h3>
                        <form id="unibox-reply-form">
                            <?= csrfField() ?>
                            <input type="hidden" id="reply-thread-id" value="<?= htmlspecialchars((string)$activeThreadId) ?>">
                            <input type="hidden" id="reply-prospect" value="<?= htmlspecialchars((string)$activeProspect) ?>">
                            <input type="hidden" id="reply-subj" value="<?= htmlspecialchars((string)$activeSubj) ?>">
                            <textarea id="reply-body" required style="width: 100%; box-sizing: border-box; background: var(--bg); border: 1px solid var(--border); color: var(--text); padding: 16px; border-radius: 8px; min-height: 140px; font-family: inherit; font-size: 14px; margin-bottom: 16px; outline: none; transition: border-color 0.2s;" placeholder="Type your reply here..."></textarea>
                            <div style="display: flex; justify-content: space-between; align-items: center;">
                                <div id="reply-status" style="font-size: 13px; font-weight: 500;"></div>
                                <button type="submit" id="reply-btn" style="background: var(--brand); color: #fff; border: none; padding: 10px 24px; border-radius: 6px; font-size: 14px; font-weight: 600; cursor: pointer; display: flex; align-items: center; gap: 8px; transition: background 0.2s;">
                                    <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 19l9 2-9-18-9 18 9-2zm0 0v-8"/></svg>
                                    Send Reply
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </div>

<script src="<?= "https://cdn.tiny.cloud/1/" . TINYMCE_API_KEY . "/tinymce/6/tinymce.min.js" ?>" referrerpolicy="origin"></script>
<script>
document.addEventListener('DOMContentLoaded', function() {
    if (window.tinymce && document.getElementById('reply-body')) {
        tinymce.init({
            selector: '#reply-body',
            height: 250,
            menubar: false,
            branding: false,
            promotion: false,
            statusbar: true,
            elementpath: false,
            plugins: 'lists link image table code preview fullscreen hr',
            toolbar: [
                'undo redo | blocks fontfamily fontsize | bold italic underline strikethrough',
                'forecolor backcolor | alignleft aligncenter alignright alignjustify | bullist numlist | lineheight | link image table hr | code preview fullscreen'
            ].join(' | '),
            font_size_formats: '8px 9px 10px 11px 12px 13px 14px 15px 16px 18px 20px 22px 24px 28px 32px 36px 40px 48px',
            font_family_formats: 'Arial=arial,helvetica,sans-serif; Arial Black=arial black; Calibri=calibri; Comic Sans MS=comic sans ms; Courier New=courier new; Georgia=georgia; Helvetica=helvetica; Impact=impact; Lucida Sans=lucida sans unicode; Segoe UI=segoe ui; Tahoma=tahoma; Times New Roman=times new roman; Trebuchet MS=trebuchet ms; Verdana=verdana',
            line_height_formats: '1 1.1 1.2 1.3 1.4 1.5 1.6 1.8 2.0 2.5 3.0',
            content_style: 'body { font-family: Outfit, Arial, sans-serif; font-size: 14px; line-height: 1.6; color: #333; padding: 8px; margin: 0; background: #fff; } p { margin: 0 0 10px 0; } a { color: #1a73e8; }',
            init_instance_callback: function(editor) { editor.on('change', function() { editor.save(); }); }
        });
    }
});

document.getElementById('unibox-reply-form')?.addEventListener('submit', async function(e) {
    e.preventDefault();
    if (window.tinymce?.get('reply-body')) {
        tinymce.get('reply-body').save();
    }
    
    const btn = document.getElementById('reply-btn');
    const status = document.getElementById('reply-status');
    const bodyInput = document.getElementById('reply-body');
    const csrfToken = document.querySelector('input[name="csrf_token"]').value;
    const threadId = document.getElementById('reply-thread-id').value;
    const prospect = document.getElementById('reply-prospect').value;
    const subj = document.getElementById('reply-subj').value;
    
    btn.disabled = true;
    btn.style.opacity = '0.7';
    btn.innerHTML = 'Sending...';
    status.style.color = 'var(--text-secondary)';
    status.innerText = '';
    
    try {
        const res = await fetch('api_unibox_reply.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                csrf_token: csrfToken,
                thread_id: threadId,
                prospect: prospect,
                subj: subj,
                reply_body: bodyInput.value
            })
        });
        const data = await res.json();
        
        if (data.success) {
            status.style.color = '#10b981';
            status.innerText = 'Reply sent successfully!';
            if (window.tinymce?.get('reply-body')) {
                tinymce.get('reply-body').setContent('');
            } else {
                bodyInput.value = '';
            }
            
            const msgsArea = document.querySelector('.messages-area');
            const newMsg = document.createElement('div');
            newMsg.className = 'message-bubble sent';
            newMsg.innerHTML = `
                <div class="msg-header">
                    <div class="msg-sender-wrap">
                        <div class="msg-avatar sent">U</div>
                        <div class="msg-sender">You <span></span></div>
                    </div>
                    <div class="msg-date">Just now</div>
                </div>
                <div class="msg-body">${data.html}</div>
            `;
            newMsg.querySelector(".msg-sender span").textContent = "<" + data.email + ">";
            msgsArea.insertBefore(newMsg, document.querySelector('.reply-box-wrapper'));
            msgsArea.scrollTop = msgsArea.scrollHeight;
        } else {
            status.style.color = '#ef4444';
            status.innerText = 'Error: ' + data.error;
        }
    } catch (err) {
        status.style.color = '#ef4444';
        status.innerText = 'Network error occurred.';
    }
    
    btn.disabled = false;
    btn.style.opacity = '1';
    btn.innerHTML = '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 19l9 2-9-18-9 18 9-2zm0 0v-8"/></svg> Send Reply';
});
</script>
</body>
</html>
