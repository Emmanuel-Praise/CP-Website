<?php
/**
 * Copy this file to includes/mail_config.php on the server and fill in the
 * Gmail App Password. Never commit the real password to Git.
 */
declare(strict_types=1);

define('CATUC_SMTP_HOST', 'smtp.gmail.com');
define('CATUC_SMTP_PORT', 587);
define('CATUC_SMTP_SECURE', 'tls'); // tls, ssl or none
define('CATUC_SMTP_USER', 'portalcatuc@gmail.com');
define('CATUC_SMTP_PASS', 'YOUR_APP_PASSWORD_HERE');
define('CATUC_MAIL_FROM', 'portalcatuc@gmail.com');
define('CATUC_MAIL_FROM_NAME', 'CATUC Examinations Authority');
define('CATUC_SMTP_TIMEOUT', 30);

// Generate a long random value for production.
define('CATUC_ATTENDANCE_CRON_KEY', 'CHANGE_ME_RANDOM_CRON_KEY');
