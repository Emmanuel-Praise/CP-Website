<?php
// backend/apis/messaging_unreact.php
declare(strict_types=1);

require __DIR__ . '/config.php';
require_once __DIR__ . '/security_middleware.php';
require __DIR__ . '/utils.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('Method not allowed', 405);
}

$body = request_json_body();
$messageId = trim((string)($body['message_id'] ?? ''));
$userId = trim((string)($body['user_id'] ?? ''));
$userId = messaging_require_user($userId);
$emoji = trim((string)($body['emoji'] ?? ''));

if ($messageId === '' || $userId === '' || $emoji === '') {
    json_error('message_id, user_id, and emoji are required', 422);
}

try {
    $conversationStmt = $pdo->prepare('SELECT conversation_id FROM chat_messages WHERE id = ?');
    $conversationStmt->execute([$messageId]);
    $conversationId = $conversationStmt->fetchColumn();
    if (!$conversationId) json_error('Message not found.', 404);
    messaging_require_conversation_access($pdo, (string)$conversationId, $userId);
    $stmt = $pdo->prepare("
        DELETE FROM chat_message_reactions 
        WHERE message_id = ? AND user_id = ? AND emoji = ?
    ");
    $stmt->execute([$messageId, $userId, $emoji]);

    json_success([
        'message' => 'Reaction removed',
        'count' => $stmt->rowCount(),
    ]);

} catch (Throwable $e) {
    json_error("Unable to remove reaction. Please try again.", 500);
}
