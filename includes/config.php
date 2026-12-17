<?php
/**
 * Application configuration.
 *
 * Keep deployment-specific values in includes/config.local.php (ignored by Git)
 * or provide them as process environment variables.
 */

$localConfig = __DIR__ . '/config.local.php';
if (is_file($localConfig)) {
    require_once $localConfig;
}

$envValue = static function (string $name, string $default = ''): string {
    $value = getenv($name);
    return $value === false ? $default : $value;
};

foreach ([
    'DB_HOST' => $envValue('DB_HOST', 'localhost'),
    'DB_NAME' => $envValue('DB_NAME'),
    'DB_USER' => $envValue('DB_USER'),
    'DB_PASS' => $envValue('DB_PASS'),
    'APP_NAME' => 'MailVibee',
    'APP_URL' => $envValue('APP_URL', 'http://localhost'),
    'APP_SECRET' => $envValue('APP_SECRET'),
    'SESSION_LIFETIME' => 86400,
    'MAX_CSV_SIZE' => 10 * 1024 * 1024,
    'MAX_CSV_ROWS' => 100000,
    'ADMIN_EMAIL' => $envValue('ADMIN_EMAIL', 'admin@example.com'),
    'SYS_SMTP_HOST' => $envValue('SYS_SMTP_HOST'),
    'SYS_SMTP_PORT' => (int) $envValue('SYS_SMTP_PORT', '465'),
    'SYS_SMTP_SECURE' => $envValue('SYS_SMTP_SECURE', 'ssl'),
    'SYS_SMTP_USER' => $envValue('SYS_SMTP_USER'),
    'SYS_SMTP_PASS' => $envValue('SYS_SMTP_PASS'),
    'SYS_SMTP_FROM_NAME' => 'MailVibee System',
    'MAX_ATTACHMENT_SIZE' => 10 * 1024 * 1024,
    'TINYMCE_API_KEY' => $envValue('TINYMCE_API_KEY'),
] as $name => $value) {
    if (!defined($name)) {
        define($name, $value);
    }
}

if (APP_SECRET === '') {
    throw new RuntimeException('APP_SECRET must be set in the environment or includes/config.local.php.');
}

require_once __DIR__ . '/db.php';
