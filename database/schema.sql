SET NAMES utf8mb4;

-- Fresh-install schema for MailVibee. Create and select the database first.
CREATE TABLE IF NOT EXISTS users (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    email VARCHAR(255) NOT NULL UNIQUE,
    timezone VARCHAR(60) DEFAULT 'UTC',
    password VARCHAR(255) NOT NULL,
    signature LONGTEXT DEFAULT NULL,
    email_verified TINYINT(1) DEFAULT 0,
    verification_token VARCHAR(255) DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS smtp_accounts (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    label VARCHAR(100) DEFAULT '',
    smtp_host VARCHAR(255) NOT NULL,
    smtp_port INT NOT NULL DEFAULT 465,
    smtp_secure ENUM('ssl','tls','none') DEFAULT 'ssl',
    email VARCHAR(255) NOT NULL,
    password VARCHAR(500) NOT NULL,
    sender_name VARCHAR(255) DEFAULT '',
    imap_host VARCHAR(255) DEFAULT NULL,
    imap_port INT DEFAULT 993,
    imap_secure ENUM('ssl','tls','none') DEFAULT 'ssl',
    is_active TINYINT(1) DEFAULT 1,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    INDEX idx_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS email_templates (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    name VARCHAR(255) NOT NULL,
    subject VARCHAR(500) NOT NULL,
    body_html LONGTEXT NOT NULL,
    is_active TINYINT(1) DEFAULT 1,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    INDEX idx_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS campaigns (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    name VARCHAR(255) NOT NULL,
    template_id INT UNSIGNED DEFAULT NULL,
    subject VARCHAR(500) NOT NULL,
    body_html LONGTEXT NOT NULL,
    delay_seconds INT DEFAULT 35,
    track_opens TINYINT(1) DEFAULT 0,
    track_clicks TINYINT(1) DEFAULT 0,
    attachment_path VARCHAR(500) DEFAULT NULL,
    attachment_name VARCHAR(255) DEFAULT NULL,
    scheduled_send_time DATETIME DEFAULT NULL,
    scheduled_timezone VARCHAR(60) DEFAULT NULL,
    randomize_send_time TINYINT(1) DEFAULT 1,
    status ENUM('draft','running','paused','completed','failed') DEFAULT 'draft',
    ab_test_enabled TINYINT(1) DEFAULT 0,
    ab_variants JSON DEFAULT NULL,
    ab_winner CHAR(1) DEFAULT NULL,
    ab_wait_hours INT DEFAULT 24,
    smart_send TINYINT(1) DEFAULT 0,
    total_count INT DEFAULT 0,
    sent_count INT DEFAULT 0,
    failed_count INT DEFAULT 0,
    started_at DATETIME DEFAULT NULL,
    completed_at DATETIME DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (template_id) REFERENCES email_templates(id) ON DELETE SET NULL,
    INDEX idx_user_status (user_id, status),
    INDEX idx_scheduled_campaigns (status, scheduled_send_time)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS campaign_emails (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    campaign_id INT UNSIGNED NOT NULL,
    smtp_account_id INT UNSIGNED DEFAULT NULL,
    recipient_email VARCHAR(255) NOT NULL,
    recipient_name VARCHAR(255) DEFAULT '',
    variables_json TEXT DEFAULT NULL,
    variant CHAR(1) DEFAULT NULL,
    status ENUM('pending','pending_winner','sending','sent','failed','skipped','retry') DEFAULT 'pending',
    error_message TEXT DEFAULT NULL,
    bounce_type VARCHAR(50) DEFAULT NULL,
    retry_count TINYINT UNSIGNED DEFAULT 0,
    scheduled_at DATETIME DEFAULT NULL,
    sent_at DATETIME DEFAULT NULL,
    opened_at DATETIME DEFAULT NULL,
    open_count INT DEFAULT 0,
    click_count INT DEFAULT 0,
    is_replied TINYINT(1) DEFAULT 0,
    track_hash VARCHAR(64) DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (campaign_id) REFERENCES campaigns(id) ON DELETE CASCADE,
    FOREIGN KEY (smtp_account_id) REFERENCES smtp_accounts(id) ON DELETE SET NULL,
    INDEX idx_campaign_status (campaign_id, status),
    INDEX idx_track_hash (track_hash),
    INDEX idx_recipient_email (recipient_email),
    INDEX idx_scheduled_email_status (status, scheduled_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS template_history (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    template_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    subject VARCHAR(500) NOT NULL,
    body_html LONGTEXT NOT NULL,
    version_note VARCHAR(255) DEFAULT 'Auto-saved before edit',
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (template_id) REFERENCES email_templates(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    INDEX idx_template (template_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sent_emails_log (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    campaign_email_id INT UNSIGNED DEFAULT NULL,
    campaign_id INT UNSIGNED DEFAULT NULL,
    recipient_email VARCHAR(255) NOT NULL,
    resolved_subject VARCHAR(500) NOT NULL,
    resolved_body LONGTEXT NOT NULL,
    smtp_email VARCHAR(255) DEFAULT NULL,
    message_id VARCHAR(255) DEFAULT NULL,
    sent_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (campaign_email_id) REFERENCES campaign_emails(id) ON DELETE CASCADE,
    FOREIGN KEY (campaign_id) REFERENCES campaigns(id) ON DELETE CASCADE,
    INDEX idx_campaign (campaign_id),
    INDEX idx_email (campaign_email_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS suppression_list (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    email VARCHAR(255) NOT NULL,
    reason VARCHAR(100) DEFAULT 'hard_bounce',
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    UNIQUE KEY uk_user_email (user_id, email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS inbox_messages (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    smtp_account_id INT UNSIGNED NOT NULL,
    campaign_id INT UNSIGNED DEFAULT NULL,
    campaign_email_id INT UNSIGNED DEFAULT NULL,
    message_id VARCHAR(255) NOT NULL,
    in_reply_to VARCHAR(255) DEFAULT NULL,
    from_email VARCHAR(255) NOT NULL,
    from_name VARCHAR(255) DEFAULT '',
    to_email VARCHAR(255) NOT NULL,
    subject VARCHAR(500) NOT NULL,
    body_text LONGTEXT DEFAULT NULL,
    body_html LONGTEXT DEFAULT NULL,
    is_read TINYINT(1) DEFAULT 0,
    received_at DATETIME NOT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (smtp_account_id) REFERENCES smtp_accounts(id) ON DELETE CASCADE,
    UNIQUE KEY uk_message_id (message_id),
    INDEX idx_message_id (message_id),
    INDEX idx_in_reply_to (in_reply_to),
    INDEX idx_campaign (campaign_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS campaign_steps (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    campaign_id INT UNSIGNED NOT NULL,
    step_number INT UNSIGNED NOT NULL,
    subject VARCHAR(500) NOT NULL,
    body_html LONGTEXT NOT NULL,
    delay_days INT UNSIGNED DEFAULT 0,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (campaign_id) REFERENCES campaigns(id) ON DELETE CASCADE,
    UNIQUE KEY uk_campaign_step (campaign_id, step_number)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS campaign_email_steps (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    campaign_email_id INT UNSIGNED NOT NULL,
    campaign_step_id INT UNSIGNED NOT NULL,
    status ENUM('pending','sending','sent','failed','retry','skipped') DEFAULT 'pending',
    scheduled_at DATETIME DEFAULT NULL,
    sent_at DATETIME DEFAULT NULL,
    retry_count INT DEFAULT 0,
    error_message TEXT DEFAULT NULL,
    bounce_type VARCHAR(50) DEFAULT NULL,
    FOREIGN KEY (campaign_email_id) REFERENCES campaign_emails(id) ON DELETE CASCADE,
    FOREIGN KEY (campaign_step_id) REFERENCES campaign_steps(id) ON DELETE CASCADE,
    INDEX idx_status_sched (status, scheduled_at),
    INDEX idx_email_steps_email (campaign_email_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS logs (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    level VARCHAR(20) NOT NULL,
    message TEXT NOT NULL,
    context JSON DEFAULT NULL,
    user_id INT UNSIGNED DEFAULT NULL,
    ip VARCHAR(45) DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_level (level),
    INDEX idx_user_id (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS cron_heartbeat (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    cron_type VARCHAR(50) NOT NULL,
    last_run DATETIME DEFAULT NULL,
    last_success DATETIME DEFAULT NULL,
    status VARCHAR(20) DEFAULT 'pending',
    error_message TEXT DEFAULT NULL,
    UNIQUE KEY unique_cron (cron_type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS email_opens (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    campaign_email_id INT UNSIGNED NOT NULL,
    opened_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    ip VARCHAR(45) DEFAULT NULL,
    user_agent VARCHAR(500) DEFAULT NULL,
    INDEX idx_email (campaign_email_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS email_clicks (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    campaign_email_id INT UNSIGNED NOT NULL,
    url VARCHAR(2000) NOT NULL,
    clicked_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    ip VARCHAR(45) DEFAULT NULL,
    user_agent VARCHAR(500) DEFAULT NULL,
    INDEX idx_email (campaign_email_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS login_attempts (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    email VARCHAR(255) NOT NULL,
    ip_address VARCHAR(45) NOT NULL,
    attempted_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    is_failed TINYINT(1) DEFAULT 1,
    INDEX idx_email_ip (email, ip_address),
    INDEX idx_attempted (attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS password_resets (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    email VARCHAR(255) NOT NULL,
    token_hash VARCHAR(64) NOT NULL,
    expires_at DATETIME NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_email_token (email, token_hash),
    INDEX idx_expires (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS notifications (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    type VARCHAR(50) NOT NULL,
    message TEXT NOT NULL,
    is_read TINYINT(1) DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_user_read (user_id, is_read)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS backups (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    type VARCHAR(50) NOT NULL,
    status VARCHAR(50) DEFAULT 'pending',
    file_path VARCHAR(255) DEFAULT NULL,
    size_bytes BIGINT UNSIGNED DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
