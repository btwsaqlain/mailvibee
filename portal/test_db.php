<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../includes/db.php';
try {
    $db = Database::connect();
    $db->exec("CREATE TABLE IF NOT EXISTS login_attempts (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        email VARCHAR(255) NOT NULL,
        ip_address VARCHAR(45) NOT NULL,
        attempted_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        is_failed TINYINT(1) DEFAULT 1,
        INDEX idx_email_ip (email, ip_address),
        INDEX idx_attempted (attempted_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    echo "login_attempts table created successfully";
} catch (Exception $e) {
    echo "Error: " . $e->getMessage();
}
