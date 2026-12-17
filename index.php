<?php
$siteTitle = 'MailVibee | Self-Hosted Cold Email & Email Marketing';
$siteDescription = 'Send human-paced cold email campaigns from your own SMTP accounts. Personalize CSV contacts, schedule follow-ups, and manage replies in one inbox.';
include __DIR__ . '/includes/site_head.php';
include __DIR__ . '/includes/site_nav.php';
?>
<main class="post">
    <section class="dispatch">
        <div class="dispatch-copy">
            <div class="caption">Email outreach &nbsp; / &nbsp; Public beta</div>
            <h1>Cold email at a human pace.<br><em>Keep it personal.</em></h1>
            <p>Send from your connected mailboxes, choose the cadence, personalize each message, and keep replies in one inbox.</p>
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
            <li><h3>Connect your mailbox</h3><p>Add an SMTP account, configure IMAP for replies, and send a test message.</p></li>
            <li><h3>Personalize the first email</h3><p>Import a CSV and use contact fields such as name and company in each message.</p></li>
            <li><h3>Choose a sending cadence</h3><p>Set the delay between messages and schedule follow-ups that stop when a reply or bounce is detected.</p></li>
            <li><h3>Continue the conversation</h3><p>Review and answer messages from connected accounts in Unibox.</p></li>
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
