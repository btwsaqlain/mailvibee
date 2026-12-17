<?php
$siteTitle = 'Cold Email & Email Marketing Features | MailVibee';
$siteDescription = 'Explore MailVibee campaign pacing, SMTP accounts, CSV personalization, scheduled follow-ups, reply inbox, bounce handling, and reporting.';
include __DIR__ . '/../includes/site_head.php';
include __DIR__ . '/../includes/site_nav.php';
?>
<main class="page-content" style="max-width:1000px;">
    <header style="text-align:center;margin-bottom:56px;">
        <div class="section-label">MailVibee features</div>
        <h1 style="font-size:clamp(32px,4vw,48px);letter-spacing:-1px;line-height:1.1;margin-bottom:16px;">Cold email that still feels personal.</h1>
        <p class="page-subtitle" style="max-width:680px;margin:0 auto;">Plan targeted email outreach, set a pace that suits your mail provider, and keep follow-up and replies together in a self-hosted workspace.</p>
    </header>

    <section class="feature-grid" aria-label="MailVibee campaign features" style="margin-bottom:60px;">
        <article class="feature-card"><h3>Send from your own SMTP accounts</h3><p>Connect mailboxes you control. Choose a delay between messages and distribute campaign sends across your active accounts.</p></article>
        <article class="feature-card"><h3>Personalize from CSV contacts</h3><p>Import contact fields and use them in the subject and message, so each recipient gets a relevant version of your email.</p></article>
        <article class="feature-card"><h3>Schedule campaigns and follow-ups</h3><p>Set a launch time, write follow-up steps, and choose how long to wait between messages.</p></article>
        <article class="feature-card"><h3>Keep conversations in Unibox</h3><p>Connect IMAP to sync replies across mailboxes and answer from the same workspace.</p></article>
        <article class="feature-card"><h3>Stop follow-ups on replies and bounces</h3><p>Reply and bounce checks update campaign contacts. Hard bounces are added to a per-user suppression list.</p></article>
        <article class="feature-card"><h3>Compare message variants</h3><p>Test subject and body variants, set a wait period, and review campaign results before choosing a winner.</p></article>
        <article class="feature-card"><h3>Review campaign activity</h3><p>See send status, failures, detected replies, opens, and tracked clicks. Export campaign results when you need a local report.</p></article>
        <article class="feature-card"><h3>Reuse and revise templates</h3><p>Write with the visual editor, save reusable templates, and browse previous versions after edits.</p></article>
        <article class="feature-card"><h3>Keep user workspaces separate</h3><p>Each account has its own sender settings, campaigns, contacts, and templates.</p></article>
        <article class="feature-card"><h3>Run it on your own hosting</h3><p>MailVibee uses PHP and MySQL and sends through the SMTP and IMAP services you configure.</p></article>
    </section>
    <section class="cta-section"><h2>Plan your next campaign</h2><p>Connect a mailbox, personalize a message, and choose when follow-ups should go out.</p><a href="/portal/register.php" class="btn btn-primary">Create an account</a></section>
</main>
<?php include __DIR__ . '/../includes/site_footer.php'; ?>
</body></html>
