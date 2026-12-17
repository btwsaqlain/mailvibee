<?php
/**
 * MailPilot — Database Installer
 * Run this ONCE: https://yourdomain.com/install.php
 * Then DELETE this file from the server.
 */

require_once __DIR__ . '/includes/config.php';

try {
    $pdo = new PDO(
        "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4",
        DB_USER, DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );

    // ── Users ──
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS users (
            id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            name        VARCHAR(100) NOT NULL,
            email       VARCHAR(255) NOT NULL UNIQUE,
            password    VARCHAR(255) NOT NULL,
            signature   LONGTEXT DEFAULT NULL,
            email_verified TINYINT(1) DEFAULT 0,
            verification_token VARCHAR(255) DEFAULT NULL,
            created_at  DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at  DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_email (email)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // ── SMTP Accounts ──
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS smtp_accounts (
            id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id      INT UNSIGNED NOT NULL,
            label        VARCHAR(100) DEFAULT '',
            smtp_host    VARCHAR(255) NOT NULL,
            smtp_port    INT NOT NULL DEFAULT 465,
            smtp_secure  ENUM('ssl','tls','none') DEFAULT 'ssl',
            email        VARCHAR(255) NOT NULL,
            password     VARCHAR(500) NOT NULL,
            sender_name  VARCHAR(255) DEFAULT '',
            imap_host    VARCHAR(255) DEFAULT NULL,
            imap_port    INT DEFAULT 993,
            imap_secure  ENUM('ssl','tls','none') DEFAULT 'ssl',
            is_active    TINYINT(1) DEFAULT 1,
            created_at   DATETIME DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
            INDEX idx_user (user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // ── Email Templates ──
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS email_templates (
            id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id     INT UNSIGNED NOT NULL,
            name        VARCHAR(255) NOT NULL,
            subject     VARCHAR(500) NOT NULL,
            body_html   LONGTEXT NOT NULL,
            is_active   TINYINT(1) DEFAULT 1,
            created_at  DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at  DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
            INDEX idx_user (user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // ── Campaigns ──
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS campaigns (
            id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id         INT UNSIGNED NOT NULL,
            name            VARCHAR(255) NOT NULL,
            template_id     INT UNSIGNED DEFAULT NULL,
            subject         VARCHAR(500) NOT NULL,
            body_html       LONGTEXT NOT NULL,
            delay_seconds   INT DEFAULT 35,
            track_opens     TINYINT(1) DEFAULT 0,
            attachment_path VARCHAR(500) DEFAULT NULL,
            attachment_name VARCHAR(255) DEFAULT NULL,
            status          ENUM('draft','running','paused','completed','failed') DEFAULT 'draft',
            ab_test_enabled TINYINT(1) DEFAULT 0,
            ab_variants     JSON DEFAULT NULL,
            ab_winner       CHAR(1) DEFAULT NULL,
            ab_wait_hours   INT DEFAULT 24,
            smart_send      TINYINT(1) DEFAULT 0,
            total_count     INT DEFAULT 0,
            sent_count      INT DEFAULT 0,
            failed_count    INT DEFAULT 0,
            started_at      DATETIME DEFAULT NULL,
            completed_at    DATETIME DEFAULT NULL,
            created_at      DATETIME DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
            FOREIGN KEY (template_id) REFERENCES email_templates(id) ON DELETE SET NULL,
            INDEX idx_user_status (user_id, status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // ── Campaign Emails (individual send log) ──
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS campaign_emails (
            id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            campaign_id     INT UNSIGNED NOT NULL,
            smtp_account_id INT UNSIGNED DEFAULT NULL,
            recipient_email VARCHAR(255) NOT NULL,
            recipient_name  VARCHAR(255) DEFAULT '',
            variables_json  TEXT DEFAULT NULL,
            variant         CHAR(1) DEFAULT NULL,
            status          ENUM('pending','pending_winner','sending','sent','failed','skipped','retry') DEFAULT 'pending',
            error_message   TEXT DEFAULT NULL,
            scheduled_at    DATETIME DEFAULT NULL,
            sent_at         DATETIME DEFAULT NULL,
            opened_at       DATETIME DEFAULT NULL,
            open_count      INT DEFAULT 0,
            is_replied      TINYINT(1) DEFAULT 0,
            track_hash      VARCHAR(64) DEFAULT NULL,
            created_at      DATETIME DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (campaign_id) REFERENCES campaigns(id) ON DELETE CASCADE,
            FOREIGN KEY (smtp_account_id) REFERENCES smtp_accounts(id) ON DELETE SET NULL,
            INDEX idx_campaign_status (campaign_id, status),
            INDEX idx_track_hash (track_hash),
            INDEX idx_recipient_email (recipient_email)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // ── Template History (version tracking) ──
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS template_history (
            id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            template_id   INT UNSIGNED NOT NULL,
            user_id       INT UNSIGNED NOT NULL,
            subject       VARCHAR(500) NOT NULL,
            body_html     LONGTEXT NOT NULL,
            version_note  VARCHAR(255) DEFAULT 'Auto-saved before edit',
            created_at    DATETIME DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (template_id) REFERENCES email_templates(id) ON DELETE CASCADE,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
            INDEX idx_template (template_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // ── Sent Emails Log (preview recording) ──
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS sent_emails_log (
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
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // ── Suppression List (Global hard bounce list) ──
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS suppression_list (
            id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id     INT UNSIGNED NOT NULL,
            email       VARCHAR(255) NOT NULL,
            reason      VARCHAR(100) DEFAULT 'hard_bounce',
            created_at  DATETIME DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
            UNIQUE KEY uk_user_email (user_id, email)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // ── Inbox Messages (Unibox) ──
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS inbox_messages (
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
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // ── Campaign Steps (Follow-up Sequences) ──
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS campaign_steps (
            id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            campaign_id INT UNSIGNED NOT NULL,
            step_number INT UNSIGNED NOT NULL,
            subject     VARCHAR(500) NOT NULL,
            body_html   LONGTEXT NOT NULL,
            delay_days  INT UNSIGNED DEFAULT 0,
            created_at  DATETIME DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (campaign_id) REFERENCES campaigns(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // ── Campaign Email Steps (per-lead step progress) ──
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS campaign_email_steps (
            id                 INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            campaign_email_id  INT UNSIGNED NOT NULL,
            campaign_step_id   INT UNSIGNED NOT NULL,
            status             ENUM('pending', 'sending', 'sent', 'failed', 'retry', 'skipped') DEFAULT 'pending',
            scheduled_at       DATETIME DEFAULT NULL,
            sent_at            DATETIME DEFAULT NULL,
            retry_count        INT DEFAULT 0,
            error_message      TEXT DEFAULT NULL,
            bounce_type        VARCHAR(50) DEFAULT NULL,
            FOREIGN KEY (campaign_email_id) REFERENCES campaign_emails(id) ON DELETE CASCADE,
            FOREIGN KEY (campaign_step_id) REFERENCES campaign_steps(id) ON DELETE CASCADE,
            INDEX idx_status_sched (status, scheduled_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // ── Create uploads directory for attachments ──
    $uploadDir = __DIR__ . '/uploads';
    if (!is_dir($uploadDir)) {
        mkdir($uploadDir, 0755, true);
        file_put_contents($uploadDir . '/.htaccess', "Deny from all\n");
    }

    echo "
    <!DOCTYPE html>
    <html><head><meta charset='utf-8'><title>MailPilot Installed</title>
    <style>
        body { font-family: sans-serif; background: #0B0E11; color: #E8ECF1; display: flex;
               align-items: center; justify-content: center; min-height: 100vh; }
        .box { background: #141820; padding: 40px; border-radius: 12px; text-align: center; max-width: 500px; }
        h1 { color: #34D399; }
        p { color: #8892A4; line-height: 1.7; }
        a { color: #4F8EF7; }
        .warn { color: #FBBF24; margin-top: 20px; font-size: 14px; }
    </style></head><body>
    <div class='box'>
        <h1>✅ MailPilot Installed</h1>
        <p>All database tables created successfully.</p>
        <p><a href='register.php'>Create your first account →</a></p>
        <p class='warn'>⚠️ DELETE this file (install.php) from your server now!</p>
    </div>
    </body></html>";

} catch (PDOException $e) {
    echo "<h1>Installation Error</h1><p>" . htmlspecialchars($e->getMessage()) . "</p>";
    echo "<p>Check your database credentials in <code>includes/config.php</code></p>";
}
