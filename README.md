# MailVibee

MailVibee is a PHP and MySQL email outreach portal with campaign sequences, contact imports, sender accounts, tracking, and a shared inbox.

## Requirements

- PHP 8.1 or later with PDO MySQL, OpenSSL, cURL, and mbstring enabled
- MySQL 8.0 or MariaDB 10.5+
- Apache with `.htaccess` support, or equivalent rules for protected application paths
- HTTPS for any public deployment

## Local setup

1. Clone this repository into a PHP web server document root.
2. Create an empty MySQL database and a database user with access to it.
3. Copy `.env.example` to your server environment, or create `includes/config.local.php` using the example below. Keep that file private; it is ignored by Git.
4. Set a unique, persistent `APP_SECRET` with at least 32 random bytes. Do not change it after users have stored SMTP credentials, because those credentials are encrypted with this key.
5. Set `APP_URL` to the canonical HTTPS URL for the site.
6. Run the CLI installer: `php install.php`.
7. Configure scheduled PHP CLI jobs as described in [DEPLOYMENT.md](DEPLOYMENT.md).

Example `includes/config.local.php`:

```php
<?php
define('DB_HOST', 'localhost');
define('DB_NAME', 'mailvibee');
define('DB_USER', 'mailvibee_user');
define('DB_PASS', 'replace-with-your-database-password');
define('APP_URL', 'https://your-domain.example');
define('APP_SECRET', 'replace-with-a-unique-random-secret');
define('TINYMCE_API_KEY', '');
define('ADMIN_EMAIL', 'admin@your-domain.example');
define('SYS_SMTP_HOST', '');
define('SYS_SMTP_PORT', 465);
define('SYS_SMTP_SECURE', 'ssl');
define('SYS_SMTP_USER', '');
define('SYS_SMTP_PASS', '');
```

The local config file takes precedence over environment variables. Keep it outside version control and restrict access to it on the server.

## Security notes

- Do not commit real credentials, `.env` files, database dumps, backups, uploads, or runtime logs.
- Remove or restrict the installer after initial setup, and keep `includes/`, `uploads/`, and other data directories inaccessible over HTTP.
- Use only contact lists you are permitted to email. Follow applicable anti-spam rules and honor unsubscribe and suppression requests.
- See [SECURITY.md](SECURITY.md) to report a security issue.

## Project status

This is an early-stage project. Review the setup and security requirements before exposing an installation to the public internet. There is no license file yet, so publication on GitHub does not grant permission to reuse or redistribute the code.
