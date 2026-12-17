<?php
/**
 * Initialize a fresh MailVibee database from the canonical schema.
 * Run once from the application directory: php install.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/includes/config.php';

$schemaPath = __DIR__ . '/database/schema.sql';
if (!is_file($schemaPath) || !is_readable($schemaPath)) {
    fwrite(STDERR, "Database schema not found: database/schema.sql\n");
    exit(1);
}

try {
    $pdo = new PDO(
        'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
        DB_USER,
        DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );

    $schema = file_get_contents($schemaPath);
    if ($schema === false) {
        throw new RuntimeException('Could not read database/schema.sql.');
    }

    $statements = preg_split('/;\s*(?:\r?\n|$)/', $schema);
    foreach ($statements as $statement) {
        $statement = trim($statement);
        if ($statement !== '') {
            $pdo->exec($statement);
        }
    }

    $uploadDir = __DIR__ . '/uploads';
    if (!is_dir($uploadDir) && !mkdir($uploadDir, 0750, true) && !is_dir($uploadDir)) {
        throw new RuntimeException('Could not create uploads directory.');
    }
    $uploadRules = $uploadDir . '/.htaccess';
    if (!is_file($uploadRules)) {
        file_put_contents($uploadRules, "Require all denied\n", LOCK_EX);
    }

    fwrite(STDOUT, "MailVibee database schema is ready.\n");
    fwrite(STDOUT, "Create your account at " . rtrim(APP_URL, '/') . "/portal/register.php\n");
    fwrite(STDOUT, "Remove or restrict this installer after setup.\n");
} catch (Throwable $error) {
    fwrite(STDERR, 'Installation failed: ' . $error->getMessage() . "\n");
    exit(1);
}
