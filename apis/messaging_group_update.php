<?php
// backend/apis/messaging_group_update.php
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
$title = trim((string)($body['title'] ?? ''));
$description = trim((string)($body['description'] ?? ''));

if ($groupId === '' || $userId === '') {
    json_error('group_id and user_id are required', 422);
}

try {
    // Check if user has admin role or is the creator
    $authStmt = $pdo->prepare("
        SELECT role FROM chat_group_members 
        WHERE conversation_id = ? AND user_id = ?
    ");
    $authStmt->execute([$groupId, $userId]);
    $userRole = $authStmt->fetchColumn();

    if ($userRole !== 'admin') {
        // Fallback: Check if they are the creator
        $creatorStmt = $pdo->prepare("SELECT creator_id FROM chat_conversations WHERE id = ?");
        $creatorStmt->execute([$groupId]);
        $creatorId = $creatorStmt->fetchColumn();
        
        if ($creatorId !== $userId) {
            json_error('Only administrators can edit group info', 403);
        }
    }

    $updateStmt = $pdo->prepare("
        UPDATE chat_conversations 
        SET title = ?, description = ?, updated_at = NOW() 
        WHERE id = ?
    ");
    $updateStmt->execute([
        $title !== '' ? $title : 'Untitled Group', 
        $description, 
        $groupId
    ]);

    json_success(['message' => 'Group info updated successfully']);
} catch (Throwable $e) {
    json_error("Unable to update group. Please try again.", 500);
}
