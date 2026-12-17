<?php
/**
 * Bounce Worker
 * Run this periodically via cron (e.g., every 5-15 minutes)
 * Connects to IMAP, reads DSN bounces, and updates campaign_emails and suppression_list
 */
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/BounceHandler.php';
require_once __DIR__ . '/../includes/IMAPHelper.php';
require_once __DIR__ . '/../includes/Logger.php';

// Prevent concurrent runs
ignore_user_abort(true);
set_time_limit(0);
$lockFile = sys_get_temp_dir() . '/mailvibee_bounce_worker.lock';
$lockHandle = fopen($lockFile, 'c');
if (!flock($lockHandle, LOCK_EX | LOCK_NB)) {
    echo "Worker is already running.\n";
    exit;
}

$db = Database::connect();
$logFile = __DIR__ . '/../uploads/bounce_worker.log';
@file_put_contents($logFile, "[" . date('Y-m-d H:i:s') . "] Started Bounce Worker\n", FILE_APPEND);
@file_put_contents(__DIR__ . '/bounce_worker.lock', time());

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

    $uids = $imap->searchUnseen();
    if (empty($uids)) {
        @file_put_contents($logFile, "  0 unread emails.\n", FILE_APPEND);
        $imap->close();
        continue;
    }

    foreach ($uids as $uid) {
        $msg = $imap->fetchMessage($uid);
        $bounce = BounceHandler::categorize($msg);

        // If it's not a bounce (unknown), just mark read and skip
        if ($bounce['type'] === BounceHandler::UNKNOWN) {
            $imap->markAsRead($uid);
            continue;
        }

        // Try to extract original recipient email
        $recipient = null;
        
        // Strategy 1: Original-Recipient header in DSN
        if (preg_match('/Original-Recipient: rfc822;\s*([^\s]+)/i', $msg, $m)) {
            $recipient = trim($m[1], '<>');
        } 
        // Strategy 2: Final-Recipient
        elseif (preg_match('/Final-Recipient: rfc822;\s*([^\s]+)/i', $msg, $m)) {
            $recipient = trim($m[1], '<>');
        }
        // Strategy 3: Check "To: " in attached original message
        elseif (preg_match('/To:\s*([^<\n]+<)?([a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,})(>?)/i', $msg, $m)) {
            // Need to make sure it's not our own email
            if (strtolower(trim($m[2])) !== strtolower(trim($acc['email']))) {
                $recipient = trim($m[2]);
            }
        }

        if (!$recipient) {
            @file_put_contents($logFile, "  ? Could not extract recipient from bounce ($uid)\n", FILE_APPEND);
            $imap->markAsRead($uid);
            continue;
        }

        @file_put_contents($logFile, "  ↳ Bounce detected for: $recipient [{$bounce['type']}]\n", FILE_APPEND);

        // Find campaign_emails that we sent to this recipient from this account
        $ceStmt = $db->prepare("
            SELECT ce.id, ce.campaign_id, ce.status, COALESCE(ce.retry_count, 0) as retry_count 
            FROM campaign_emails ce
            JOIN campaigns c ON c.id = ce.campaign_id
            WHERE ce.recipient_email = ? 
              AND ce.smtp_account_id = ? 
              AND ce.status IN ('sent', 'sending', 'pending', 'retry')
            ORDER BY ce.sent_at DESC, ce.id DESC
            LIMIT 1
        ");
        $ceStmt->execute([$recipient, $acc['id']]);
        $ce = $ceStmt->fetch();

        if ($ce) {
            if ($bounce['type'] === BounceHandler::HARD_BOUNCE) {
                // HARD BOUNCE: Mark failed and add to suppression list
                $db->prepare("UPDATE campaign_emails SET status = 'failed', error_message = 'Hard Bounce (Asynchronous)', bounce_type = 'hard' WHERE id = ?")
                   ->execute([$ce['id']]);
                
                try {
                    $db->prepare("INSERT INTO suppression_list (user_id, email, reason) VALUES (?, ?, 'hard_bounce')")
                       ->execute([$acc['user_id'], $recipient]);
                    @file_put_contents($logFile, "    → Added to suppression list\n", FILE_APPEND);
                    
                    $db->prepare("INSERT INTO notifications (user_id, type, message) VALUES (?, 'warning', ?)")
                       ->execute([$acc['user_id'], "Hard bounce from {$recipient} (added to suppression list)."]);
                } catch (PDOException $e) {
                    // Ignore duplicate key error if already suppressed
                }

                // Update campaign stats
                $db->prepare("UPDATE campaigns SET failed_count = failed_count + 1, sent_count = GREATEST(0, sent_count - 1) WHERE id = ?")->execute([$ce['campaign_id']]);
            } 
            elseif ($bounce['type'] === BounceHandler::SOFT_BOUNCE) {
                // SOFT BOUNCE: Schedule retry
                $newRetryCount = $ce['retry_count'] + 1;
                
                if ($newRetryCount >= 4) {
                    // Max retries reached
                    $db->prepare("UPDATE campaign_emails SET status = 'failed', error_message = 'Soft Bounce Max Retries Reached', bounce_type = 'soft' WHERE id = ?")
                       ->execute([$ce['id']]);
                    $db->prepare("UPDATE campaigns SET failed_count = failed_count + 1, sent_count = GREATEST(0, sent_count - 1) WHERE id = ?")->execute([$ce['campaign_id']]);
                    @file_put_contents($logFile, "    → Soft bounce max retries reached, marked failed.\n", FILE_APPEND);
                } else {
                    // Calculate retry interval: 30m, 2h, 24h
                    if ($newRetryCount === 1) $interval = '+30 minutes';
                    elseif ($newRetryCount === 2) $interval = '+2 hours';
                    else $interval = '+1 day';
                    
                    $scheduledAt = date('Y-m-d H:i:s', strtotime($interval));
                    
                    $db->prepare("UPDATE campaign_emails SET status = 'retry', retry_count = ?, scheduled_at = ?, error_message = 'Soft Bounce Delay' WHERE id = ?")
                       ->execute([$newRetryCount, $scheduledAt, $ce['id']]);
                       
                    @file_put_contents($logFile, "    → Soft bounce scheduled for retry ($newRetryCount) at $scheduledAt\n", FILE_APPEND);
                }
            }
        } else {
            @file_put_contents($logFile, "    → No matching sent email found for $recipient\n", FILE_APPEND);
        }

        $imap->markAsDeleted($uid); // Delete the bounce message so we don't process it again
    }

    $imap->expunge();
    $imap->close();
}

@file_put_contents($logFile, "[" . date('Y-m-d H:i:s') . "] Finished Bounce Worker\n\n", FILE_APPEND);
flock($lockHandle, LOCK_UN);
fclose($lockHandle);
