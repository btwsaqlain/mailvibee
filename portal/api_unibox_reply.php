<?php
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/SMTPHelper.php';
require_once __DIR__ . '/../includes/IMAPHelper.php';

require_once __DIR__ . '/../includes/mail_body.php';
header('Content-Type: application/json');

if (empty($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Unauthorized']);
    exit;
}

$uid = (int)$_SESSION['user_id'];

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
    exit;
}

$data = json_decode(file_get_contents('php://input'), true);

if (empty($_SESSION['csrf_token']) || !is_string($data['csrf_token'] ?? null) || !hash_equals($_SESSION['csrf_token'] ?? '', $data['csrf_token'])) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Invalid CSRF token']);
    exit;
}

$threadId = !empty($data['thread_id']) ? (int)$data['thread_id'] : null;
$prospectEmail = !empty($data['prospect']) ? trim($data['prospect']) : null;
$activeSubj = !empty($data['subj']) ? trim($data['subj']) : null;
$replyBody = trim($data['reply_body'] ?? '');

if (!$replyBody) {
    echo json_encode(['success' => false, 'error' => 'Reply body cannot be empty']);
    exit;
}

if (!$threadId && !$prospectEmail) {
    echo json_encode(['success' => false, 'error' => 'Thread reference missing']);
    exit;
}

