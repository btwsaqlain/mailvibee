<?php
$siteTitle = 'Documentation — MailVibee';
$siteDescription = 'Learn how to set up and use MailVibee. Guides for SMTP configuration, CSV formatting, template tags, and campaign sending.';
include __DIR__ . '/../includes/site_head.php';
include __DIR__ . '/../includes/site_nav.php';
?>
<section class="page-content" style="max-width:820px;">
    <div class="section-label">Documentation</div>
    <h1>Getting Started with MailVibee</h1>
    <p class="page-subtitle">Everything you need to go from signup to your first successful campaign in under 5 minutes.</p>

    <h2>1. Create Your Account</h2>
    <p>Head to <a href="/portal/register.php">the signup page</a> and create your account with your name, email, and a password of at least 12 characters with uppercase, lowercase, number, and special characters. Verify your email before signing in.</p>

    <h2>2. Add an SMTP Account</h2>
    <p>Navigate to <strong>SMTP Accounts</strong> in the sidebar. You'll need:</p>
    <ul>
        <li><strong>SMTP Server:</strong> Your email provider's SMTP host (e.g., <code>smtp.hostinger.com</code>, <code>smtp.gmail.com</code>)</li>
        <li><strong>Port:</strong> Usually 465 for SSL or 587 for TLS</li>
        <li><strong>Security:</strong> SSL (recommended) or TLS</li>
        <li><strong>Email & Password:</strong> Your email account credentials</li>
        <li><strong>Sender Name:</strong> The name recipients see (e.g., "Jane from Acme")</li>
    </ul>
    <p>Your SMTP password is encrypted with AES-256-CBC before storage. Add multiple accounts for automatic SMTP rotation.</p>

    <h2>3. Create a Template (Optional)</h2>
    <p>Go to <strong>Templates</strong> and click "New Template." Use the WYSIWYG editor to write your email just like you would in Gmail. Use personalization tags like <code>${name}</code> or <code>${company}</code> that will be replaced with CSV data at send time.</p>

    <h2>4. Prepare Your CSV File</h2>
    <p>Create a CSV file with at minimum an <code>email</code> column. Add any additional columns and they automatically become personalization tags:</p>
    <div style="background:var(--surface-sunken);border:1px solid var(--border);border-radius:var(--radius-sm);padding:16px;margin:16px 0;font-family:'JetBrains Mono',monospace;font-size:13px;line-height:1.8;overflow-x:auto;">
        email,name,company,position<br>
        jane@acme.com,Jane Smith,Acme Corp,CTO<br>
        bob@techflow.io,Bob Lee,TechFlow,VP Engineering
    </div>
    <p>Column headers are case-insensitive — <code>Name</code>, <code>name</code>, and <code>NAME</code> all work with <code>${name}</code>. MailVibee also auto-combines <code>first_name</code> + <code>last_name</code> into <code>${name}</code> if no name column exists.</p>

    <h2>5. Create a Campaign</h2>
    <p>Go to <strong>Campaigns</strong> → "New Campaign." Fill in:</p>
    <ul>
        <li><strong>Campaign Name:</strong> Internal label for your reference</li>
        <li><strong>Template:</strong> Pick a saved template or write custom content</li>
        <li><strong>Subject Line:</strong> Supports ${tags} for personalization</li>
        <li><strong>Email Body:</strong> Your email content with personalization tags</li>
        <li><strong>CSV File:</strong> Upload your contacts file</li>
        <li><strong>Delay:</strong> Seconds between each email (default 35s, recommended 30-60s)</li>
        <li><strong>Attachment:</strong> Optional file attachment (max 10MB)</li>
        <li><strong>Open Tracking:</strong> Toggle to enable/disable pixel tracking</li>
    </ul>

    <h2>6. Send Your Campaign</h2>
    <p>After creating a campaign, you'll see the campaign view with all contacts loaded. Click "Start Sending" to begin. The background worker:</p>
    <ul>
        <li>Rotates through your active SMTP accounts sequentially</li>
        <li>Replaces all ${tags} with CSV data per recipient</li>
        <li>Inserts the ${signature} tag with your saved signature</li>
        <li>Respects the delay between each email</li>
        <li>Continues sending even if you close the browser tab</li>
    </ul>
    <p>You can pause sending at any time. The current email will finish, then the worker stops.</p>

    <h2>7. Available Template Tags</h2>
    <div style="overflow-x:auto;">
        <table style="width:100%;border-collapse:collapse;font-size:14px;margin:16px 0;">
            <thead><tr style="border-bottom:2px solid var(--border);"><th style="text-align:left;padding:10px 16px;">Tag</th><th style="text-align:left;padding:10px 16px;">Source</th><th style="text-align:left;padding:10px 16px;">Description</th></tr></thead>
            <tbody>
                <tr style="border-bottom:1px solid var(--border-light);"><td style="padding:10px 16px;"><code>${name}</code></td><td style="padding:10px 16px;">CSV</td><td style="padding:10px 16px;">Recipient name (auto-detected)</td></tr>
                <tr style="border-bottom:1px solid var(--border-light);"><td style="padding:10px 16px;"><code>${email}</code></td><td style="padding:10px 16px;">CSV</td><td style="padding:10px 16px;">Recipient email address</td></tr>
                <tr style="border-bottom:1px solid var(--border-light);"><td style="padding:10px 16px;"><code>${company}</code></td><td style="padding:10px 16px;">CSV</td><td style="padding:10px 16px;">From CSV "company" column</td></tr>
                <tr style="border-bottom:1px solid var(--border-light);"><td style="padding:10px 16px;"><code>${signature}</code></td><td style="padding:10px 16px;">Settings</td><td style="padding:10px 16px;">Your saved email signature</td></tr>
                <tr><td style="padding:10px 16px;"><code>${any_column}</code></td><td style="padding:10px 16px;">CSV</td><td style="padding:10px 16px;">Any CSV column header becomes a tag</td></tr>
            </tbody>
        </table>
    </div>

    <h2>8. Gmail SMTP Setup</h2>
    <p>To use Gmail as an SMTP account:</p>
    <ul>
        <li>Enable 2-Factor Authentication on your Google Account</li>
        <li>Generate an App Password at <code>myaccount.google.com/apppasswords</code></li>
        <li>Use <code>smtp.gmail.com</code>, port <code>587</code>, security <code>TLS</code></li>
        <li>Use the App Password (not your regular Gmail password)</li>
    </ul>

    <h2>Need Help?</h2>
    <p>Reach out to <a href="mailto:hello@vibeecodex.com">hello@vibeecodex.com</a> — we reply within 24 hours.</p>
</section>
<?php include __DIR__ . '/../includes/site_footer.php'; ?>
</body></html>
