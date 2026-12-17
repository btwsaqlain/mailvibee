<?php
// Site head component
$siteTitle = $siteTitle ?? 'MailVibee | Self-Hosted Cold Email';
$siteDescription = $siteDescription ?? 'Personalize email campaigns, set a human sending cadence, and manage replies from your connected mailboxes.';
$siteUrl = rtrim(getenv('APP_URL') ?: 'https://esend.vibeecodex.com', '/');
$siteImage = $siteUrl . '/assets/images/dashboard_mockup.png';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($siteTitle) ?></title>
    <meta name="description" content="<?= htmlspecialchars($siteDescription) ?>">
    <meta name="author" content="VibeeCodex">
    <link rel="canonical" href="<?= htmlspecialchars($siteUrl . explode('?', $_SERVER['REQUEST_URI'] ?? '/')[0], ENT_QUOTES, 'UTF-8') ?>">

    <!-- Open Graph -->
    <meta property="og:type" content="website">
    <meta property="og:title" content="<?= htmlspecialchars($siteTitle) ?>">
    <meta property="og:description" content="<?= htmlspecialchars($siteDescription) ?>">
    <meta property="og:url" content="<?= htmlspecialchars($siteUrl . explode('?', $_SERVER['REQUEST_URI'] ?? '/')[0], ENT_QUOTES, 'UTF-8') ?>">
    <meta property="og:image" content="<?= $siteImage ?>">
    <meta property="og:site_name" content="MailVibee">

    <!-- Twitter -->
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="<?= htmlspecialchars($siteTitle) ?>">
    <meta name="twitter:description" content="<?= htmlspecialchars($siteDescription) ?>">
    <meta name="twitter:image" content="<?= $siteImage ?>">

    <!-- Styles -->
    <link rel="stylesheet" href="/assets/css/app.css">
    <link rel="stylesheet" href="/assets/css/site.css">

    <link rel="stylesheet" href="/assets/css/dispatch.css">
    <script defer src="/assets/js/site.js"></script>
    <!-- Schema.org -->
    <script type="application/ld+json">
    {
        "@context": "https://schema.org",
        "@type": "SoftwareApplication",
        "name": "MailVibee",
        "applicationCategory": "BusinessApplication",
        "operatingSystem": "Web",
        "offers": {
            "@type": "Offer",
            "price": "0",
            "priceCurrency": "USD"
        },
        "description": "<?= htmlspecialchars($siteDescription, ENT_QUOTES, 'UTF-8') ?>",
        "url": "<?= $siteUrl ?>",
        "publisher": {
            "@type": "Organization",
            "name": "VibeeCodex",
            "url": "https://vibeecodex.com"
        },
        "featureList": [
            "SMTP sending from connected mailboxes",
            "CSV contact personalization",
            "Scheduled campaigns and follow-up sequences",
            "Shared reply inbox and bounce handling",
            "Campaign analytics and template history"
        ]
    }
    </script>
</head>
<body>
