<?php
$siteTitle = 'MailVibee self-hosting costs';
$siteDescription = 'MailVibee is self-hosted. Choose and pay your own web hosting, database, and mailbox providers; billing is not built into the beta.';
include __DIR__ . '/../includes/site_head.php';
include __DIR__ . '/../includes/site_nav.php';
?>
<main class="page-content" style="max-width:820px;">
    <div class="section-label">Costs</div>
    <h1>Choose the services you want to run it on.</h1>
    <p class="page-subtitle">MailVibee is self-hosted PHP and MySQL software. The project does not include paid tiers or in-app billing. You choose your hosting, database, and email providers, and pay them according to their own plans.</p>

    <section class="section">
        <h2>What you arrange</h2>
        <ul>
            <li>A PHP web host with MySQL or MariaDB and HTTPS.</li>
            <li>SMTP mailboxes that you are authorized to send from.</li>
            <li>IMAP access if you want replies and bounces synced into the app.</li>
        </ul>
        <p>Your provider sets sending quotas, mailbox limits, and infrastructure costs. MailVibee's pacing controls do not increase those limits or guarantee delivery.</p>
        <p>Read the <a href="/pages/docs.php">setup guide</a> and <a href="/pages/features.php">feature overview</a> before choosing a host or mailbox plan.</p>
    </section>

    <section class="cta-section"><h2>Run MailVibee on your own hosting</h2><p>Set up the database and configuration, then create an account in your installation.</p><a href="/pages/docs.php" class="btn btn-primary">Read the setup guide</a></section>
</main>
<?php include __DIR__ . '/../includes/site_footer.php'; ?>
</body></html>
