<?php
$siteTitle = 'Pricing — MailVibee';
$siteDescription = 'MailVibee is free during beta. Get lifetime early access to SMTP rotation, open tracking, and more.';
include __DIR__ . '/../includes/site_head.php';
include __DIR__ . '/../includes/site_nav.php';
?>
<section class="page-content" style="max-width:1100px;">
    <div style="text-align:center;margin-bottom:56px;">
        <div class="section-label">Pricing</div>
        <h1 style="font-size:clamp(32px,4vw,48px);letter-spacing:-1px;line-height:1.1;margin-bottom:16px;">Simple, transparent pricing</h1>
        <p class="page-subtitle" style="max-width:500px;margin:0 auto;">MailVibee is free during the beta. Early adopters get lifetime access to generous free limits when paid plans launch.</p>
    </div>
    <div class="pricing-grid">
        <div class="pricing-card">
            <h3>Starter</h3>
            <p class="text-muted text-sm">For individuals testing the waters</p>
            <div class="price">$0</div>
            <div class="price-label">Free during beta</div>
            <ul class="pricing-features">
                <li>Up to 3 SMTP accounts</li>
                <li>Unlimited templates</li>
                <li>500 emails per campaign</li>
                <li>Open tracking</li>
                <li>CSV personalization</li>
                <li>File attachments</li>
            </ul>
            <a href="/portal/register.php" class="btn btn-primary btn-block">Get Started Free</a>
        </div>
        <div class="pricing-card featured">
            <h3>Growth</h3>
            <p class="text-muted text-sm">For teams running regular campaigns</p>
            <div class="price">$0</div>
            <div class="price-label">Free during beta — $29/mo after</div>
            <ul class="pricing-features">
                <li>Up to 10 SMTP accounts</li>
                <li>Unlimited templates</li>
                <li>5,000 emails per campaign</li>
                <li>Open tracking + analytics</li>
                <li>Priority background sending</li>
                <li>Template version history</li>
                <li>Email signature system</li>
            </ul>
            <a href="/portal/register.php" class="btn btn-primary btn-block">Get Early Access</a>
        </div>
        <div class="pricing-card">
            <h3>Scale</h3>
            <p class="text-muted text-sm">For high-volume senders</p>
            <div class="price">$0</div>
            <div class="price-label">Free during beta — $79/mo after</div>
            <ul class="pricing-features">
                <li>Unlimited SMTP accounts</li>
                <li>Unlimited templates</li>
                <li>Unlimited emails per campaign</li>
                <li>Advanced analytics</li>
                <li>API access (coming soon)</li>
                <li>Priority support</li>
                <li>Custom sender domains</li>
            </ul>
            <a href="/portal/register.php" class="btn btn-block">Get Early Access</a>
        </div>
    </div>
</section>

<section class="section">
    <div class="section-header">
        <div class="section-label">FAQ</div>
        <h2>Pricing questions</h2>
    </div>
    <div class="faq-list">
        <div class="faq-item">
            <button class="faq-question" onclick="this.parentElement.classList.toggle('open')">Will I have to pay when beta ends?<span class="faq-toggle">+</span></button>
            <div class="faq-answer">Beta users will be grandfathered into generous free limits. You'll only need to upgrade if your usage exceeds those limits. We'll give plenty of notice before any changes.</div>
        </div>
        <div class="faq-item">
            <button class="faq-question" onclick="this.parentElement.classList.toggle('open')">Is a credit card required?<span class="faq-toggle">+</span></button>
            <div class="faq-answer">No. MailVibee is completely free during beta with no credit card required. Just sign up and start sending.</div>
        </div>
        <div class="faq-item">
            <button class="faq-question" onclick="this.parentElement.classList.toggle('open')">What happens to my data if I don't upgrade?<span class="faq-toggle">+</span></button>
            <div class="faq-answer">Your data stays safe. If you exceed free limits, you'll still be able to access and export everything — you just won't be able to create new campaigns until you upgrade or reduce usage.</div>
        </div>
    </div>
</section>

<section class="cta-section"><h2>Start for free today</h2><p>No credit card. No hidden fees. Just better email campaigns.</p><a href="/portal/register.php" class="btn btn-primary">Create Free Account →</a></section>
<?php include __DIR__ . '/../includes/site_footer.php'; ?>
</body></html>
