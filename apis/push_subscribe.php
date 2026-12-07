<?php
// POST JSON {endpoint, keys:{p256dh, auth}} — saves/updates this user's push subscription.
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/web_push.php';

if (session_status() !== PHP_SESSION_ACTIVE) session_start();
$userId = $_SESSION['user_id'] ?? null;
if (!$userId) { http_response_code(401); echo json_encode(['ok' => false, 'message' => 'Not signed in']); exit; }
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { http_response_code(405); echo json_encode(['ok' => false, 'message' => 'POST only']); exit; }

$in = json_decode(file_get_contents('php://input'), true);
if (!is_array($in)) $in = $_POST;
$endpoint = trim((string)($in['endpoint'] ?? ''));
$keys = $in['keys'] ?? [];
$p256dh = trim((string)($keys['p256dh'] ?? ''));
$auth = trim((string)($keys['auth'] ?? ''));
$ua = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 250);

if (!preg_match('#^https://#i', $endpoint) || $p256dh === '' || $auth === '') {
    http_response_code(400);
    echo json_encode(['ok' => false, 'message' => 'Invalid subscription']);
    exit;
}

try {
    WebPush::ensureTables($pdo);
    $hash = hash('sha256', $endpoint);
    $stmt = $pdo->prepare("INSERT INTO push_subscriptions (user_id, endpoint_hash, endpoint, p256dh, auth, user_agent)
        VALUES (?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), endpoint = VALUES(endpoint), p256dh = VALUES(p256dh), auth = VALUES(auth), user_agent = VALUES(user_agent)");
    $stmt->execute([$userId, $hash, $endpoint, $p256dh, $auth, $ua]);
    echo json_encode(['ok' => true]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'message' => 'Save failed']);
}
