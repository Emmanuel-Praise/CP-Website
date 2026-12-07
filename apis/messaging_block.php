<?php
// backend/apis/messaging_block.php
declare(strict_types=1);

require __DIR__ . '/config.php';
require_once __DIR__ . '/security_middleware.php';
require __DIR__ . '/utils.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('Method not allowed', 405);
}

$body = request_json_body();
$blockerId = trim((string)($body['user_id'] ?? ''));
$blockedId = trim((string)($body['target_id'] ?? ''));
$action = trim((string)($body['action'] ?? 'block')); // block or unblock

if ($blockerId === '' || $blockedId === '') {
    json_error('user_id and target_id are required', 422);
}

try {
    if ($action === 'block') {
        $stmt = $pdo->prepare("INSERT IGNORE INTO user_blocks (blocker_id, blocked_id) VALUES (?, ?)");
        $stmt->execute([$blockerId, $blockedId]);
        json_success(['message' => 'User blocked']);
    } else {
        $stmt = $pdo->prepare("DELETE FROM user_blocks WHERE blocker_id = ? AND blocked_id = ?");
        $stmt->execute([$blockerId, $blockedId]);
        json_success(['message' => 'User unblocked']);
    }
} catch (Throwable $e) {
    json_error("Unable to update block status. Please try again.", 500);
}
