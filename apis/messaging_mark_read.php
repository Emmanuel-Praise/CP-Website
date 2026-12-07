<?php
// backend/apis/messaging_mark_read.php
declare(strict_types=1);

require __DIR__ . '/config.php';
require_once __DIR__ . '/security_middleware.php';
require __DIR__ . '/utils.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('Method not allowed', 405);
}

$body = request_json_body();
$conversationId = trim((string)($body['conversation_id'] ?? ''));
$userId = trim((string)($body['user_id'] ?? ''));
$userId = messaging_require_user($userId);

if ($conversationId === '' || $userId === '') {
    json_error('conversation_id and user_id are required', 422);
}

try {
    messaging_require_conversation_access($pdo, $conversationId, $userId);
    $stmt = $pdo->prepare("
        UPDATE chat_messages 
        SET status = 'read' 
        WHERE conversation_id = ? AND sender_id != ? AND status != 'read'
    ");
    $stmt->execute([$conversationId, $userId]);

    json_success([
        'message' => 'Messages marked as read',
        'count' => $stmt->rowCount(),
    ]);

} catch (Throwable $e) {
    json_error("Unable to mark messages as read. Please try again.", 500);
}
