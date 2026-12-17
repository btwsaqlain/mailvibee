<?php
/**
 * MailVibee Email Worker - Production Hardened
 * 
 * Fixes from latest log:
 * 1. ALWAYS enforce delay before each email (not just first email of batch)
 * 2. MySQL GET_LOCK() as primary lock (flock unreliable on Hostinger NFS)
 * 3. Bad SMTP detected and disabled even on script death
 * 4. Detect stuck 'sending' emails on worker start and recover
 */

ignore_user_abort(true);
set_time_limit(0);
@ini_set('max_execution_time', 0);
@ini_set('memory_limit', '256M');


require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/worker_auth.php';
require_once __DIR__ . '/../includes/BounceHandler.php';
require_once __DIR__ . '/../includes/Logger.php';
require_once __DIR__ . '/../includes/SMTPHelper.php';
require_once __DIR__ . '/../includes/IMAPHelper.php';

// ──────────────── CONFIG ────────────────
$BATCH_TIME_LIMIT  = 80;
$BATCH_EMAIL_LIMIT = 10;
$BATCH_BUFFER      = 5;
$MAX_EMAIL_RETRIES = 2;
$MAX_CONSEC_ERRORS = 5;
$EMAIL_HARD_TIMEOUT = 25;
$STUCK_SENDING_SECONDS = 90;  // Reset 'sending' emails older than this

// ──────────────── VALIDATE ────────────────
if (php_sapi_name() === 'cli') {
    $options = getopt("", ["campaign_id:", "resume:"]);
    if (isset($options['campaign_id'])) $_GET['campaign_id'] = $options['campaign_id'];
    if (isset($options['resume'])) $_GET['resume'] = $options['resume'];
}

$campaignId = (int)($_GET['campaign_id'] ?? $_POST['campaign_id'] ?? 0);
$resumeMode = !empty($_GET['resume']) || !empty($_POST['resume']);
$uid = $_SESSION['user_id'] ?? null;

if (!$campaignId) { http_response_code(400); die('No campaign ID'); }

$internal = PHP_SAPI === 'cli' || ($resumeMode && signedWorkerRequest($campaignId));
if (!$internal) requireWorkerPost();
$db = Database::connect();

if ($internal) {
    $stmt = $db->prepare("SELECT user_id FROM campaigns WHERE id = ?");
    $stmt->execute([$campaignId]);
    $row = $stmt->fetch();
    if ($row) $uid = (int)$row['user_id'];
}

if (!$uid) { http_response_code(401); die('Not authenticated'); }

$stmt = $db->prepare("SELECT * FROM campaigns WHERE id = ? AND user_id = ?");
$stmt->execute([$campaignId, $uid]);
$campaign = $stmt->fetch();
if (!$campaign) { http_response_code(404); die('Campaign not found'); }

if (in_array($campaign['status'], ['completed', 'failed'])) {
    echo 'already_' . $campaign['status'];
    exit;
}

// ──────────────── ACQUIRE MYSQL LOCK ────────────────
// MySQL GET_LOCK is reliable across all hosts (unlike flock on NFS)
$lockName = "mailvibee_campaign_$campaignId";
$lockStmt = $db->prepare("SELECT GET_LOCK(?, 0) AS got");
$lockStmt->execute([$lockName]);
$gotLock = (int)$lockStmt->fetchColumn();

if ($gotLock !== 1) {
    echo 'already_running';
    exit;
}

// Recheck after locking. Automatic retries must respect pauses and future drafts.
$eligible = $resumeMode
    ? "status = 'draft' AND scheduled_send_time IS NOT NULL AND scheduled_send_time <= UTC_TIMESTAMP()"
    : "status IN ('draft','paused')";
$claim = $db->prepare("UPDATE campaigns SET status = 'running' WHERE id = ? AND user_id = ? AND $eligible");
$claim->execute([$campaignId, $uid]);
$state = $db->prepare('SELECT status FROM campaigns WHERE id = ? AND user_id = ?');
$state->execute([$campaignId, $uid]);
if ($state->fetchColumn() !== 'running') {
    $db->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]);
    exit('Campaign is not running');
}
// Also create a file lock for monitoring (heartbeat)
$lockFile = __DIR__ . "/../uploads/campaign_{$campaignId}.lock";
@file_put_contents($lockFile, time());

// Respond to browser immediately
if (!$resumeMode) {
    echo 'started';
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    } else {
        @header('Connection: close');
        @header('Content-Length: ' . ob_get_length());
        @ob_end_flush(); @ob_flush(); @flush();
    }
}

// Add retry_count column if missing
try { $db->exec("ALTER TABLE campaign_emails ADD COLUMN retry_count TINYINT UNSIGNED DEFAULT 0"); } catch (PDOException $e) {}

// Register shutdown function to ALWAYS release lock
register_shutdown_function('cleanup_worker', $campaignId);

// ──────────────── BACKGROUND PROCESSING ────────────────

$errorLog = __DIR__ . "/../uploads/worker_error_{$campaignId}.log";

if (!$resumeMode) {
    @file_put_contents($errorLog, "=== Campaign {$campaignId} STARTED " . date('Y-m-d H:i:s') . " ===\n");
} else {
    @file_put_contents($errorLog, "--- Batch " . date('H:i:s') . " ---\n", FILE_APPEND);
}

Logger::init($db);


