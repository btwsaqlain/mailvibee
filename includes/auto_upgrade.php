<?php
/**
 * Auto-upgrade database schema
 * Runs idempotent ALTER TABLE statements
 */
class AutoUpgrade {
    public static function run($db) {
        $flagFile = __DIR__ . '/../uploads/.db_v20';
        if (file_exists($flagFile)) return;
        
        $upgrades = [
            // v1-v4 (legacy upgrades, idempotent)
            "ALTER TABLE campaigns ADD COLUMN track_opens TINYINT(1) DEFAULT 1 AFTER delay_seconds",
            "ALTER TABLE campaigns ADD COLUMN attachment_path VARCHAR(500) DEFAULT NULL AFTER track_clicks",
            "ALTER TABLE campaigns ADD COLUMN attachment_name VARCHAR(255) DEFAULT NULL AFTER attachment_path",
            "ALTER TABLE campaigns ADD COLUMN scheduled_send_time DATETIME DEFAULT NULL AFTER attachment_name",
            "ALTER TABLE campaigns ADD COLUMN scheduled_timezone VARCHAR(60) DEFAULT NULL AFTER scheduled_send_time",
            "ALTER TABLE campaigns ADD COLUMN track_clicks TINYINT(1) DEFAULT 0 AFTER track_opens",
            "ALTER TABLE campaigns ADD COLUMN randomize_send_time TINYINT(1) DEFAULT 1 AFTER scheduled_send_time",
            "ALTER TABLE campaigns ADD COLUMN completed_at DATETIME DEFAULT NULL",
            
            "ALTER TABLE campaign_emails ADD COLUMN bounce_type VARCHAR(50) DEFAULT NULL",
            "ALTER TABLE campaign_emails ADD COLUMN smtp_account_id INT UNSIGNED DEFAULT NULL",
            "ALTER TABLE campaign_emails ADD COLUMN opened_at DATETIME DEFAULT NULL",
            "ALTER TABLE campaign_emails ADD COLUMN open_count INT DEFAULT 0",
            "ALTER TABLE campaign_emails ADD COLUMN click_count INT DEFAULT 0",
            
            "ALTER TABLE smtp_accounts ADD COLUMN is_active TINYINT(1) DEFAULT 1",
            "ALTER TABLE smtp_accounts ADD COLUMN sender_name VARCHAR(255) DEFAULT NULL",
            
            "ALTER TABLE users ADD COLUMN timezone VARCHAR(60) DEFAULT 'UTC' AFTER email",
            "ALTER TABLE users ADD COLUMN signature TEXT DEFAULT NULL",
            
            // v8: Expand campaign_emails status ENUM to include 'skipped' and 'sending'
            "ALTER TABLE campaign_emails MODIFY COLUMN status ENUM('pending','sending','sent','failed','skipped') DEFAULT 'pending'",
            
            // v9: Email verification
            "ALTER TABLE users ADD COLUMN email_verified TINYINT(1) DEFAULT 0 AFTER signature",
            "ALTER TABLE users ADD COLUMN verification_token VARCHAR(255) DEFAULT NULL AFTER email_verified",
            
            // v10: A/B Testing
            "ALTER TABLE campaigns ADD COLUMN ab_test_enabled TINYINT(1) DEFAULT 0",
            "ALTER TABLE campaigns ADD COLUMN ab_variants JSON DEFAULT NULL",
            "ALTER TABLE campaigns ADD COLUMN ab_winner CHAR(1) DEFAULT NULL",
            "ALTER TABLE campaigns ADD COLUMN ab_wait_hours INT DEFAULT 24",
            "ALTER TABLE campaign_emails MODIFY COLUMN status ENUM('pending','pending_winner','sending','sent','failed','skipped') DEFAULT 'pending'",
            "ALTER TABLE campaign_emails ADD COLUMN variant CHAR(1) DEFAULT NULL",
            
            // v11: Smart Send & Queue Statuses
            "ALTER TABLE campaigns ADD COLUMN smart_send TINYINT(1) DEFAULT 0",
            "ALTER TABLE campaign_emails ADD COLUMN scheduled_at DATETIME DEFAULT NULL",
            "ALTER TABLE campaign_emails MODIFY COLUMN status ENUM('pending','pending_winner','sending','sent','failed','skipped','retry') DEFAULT 'pending'",
            "CREATE INDEX idx_recipient_email ON campaign_emails(recipient_email)",
            
            // v12: IMAP Settings
            "ALTER TABLE smtp_accounts ADD COLUMN imap_host VARCHAR(255) DEFAULT NULL",
            "ALTER TABLE smtp_accounts ADD COLUMN imap_port INT DEFAULT 993",
            "ALTER TABLE smtp_accounts ADD COLUMN imap_secure ENUM('ssl','tls','none') DEFAULT 'ssl'",
            
            // v13: Reply Detection & Unibox
            "ALTER TABLE sent_emails_log ADD COLUMN message_id VARCHAR(255) DEFAULT NULL",
            "ALTER TABLE campaign_emails ADD COLUMN is_replied TINYINT(1) DEFAULT 0",
            
            // v14: Follow-Up Automation
            "ALTER TABLE inbox_messages ADD UNIQUE INDEX uk_message_id (message_id)",
            
            // v15: Make sent_emails_log foreign keys nullable for direct Unibox replies
            "ALTER TABLE sent_emails_log MODIFY COLUMN campaign_email_id INT UNSIGNED NULL",
            "ALTER TABLE sent_emails_log MODIFY COLUMN campaign_id INT UNSIGNED NULL",
            
            "CREATE TABLE IF NOT EXISTS campaign_steps (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                campaign_id INT UNSIGNED NOT NULL,
                step_number INT UNSIGNED NOT NULL,
                subject VARCHAR(500) NOT NULL,
                body_html LONGTEXT NOT NULL,
                delay_days INT UNSIGNED DEFAULT 0,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (campaign_id) REFERENCES campaigns(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            
            "CREATE TABLE IF NOT EXISTS campaign_email_steps (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                campaign_email_id INT UNSIGNED NOT NULL,
                campaign_step_id INT UNSIGNED NOT NULL,
                status ENUM('pending', 'sending', 'sent', 'failed', 'retry', 'skipped') DEFAULT 'pending',
                scheduled_at DATETIME DEFAULT NULL,
                sent_at DATETIME DEFAULT NULL,
                retry_count INT DEFAULT 0,
                error_message TEXT DEFAULT NULL,
                bounce_type VARCHAR(50) DEFAULT NULL,
                FOREIGN KEY (campaign_email_id) REFERENCES campaign_emails(id) ON DELETE CASCADE,
                FOREIGN KEY (campaign_step_id) REFERENCES campaign_steps(id) ON DELETE CASCADE,
                INDEX idx_status_sched (status, scheduled_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        ];
        
        foreach ($upgrades as $sql) {
            try { $db->exec($sql); } 
            catch (PDOException $e) { /* column exists, ignore */ }
        }
        
        // Create supporting tables
        $tables = [
            "CREATE TABLE IF NOT EXISTS logs (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                level VARCHAR(20) NOT NULL,
                message TEXT NOT NULL,
                context JSON DEFAULT NULL,
                user_id INT UNSIGNED DEFAULT NULL,
                ip VARCHAR(45) DEFAULT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_level (level),
                INDEX idx_user_id (user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

            "CREATE TABLE IF NOT EXISTS cron_heartbeat (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                cron_type VARCHAR(50) NOT NULL,
                last_run DATETIME DEFAULT NULL,
                last_success DATETIME DEFAULT NULL,
                status VARCHAR(20) DEFAULT 'pending',
                error_message TEXT DEFAULT NULL,
                UNIQUE KEY unique_cron (cron_type)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

            "CREATE TABLE IF NOT EXISTS email_opens (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                campaign_email_id INT UNSIGNED NOT NULL,
                opened_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                ip VARCHAR(45) DEFAULT NULL,
                user_agent VARCHAR(500) DEFAULT NULL,
                INDEX idx_email (campaign_email_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

            "CREATE TABLE IF NOT EXISTS email_clicks (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                campaign_email_id INT UNSIGNED NOT NULL,
                url VARCHAR(2000) NOT NULL,
                clicked_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                ip VARCHAR(45) DEFAULT NULL,
                user_agent VARCHAR(500) DEFAULT NULL,
                INDEX idx_email (campaign_email_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

            "CREATE TABLE IF NOT EXISTS sent_emails_log (
                id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                campaign_email_id INT UNSIGNED NOT NULL,
                campaign_id      INT UNSIGNED NOT NULL,
                recipient_email  VARCHAR(255) NOT NULL,
                resolved_subject VARCHAR(500) NOT NULL,
                resolved_body    LONGTEXT NOT NULL,
                smtp_email       VARCHAR(255) DEFAULT NULL,
                message_id       VARCHAR(255) DEFAULT NULL,
                sent_at          DATETIME DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (campaign_email_id) REFERENCES campaign_emails(id) ON DELETE CASCADE,
                FOREIGN KEY (campaign_id) REFERENCES campaigns(id) ON DELETE CASCADE,
                INDEX idx_campaign (campaign_id),
                INDEX idx_email (campaign_email_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            "CREATE TABLE IF NOT EXISTS login_attempts (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                email VARCHAR(255) NOT NULL,
                ip_address VARCHAR(45) NOT NULL,
                attempted_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                is_failed TINYINT(1) DEFAULT 1,
                INDEX idx_email_ip (email, ip_address),
                INDEX idx_attempted (attempted_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

            "CREATE TABLE IF NOT EXISTS suppression_list (
                id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                user_id     INT UNSIGNED NOT NULL,
                email       VARCHAR(255) NOT NULL,
                reason      VARCHAR(100) DEFAULT 'hard_bounce',
                created_at  DATETIME DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                UNIQUE KEY uk_user_email (user_id, email)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            
            "CREATE TABLE IF NOT EXISTS inbox_messages (
                id                INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                user_id           INT UNSIGNED NOT NULL,
                smtp_account_id   INT UNSIGNED NOT NULL,
                campaign_id       INT UNSIGNED DEFAULT NULL,
                campaign_email_id INT UNSIGNED DEFAULT NULL,
                message_id        VARCHAR(255) NOT NULL,
                in_reply_to       VARCHAR(255) DEFAULT NULL,
                from_email        VARCHAR(255) NOT NULL,
                from_name         VARCHAR(255) DEFAULT '',
                to_email          VARCHAR(255) NOT NULL,
                subject           VARCHAR(500) NOT NULL,
                body_text         LONGTEXT DEFAULT NULL,
                body_html         LONGTEXT DEFAULT NULL,
                is_read           TINYINT(1) DEFAULT 0,
                received_at       DATETIME NOT NULL,
                created_at        DATETIME DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                FOREIGN KEY (smtp_account_id) REFERENCES smtp_accounts(id) ON DELETE CASCADE,
                INDEX idx_message_id (message_id),
                INDEX idx_in_reply_to (in_reply_to),
                INDEX idx_campaign (campaign_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            
            "CREATE TABLE IF NOT EXISTS password_resets (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                email VARCHAR(255) NOT NULL,
                token_hash VARCHAR(64) NOT NULL,
                expires_at DATETIME NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_email_token (email, token_hash),
                INDEX idx_expires (expires_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

            "CREATE TABLE IF NOT EXISTS notifications (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                user_id INT UNSIGNED NOT NULL,
                type VARCHAR(50) NOT NULL,
                message TEXT NOT NULL,
                is_read TINYINT(1) DEFAULT 0,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_user_read (user_id, is_read)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            
            "CREATE TABLE IF NOT EXISTS backups (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                user_id INT UNSIGNED NOT NULL,
                type VARCHAR(50) NOT NULL,
                status VARCHAR(50) DEFAULT 'pending',
                file_path VARCHAR(255) DEFAULT NULL,
                size_bytes BIGINT UNSIGNED DEFAULT 0,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        ];
        
        foreach ($tables as $sql) {
            try { $db->exec($sql); } catch (Exception $e) {}
        }
        
        // v14: Migrate existing campaigns to campaign_steps (Step 1)
        try {
            $stmt = $db->query("
                SELECT c.id, c.subject, c.body_html 
                FROM campaigns c 
                LEFT JOIN campaign_steps cs ON cs.campaign_id = c.id 
                WHERE cs.id IS NULL AND c.subject IS NOT NULL AND c.subject != ''
            ");
            
            if ($stmt) {
                $existing = $stmt->fetchAll(PDO::FETCH_ASSOC);
                if (!empty($existing)) {
                    $stepInsert = $db->prepare("INSERT INTO campaign_steps (campaign_id, step_number, subject, body_html, delay_days) VALUES (?, 1, ?, ?, 0)");
                    foreach ($existing as $camp) {
                        $stepInsert->execute([$camp['id'], $camp['subject'], $camp['body_html']]);
                    }
                }
            }
        } catch (PDOException $e) { /* migration may already be done */ }
        catch (Exception $e) { /* catch all */ }
        @file_put_contents($flagFile, time());
    }
}

// Backward-compatible function wrapper
if (!function_exists('autoUpgradeIfNeeded')) {
    function autoUpgradeIfNeeded() {
        $db = Database::connect();
        AutoUpgrade::run($db);
    }
}
