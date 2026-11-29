<?php
// Local development (Laragon + Mailpit). Not deployed.
 define('SMTP_HOST', '127.0.0.1');
 define('SMTP_PORT', 1025);
 define('SMTP_SECURE', '');           // Mailpit: no TLS
 define('SMTP_USER', '');             // Mailpit: no auth
 define('SMTP_PASS', '');
 define('MAIL_FROM_ADDRESS', 'noreply@clubmanager.com');
 define('MAIL_FROM_NAME', 'Club Manager (local)');
 define('MAIL_HOURLY_LIMIT', 150);
?>