try {
    $db = Database::connect();
    
    // Find the original thread information to know who to reply to and which account to send from
    $recipientEmail = null;
    $smtpEmail = null;
    $originalSubject = '';
    
    if ($threadId) {
        $stmt = $db->prepare("
            SELECT from_email, to_email, subject, message_id 
            FROM inbox_messages 
            WHERE campaign_email_id = ? AND user_id = ? 
            ORDER BY received_at DESC LIMIT 1
        ");
        $stmt->execute([$threadId, $uid]);
        $lastMsg = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($lastMsg) {
            $recipientEmail = $lastMsg['from_email'];
            $smtpEmail = $lastMsg['to_email']; // The inbox message was sent TO our SMTP account
            $originalSubject = $lastMsg['subject'];
        } else {
            // Fallback: Check if it was an outbound-only thread so far
            $stmt2 = $db->prepare("
                SELECT recipient_email as from_email, smtp_email as to_email, resolved_subject as subject, message_id
                FROM sent_emails_log
                WHERE campaign_email_id = ? 
                ORDER BY sent_at DESC LIMIT 1
            ");
            $stmt2->execute([$threadId]);
            $lastSent = $stmt2->fetch(PDO::FETCH_ASSOC);
            if ($lastSent) {
                $recipientEmail = $lastSent['from_email'];
                $smtpEmail = $lastSent['to_email'];
                $originalSubject = $lastSent['subject'];
            }
        }
    } elseif ($prospectEmail && $activeSubj) {
        $stmt = $db->prepare("
            SELECT to_email, subject, from_email, message_id 
            FROM inbox_messages 
            WHERE user_id = ? AND campaign_email_id IS NULL AND (from_email = ? OR to_email = ?)
            ORDER BY received_at DESC
        ");
        $stmt->execute([$uid, $prospectEmail, $prospectEmail]);
        $lastMsg = null;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $cleanSubj = trim(preg_replace('/^((re|fwd|fw|aw|reply|\[.*?\]):\s*)+/i', '', $row['subject']));
            // Fix: ignore underscores when matching subject to handle old broken MimeParser Q-encoding
            if (strtolower(str_replace('_', ' ', $cleanSubj)) === strtolower(str_replace('_', ' ', $activeSubj))) {
                $lastMsg = $row;
                break;
            }
        }
        
        if ($lastMsg) {
            $recipientEmail = $prospectEmail;
            $smtpEmail = ($lastMsg['from_email'] === $prospectEmail) ? $lastMsg['to_email'] : $lastMsg['from_email'];
            $originalSubject = $lastMsg['subject'];
            $lastMessageId = $lastMsg['message_id'] ?? null;
        }
    }
    
    // Grab the lastMessageId from the earlier blocks if not set
    if (!isset($lastMessageId)) {
        if (isset($lastMsg) && $lastMsg) $lastMessageId = $lastMsg['message_id'] ?? null;
        elseif (isset($lastSent) && $lastSent) $lastMessageId = $lastSent['message_id'] ?? null;
    }
    
    if (!$recipientEmail || !$smtpEmail) {
        echo json_encode(['success' => false, 'error' => 'Could not determine thread participants']);
        exit;
    }
    
    // Clean all existing Re/Fwd prefixes to prevent Re: Re: Re:
    $cleanSubject = preg_replace('/^((re|fwd|fw|aw|reply|\[.*?\]):\s*)+/i', '', trim($originalSubject));
    $replySubject = "Re: " . $cleanSubject;
    
    // Look up the SMTP account
    $stmt = $db->prepare("SELECT * FROM smtp_accounts WHERE email = ? AND user_id = ?");
    $stmt->execute([$smtpEmail, $uid]);
    $smtp = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$smtp) {
        echo json_encode(['success' => false, 'error' => 'Matching SMTP account not found or you do not have permission to use it']);
        exit;
    }
    
    // Format the email
    $domain = substr(strrchr($smtp['email'], '@'), 1);
    // Determine sender name, safely falling back if empty (not just null)
    $senderName = trim($smtp['sender_name'] ?? '');
    if (empty($senderName)) {
        $senderName = trim($smtp['label'] ?? '');
    }
    if (empty($senderName)) {
        $localPart = explode('@', $smtp['email'])[0];
        $senderName = ucwords(str_replace(['.', '_', '-'], ' ', $localPart));
    }
    
    // The input from Unibox is already rich HTML (from TinyMCE)
    $bodyHtml = $replyBody;
    
    $buildData = EmailMessageBuilder::build([
        'from' => $smtp['email'],
        'from_name' => $senderName,
        'to' => $recipientEmail,
        'to_name' => '',
        'subject' => $replySubject,
        'domain' => $domain,
        'html_body' => $bodyHtml,
        'in_reply_to' => $lastMessageId,
        'references' => $lastMessageId
    ]);
    
    // Decrypt password
    function decryptPassword($encoded) {
        $decoded = base64_decode($encoded);
        $parts = explode('::', $decoded, 2);
        if (count($parts) === 2) {
            $rawIv = @hex2bin($parts[0]);
            if ($rawIv !== false && strlen($rawIv) === 16) {
                return @openssl_decrypt($parts[1], 'AES-256-CBC', APP_SECRET, 0, $rawIv) ?: $encoded;
            }
            return @openssl_decrypt($parts[1], 'AES-256-CBC', APP_SECRET, 0, $parts[0]) ?: $encoded;
        }
        return $encoded;
    }
    
    $smtpPassword = decryptPassword($smtp['password']);
    
    // Send email
    $smtpClient = new SMTPHelper();
    if (!$smtpClient->connect($smtp['smtp_host'], (int)$smtp['smtp_port'], $smtp['smtp_secure'])) {
        throw new Exception("Connection failed: " . $smtpClient->lastError);
    }
    
    $smtpClient->ehlo();
    if ((int)$smtp['smtp_port'] === 587 || strtolower($smtp['smtp_secure']) === 'tls') {
        try { $smtpClient->startTLS(); } catch (Exception $e) {}
    }
    
    $smtpClient->authenticate($smtp['email'], $smtpPassword);
    $smtpClient->mailFrom($smtp['email']);
    $smtpClient->rcptTo($recipientEmail);
    $smtpClient->data($buildData['raw']);
    $smtpClient->quit();
    
    // Append to IMAP Sent folder if configured
    if (!empty($smtp['imap_host'])) {
        try {
            $imap = new IMAPHelper();
            if ($imap->connect($smtp['imap_host'], (int)($smtp['imap_port'] ?: 993), $smtp['imap_secure'] ?: 'ssl')) {
                if ($imap->login($smtp['email'], $smtpPassword)) {
                    $sentFolder = $imap->findSentFolder();
                    if ($sentFolder) {
                        $imap->append($sentFolder, $buildData['raw']);
                    }
                }
                $imap->close();
            }
        } catch (Exception $e) {
            // Silently fail IMAP append for manual replies
        }
    }
    
    // Log it into sent_emails_log
    $logStmt = $db->prepare("
        INSERT INTO sent_emails_log 
        (campaign_email_id, campaign_id, recipient_email, resolved_subject, resolved_body, smtp_email, message_id, sent_at)
        VALUES (?, NULL, ?, ?, ?, ?, ?, NOW())
    ");
    $logStmt->execute([
        $threadId ?: null, 
        $recipientEmail, 
        $replySubject, 
        $bodyHtml, 
        $smtp['email'], 
        $buildData['message_id']
    ]);
    
    // If we only had a fallback thread without a campaign_email_id, we also insert into inbox_messages to show it as a pseudo-sent message
    if (!$threadId && $prospectEmail) {
        $db->prepare("
            INSERT INTO inbox_messages 
            (user_id, smtp_account_id, from_email, to_email, subject, body_text, body_html, received_at, is_read, message_id)
            VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), 1, ?)
        ")->execute([
            $uid, 
            $smtp['id'],
            $smtp['email'], // Outbound reply from us
            $recipientEmail, // To the prospect
            $replySubject, 
            $replyBody, 
            $bodyHtml, 
            $buildData['message_id']
        ]);
    }
    
    echo json_encode([
        'success' => true,
        'message' => 'Reply sent successfully',
        'html' => renderMailBody($bodyHtml),
        'sender' => $senderName,
        'email' => $smtp['email'],
        'date' => date('M j, Y \a\t g:i A')
    ]);

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Could not confirm delivery. Check Sent Emails before retrying.']);
}
