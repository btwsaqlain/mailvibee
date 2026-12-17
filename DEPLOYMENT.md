# MailVibee deployment

## Before going live

1. Point the site's document root at this project and enable PHP 8.1+, PDO MySQL, OpenSSL, cURL, mbstring, and HTTPS.
2. Create an empty MySQL database and restricted database user. Configure the application using server environment variables or `includes/config.local.php`; `.env.example` is a reference and is not loaded automatically.
3. Set `APP_URL` to the final HTTPS origin and set a persistent `APP_SECRET` with at least 32 random bytes. Keep the same secret for the web process and all cron jobs.
4. Import `database/schema.sql` with your database tool, or run `php install.php` from the project directory using PHP CLI. The database itself must already exist.
5. Create your account at `/portal/register.php`. Restrict or remove `install.php` after installation.
6. Set `MAILVIBEE_ADMIN_ID` to the numeric ID of a trusted account in the web PHP environment and the cron environment. It controls site-wide administration and backup access; `ADMIN_EMAIL` does not grant admin access.
7. Configure the cron jobs below. Test with a staging database and a capture-only mailbox before sending to real contacts.

## Cron jobs

Use the host's PHP CLI binary and the absolute path to the project directory. The script paths below are relative to the project root. These intervals are a sensible starting point; adjust them to your hosting limits and mailbox provider's policies.

| Schedule | Script | Purpose |
| --- | --- | --- |
| Every 5 minutes | `portal/schedule_checker.php` | Starts campaigns whose scheduled time has arrived. |
| Every 2 minutes | `portal/campaign_resumer.php` | Restarts eligible workers after an interrupted send. |
| Every 10 minutes | `portal/reply_worker.php` | Checks connected IMAP inboxes and syncs replies. |
| Every 10 minutes | `portal/bounce_worker.php` | Processes delivery notices and updates bounce suppression. |
| Daily at 02:30 | `portal/backup_worker.php` | Creates due daily, weekly, and monthly backups and prunes old archives. |

Example for a typical Linux cron panel (replace both paths and the account ID):

```cron
*/5 * * * * cd /home/ACCOUNT/domains/DOMAIN/public_html && /usr/bin/php portal/schedule_checker.php >> uploads/cron_scheduler.log 2>&1
*/2 * * * * cd /home/ACCOUNT/domains/DOMAIN/public_html && /usr/bin/php portal/campaign_resumer.php >> uploads/cron_resumer.log 2>&1
*/10 * * * * cd /home/ACCOUNT/domains/DOMAIN/public_html && /usr/bin/php portal/reply_worker.php >> uploads/reply_worker.log 2>&1
*/10 * * * * cd /home/ACCOUNT/domains/DOMAIN/public_html && /usr/bin/php portal/bounce_worker.php >> uploads/bounce_worker.log 2>&1
30 2 * * * cd /home/ACCOUNT/domains/DOMAIN/public_html && MAILVIBEE_ADMIN_ID=1 /usr/bin/php portal/backup_worker.php >> uploads/backup_worker.log 2>&1
```

Some hosting panels provide separate command, working-directory, and environment fields. In that case, set the project directory as the working directory, use the command `/usr/bin/php portal/SCRIPT.php`, and add `MAILVIBEE_ADMIN_ID` to the cron environment. Use the exact PHP CLI path supplied by your host. The backup worker exits without `MAILVIBEE_ADMIN_ID` or if that account ID does not exist.

The schedule checker and resumer launch campaign workers asynchronously. Avoid adding a separate cron entry for `portal/send_worker.php`; it requires a campaign ID and is started by the application. Reply and bounce workers use process locks to avoid overlapping runs.

Confirm that `uploads/` is writable by PHP, private from direct web access, and has enough space for logs and backups. Backups contain installation and user data; move them off-host securely if you need disaster recovery, and restrict who can download them.

## Web server and safety

- The root `.htaccess` targets Apache 2.4 with rewrite and override support. Configure equivalent restrictions on other servers.
- Deny direct HTTP access to `includes/`, `database/`, `tests/`, `uploads/`, backup archives, configuration files, SQL files, logs, and deployment scripts. Keep `portal/templates/` private from direct access.
- Do not expose `install.php`, `migrate.php`, or `upgrade.php` to public web requests. Run supported setup commands with PHP CLI.
- Keep the site on HTTPS. If a reverse proxy terminates TLS, configure it to pass the original HTTPS scheme safely.
- Preserve a stable `APP_SECRET`; stored SMTP credentials cannot be decrypted after an unplanned key change.
- Use only contact lists you are permitted to email, identify senders accurately, honor opt-outs, and follow provider rate limits and applicable laws.
- Open and click tracking may require notice or consent under your privacy rules. Disable tracking when it is not appropriate.

Unibox currently displays basic text formatting. External media and link destinations from received messages are omitted. The public contact form opens the visitor's email client so they can review and send a draft.

## Pre-launch review

On staging, verify registration and login, the campaign schedule, pause and resume behavior, multi-batch sends, reply sync, hard-bounce suppression, exports, and backup restore. Confirm a second account cannot access another account's campaigns or site administration. Keep production credentials and real recipient data out of staging.
