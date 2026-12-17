<?php
$siteTitle = 'MailVibee — Email outreach and shared inbox';
$siteDescription = 'Write personalized campaigns, schedule follow-ups and manage replies from your connected mailboxes in MailVibee.';
include __DIR__ . '/includes/site_head.php';
include __DIR__ . '/includes/site_nav.php';
?>
<main class="post">
    <section class="dispatch">
        <div class="dispatch-copy">
            <div class="caption">Email outreach &nbsp; / &nbsp; Public beta</div>
            <h1>Send in bulk.<br><em>Keep it personal.</em></h1>
            <p>Write one email, tailor it to each contact, and keep every reply in one inbox.</p>
            <div class="post-actions">
                <a class="btn btn-primary" href="/portal/register.php">Start for free <span>↗</span></a>
                <a href="#how-it-works">How it works ↓</a>
            </div>
        </div>
        <?php include __DIR__ . '/includes/letter.svg'; ?>
    </section>
    <section id="how-it-works" class="workflow">
        <div>
            <div class="caption">Campaign workflow</div>
            <h2>From list to reply.</h2>
            <a href="/pages/docs.php">Read the setup guide ↗</a>
        </div>
        <ol>
            <li><h3>Connect your mailbox</h3><p>Add your SMTP account and send a test email to check the connection.</p></li>
            <li><h3>Make each message specific</h3><p>Import a CSV and use fields like first name and company in your subject and message.</p></li>
            <li><h3>Schedule your follow-ups</h3><p>Choose when each step goes out and how long to wait between emails.</p></li>
            <li><h3>Pick up the conversation</h3><p>Read and answer replies across connected accounts in Unibox.</p></li>
        </ol>
    </section>
    <section class="post-end"><h2>Ready to write?</h2><a class="btn btn-primary" href="/portal/register.php">Create an account ↗</a></section>
</main>
<script defer src="/assets/vendor/gsap.min.js"></script>
<script defer src="/assets/vendor/ScrollTrigger.min.js"></script>
<script defer src="/assets/js/dispatch.js"></script>
<?php include __DIR__ . '/includes/site_footer.php'; ?>
</body>
</html>