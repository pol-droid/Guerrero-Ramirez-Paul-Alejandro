<?php

// Google OAuth 2.0 credentials
// Obtain from: https://console.cloud.google.com/ > APIs & Services > Credentials
$gdClientId = 'YOUR_GOOGLE_CLIENT_ID.apps.googleusercontent.com' ;
$gdClientSecret = 'YOUR_GOOGLE_CLIENT_SECRET' ;
$gdApiKey = 'YOUR_GOOGLE_API_KEY' ;

// Microsoft OAuth 2.0 credentials
// Obtain from: https://portal.azure.com/ > App registrations
$odClientId = 'YOUR_MICROSOFT_CLIENT_ID' ;
$odClientSecret = 'YOUR_MICROSOFT_CLIENT_SECRET' ;

// MongoDB connection strings
// Remote (MongoDB Atlas or self-hosted): used for persistent storage
$mongoRemoteConnections = [
    'mongodb+srv://USERNAME:PASSWORD@cluster0.example.mongodb.net/wwwdrv?retryWrites=true&w=majority',
] ;
// Local (Unix socket): used for primary read/write on the app server
$mongoLocalConnection = 'mongodb://USERNAME:PASSWORD@%2Ftmp%2Fmongodb-27017.sock/wwwdrv' ;

// SMTP credentials for transactional email (e.g. site auth codes)
// Example shown for AWS SES; adapt for any SMTP provider
$smtpPassword = 'YOUR_SMTP_PASSWORD' ;
$sesSmtpUser = 'YOUR_SES_SMTP_USER' ;
$sesSmtpPassword = 'YOUR_SES_SMTP_PASSWORD' ;

// API tokens for trusted callers (e.g. abuse-reporting integrations)
// Keys are caller names, values are long random secrets you generate
$apiTokens = array(
    // 'caller-name' => 'YOUR_RANDOM_TOKEN',
) ;