// ──────────────── RECOVER STUCK 'SENDING' EMAILS ────────────────
// If previous workers died mid-send, those emails are stuck in 'sending' state
try {
    $db->prepare("UPDATE campaign_email_steps SET status = 'pending' WHERE status = 'sending' AND campaign_email_id IN (SELECT id FROM campaign_emails WHERE campaign_id = ?)")->execute([$campaignId]);
    $stuckStmt = $db->prepare("
        UPDATE campaign_emails 
        SET status = 'pending'
        WHERE campaign_id = ? AND status = 'sending'
    ");
    $stuckStmt->execute([$campaignId]);
    $recovered = $stuckStmt->rowCount();
    if ($recovered > 0) {
        @file_put_contents($errorLog, "♻ Recovered {$recovered} stuck emails (worker likely died mid-send)\n", FILE_APPEND);
    }
} catch (Exception $e) {}

// ──────────────── LOAD SMTP ACCOUNTS ────────────────
$smtpStmt = $db->prepare("SELECT * FROM smtp_accounts WHERE user_id = ? AND is_active = 1 ORDER BY id");
$smtpStmt->execute([$uid]);
$smtpAccounts = $smtpStmt->fetchAll();

if (empty($smtpAccounts)) {
    @file_put_contents($errorLog, "ERROR: No active SMTP accounts\n", FILE_APPEND);
    $db->prepare("UPDATE campaigns SET status = 'paused' WHERE id = ?")->execute([$campaignId]);
    exit;
}

// Build rotation
$smtpByDomain = [];
foreach ($smtpAccounts as $smtp) {
    $domain = substr(strrchr($smtp['email'], '@'), 1);
    $smtpByDomain[$domain][] = $smtp;
}
ksort($smtpByDomain);

$smtpRotation = [];
$maxPerDomain = max(array_map('count', $smtpByDomain));
for ($i = 0; $i < $maxPerDomain; $i++) {
    foreach ($smtpByDomain as $domain => $accounts) {
        if (isset($accounts[$i])) $smtpRotation[] = $accounts[$i];
    }
}

if (!$resumeMode) {
    @file_put_contents($errorLog, "ROTATION (" . count($smtpByDomain) . " domains, " . count($smtpRotation) . " accounts):\n", FILE_APPEND);
    foreach ($smtpRotation as $i => $acc) {
        @file_put_contents($errorLog, "  [" . ($i+1) . "] " . $acc['email'] . "\n", FILE_APPEND);
    }
}

// Load attachments
$attachments = [];
$attachPath = $campaign['attachment_path'] ?? '';
if (!empty($attachPath)) {
    if (file_exists($attachPath) && is_readable($attachPath)) {
        $attachments[] = ['path' => $attachPath, 'name' => $campaign['attachment_name'] ?: basename($attachPath)];
    } else {
        $altPath = __DIR__ . '/../uploads/' . basename($attachPath);
        if (file_exists($altPath) && is_readable($altPath)) {
            $attachments[] = ['path' => $altPath, 'name' => $campaign['attachment_name'] ?: basename($altPath)];
        }
    }
}

$userStmt = $db->prepare("SELECT signature FROM users WHERE id = ?");
$userStmt->execute([$uid]);
$userSignature = $userStmt->fetchColumn() ?: '';

// ──────────────── SEED INITIAL STEPS ────────────────
// For any pending email that doesn't have a step record, assign Step 1
try {
    $firstStepStmt = $db->prepare("SELECT id FROM campaign_steps WHERE campaign_id = ? ORDER BY step_number ASC LIMIT 1");
    $firstStepStmt->execute([$campaignId]);
    $firstStepId = $firstStepStmt->fetchColumn();

    if ($firstStepId) {
        $seedStmt = $db->prepare("
            INSERT INTO campaign_email_steps (campaign_email_id, campaign_step_id, status, scheduled_at)
            SELECT ce.id, ?, 'pending', ce.scheduled_at
            FROM campaign_emails ce
            LEFT JOIN campaign_email_steps ces ON ces.campaign_email_id = ce.id
            WHERE ce.campaign_id = ? AND ces.id IS NULL AND ce.status IN ('pending', 'retry', 'sending')
        ");
        $seedStmt->execute([$firstStepId, $campaignId]);
        $seeded = $seedStmt->rowCount();
        if ($seeded > 0) @file_put_contents($errorLog, "Seeded {$seeded} initial steps.\n", FILE_APPEND);
    }
} catch (Exception $e) {}

// ──────────────── BATCH LOOP ────────────────
$delaySeconds = max(25, (int)($campaign['delay_seconds'] ?? 35));
$batchStartTime = time();
$batchEmailCount = 0;
$consecutiveErrors = 0;
$disabledAccounts = [];

try {
    while (true) {
        // ── SAFETY: Reconnect if MySQL connection died ──
        try {
            $db->query("SELECT 1");  // Test connection
        } catch (PDOException $e) {
            if (strpos($e->getMessage(), '2006') !== false || strpos($e->getMessage(), 'gone away') !== false) {
                $db = Database::reconnect();
                @file_put_contents($errorLog, "  ⚠ MySQL reconnected (connection was dead)\n", FILE_APPEND);
            }
        }
        
        // ── Check batch limits & chain if needed ──
        $elapsed = time() - $batchStartTime;
        if ($batchEmailCount >= $BATCH_EMAIL_LIMIT) {
            @file_put_contents($errorLog, "[BATCH] {$batchEmailCount} emails done, chaining...\n", FILE_APPEND);
            chain_and_exit($campaignId, $lockName);
        }
        
        $estimatedNext = $elapsed + $delaySeconds + $BATCH_BUFFER;
        if ($batchEmailCount > 0 && $estimatedNext > $BATCH_TIME_LIMIT) {
            @file_put_contents($errorLog, "[BATCH] Time {$elapsed}s, chaining...\n", FILE_APPEND);
            chain_and_exit($campaignId, $lockName);
        }

        // DB heartbeat
        try { $db->query("SELECT 1"); } 
        catch (PDOException $e) {
            $db = Database::connect();
        }

        // ── Fetch up to 20 pending emails to allow skipping busy ones ──
        $db->beginTransaction();
        try {
            $pendingStmt = $db->prepare("
                SELECT ces.id as step_record_id, ces.campaign_email_id, ces.campaign_step_id, ces.retry_count,
                       ce.recipient_email, ce.recipient_name, ce.variables_json, ce.track_hash, ce.variant, ce.is_replied, ce.smtp_account_id,
                       cs.step_number, cs.subject as step_subject, cs.body_html as step_body
                FROM campaign_email_steps ces
                JOIN campaign_emails ce ON ces.campaign_email_id = ce.id
                JOIN campaign_steps cs ON ces.campaign_step_id = cs.id
                WHERE ce.campaign_id = ? 
                  AND ces.status IN ('pending', 'retry')
                  AND (ces.scheduled_at IS NULL OR ces.scheduled_at <= NOW())
                  AND ce.status NOT IN ('skipped', 'pending_winner', 'failed')
                ORDER BY ces.scheduled_at ASC, ces.id ASC LIMIT 20
                FOR UPDATE
            ");
            $pendingStmt->execute([$campaignId]);
            $pendingEmails = $pendingStmt->fetchAll();
            
            $pe = null;
            $acc = null;
            
            if (empty($pendingEmails)) {
                // ── A/B Testing Winner Calculation ──
                $waitStmt = $db->prepare("SELECT COUNT(*) FROM campaign_emails WHERE campaign_id = ? AND status = 'pending_winner'");
                $waitStmt->execute([$campaignId]);
                $waitCount = (int)$waitStmt->fetchColumn();

                if ($waitCount > 0) {
                    $abWaitHours = (int)($campaign['ab_wait_hours'] ?? 24);
                    $lastTestStmt = $db->prepare("SELECT UNIX_TIMESTAMP(MAX(sent_at)) FROM campaign_emails WHERE campaign_id = ? AND status = 'sent' AND variant IN ('A','B','C')");
                    $lastTestStmt->execute([$campaignId]);
                    $lastTestSentUnix = (int)$lastTestStmt->fetchColumn();

                    if ($lastTestSentUnix > 0 && time() >= ($lastTestSentUnix + ($abWaitHours * 3600))) {
                        @file_put_contents($errorLog, "=== A/B TEST WAIT ELAPSED. CALCULATING WINNER ===\n", FILE_APPEND);
                        $winStmt = $db->prepare("SELECT variant, SUM(open_count) as opens FROM campaign_emails WHERE campaign_id = ? AND variant IN ('A','B','C') GROUP BY variant ORDER BY opens DESC, variant ASC LIMIT 1");
                        $winStmt->execute([$campaignId]);
                        $winnerRow = $winStmt->fetch();
                        $winStmt->closeCursor();
                        
                        $winnerVariant = $winnerRow ? $winnerRow['variant'] : 'A';
                        
                        $db->prepare("UPDATE campaigns SET ab_winner = ? WHERE id = ?")->execute([$winnerVariant, $campaignId]);
                        $db->prepare("UPDATE campaign_emails SET status = 'pending', variant = ? WHERE campaign_id = ? AND status = 'pending_winner'")->execute([$winnerVariant, $campaignId]);
                           
                        $db->commit();
                        @file_put_contents($errorLog, "  Winner is Variant {$winnerVariant}. Resuming...\n", FILE_APPEND);
                        continue;
                    } else {
                        $db->commit();
                        $timeLeft = ($lastTestSentUnix > 0) ? (($lastTestSentUnix + ($abWaitHours * 3600)) - time()) : 0;
                        @file_put_contents($errorLog, "=== WAITING FOR A/B TEST WINNER ({$timeLeft}s left) ===\n", FILE_APPEND);
                        break;
                    }
                }

                $db->commit();
                
                // Check if there are future steps before marking as completed
                $futureStmt = $db->prepare("
                    SELECT COUNT(*) FROM campaign_email_steps ces
                    JOIN campaign_emails ce ON ces.campaign_email_id = ce.id
                    WHERE ce.campaign_id = ? 
                      AND ces.status IN ('pending', 'retry')
                      AND ce.status NOT IN ('skipped', 'pending_winner', 'failed')
                ");
                $futureStmt->execute([$campaignId]);
                $futureCount = (int)$futureStmt->fetchColumn();
                
                if ($futureCount > 0) {
                    @file_put_contents($errorLog, "=== WAITING FOR SCHEDULED EMAILS ({$futureCount} future steps) ===\n", FILE_APPEND);
                    // Do NOT mark as completed, just pause this worker until the schedule arrives
                    break;
                }

                $db->prepare("UPDATE campaigns SET status = 'completed', completed_at = NOW() WHERE id = ?")->execute([$campaignId]);
                
                // Add notification
                try {
                    $campaignName = $campaign['name'] ?? 'Campaign';
                    $db->prepare("INSERT INTO notifications (user_id, type, message) VALUES (?, 'success', ?)")
                       ->execute([$uid, "Campaign '{$campaignName}' has completed."]);
                } catch (Exception $e) {}

                @file_put_contents($errorLog, "=== CAMPAIGN COMPLETED ===\n", FILE_APPEND);
                break;
            }

            // Calculate Smart Offset for Step 1 Domain Rotation
            $stmtRank = $db->query("SELECT id FROM campaigns WHERE status = 'running' ORDER BY id ASC");
            $runningCampaigns = $stmtRank->fetchAll(PDO::FETCH_COLUMN);
            $rank = array_search($campaignId, $runningCampaigns);
            if ($rank === false) $rank = 0;
            
            $cnt = $db->prepare("SELECT sent_count, failed_count FROM campaigns WHERE id = ?");
            $cnt->execute([$campaignId]);
            $cntRow = $cnt->fetch();
            $cnt->closeCursor();
            $totalDone = (int)$cntRow['sent_count'] + (int)$cntRow['failed_count'];
            
            $step1RotIdx = ($totalDone + $rank) % count($smtpRotation);

            // Loop through pending emails to find one whose SMTP account is free
            foreach ($pendingEmails as $candidateEmail) {
                $actualDelay = mt_rand($delaySeconds, $delaySeconds + 40);
                
                $candidateAcc = null;
                if (!empty($candidateEmail['smtp_account_id'])) {
                    // Follow-up: must use specific account
                    foreach ($smtpRotation as $sa) {
                        if ($sa['id'] == $candidateEmail['smtp_account_id']) { $candidateAcc = $sa; break; }
                    }
                    if (!$candidateAcc || in_array($candidateAcc['id'], $disabledAccounts)) {
                        // Original SMTP missing/disabled. Mark failed.
                        $db->prepare("UPDATE campaign_email_steps SET status = 'failed', error_message = 'Original SMTP disabled' WHERE id = ?")->execute([$candidateEmail['step_record_id']]);
                        $db->prepare("UPDATE campaign_emails SET status = 'failed', error_message = 'Original SMTP disabled (Thread broken)', bounce_type = 'unknown' WHERE id = ?")->execute([$candidateEmail['campaign_email_id']]);
                        $db->prepare("UPDATE campaigns SET failed_count = failed_count + 1 WHERE id = ?")->execute([$campaignId]);
                        continue;
                    }
                } else {
                    // Step 1: use calculated offset rotation
                    $candidateAcc = null;
                    for ($tries = 0; $tries < count($smtpRotation); $tries++) {
                        $testAcc = $smtpRotation[$step1RotIdx];
                        if (!in_array($testAcc['id'], $disabledAccounts)) {
                            $candidateAcc = $testAcc;
                            break;
                        }
                        $step1RotIdx = ($step1RotIdx + 1) % count($smtpRotation);
                    }
                    if (!$candidateAcc) {
                        // All accounts disabled
                        if (count($disabledAccounts) === count($smtpRotation)) {
                            $db->prepare("UPDATE campaign_email_steps SET status = 'pending' WHERE id = ?")->execute([$candidateEmail['step_record_id']]);
                            $db->prepare("UPDATE campaign_emails SET status = 'pending' WHERE id = ?")->execute([$candidateEmail['campaign_email_id']]);
                            $db->prepare("UPDATE campaigns SET status = 'paused' WHERE id = ?")->execute([$campaignId]);
                            @file_put_contents($errorLog, "✗ All SMTP disabled. Pausing campaign.\n", FILE_APPEND);
                            break 2; // Break out of BOTH foreach and while(true)
                        } else {
                            continue;
                        }
                    }
                    $step1RotIdx = ($step1RotIdx + 1) % count($smtpRotation);
                }

                if ($candidateAcc) {
                    $pe = $candidateEmail;
                    $acc = $candidateAcc;

                    // Apply Campaign-Level Delay Check
                    $lastCampSentStmt = $db->prepare("SELECT UNIX_TIMESTAMP(MAX(sent_at)) FROM campaign_emails WHERE campaign_id = ? AND status IN ('sent', 'sending')");
                    $lastCampSentStmt->execute([$campaignId]);
                    $lsCamp = (int)$lastCampSentStmt->fetchColumn();
                    $lastCampSentStmt->closeCursor();

                    if ($lsCamp > 0) {
                        $timeSinceCamp = time() - $lsCamp;
                        if ($timeSinceCamp < $actualDelay) {
                            $waitSecs = $actualDelay - $timeSinceCamp;
                            sleep_with_heartbeat($waitSecs);
                        }
                    }
                    break;
                }
            }
            
            if (!$pe) {
                $db->rollBack();
                // All available pending emails are currently locked by global SMTP delays.
                // Sleep and try again shortly to let other campaigns finish.
                sleep_with_heartbeat(5);
                continue;
            }
            
            $db->prepare("UPDATE campaign_email_steps SET status = 'sending', retry_count = retry_count + 1 WHERE id = ?")
               ->execute([$pe['step_record_id']]);
            $db->prepare("UPDATE campaign_emails SET status = 'sending', smtp_account_id = ?, sent_at = NOW() WHERE id = ?")
               ->execute([$acc['id'], $pe['campaign_email_id']]);
            $db->commit();
            $pe['retry_count'] = ($pe['retry_count'] ?? 0) + 1;
        } catch (Exception $e) {
            $db->rollBack();
            throw $e;
        }

        // ── Kill Switch (Replied) ──
        if ($pe['is_replied'] == 1) {
            $db->prepare("UPDATE campaign_email_steps SET status = 'skipped' WHERE id = ?")->execute([$pe['step_record_id']]);
            $db->prepare("UPDATE campaign_emails SET status = 'replied' WHERE id = ?")->execute([$pe['campaign_email_id']]);
            @file_put_contents($errorLog, "✓ Email #{$pe['campaign_email_id']} → REPLIED (Skipping further steps)\n", FILE_APPEND);
            $batchEmailCount++;
            continue;
        }

        if ($pe['retry_count'] > $MAX_EMAIL_RETRIES) {
            $db->prepare("UPDATE campaign_email_steps SET status = 'failed', error_message = ? WHERE id = ?")
               ->execute(['Exceeded max retries', $pe['step_record_id']]);
            $db->prepare("UPDATE campaign_emails SET status = 'failed', error_message = ?, bounce_type = 'unknown' WHERE id = ?")
               ->execute(['Exceeded max retries', $pe['campaign_email_id']]);
            $db->prepare("UPDATE campaigns SET failed_count = failed_count + 1 WHERE id = ?")->execute([$campaignId]);
            @file_put_contents($errorLog, "✗ Email #{$pe['campaign_email_id']} → MAX RETRIES EXCEEDED\n", FILE_APPEND);
            $batchEmailCount++;
            continue;
        }

        // ── Suppression List Check ──
        $suppressionStmt = $db->prepare("SELECT reason FROM suppression_list WHERE email = ? AND user_id = ?");
        $suppressionStmt->execute([$pe['recipient_email'], $campaign['user_id']]);
        $isSuppressed = $suppressionStmt->fetch();
        $suppressionStmt->closeCursor();
        if ($isSuppressed) {
            $db->prepare("UPDATE campaign_email_steps SET status = 'failed', error_message = 'Suppressed' WHERE id = ?")->execute([$pe['step_record_id']]);
            $db->prepare("UPDATE campaign_emails SET status = 'failed', error_message = 'Suppressed (Hard Bounce)', bounce_type = 'hard' WHERE id = ?")
               ->execute([$pe['campaign_email_id']]);
            $db->prepare("UPDATE campaigns SET failed_count = failed_count + 1 WHERE id = ?")->execute([$campaignId]);
            @file_put_contents($errorLog, "✗ Email #{$pe['campaign_email_id']} → SUPPRESSED\n", FILE_APPEND);
            $batchEmailCount++;
            continue;
        }

        // ── MX Record Check ──
        static $mxCache = [];
        $recipientDomain = substr(strrchr($pe['recipient_email'], '@'), 1);
        
        if (!isset($mxCache[$recipientDomain])) {
            $mxCache[$recipientDomain] = checkdnsrr($recipientDomain, 'MX');
        }
        
        if (!$mxCache[$recipientDomain]) {
            $db->prepare("UPDATE campaign_email_steps SET status = 'failed', error_message = 'Invalid MX' WHERE id = ?")->execute([$pe['step_record_id']]);
            $db->prepare("UPDATE campaign_emails SET status = 'failed', error_message = ?, bounce_type = 'Invalid MX' WHERE id = ?")
               ->execute(['Domain MX record not found', $pe['campaign_email_id']]);
            $db->prepare("UPDATE campaigns SET failed_count = failed_count + 1 WHERE id = ?")->execute([$campaignId]);
            @file_put_contents($errorLog, "✗ Email #{$pe['campaign_email_id']} → INVALID MX RECORD ({$recipientDomain})\n", FILE_APPEND);
            $batchEmailCount++;
            continue;
        }

        // ── Find rotIdx for logging ──
        $rotIdx = 0;
        if ($acc) {
            foreach ($smtpRotation as $idx => $candidate) {
                if ($candidate['id'] == $acc['id']) {
                    $rotIdx = $idx;
                    break;
                }
            }
        }

        if (!$acc) {
            @file_put_contents($errorLog, "✗ All SMTP disabled. Pausing campaign.\n", FILE_APPEND);
            $db->prepare("UPDATE campaign_email_steps SET status = 'pending' WHERE id = ?")->execute([$pe['step_record_id']]);
            $db->prepare("UPDATE campaign_emails SET status = 'pending' WHERE id = ?")->execute([$pe['campaign_email_id']]);
            $db->prepare("UPDATE campaigns SET status = 'paused' WHERE id = ?")->execute([$campaignId]);
            break;
        }

        $accDomain = substr(strrchr($acc['email'], '@'), 1);

        @file_put_contents($errorLog, sprintf("[%s] Email #%d (Step %d) → %s | via %s [%d/%d]\n",
            date('H:i:s'), $pe['campaign_email_id'], $pe['step_number'], $pe['recipient_email'], $acc['email'], $rotIdx + 1, count($smtpRotation)
        ), FILE_APPEND);

        $smtpPassword = decryptPassword($acc['password']);

        // Personalize
        $vars = json_decode($pe['variables_json'] ?? '{}', true) ?: [];
        $vars['signature'] = $userSignature;
        $body = $pe['step_body'];
        
        $subject = $pe['step_subject'];
        if ($pe['step_number'] == 1 && !empty($campaign['ab_test_enabled']) && !empty($pe['variant'])) {
            $abVariants = json_decode($campaign['ab_variants'] ?? '{}', true) ?: [];
            if (!empty($abVariants[$pe['variant']])) {
                $subject = $abVariants[$pe['variant']];
            }
        }
        foreach ($vars as $key => $val) {
            $body = str_replace('${' . $key . '}', $val, $body);
            $subject = str_replace('${' . $key . '}', $val, $subject);
        }

        $senderName = trim($acc['sender_name'] ?? '');
        if (empty($senderName)) {
            $localPart = explode('@', $acc['email'])[0];
            $senderName = ucwords(str_replace(['.', '_', '-'], ' ', $localPart));
        }
        
        $lastMessageId = null;
        if ($pe['step_number'] > 1) {
            $lastMsgStmt = $db->prepare("SELECT message_id FROM sent_emails_log WHERE campaign_email_id = ? ORDER BY sent_at DESC LIMIT 1");
            $lastMsgStmt->execute([$pe['campaign_email_id']]);
            $lastMessageId = $lastMsgStmt->fetchColumn();
        }

        $buildData = EmailMessageBuilder::build([
            'from' => $acc['email'], 'from_name' => $senderName,
            'to' => $pe['recipient_email'], 'to_name' => $pe['recipient_name'] ?? '',
            'subject' => $subject, 'domain' => $accDomain,
            'html_body' => $body, 'attachments' => $attachments,
            'in_reply_to' => $lastMessageId,
            'references' => $lastMessageId,
            // TRACKING PARAMETERS
            'email_id' => $pe['campaign_email_id'],
            'user_id' => $uid,
            'track_opens' => (bool)$campaign['track_opens'],
            'track_clicks' => (bool)$campaign['track_clicks'],
            'app_secret' => defined('APP_SECRET') ? APP_SECRET : '',
            'app_url' => defined('APP_URL') ? APP_URL : '',
        ]);
        
        $message = $buildData['raw'];
        $messageId = $buildData['message_id'];

        // ── SEND with tight timeout and Global Stagger ──
        $success = false; $errorMsg = '';
        
        // Enforce 20-second Global Server Stagger BEFORE connecting
        $lockStmt = $db->query("SELECT GET_LOCK('mailvibee_global_send_stagger', 30)");
        $lockStmt->fetch();
        $lockStmt->closeCursor();
        $globalLockFile = __DIR__ . '/../uploads/global_send_stagger.lock';
        if (file_exists($globalLockFile)) {
            $timeSinceGlobal = time() - filemtime($globalLockFile);
            if ($timeSinceGlobal < 20) {
                sleep_with_heartbeat(20 - $timeSinceGlobal);
            }
        }
        @touch($globalLockFile);
        $db->query("SELECT RELEASE_LOCK('mailvibee_global_send_stagger')")->fetch();
        
        $sendStart = time();
        try {
            $smtp = new SMTPHelper();
            if (!$smtp->connect($acc['smtp_host'], (int)$acc['smtp_port'], $acc['smtp_secure'])) {
                throw new Exception($smtp->lastError);
            }
            $smtp->setTimeout(8);  // Tight 8s timeout per SMTP response
            $smtp->ehlo();
            if ((int)$acc['smtp_port'] === 587 || strtolower($acc['smtp_secure']) === 'tls') {
                try { $smtp->startTLS(); } catch (Exception $e) {}
            }
            if (time() - $sendStart > $EMAIL_HARD_TIMEOUT) throw new Exception("Hard timeout exceeded");
            $smtp->authenticate($acc['email'], $smtpPassword);
            $smtp->mailFrom($acc['email']);
            $smtp->rcptTo($pe['recipient_email']);
            $smtp->data($message);
            $smtp->quit();
            $success = true;
            $consecutiveErrors = 0;
        } catch (Exception $e) {
            $errorMsg = $e->getMessage();
            $consecutiveErrors++;
            if (isset($smtp)) $smtp->quit();
        }

        $sendDuration = time() - $sendStart;

        // ── SAFETY: Reconnect if MySQL connection died during SMTP wait ──
        try {
            $db->query("SELECT 1");
        } catch (PDOException $e) {
            if (strpos($e->getMessage(), '2006') !== false || strpos($e->getMessage(), 'gone away') !== false) {
                $db = Database::reconnect();
                @file_put_contents($errorLog, "  ⚠ MySQL reconnected (after SMTP send/timeout)\n", FILE_APPEND);
            }
        }

        if ($success) {
            // Append to IMAP Sent folder if configured
            if (!empty($acc['imap_host'])) {
                try {
                    $imap = new IMAPHelper();
                    if ($imap->connect($acc['imap_host'], (int)($acc['imap_port'] ?: 993), $acc['imap_secure'] ?: 'ssl')) {
                        if ($imap->login($acc['email'], $smtpPassword)) {
                            $sentFolder = $imap->findSentFolder();
                            if ($sentFolder) {
                                $imap->append($sentFolder, $message);
                            }
                        }
                        $imap->close();
                    }
                } catch (Exception $e) {
                    @file_put_contents($errorLog, "  ⚠ IMAP Append failed: " . $e->getMessage() . "\n", FILE_APPEND);
                }
            }

            $db->prepare("UPDATE campaign_email_steps SET status = 'sent', sent_at = NOW() WHERE id = ?")
               ->execute([$pe['step_record_id']]);
            
            // Check for next step
            $nextStepStmt = $db->prepare("SELECT id, delay_days FROM campaign_steps WHERE campaign_id = ? AND step_number = ?");
            $nextStepStmt->execute([$campaignId, $pe['step_number'] + 1]);
            $nextStep = $nextStepStmt->fetch();
            $nextStepStmt->closeCursor();

            if ($nextStep) {
                // Schedule next step
                $db->prepare("INSERT INTO campaign_email_steps (campaign_email_id, campaign_step_id, status, scheduled_at) VALUES (?, ?, 'pending', DATE_ADD(NOW(), INTERVAL ? DAY))")
                   ->execute([$pe['campaign_email_id'], $nextStep['id'], (int)$nextStep['delay_days']]);
                   
                $db->prepare("UPDATE campaign_emails SET status = 'pending', smtp_account_id = ?, sent_at = NOW() WHERE id = ?")
                   ->execute([$acc['id'], $pe['campaign_email_id']]);
            } else {
                // Sequence completed
                $db->prepare("UPDATE campaign_emails SET status = 'sent', smtp_account_id = ?, sent_at = NOW() WHERE id = ?")
                   ->execute([$acc['id'], $pe['campaign_email_id']]);
            }

            if ($pe['step_number'] == 1) {
                $db->prepare("UPDATE campaigns SET sent_count = sent_count + 1 WHERE id = ?")->execute([$campaignId]);
            }
            
            // Record the resolved email preview for the sent emails log
            try {
                $db->prepare("INSERT INTO sent_emails_log (campaign_email_id, campaign_id, recipient_email, resolved_subject, resolved_body, smtp_email, message_id, sent_at) VALUES (?, ?, ?, ?, ?, ?, ?, NOW())")
                   ->execute([$pe['campaign_email_id'], $campaignId, $pe['recipient_email'], $subject, $body, $acc['email'], $messageId]);
            } catch (PDOException $e) { }
            
            @file_put_contents($errorLog, "  ✓ SENT Step {$pe['step_number']}" . (!empty($attachments) ? " (+attachment)" : "") . " [{$sendDuration}s]\n", FILE_APPEND);
        } else {
            $bounce = BounceHandler::categorize($errorMsg);
            
            // Check current retry count
            $retryStmt = $db->prepare("SELECT COALESCE(retry_count, 0) AS retry_count FROM campaign_email_steps WHERE id = ?");
            $retryStmt->execute([$pe['step_record_id']]);
            $retryCount = (int)$retryStmt->fetchColumn();
            
            if ($retryCount < $MAX_EMAIL_RETRIES) {
                // RETRY
                $db->prepare("UPDATE campaign_email_steps SET status = 'retry', retry_count = retry_count + 1, error_message = ? WHERE id = ?")
                   ->execute([$errorMsg, $pe['step_record_id']]);
                $db->prepare("UPDATE campaign_emails SET status = 'retry', error_message = ? WHERE id = ?")
                   ->execute([$errorMsg, $pe['campaign_email_id']]);
                @file_put_contents($errorLog, "  ⟲ RETRY #" . ($retryCount + 1) . " [{$bounce['type']}] [{$sendDuration}s]: $errorMsg\n", FILE_APPEND);
            } else {
                // PERMANENT FAIL
                $db->prepare("UPDATE campaign_email_steps SET status = 'failed', error_message = ?, bounce_type = ? WHERE id = ?")
                   ->execute([$errorMsg, $bounce['type'], $pe['step_record_id']]);
                $db->prepare("UPDATE campaign_emails SET status = 'failed', smtp_account_id = ?, error_message = ?, bounce_type = ? WHERE id = ?")
                   ->execute([$acc['id'], $errorMsg, $bounce['type'], $pe['campaign_email_id']]);
                if ($pe['step_number'] > 1) {
                    $db->prepare("UPDATE campaigns SET failed_count = failed_count + 1, sent_count = GREATEST(0, sent_count - 1) WHERE id = ?")->execute([$campaignId]);
                } else {
                    $db->prepare("UPDATE campaigns SET failed_count = failed_count + 1 WHERE id = ?")->execute([$campaignId]);
                }
                @file_put_contents($errorLog, "  ✗ FAILED (after $MAX_EMAIL_RETRIES retries) [{$bounce['type']}] [{$sendDuration}s]: $errorMsg\n", FILE_APPEND);
            }
            
            if (!empty($bounce['should_disable_smtp'])) {
                $db->prepare("UPDATE smtp_accounts SET is_active = 0 WHERE id = ?")->execute([$acc['id']]);
                $disabledAccounts[] = $acc['id'];
                @file_put_contents($errorLog, "  ⚠ AUTO-DISABLED SMTP: {$acc['email']}\n", FILE_APPEND);
                try {
                    $db->prepare("INSERT INTO notifications (user_id, type, message) VALUES (?, 'error', ?)")
                       ->execute([$uid, "SMTP '{$acc['email']}' was automatically disabled due to connection errors."]);
                } catch (Exception $e) {}
            }
        }

        $batchEmailCount++;
        @file_put_contents($lockFile, time()); // heartbeat

        if ($consecutiveErrors >= $MAX_CONSEC_ERRORS) {
            $db->prepare("UPDATE campaigns SET status = 'paused' WHERE id = ?")->execute([$campaignId]);
            @file_put_contents($errorLog, "[PAUSED] {$MAX_CONSEC_ERRORS} consecutive errors\n", FILE_APPEND);
            try {
                $campaignName = $campaign['name'] ?? 'Campaign';
                $db->prepare("INSERT INTO notifications (user_id, type, message) VALUES (?, 'error', ?)")
                   ->execute([$uid, "Campaign '{$campaignName}' paused due to consecutive sending errors."]);
            } catch (Exception $e) {}
            break;
        }
        
        // ── Check if we should continue in this batch ──
        $elapsed = time() - $batchStartTime;
        $estimatedNext = $elapsed + $delaySeconds + $BATCH_BUFFER;
        if ($estimatedNext > $BATCH_TIME_LIMIT || $batchEmailCount >= $BATCH_EMAIL_LIMIT) {
            @file_put_contents($errorLog, "  ↪ Chaining (next batch will handle delay)\n", FILE_APPEND);
            chain_and_exit($campaignId, $lockName);
        }
        
        // No sleep here - the top-of-loop delay check handles it
    }
} catch (Throwable $e) {
    @file_put_contents($errorLog, "FATAL: " . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n", FILE_APPEND);
    Logger::error('Worker fatal', ['campaign_id' => $campaignId, 'error' => $e->getMessage()]);
}

// Normal exit - shutdown function handles cleanup


// ──────────────── HELPERS ────────────────

function cleanup_worker($campaignId) {
    global $db, $lockName, $lockFile;
    static $cleaned = false;
    if ($cleaned) return;
    $cleaned = true;
    try {
        // Reset any 'sending' status to pending
        if ($db) {
            $db->prepare("UPDATE campaign_email_steps SET status = 'pending' WHERE status = 'sending' AND campaign_email_id IN (SELECT id FROM campaign_emails WHERE campaign_id = ?)")->execute([$campaignId]);
            $db->prepare("UPDATE campaign_emails SET status = 'pending' WHERE campaign_id = ? AND status = 'sending'")
               ->execute([$campaignId]);
            @unlink($lockFile);
            // Release MySQL lock
            $db->prepare("SELECT RELEASE_LOCK(?)")->execute([$lockName]);
        }
    } catch (Exception $e) {}
}

function chain_and_exit($campaignId, $lockName) {
    global $errorLog, $db, $lockFile;
    
    @file_put_contents($errorLog, "  → Releasing locks & chaining next worker\n", FILE_APPEND);
    
    // A later shutdown callback must not reset the next batch.
    cleanup_worker($campaignId);

    // Brief pause to ensure connections close before chain fires
    usleep(300000); // 0.3s
    
    $baseUrl = defined('APP_URL') ? rtrim(APP_URL, '/') : '';

    
    if ($baseUrl) {
        $url = $baseUrl . '/portal/send_worker.php?campaign_id=' . $campaignId . '&resume=1';
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_HTTPHEADER => workerHeaders($campaignId),
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 8,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_NOSIGNAL       => 1,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        @file_put_contents($errorLog, "  → Chain: HTTP {$httpCode} '{$response}'\n", FILE_APPEND);
    } else {
        @file_put_contents($errorLog, "  ✗ APP_URL not set\n", FILE_APPEND);
    }
    
    exit;
}

function sleep_with_heartbeat($seconds) {
    global $lockFile, $db, $campaignId;
    $remaining = max(0, (int)$seconds);
    while ($remaining > 0) {
        $chunk = min($remaining, 5);  // Sleep 5 seconds at a time
        sleep($chunk);
        $remaining -= $chunk;
        
        // Update lock file heartbeat
        if ($lockFile) @file_put_contents($lockFile, time());
        
        // CRITICAL: Keep MySQL connection alive (Hostinger kills idle connections)
        if ($remaining > 0 && $db) {
            try {
                $db->query("SELECT 1");  // Ping the database
            } catch (PDOException $e) {
                // Connection died, reconnect
                if (strpos($e->getMessage(), '2006') !== false || strpos($e->getMessage(), 'gone away') !== false) {
                    try { $db = Database::reconnect(); } catch (Exception $ignore) {}
                }
            }
        }
    }
}

function decryptPassword($encrypted) {
    $decoded = base64_decode($encrypted);
    $parts = explode('::', $decoded, 2);
    if (count($parts) === 2 && defined('APP_SECRET')) {
        $rawIv = @hex2bin($parts[0]);
        if ($rawIv !== false && strlen($rawIv) === 16) {
            $decrypted = @openssl_decrypt($parts[1], 'AES-256-CBC', APP_SECRET, 0, $rawIv);
            if ($decrypted !== false) return $decrypted;
        }
        $decrypted = @openssl_decrypt($parts[1], 'AES-256-CBC', APP_SECRET, 0, $parts[0]);
        if ($decrypted !== false) return $decrypted;
    }
    return $encrypted;
}
