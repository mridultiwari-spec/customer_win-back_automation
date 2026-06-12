<?php

$smtp_config = array(
    'host' => 'smtp.gmail.com',
    'port' => 587,
    'encryption' => 'tls',
    'username' => 'en21cs301472@medicaps.ac.in',
    'from_email' => 'en21cs301472@medicaps.ac.in',
    'from_name' => 'Customer Win-Back Automation',
);

// Alternative: For SendGrid
/*
$smtp_config = array(
    'host' => 'smtp.sendgrid.net',
    'port' => 587,
    'encryption' => 'tls',
    'username' => 'apikey',
    'password' => 'your-sendgrid-api-key',
    'from_email' => 'noreply@yourdomain.com',
    'from_name' => 'Win-Back Automation',
    'debug' => false
);
*/

// Alternative: For Outlook/Hotmail
/*
$smtp_config = array(
    'host' => 'smtp-mail.outlook.com',
    'port' => 587,
    'encryption' => 'tls',
    'username' => 'your-email@outlook.com',
    'password' => 'your-password',
    'from_email' => 'your-email@outlook.com',
    'from_name' => 'Win-Back Automation',
    'debug' => false
);
*/

// Alternative: For Zoho
/*
$smtp_config = array(
    'host' => 'smtp.zoho.com',
    'port' => 587,
    'encryption' => 'tls',
    'username' => 'your-email@zoho.com',
    'password' => 'your-password',
    'from_email' => 'your-email@zoho.com',
    'from_name' => 'Win-Back Automation',
    'debug' => false
);
*/