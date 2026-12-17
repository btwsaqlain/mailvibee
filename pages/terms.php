<?php
$siteTitle = 'Terms of Service — MailVibee';
$siteDescription = 'MailVibee terms of service. Acceptable use, limitations, and your responsibilities.';
include __DIR__ . '/../includes/site_head.php';
include __DIR__ . '/../includes/site_nav.php';
?>
<section class="page-content">
    <div class="section-label">Legal</div>
    <h1>Terms of Service</h1>
    <p class="page-subtitle">Last updated: <?= date('F j, Y') ?></p>

    <h2>1. Acceptance of Terms</h2>
    <p>By accessing or using MailVibee ("the Service"), operated by VibeeCodex, you agree to be bound by these Terms of Service. If you do not agree, do not use the Service.</p>

    <h2>2. Description of Service</h2>
    <p>MailVibee is an email campaign management platform that allows you to create, personalize, and send email campaigns using your own SMTP accounts. The Service includes template management, CSV-based personalization, SMTP rotation, open tracking, and background sending capabilities.</p>

    <h2>3. Account Responsibilities</h2>
    <p>You are responsible for maintaining the security of your account credentials. You must provide accurate registration information. You are responsible for all activity that occurs under your account.</p>

    <h2>4. Acceptable Use</h2>
    <p>You agree not to use MailVibee to:</p>
    <ul>
        <li>Send unsolicited bulk email (spam)</li>
        <li>Send emails that violate CAN-SPAM, GDPR, or any applicable anti-spam legislation</li>
        <li>Harvest or collect email addresses without consent</li>
        <li>Send malicious content, malware, or phishing emails</li>
        <li>Impersonate another person or entity</li>
        <li>Violate any applicable laws or regulations</li>
    </ul>
    <p>We reserve the right to suspend or terminate accounts that violate these terms.</p>

    <h2>5. SMTP Accounts</h2>
    <p>You are responsible for the SMTP accounts you configure in MailVibee. You must have authorization to send emails from those accounts. We encrypt stored credentials but are not liable for unauthorized access resulting from compromised server environments you control.</p>

    <h2>6. Data and Content</h2>
    <p>You retain ownership of all content you create and upload (templates, CSV files, campaign data). We do not claim any intellectual property rights over your content.</p>

    <h2>7. Service Availability</h2>
    <p>MailVibee is provided "as is" during the beta period. We aim for high availability but do not guarantee uninterrupted service. We may perform maintenance, updates, or changes that temporarily affect availability.</p>

    <h2>8. Limitation of Liability</h2>
    <p>To the fullest extent permitted by law, VibeeCodex shall not be liable for any indirect, incidental, special, consequential, or punitive damages resulting from your use of the Service, including but not limited to email deliverability issues, data loss, or service interruptions.</p>

    <h2>9. Beta Terms</h2>
    <p>During the beta period, the Service is provided free of charge. Features, limits, and pricing may change when the beta period ends. We will provide reasonable notice before implementing paid plans.</p>

    <h2>10. Termination</h2>
    <p>You may stop using the Service at any time. We may suspend or terminate your access for violation of these terms. Upon termination, your data may be deleted after a reasonable retention period.</p>

    <h2>11. Changes to Terms</h2>
    <p>We may update these Terms from time to time. Continued use of the Service after changes constitutes acceptance of the new terms.</p>

    <h2>12. Contact</h2>
    <p>For questions about these terms, contact us at <a href="mailto:hello@vibeecodex.com">hello@vibeecodex.com</a>.</p>
</section>
<?php include __DIR__ . '/../includes/site_footer.php'; ?>
</body></html>
