# MailVibee

MailVibee is a self-hosted cold email and email marketing portal built with PHP and MySQL. It sends through the SMTP accounts you connect, lets you pace delivery between messages, personalizes each email from CSV fields, and brings campaign replies into one inbox.

The goal is practical one-to-one outreach at a chosen cadence: messages come from your configured mailboxes and sender identities. MailVibee does not promise inbox placement or bypass provider limits.

## Features

- Create campaigns and reusable email templates with a visual editor.
- Import contacts from CSV and personalize subjects and message content with column tags.
- Set send delays, schedule campaign launches, pause and resume work, and continue sending in the background.
- Connect multiple SMTP accounts and distribute sends across the accounts you configure.
- Build delayed follow-up sequences; replies and detected bounces stop later steps for that contact.
- Run A/B subject and message variants, then review campaign delivery, opens, clicks, failures, and replies.
- Sync connected IMAP inboxes into Unibox and reply in the same conversation.
- Track template revisions, add signatures and attachments, export campaign results, and manage hard-bounce suppressions.
- Keep separate user accounts and their campaigns, templates, and sender settings.

## Requirements

- PHP 8.1 or later with PDO MySQL, OpenSSL, cURL, and mbstring enabled
- MySQL 8.0 or MariaDB 10.5+
- Apache 2.4 with `.htaccess` support, or equivalent access restrictions on another web server
- PHP CLI for installation and scheduled workers
- HTTPS for any public deployment

## Database setup

Create an empty database and a database user with access to it. The schema is available in [`database/schema.sql`](database/schema.sql).

You can import it directly:

```sh
mysql -u mailvibee_user -p mailvibee < database/schema.sql
```

Or let the CLI installer apply the same schema:

```sh
php install.php
```

Both commands require an existing database. Existing installations should be backed up before updating; the application includes compatibility upgrades for older schemas.

## Configuration

Set deployment values in the PHP process environment or create `includes/config.local.php` from the example below. `.env.example` is a reference file; MailVibee does not load `.env` files itself. Keep real configuration outside version control.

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

Generate a persistent `APP_SECRET` with at least 32 random bytes. Do not rotate it while encrypted sender passwords exist unless you have a migration plan. `MAILVIBEE_ADMIN_ID` is a separate environment variable: set it to the numeric ID of the trusted account that should have site-wide administration and backup access.

After installation, open `/portal/register.php` to create an account. Restrict or remove `install.php` after setup.

## Scheduled jobs

Campaign scheduling, recovery, reply and bounce checks, and backups use PHP CLI jobs. Add the example entries from [`DEPLOYMENT.md`](DEPLOYMENT.md) to your host's cron panel and replace the PHP binary, project path, and administrator ID with your own values.

## Checks

Run the local smoke check with:

```sh
php tests/smoke.php
```

GitHub Actions also checks PHP syntax, runs the smoke check, and imports the database schema into MySQL on pushes and pull requests.

## Responsible use

Use contact data you are allowed to contact, identify the sender accurately, follow provider sending limits and applicable email laws, and honor opt-outs and suppression requests. Open and click tracking may be subject to privacy requirements. The built-in suppression list currently handles detected hard bounces; review your deployment's unsubscribe process before sending campaigns.

MailVibee is available under the [MIT License](LICENSE), which permits use, modification, and redistribution subject to retaining the copyright and license notice.

See [`SECURITY.md`](SECURITY.md) for vulnerability reporting and [`DEPLOYMENT.md`](DEPLOYMENT.md) for server setup.

