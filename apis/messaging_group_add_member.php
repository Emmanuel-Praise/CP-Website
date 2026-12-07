<?php
// backend/apis/messaging_group_add_member.php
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
$addedBy = trim((string)($body['added_by'] ?? ''));
$addedBy = messaging_require_user($addedBy);

if ($groupId === '' || $userId === '' || $addedBy === '') {
    json_error('group_id, user_id, and added_by are required', 422);
}

try {
    $exists = $pdo->prepare('SELECT 1 FROM users WHERE user_id = ? LIMIT 1');
    $exists->execute([$userId]);
    if (!$exists->fetchColumn()) json_error('The selected user could not be found.', 404);
    // Authorization check: Is the person adding an admin?
    $adminStmt = $pdo->prepare("SELECT role FROM chat_group_members WHERE conversation_id = ? AND user_id = ?");
    $adminStmt->execute([$groupId, $addedBy]);
    $adminRow = $adminStmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$adminRow || $adminRow['role'] !== 'admin') {
        // Also check if they are the creator in chat_conversations as a fallback
        $creatorStmt = $pdo->prepare("SELECT creator_id FROM chat_conversations WHERE id = ?");
        $creatorStmt->execute([$groupId]);
        $creator = $creatorStmt->fetchColumn();
        
        if ($creator !== $addedBy) {
            json_error('Only administrators can add members to this group', 403);
        }
    }

    // Check if recipient is already a member
    $checkStmt = $pdo->prepare("SELECT id FROM chat_group_members WHERE conversation_id = ? AND user_id = ?");
    $checkStmt->execute([$groupId, $userId]);
    if ($checkStmt->fetch()) {
        json_error('User is already a member of this group', 409);
    }

    $memberId = 'gm_' . uniqid();
    $stmt = $pdo->prepare("
        INSERT INTO chat_group_members (id, conversation_id, user_id, role, joined_at)
        VALUES (?, ?, ?, 'member', NOW())
    ");
    $stmt->execute([$memberId, $groupId, $userId]);

    json_success([
        'message' => 'Member added successfully',
        'member_id' => $memberId,
    ]);

} catch (Throwable $e) {
    json_error("Unable to add member. Please try again.", 500);
}
