<?php
$siteTitle = 'Privacy Policy — MailVibee';
$siteDescription = 'MailVibee privacy policy. How we handle your data, SMTP credentials, and campaign information.';
include __DIR__ . '/../includes/site_head.php';
include __DIR__ . '/../includes/site_nav.php';
?>
<section class="page-content">
    <div class="section-label">Legal</div>
    <h1>Privacy Policy</h1>
    <p class="page-subtitle">Last updated: <?= date('F j, Y') ?></p>

    <h2>1. Introduction</h2>
    <p>MailVibee ("we", "our", "us") is operated by VibeeCodex. This Privacy Policy explains how we collect, use, and protect your information when you use the MailVibee platform at mailvibee.com.</p>

    <h2>2. Information We Collect</h2>
    <p><strong>Account information:</strong> When you register, we collect your name, email address, and a hashed password. Passwords are hashed using bcrypt and never stored in plaintext.</p>
    <p><strong>SMTP credentials:</strong> When you add SMTP accounts, we store the server details and encrypt passwords using AES-256-CBC encryption at rest. We never transmit your SMTP passwords to any third party.</p>
    <p><strong>Campaign data:</strong> We store campaign content, recipient lists, sending logs, and open tracking data. This data is associated with your account and isolated from other users.</p>
    <p><strong>Usage data:</strong> We may collect basic analytics (page views, feature usage) to improve the product. We do not sell this data.</p>

    <h2>3. How We Use Your Information</h2>
    <ul>
        <li>To provide and maintain the MailVibee service</li>
        <li>To authenticate you and secure your account</li>
        <li>To send emails on your behalf through your configured SMTP accounts</li>
        <li>To track email opens when you enable open tracking</li>
        <li>To improve the product based on usage patterns</li>
    </ul>

    <h2>4. Data Security</h2>
    <p>We take security seriously. SMTP passwords are encrypted with AES-256-CBC. User passwords are hashed with bcrypt (cost factor 12). All forms use CSRF protection. SQL queries use prepared statements to prevent injection attacks.</p>

    <h2>5. Data Sharing</h2>
    <p>We do not sell, rent, or share your personal information with third parties. Your campaign data, recipient lists, and SMTP credentials are never shared.</p>

    <h2>6. Data Retention</h2>
    <p>Your data is retained as long as your account is active. You can delete campaigns, templates, and SMTP accounts at any time. To delete your entire account and associated data, contact us at <a href="mailto:hello@vibeecodex.com">hello@vibeecodex.com</a>.</p>

    <h2>7. Open Tracking</h2>
    <p>When you enable open tracking for a campaign, MailVibee inserts an invisible 1x1 pixel image in each email. When a recipient opens the email and loads images, we record the open event (timestamp and count). Recipients are not individually identified beyond the email address you provided in the CSV.</p>

    <h2>8. Cookies</h2>
    <p>We use session cookies to maintain your login state. We do not use advertising cookies or third-party tracking cookies.</p>

    <h2>9. Your Rights</h2>
    <p>You have the right to access, correct, or delete your personal data. You can update your profile in Settings or contact us for data export or deletion requests.</p>

    <h2>10. Changes to This Policy</h2>
    <p>We may update this Privacy Policy from time to time. Changes will be posted on this page with an updated "Last updated" date.</p>

    <h2>11. Contact Us</h2>
    <p>For privacy-related questions, contact us at <a href="mailto:hello@vibeecodex.com">hello@vibeecodex.com</a>.</p>
</section>
<?php include __DIR__ . '/../includes/site_footer.php'; ?>
</body></html>
