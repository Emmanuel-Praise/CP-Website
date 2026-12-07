<?php
// backend/apis/messaging_group_remove_member.php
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
$removedBy = trim((string)($body['removed_by'] ?? ''));
$removedBy = messaging_require_user($removedBy);

if ($groupId === '' || $userId === '' || $removedBy === '') {
    json_error('group_id, user_id, and removed_by are required', 422);
}

try {
    // Authorization check: Is the person removing an admin? 
    // Or are they removing themselves?
    if ($removedBy !== $userId) {
        $adminStmt = $pdo->prepare("SELECT role FROM chat_group_members WHERE conversation_id = ? AND user_id = ?");
        $adminStmt->execute([$groupId, $removedBy]);
        $adminRow = $adminStmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$adminRow || $adminRow['role'] !== 'admin') {
            // Check if they are the creator
            $creatorStmt = $pdo->prepare("SELECT creator_id FROM chat_conversations WHERE id = ?");
            $creatorStmt->execute([$groupId]);
            $creator = $creatorStmt->fetchColumn();
            
            if ($creator !== $removedBy) {
                json_error('Only administrators can remove members from this group', 403);
            }
        }
    }

    $stmt = $pdo->prepare("
        DELETE FROM chat_group_members 
        WHERE conversation_id = ? AND user_id = ?
    ");
    $stmt->execute([$groupId, $userId]);

    if ($stmt->rowCount() === 0) {
        json_error('Member not found in this group', 404);
    }

    json_success([
        'message' => 'Member removed successfully',
    ]);

} catch (Throwable $e) {
    json_error("Unable to remove member. Please try again.", 500);
}
