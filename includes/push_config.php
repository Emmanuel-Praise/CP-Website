<?php
/**
 * Browser Push (Web Push / VAPID) configuration.
 * Keys are HARDCODED per site owner request — do NOT move to system_settings.
 * Private key must never be exposed to the browser.
 */
declare(strict_types=1);

define('PUSH_VAPID_SUBJECT', 'mailto:portalcatuc@gmail.com');
define('PUSH_VAPID_PUBLIC_KEY', 'BGcc9_L1pab8zOIWJXXtLIz5mIMLwdX9gb2TsiqpEQe46QdlGpi2CXjPCOYZhABw24lEHB5no0yfOYO5k0CIiNE');
define('PUSH_VAPID_PRIVATE_KEY', (string)(getenv('PUSH_VAPID_PRIVATE_KEY') ?: ''));

// Default TTLs (seconds)
define('PUSH_TTL_REMINDER', 3600);   // class reminders
define('PUSH_TTL_BIRTHDAY', 86400);  // birthdays

// Secret guard for cron-over-HTTP (?key=...). CLI runs bypass it.
define('PUSH_CRON_KEY', (string)(getenv('PUSH_CRON_KEY') ?: ''));

// Send-attempt debug log (server-side visibility for live pushes).
// Path is relative to the portal root. Rotate handled in code (~500KB).
define('PUSH_DEBUG_LOG', __DIR__ . '/../cron/push_debug.log');
