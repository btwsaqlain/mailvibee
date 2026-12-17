<?php
$siteTitle = 'Contact MailVibee — Get in Touch';
$siteDescription = 'Get in touch with the MailVibee team for support, sales inquiries, or just to say hi.';
include __DIR__ . '/../includes/site_head.php';
include __DIR__ . '/../includes/site_nav.php';
?>

<!-- Contact Hero -->
<section class="contact-hero">
    <div class="contact-header">
        <div class="pill-badge">CONTACT US</div>
        <h1>Contact <span>MAILVIBEE</span></h1>
        <p>Our support and sales teams are ready to help.</p>
    </div>

    <!-- Contact Cards Grid -->
    <div class="contact-cards-grid">
        <div class="contact-card">
            <div class="contact-icon">
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M21.75 6.75v10.5a2.25 2.25 0 01-2.25 2.25h-15a2.25 2.25 0 01-2.25-2.25V6.75m19.5 0A2.25 2.25 0 0019.5 4.5h-15a2.25 2.25 0 00-2.25 2.25m19.5 0v.243a2.25 2.25 0 01-1.07 1.916l-7.5 4.615a2.25 2.25 0 01-2.36 0L3.32 8.91a2.25 2.25 0 01-1.07-1.916V6.75"/></svg>
            </div>
            <div>
                <div class="card-title">EMAIL US</div>
                <div class="card-detail">support@vibeecodex.com</div>
            </div>
        </div>
        <div class="contact-card">
            <div class="contact-icon">
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M12 21a9.004 9.004 0 008.716-6.747M12 21a9.004 9.004 0 01-8.716-6.747M12 21c2.485 0 4.5-4.03 4.5-9S14.485 3 12 3m0 18c-2.485 0-4.5-4.03-4.5-9S9.515 3 12 3m0 0a8.997 8.997 0 017.843 4.582M12 3a8.997 8.997 0 00-7.843 4.582m15.686 0A11.953 11.953 0 0112 10.5c-2.998 0-5.74-1.1-7.843-2.918m15.686 0A8.959 8.959 0 0121 12c0 .778-.099 1.533-.284 2.253m0 0A17.919 17.919 0 0112 16.5c-3.162 0-6.133-.815-8.716-2.247m0 0A9.015 9.015 0 013 12c0-1.605.42-3.113 1.157-4.418"/></svg>
            </div>
            <div>
                <div class="card-title">SALES INQUIRIES</div>
                <div class="card-detail">sales@vibeecodex.com</div>
            </div>
        </div>
        <div class="contact-card">
            <div class="contact-icon">
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6h4.5m4.5 0a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
            </div>
            <div>
                <div class="card-title">SUPPORT HOURS</div>
                <div class="card-detail">24 / 7 available</div>
            </div>
        </div>
    </div>
</section>

<!-- Split Layout Contact Section -->
<section class="split-contact-section">
    <div class="contact-left">
        <div class="split-label">SEND A MESSAGE</div>
        <h2>We'd love to <span>hear from you</span></h2>
        
        <form class="gymnexa-contact-form" id="support-draft" action="mailto:support@vibeecodex.com" method="post" enctype="text/plain">
            <div class="form-row">
                <div class="form-group">
                    <label for="sender">Your Name</label>
                <input required name="sender" id="sender" type="text" placeholder="John Smith">
                </div>
                <div class="form-group">
                    <label for="email">Email Address</label>
                <input required name="email" id="email" type="email" placeholder="you@example.com">
                </div>
            </div>
            <div class="form-group">
                <label for="subject">Subject</label>
                <input required name="subject" id="subject" type="text" placeholder="How can we help?">
            </div>
            <div class="form-group">
                <label for="message">Message</label>
                <textarea required name="message" id="message" rows="4" placeholder="Tell us more about your enquiry..."></textarea>
            </div>
            <button type="submit" class="btn btn-primary">
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" style="width:16px; height:16px; margin-right:8px;"><path stroke-linecap="round" stroke-linejoin="round" d="M12 19l9 2-9-18-9 18 9-2zm0 0v-8"/></svg>
                Open email draft
            </button>
        </form>
        <p>Send from your email app or write directly to <a href="mailto:support@vibeecodex.com">support@vibeecodex.com</a>.</p>
    </div>
    
    <div class="contact-right">
        <div class="split-label">FIND US</div>
        <h2>Our <span>Office</span></h2>
        
        <div class="office-card">
            <div class="office-icon">
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M15 10.5a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" d="M19.5 10.5c0 7.142-7.5 11.25-7.5 11.25S4.5 17.642 4.5 10.5a7.5 7.5 0 1115 0z"/></svg>
            </div>
            <div class="office-address">Peshawar, Pakistan — VibeeCodex HQ</div>
        </div>
        
        <!-- Embedded Map placeholder (styling mimic) -->
        <div class="map-placeholder">
            <iframe src="https://www.google.com/maps/embed?pb=!1m18!1m12!1m3!1d105634.3413988676!2d71.43926838321683!3d33.97750868853754!2m3!1f0!2f0!3f0!3m2!1i1024!2i768!4f13.1!3m3!1m2!1s0x38d917b90f0e79cf%3A0xa816b2637558a412!2sPeshawar%2C%20Khyber%20Pakhtunkhwa%2C%20Pakistan!5e0!3m2!1sen!2s!4v1714562000000!5m2!1sen!2s" width="100%" height="100%" style="border:0; border-radius: 12px;" allowfullscreen="" loading="lazy" referrerpolicy="no-referrer-when-downgrade"></iframe>
        </div>
    </div>
</section>

<!-- Meet Our Team -->
<section class="team-profiles-section">
    <div class="section-header">
        <div class="section-label" style="text-align: center; margin-bottom: 16px;">THE PEOPLE</div>
        <h2 style="text-align: center;">Meet Our <span>Team</span></h2>
        <p style="text-align: center; color: var(--text-secondary);">The people behind MailVibee — building the future of cold outreach.</p>
    </div>
    
    <div class="team-profiles-grid">
        <div class="profile-card">
            <div class="profile-avatar">S</div>
            <div class="profile-name">Saqlain</div>
            <div class="profile-role">Founder & CEO</div>
        </div>
        <div class="profile-card">
            <div class="profile-avatar">U</div>
            <div class="profile-name">Uzair Ahmed</div>
            <div class="profile-role">CTO & Lead Engineer</div>
        </div>
        <div class="profile-card">
            <div class="profile-avatar">H</div>
            <div class="profile-name">Haider Raza</div>
            <div class="profile-role">Head of Design</div>
        </div>
        <div class="profile-card">
            <div class="profile-avatar">H</div>
            <div class="profile-name">Hassan Iqbal</div>
            <div class="profile-role">Customer Success</div>
        </div>
    </div>
</section>

<?php include __DIR__ . '/../includes/site_footer.php'; ?>
</body>
</html>
