<?php
// backend/apis/messaging_create_group.php
declare(strict_types=1);

require __DIR__ . '/config.php';
require_once __DIR__ . '/security_middleware.php';
require __DIR__ . '/utils.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('Method not allowed', 405);
}

$body = request_json_body();
$creatorId = trim((string)($body['creator_id'] ?? $_POST['creator_id'] ?? $_REQUEST['creator_id'] ?? ''));
$creatorId = messaging_require_user($creatorId);
$creatorName = trim((string)($body['creator_name'] ?? $_POST['creator_name'] ?? $_REQUEST['creator_name'] ?? ''));
$groupName = trim((string)($body['group_name'] ?? $_POST['group_name'] ?? $_REQUEST['group_name'] ?? ''));
$description = trim((string)($body['description'] ?? $_POST['description'] ?? $_REQUEST['description'] ?? ''));
$isPublic = isset($body['is_public']) ? (bool)$body['is_public'] : (bool)($_POST['is_public'] ?? $_REQUEST['is_public'] ?? false);
$memberIds = $body['member_ids'] ?? $_POST['member_ids'] ?? $_REQUEST['member_ids'] ?? [];

if ($creatorId === '' || $groupName === '') {
    error_log("create_group: missing creator_id or group_name. body=" . json_encode($body) . " post=" . json_encode($_POST));
    json_error('Your user account and a group name are required. Please try refreshing the page.', 422);
}

if (!is_array($memberIds)) {
    $memberIds = [$memberIds];
}

if (!in_array($creatorId, $memberIds)) {
    $memberIds[] = $creatorId;
}

$memberIds = array_values(array_unique(array_filter(array_map(static fn($id) => trim((string)$id), $memberIds))));
if (count($memberIds) < 2) {
    json_error('Add at least one other person to the group.', 422);
}

try {
    $placeholders = implode(',', array_fill(0, count($memberIds), '?'));
    $validUsers = $pdo->prepare("SELECT COUNT(*) FROM users WHERE user_id IN ($placeholders)");
    $validUsers->execute($memberIds);
    if ((int)$validUsers->fetchColumn() !== count($memberIds)) {
        json_error('One or more group members could not be found.', 404);
    }
    $inviteCode = 'GRP-' . strtoupper(substr(md5(uniqid((string)rand(), true)), 0, 8));
    $groupId = 'grp_' . uniqid() . '_' . time();

    $pdo->prepare("
        INSERT INTO chat_conversations (id, type, title, profile_pic, description, creator_id, is_public, group_id, created_at, updated_at)
        VALUES (?, 'group', ?, NULL, ?, ?, ?, ?, NOW(), NOW())
    ")->execute([$groupId, $groupName, $description, $creatorId, $isPublic ? 1 : 0, $inviteCode]);

    foreach ($memberIds as $memberId) {
        $memberId = trim((string)$memberId);
        if ($memberId === '') continue;
        $role = ($memberId === $creatorId) ? 'admin' : 'member';
        $memberRecordId = 'gm_' . uniqid() . '_' . substr(md5($memberId), 0, 6);
        $pdo->prepare("
            INSERT INTO chat_group_members (id, conversation_id, user_id, role, joined_at)
            VALUES (?, ?, ?, ?, NOW())
        ")->execute([$memberRecordId, $groupId, $memberId, $role]);
    }

    $memberCount = count($memberIds);

    $conversation = [
        'id' => $groupId,
        'title' => $groupName,
        'type' => 'group',
        'creator_id' => $creatorId,
        'description' => $description,
        'is_public' => $isPublic,
        'invite_code' => $inviteCode,
        'member_ids' => $memberIds,
        'member_count' => $memberCount,
        'last_message' => 'Group created',
        'last_message_time' => date('Y-m-d H:i:s'),
        'unread_count' => 0,
    ];

    json_success([
        'conversation' => $conversation,
        'message' => 'Group created successfully',
    ]);

} catch (Throwable $e) {
    json_error("Unable to create group. Please try again.", 500);
}
