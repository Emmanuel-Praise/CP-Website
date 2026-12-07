<?php
/**
 * Temporary, read-only Web Push deployment diagnostic.
 * CLI: php cron/push_diagnose.php
 * Web: /cron/push_diagnose.php?key=YOUR_PUSH_CRON_KEY
 * Does not send a push or create/update database tables.
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/push_config.php';

if (php_sapi_name() !== 'cli') {
    header('Content-Type: application/json; charset=utf-8');
    if (!hash_equals(PUSH_CRON_KEY, (string)($_GET['key'] ?? ''))) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'forbidden']);
        exit;
    }
}

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/web_push.php';

$out = [
    'ok' => true,
    'checked_at' => date('Y-m-d H:i:s T'),
    'php_version' => PHP_VERSION,
    'script_path' => __FILE__,
    'database_connection_file' => 'includes/db.php',
    'checks' => [],
    'issues' => [],
];

try {
    $out['database_name'] = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
    $out['checks']['database_connection'] = $out['database_name'] !== '';
} catch (Throwable $e) {
    $out['checks']['database_connection'] = false;
    $out['issues'][] = 'Could not query the selected database.';
}

foreach (['curl', 'openssl', 'bcmath', 'mbstring', 'json'] as $extension) {
    $out['checks']['php_ext_' . $extension] = extension_loaded($extension);
    if (!extension_loaded($extension)) $out['issues'][] = 'PHP extension is missing: ' . $extension;
}

function pushDiagTableExists(PDO $pdo, string $table): bool
{
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?');
    $stmt->execute([$table]);
    return (int)$stmt->fetchColumn() > 0;
}

$tableNames = ['push_subscriptions', 'app_push_tokens', 'push_scan_state', 'notifications_log', 'announcements', 'announcement_courses', 'announcement_roles'];
foreach ($tableNames as $tableName) {
    try {
        $exists = pushDiagTableExists($pdo, $tableName);
        $out['checks']['table_' . $tableName] = $exists;
        if (!$exists) $out['issues'][] = 'Required table is missing: ' . $tableName;
    } catch (Throwable $e) {
        $out['checks']['table_' . $tableName] = false;
        $out['issues'][] = 'Could not inspect table: ' . $tableName;
    }
}

$cryptoReady = extension_loaded('bcmath') && extension_loaded('openssl');
if ($cryptoReady) {
    try {
        $pub = WebPush::b64urlDecode(PUSH_VAPID_PUBLIC_KEY);
        $priv = WebPush::b64urlDecode(PUSH_VAPID_PRIVATE_KEY);
        $out['vapid_public_key_bytes'] = is_string($pub) ? strlen($pub) : 0;
        $out['vapid_private_key_bytes'] = is_string($priv) ? strlen($priv) : 0;
        $out['checks']['vapid_key_pair_match'] = is_string($pub) && is_string($priv)
            && strlen($priv) === 32
            && WebPush::affineToUncompressed(WebPush::scalarMul($priv, WebPush::generatorJ())) === $pub;
        $jwt = WebPush::vapidJwt('https://fcm.googleapis.com');
        $out['checks']['vapid_jwt_signing'] = is_string($jwt) && substr_count($jwt, '.') === 2;
        if (!$out['checks']['vapid_key_pair_match']) $out['issues'][] = 'The configured VAPID public and private keys do not match.';
        if (!$out['checks']['vapid_jwt_signing']) $out['issues'][] = 'The server could not sign a VAPID token.';
    } catch (Throwable $e) {
        $out['checks']['vapid_key_pair_match'] = false;
        $out['checks']['vapid_jwt_signing'] = false;
        $out['issues'][] = 'VAPID crypto check failed: ' . substr($e->getMessage(), 0, 180);
    }
} else {
    $out['checks']['vapid_key_pair_match'] = false;
    $out['checks']['vapid_jwt_signing'] = false;
}

if (extension_loaded('curl')) {
    $ch = curl_init('https://fcm.googleapis.com/');
    curl_setopt_array($ch, [
        CURLOPT_NOBODY => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 7,
        CURLOPT_CONNECTTIMEOUT => 5,
    ]);
    $result = curl_exec($ch);
    $curlError = curl_error($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    $out['fcm_http_code'] = $httpCode;
    $out['checks']['fcm_network_reachable'] = $result !== false;
    if ($result === false) {
        $out['fcm_network_error'] = substr($curlError, 0, 180);
        $out['issues'][] = 'This server could not reach fcm.googleapis.com.';
    }
}

try {
    if (pushDiagTableExists($pdo, 'push_subscriptions')) {
        $out['subscription_count'] = (int)$pdo->query('SELECT COUNT(*) FROM push_subscriptions')->fetchColumn();
        $out['subscriber_account_count'] = (int)$pdo->query('SELECT COUNT(DISTINCT user_id) FROM push_subscriptions')->fetchColumn();
    }
    if (pushDiagTableExists($pdo, 'app_push_tokens')) {
        $out['app_token_count'] = (int)$pdo->query('SELECT COUNT(*) FROM app_push_tokens')->fetchColumn();
        $out['app_token_account_count'] = (int)$pdo->query('SELECT COUNT(DISTINCT user_id) FROM app_push_tokens')->fetchColumn();
    }
    $fcmConfig = __DIR__ . '/../includes/fcm_config.php';
    if (is_file($fcmConfig)) require_once $fcmConfig;
    $fcmPath = trim((string)(getenv('FCM_SERVICE_ACCOUNT_PATH') ?: ($_SERVER['FCM_SERVICE_ACCOUNT_PATH'] ?? (defined('FCM_SERVICE_ACCOUNT_PATH') ? FCM_SERVICE_ACCOUNT_PATH : ''))));
    $out['checks']['fcm_service_account_readable'] = $fcmPath !== '' && is_file($fcmPath) && is_readable($fcmPath);
    if (($out['app_token_account_count'] ?? 0) > 0 && !$out['checks']['fcm_service_account_readable']) {
        $out['issues'][] = 'App devices are registered, but the FCM service-account file is not configured or readable.';
    }
    if (pushDiagTableExists($pdo, 'notifications_log')) {
        $stmt = $pdo->query("SELECT kind, status, COUNT(*) AS total FROM notifications_log GROUP BY kind, status ORDER BY kind, status");
        $out['delivery_log_counts'] = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stmt = $pdo->query("SELECT response_code, COUNT(*) AS total FROM notifications_log WHERE kind = 'announcement' GROUP BY response_code ORDER BY response_code");
        $out['announcement_response_codes'] = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    if (pushDiagTableExists($pdo, 'announcements')) {
        $out['published_unexpired_announcement_count'] = (int)$pdo->query("SELECT COUNT(*) FROM announcements
            WHERE (is_published = 1 OR is_published IS NULL)
              AND (expires_at IS NULL OR expires_at > NOW())")->fetchColumn();
        if ($out['published_unexpired_announcement_count'] === 0) {
            $out['issues'][] = 'There are no published, unexpired announcements to notify.';
        }
    }

    // Show recipient/pending counts for up to five latest active announcements.
    $out['recent_announcements'] = [];
    if (pushDiagTableExists($pdo, 'announcements') && pushDiagTableExists($pdo, 'push_subscriptions')
        && pushDiagTableExists($pdo, 'app_push_tokens')
        && pushDiagTableExists($pdo, 'notifications_log')
        && pushDiagTableExists($pdo, 'announcement_courses')
        && pushDiagTableExists($pdo, 'announcement_roles')) {
        $announcements = $pdo->query("SELECT a.announcement_id, a.title, a.is_published, a.expires_at
            FROM announcements a
            WHERE (a.is_published = 1 OR a.is_published IS NULL)
              AND (a.expires_at IS NULL OR a.expires_at > NOW())
            ORDER BY COALESCE(a.published_at, a.created_at) DESC
            LIMIT 5")->fetchAll(PDO::FETCH_ASSOC);
        $courseStmt = $pdo->prepare('SELECT course_id FROM announcement_courses WHERE announcement_id = ?');
        $roleStmt = $pdo->prepare('SELECT role FROM announcement_roles WHERE announcement_id = ?');
        $doneStmt = $pdo->prepare("SELECT user_id FROM notifications_log WHERE kind = 'announcement' AND ref_key = ? AND status IN ('claimed', 'sent')");

        foreach ($announcements as $announcement) {
            $annId = (string)$announcement['announcement_id'];
            $courseStmt->execute([$annId]);
            $courseIds = $courseStmt->fetchAll(PDO::FETCH_COLUMN);
            $roleStmt->execute([$annId]);
            $roles = $roleStmt->fetchAll(PDO::FETCH_COLUMN);
            $recipients = [];
            if (!$courseIds && !$roles) {
                $recipients = $pdo->query('SELECT user_id FROM push_subscriptions UNION SELECT user_id FROM app_push_tokens')->fetchAll(PDO::FETCH_COLUMN);
            } else {
                if ($courseIds) {
                    $marks = implode(',', array_fill(0, count($courseIds), '?'));
                    $stmt = $pdo->prepare("SELECT DISTINCT e.student_id AS user_id FROM enrollments e
                        JOIN class_sections cs ON cs.section_id = e.section_id
                        JOIN (SELECT user_id FROM push_subscriptions UNION SELECT user_id FROM app_push_tokens) dest ON dest.user_id = e.student_id
                        WHERE e.enrollment_status IN ('enrolled', 'pending') AND cs.course_id IN ($marks)");
                    $stmt->execute($courseIds);
                    $recipients = array_merge($recipients, $stmt->fetchAll(PDO::FETCH_COLUMN));
                }
                if ($roles) {
                    $marks = implode(',', array_fill(0, count($roles), '?'));
                    $stmt = $pdo->prepare("SELECT DISTINCT u.user_id FROM users u
                        JOIN (SELECT user_id FROM push_subscriptions UNION SELECT user_id FROM app_push_tokens) dest ON dest.user_id = u.user_id
                        WHERE u.role IN ($marks)");
                    $stmt->execute($roles);
                    $recipients = array_merge($recipients, $stmt->fetchAll(PDO::FETCH_COLUMN));
                }
                $recipients = array_values(array_unique($recipients));
            }
            $ref = 'ann:' . $annId;
            $doneStmt->execute([$ref]);
            $done = array_fill_keys($doneStmt->fetchAll(PDO::FETCH_COLUMN), true);
            $pending = 0;
            foreach ($recipients as $recipient) if (!isset($done[$recipient])) $pending++;
            $out['recent_announcements'][] = [
                'title' => (string)$announcement['title'],
                'published' => (bool)$announcement['is_published'],
                'expires_at' => $announcement['expires_at'],
                'course_target_count' => count($courseIds),
                'role_target_count' => count($roles),
                'subscribed_recipients' => count($recipients),
                'not_yet_attempted' => $pending,
            ];
        }
    }
} catch (Throwable $e) {
    $out['checks']['database_diagnostics'] = false;
    $out['issues'][] = 'A database diagnostic query failed: ' . substr($e->getMessage(), 0, 180);
}

$out['class_reminder_cron_exists'] = is_file(__DIR__ . '/push_class_reminders.php');
$out['push_debug_log_writable'] = is_dir(dirname(PUSH_DEBUG_LOG)) && is_writable(dirname(PUSH_DEBUG_LOG));
if (!$out['push_debug_log_writable']) $out['issues'][] = 'The cron directory is not writable, so push attempts cannot be recorded in its debug log.';
$out['ok'] = empty($out['issues']);

echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
