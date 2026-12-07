<?php
// GET — diagnostics for push: env, VAPID validity, my subscriptions,
// recent send log, crypto self-test (no network). Must be signed in.
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/web_push.php';

if (session_status() !== PHP_SESSION_ACTIVE) session_start();
$userId = $_SESSION['user_id'] ?? null;
if (!$userId) { http_response_code(401); echo json_encode(['ok' => false, 'message' => 'Not signed in']); exit; }

$out = ['ok' => true, 'time' => date('Y-m-d H:i:s')];
$out['php'] = PHP_VERSION;
foreach (['curl', 'openssl', 'bcmath', 'hash', 'json', 'mbstring'] as $ext) {
    $out['ext_' . $ext] = extension_loaded($ext);
}

// VAPID key validity (on-curve + pair match)
$pub = WebPush::b64urlDecode(PUSH_VAPID_PUBLIC_KEY);
$priv = WebPush::b64urlDecode(PUSH_VAPID_PRIVATE_KEY);
$out['vapid_pub_len'] = is_string($pub) ? strlen($pub) : -1;
$out['vapid_priv_len'] = is_string($priv) ? strlen($priv) : -1;
$one = str_repeat("\x00", 31) . "\x01";
$out['vapid_on_curve'] = is_string($pub) && WebPush::ecdh($one, $pub) !== false;
$calc = (is_string($priv) && strlen($priv) === 32) ? WebPush::scalarMul($priv, WebPush::generatorJ()) : null;
$out['vapid_pair_match'] = $calc !== null && WebPush::affineToUncompressed($calc) === $pub;

// Crypto self-test (encrypt only, no network)
$uaPub = WebPush::affineToUncompressed(WebPush::scalarMul(hash('sha256', 'diag', true), WebPush::generatorJ()));
$enc = WebPush::encryptAes128Gcm($uaPub, random_bytes(16), 'diag payload');
$out['crypto_encrypt'] = $enc !== false;

// JWT self-test
$jwt = WebPush::vapidJwt('https://fcm.googleapis.com');
$out['crypto_jwt'] = is_string($jwt) && substr_count($jwt, '.') === 2;

// My subscriptions + tables
try {
    WebPush::ensureTables($pdo);
    $stmt = $pdo->prepare("SELECT id, LEFT(endpoint, 60) AS endpoint_head, user_agent, created_at, updated_at FROM push_subscriptions WHERE user_id = ? ORDER BY updated_at DESC");
    $stmt->execute([$userId]);
    $subs = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $out['my_subscriptions'] = count($subs);
    $out['my_subs'] = $subs;
    $out['log_rows'] = (int)$pdo->query("SELECT COUNT(*) FROM notifications_log")->fetchColumn();
} catch (Throwable $e) {
    $out['db_error'] = substr($e->getMessage(), 0, 200);
}

// Recent send log (server-side truth of what happened)
$log = [];
if (defined('PUSH_DEBUG_LOG') && is_file(PUSH_DEBUG_LOG)) {
    $lines = @file(PUSH_DEBUG_LOG, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (is_array($lines)) $log = array_slice($lines, -20);
}
$out['send_log_tail'] = $log;
$out['send_log_hint'] = empty($log) ? 'Log empty — no push attempt has been recorded by this server copy yet.' : 'Latest attempts first-read bottom-up (last line = newest).';

echo json_encode($out, JSON_PRETTY_PRINT);
