<?php
require_once __DIR__ . '/../includes/db.php';
requireLogin();

$filename = "mailvibee_smtp_sample.csv";

header("Content-Type: text/csv");
header("Content-Disposition: attachment; filename=\"$filename\"");

$output = fopen("php://output", "w");
fputcsv($output, ['Email', 'Password', 'Sender Name', 'SMTP Host', 'SMTP Port', 'SMTP Secure', 'IMAP Host', 'IMAP Port', 'IMAP Secure']);
fputcsv($output, ['hello@example.com', 'mypassword123', 'John Doe', 'smtp.example.com', '587', 'tls', 'imap.example.com', '993', 'ssl']);
fputcsv($output, ['sales@example.com', 'supersecret456', 'Jane Smith', 'smtp.example.com', '465', 'ssl', 'imap.example.com', '993', 'ssl']);
fclose($output);
exit;
