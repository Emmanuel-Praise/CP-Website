<?php
// POST JSON {endpoint} — removes this user's push subscription.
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

try {
    WebPush::ensureTables($pdo);
    if ($endpoint !== '') {
        $pdo->prepare("DELETE FROM push_subscriptions WHERE user_id = ? AND endpoint_hash = ?")
            ->execute([$userId, hash('sha256', $endpoint)]);
    } else {
        $pdo->prepare("DELETE FROM push_subscriptions WHERE user_id = ?")->execute([$userId]);
    }
    echo json_encode(['ok' => true]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'message' => 'Remove failed']);
}
