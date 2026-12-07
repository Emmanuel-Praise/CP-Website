<?php
// backend/apis/messaging_exit_group.php
declare(strict_types=1);

require __DIR__ . '/config.php';
require_once __DIR__ . '/security_middleware.php';
require __DIR__ . '/utils.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('Method not allowed', 405);
}

$body = request_json_body();
$groupId = trim((string)($body['group_id'] ?? ''));
$userId = trim((string)($body['user_id'] ?? ''));
$userId = messaging_require_user($userId);

if ($groupId === '' || $userId === '') {
    json_error('group_id and user_id are required', 422);
}

try {
    $stmt = $pdo->prepare("DELETE FROM chat_group_members WHERE conversation_id = ? AND user_id = ?");
    $stmt->execute([$groupId, $userId]);
    
    json_success(['message' => 'Left group successfully']);
} catch (Throwable $e) {
    json_error("Unable to leave group. Please try again.", 500);
}
