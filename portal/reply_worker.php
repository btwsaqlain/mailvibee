<?php
/**
 * Reply Worker
 * Run this periodically via cron (e.g., every 5-10 minutes)
 * Connects to IMAP, reads incoming emails, parses them, and threads them back to campaigns
 */
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/IMAPHelper.php';
require_once __DIR__ . '/../includes/MimeParser.php';

// Prevent concurrent runs
ignore_user_abort(true);
set_time_limit(0);
$lockFile = sys_get_temp_dir() . '/mailvibee_reply_worker.lock';
$lockHandle = fopen($lockFile, 'c');
if (!flock($lockHandle, LOCK_EX | LOCK_NB)) {
    echo "Worker is already running.\n";
    exit;
}

$db = Database::connect();
$logFile = __DIR__ . '/../uploads/reply_worker.log';
@file_put_contents($logFile, "[" . date('Y-m-d H:i:s') . "] Started Reply Worker\n", FILE_APPEND);
@file_put_contents(__DIR__ . '/reply_worker.lock', time());

// Get active SMTP accounts with IMAP configured
$stmt = $db->query("SELECT * FROM smtp_accounts WHERE is_active = 1 AND imap_host IS NOT NULL AND imap_host != ''");
$accounts = $stmt->fetchAll();

foreach ($accounts as $acc) {
    echo "Checking account: {$acc['email']}...\n";
    @file_put_contents($logFile, "Checking {$acc['email']}\n", FILE_APPEND);

    // Decrypt password
    $decoded = base64_decode($acc['password']);
    $parts = explode('::', $decoded, 2);
    $pwd = (count($parts) === 2) 
        ? @openssl_decrypt($parts[1], 'AES-256-CBC', APP_SECRET, 0, hex2bin($parts[0]))
        : $acc['password'];

    $imap = new IMAPHelper();
    if (!$imap->connect($acc['imap_host'], (int)$acc['imap_port'], $acc['imap_secure'])) {
        @file_put_contents($logFile, "  ✗ Connection failed: " . $imap->lastError . "\n", FILE_APPEND);
        continue;
    }

    if (!$imap->login($acc['email'], $pwd)) {
        @file_put_contents($logFile, "  ✗ Login failed\n", FILE_APPEND);
        $imap->close();
        continue;
    }

    if (!$imap->selectFolder('INBOX')) {
        @file_put_contents($logFile, "  ✗ Select INBOX failed\n", FILE_APPEND);
        $imap->close();
        continue;
    }

    $uidsUnseen = $imap->searchUnseen();
    $uidsRecent = $imap->searchAllRecent(100);
    $uids = array_unique(array_merge($uidsUnseen, $uidsRecent));
    
    if (empty($uids)) {
        @file_put_contents($logFile, "  0 emails to process.\n", FILE_APPEND);
        $imap->close();
        continue;
    }

    foreach ($uids as $uid) {
        $msg = $imap->fetchMessage($uid);
        $parsed = MimeParser::parse($msg);

        // Skip bounce messages which are handled by bounce_worker
        if (preg_match('/mailer-daemon|postmaster|bounce/i', $parsed['from_email'])) {
            continue;
        }

        $parsed['message_id'] = $parsed['message_id'] ?: uniqid('msg_', true) . '@mailvibee.local';

        // Check if already exists before doing heavy lifting
        $checkStmt = $db->prepare("SELECT id FROM inbox_messages WHERE message_id = ? AND user_id = ?");
        $checkStmt->execute([$parsed['message_id'], $acc['user_id']]);
        if ($checkStmt->fetch()) {
            continue; // Already synced
        }

        @file_put_contents($logFile, "  ↳ Syncing email from: {$parsed['from_email']} | Subject: {$parsed['subject']}\n", FILE_APPEND);

        $campaignId = null;
        $campaignEmailId = null;

        // Try to match In-Reply-To or References against sent_emails_log
        $matchId = $parsed['in_reply_to'] ?: $parsed['references'];
        if ($matchId) {
            // Because references can be space separated, extract first or search all
            $matchIds = explode(' ', $matchId);
            $inClause = str_repeat('?,', count($matchIds) - 1) . '?';
            
            $matchStmt = $db->prepare("SELECT campaign_id, campaign_email_id FROM sent_emails_log WHERE message_id IN ($inClause) LIMIT 1");
            $matchStmt->execute($matchIds);
            $match = $matchStmt->fetch();
            
            if ($match) {
                $campaignId = $match['campaign_id'];
                $campaignEmailId = $match['campaign_email_id'];
                
                // Mark as replied
                $db->prepare("UPDATE campaign_emails SET is_replied = 1, status = 'sent' WHERE id = ?")->execute([$campaignEmailId]);
                @file_put_contents($logFile, "    ✓ Matched to Campaign #{$campaignId}, marked as replied.\n", FILE_APPEND);
            } else {
                // Also check if they replied to a previous inbound message in inbox_messages
                $inboxMatchStmt = $db->prepare("SELECT campaign_id, campaign_email_id FROM inbox_messages WHERE message_id IN ($inClause) LIMIT 1");
                $inboxMatchStmt->execute($matchIds);
                $inboxMatch = $inboxMatchStmt->fetch();
                if ($inboxMatch) {
                    $campaignId = $inboxMatch['campaign_id'];
                    $campaignEmailId = $inboxMatch['campaign_email_id'];
                    if ($campaignEmailId) {
                        $db->prepare("UPDATE campaign_emails SET is_replied = 1, status = 'sent' WHERE id = ?")->execute([$campaignEmailId]);
                    }
                    @file_put_contents($logFile, "    ✓ Matched to previous inbox message, linked to Campaign #{$campaignId}.\n", FILE_APPEND);
                }
            }
        }
        
        // If we didn't match via Message-ID, fallback to finding by recipient email (less accurate for threading, but ok for catching replies)
        if (!$campaignId) {
            $fallbackStmt = $db->prepare("
                SELECT ce.campaign_id, ce.id 
                FROM campaign_emails ce
                JOIN campaigns c ON ce.campaign_id = c.id
                WHERE ce.recipient_email = ? AND c.user_id = ?
                ORDER BY ce.sent_at DESC LIMIT 1
            ");
            $fallbackStmt->execute([$parsed['from_email'], $acc['user_id']]);
            $fallback = $fallbackStmt->fetch();
            
            if ($fallback) {
                $campaignId = $fallback['campaign_id'];
                $campaignEmailId = $fallback['id'];
                $db->prepare("UPDATE campaign_emails SET is_replied = 1, status = 'sent' WHERE id = ?")->execute([$campaignEmailId]);
                @file_put_contents($logFile, "    ✓ Fallback matched to Campaign #{$campaignId} by email, marked as replied.\n", FILE_APPEND);
            }
        }

        // Insert into inbox_messages
        $date = !empty($parsed['date']) ? date('Y-m-d H:i:s', strtotime($parsed['date'])) : date('Y-m-d H:i:s');
        
        try {
            $db->prepare("
                INSERT INTO inbox_messages 
                (user_id, smtp_account_id, campaign_id, campaign_email_id, message_id, in_reply_to, from_email, from_name, to_email, subject, body_text, body_html, received_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ")->execute([
                $acc['user_id'], $acc['id'], $campaignId, $campaignEmailId, 
                $parsed['message_id'], $parsed['in_reply_to'], 
                $parsed['from_email'], $parsed['from_name'], $parsed['to_email'], 
                $parsed['subject'], $parsed['body_text'], $parsed['body_html'], $date
            ]);
            
            if ($campaignId) {
                try {
                    $db->prepare("INSERT INTO notifications (user_id, type, message) VALUES (?, 'info', ?)")
                       ->execute([$acc['user_id'], "New reply received from {$parsed['from_email']}."]);
                } catch (Exception $e) {}
            }

            // If it was in unseen, mark it read
            if (in_array($uid, $uidsUnseen)) {
                $imap->markAsRead($uid);
            }
        } catch (PDOException $e) {
            // Ignore duplicate
        }
    }

    // ---------------------------------------------------------
    // SENT FOLDER SYNC: Catch manual replies sent via phone/Gmail
    // ---------------------------------------------------------
    $sentFolder = $imap->findSentFolder();
    if ($sentFolder && $imap->selectFolder($sentFolder)) {
        @file_put_contents($logFile, "  → Syncing Sent folder ($sentFolder)\n", FILE_APPEND);
        $sentUids = $imap->searchAllRecent(20);
        
        foreach ($sentUids as $uid) {
            $rawMsg = $imap->fetchMessage($uid);
            if (!$rawMsg) continue;
            
            $parsed = MimeParser::parse($rawMsg);
            if (empty($parsed['message_id']) || empty($parsed['to_email'])) continue;
            
            // Check if already in sent_emails_log
            $checkStmt = $db->prepare("SELECT 1 FROM sent_emails_log WHERE message_id = ?");
            $checkStmt->execute([$parsed['message_id']]);
            if ($checkStmt->fetchColumn()) {
                continue; // Already processed
            }
            
            $campaignId = null;
            $campaignEmailId = null;
            
            // Try to match to an existing thread using In-Reply-To or References
            $matchIds = [];
            if (!empty($parsed['in_reply_to'])) $matchIds[] = trim($parsed['in_reply_to'], '<>');
            if (!empty($parsed['references'])) {
                foreach ($parsed['references'] as $ref) $matchIds[] = trim($ref, '<>');
            }
            
            if (!empty($matchIds)) {
                $inClause = implode(',', array_fill(0, count($matchIds), '?'));
                // Match against inbox_messages
                $matchStmt = $db->prepare("SELECT campaign_id, campaign_email_id FROM inbox_messages WHERE message_id IN ($inClause) LIMIT 1");
                $matchStmt->execute($matchIds);
                $match = $matchStmt->fetch();
                
                if ($match) {
                    $campaignId = $match['campaign_id'];
                    $campaignEmailId = $match['campaign_email_id'];
                } else {
                    // Match against sent_emails_log
                    $matchStmt2 = $db->prepare("SELECT campaign_id, campaign_email_id FROM sent_emails_log WHERE message_id IN ($inClause) LIMIT 1");
                    $matchStmt2->execute($matchIds);
                    $match2 = $matchStmt2->fetch();
                    if ($match2) {
                        $campaignId = $match2['campaign_id'];
                        $campaignEmailId = $match2['campaign_email_id'];
                    }
                }
            }
            
            $date = !empty($parsed['date']) ? date('Y-m-d H:i:s', strtotime($parsed['date'])) : date('Y-m-d H:i:s');
            
            try {
                $db->prepare("
                    INSERT INTO sent_emails_log 
                    (campaign_id, campaign_email_id, smtp_email, recipient_email, resolved_subject, resolved_body, message_id, sent_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                ")->execute([
                    $campaignId ?: null,
                    $campaignEmailId ?: null,
                    $acc['email'],
                    $parsed['to_email'],
                    $parsed['subject'],
                    $parsed['body_html'] ?: $parsed['body_text'],
                    $parsed['message_id'],
                    $date
                ]);
                @file_put_contents($logFile, "    ✓ Synced external sent email to {$parsed['to_email']} (Matched Thread: " . ($campaignEmailId ?: 'No') . ")\n", FILE_APPEND);
            } catch (PDOException $e) {
                // Ignore duplicate constraints
            }
        }
    }

    $imap->close();
}

@file_put_contents($logFile, "[" . date('Y-m-d H:i:s') . "] Finished Reply Worker\n\n", FILE_APPEND);
flock($lockHandle, LOCK_UN);
fclose($lockHandle);
