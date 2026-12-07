<?php
// backend/apis/messaging_create_conversation.php
declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', 1);

require __DIR__ . '/config.php';
require_once __DIR__ . '/security_middleware.php';
require __DIR__ . '/utils.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('Method not allowed', 405);
}

$body = request_json_body();
$creatorId = trim((string)($body['creator_id'] ?? $_POST['creator_id'] ?? ''));
$creatorId = messaging_require_user($creatorId);
$creatorName = trim((string)($body['creator_name'] ?? $_POST['creator_name'] ?? ''));
$creatorRole = trim((string)($body['creator_role'] ?? $_POST['creator_role'] ?? 'student'));
$title = trim((string)($body['title'] ?? $_POST['title'] ?? ''));
$type = trim((string)($body['type'] ?? $_POST['type'] ?? 'private'));
$participantIds = $body['participant_ids'] ?? $_POST['participant_ids'] ?? [];

if ($creatorId === '') {
    json_error('creator_id is required', 422);
}

if (empty($participantIds)) {
    json_error('participant_ids is required', 422);
}

try {
    if (!is_array($participantIds)) {
        $participantIds = [$participantIds];
    }

    $otherUserId = '';
    foreach ($participantIds as $pid) {
        $pid = trim((string)$pid);
        if ($pid !== '' && $pid !== $creatorId) {
            $otherUserId = $pid;
            break;
        }
    }

    if ($otherUserId === '') {
        json_error('No valid participant found', 422);
    }
    $userExists = $pdo->prepare('SELECT 1 FROM users WHERE user_id = ? LIMIT 1');
    $userExists->execute([$otherUserId]);
    if (!$userExists->fetchColumn()) {
        json_error('The selected student could not be found.', 404);
    }

    $checkStmt = $pdo->prepare("
        SELECT cc.id
        FROM chat_conversations cc
        JOIN chat_group_members cgm1 ON cc.id = cgm1.conversation_id
        JOIN chat_group_members cgm2 ON cc.id = cgm2.conversation_id
        WHERE cc.type = 'private'
          AND cgm1.user_id = ?
          AND cgm2.user_id = ?
        LIMIT 1
    ");
    $checkStmt->execute([$creatorId, $otherUserId]);
    $existing = $checkStmt->fetch(PDO::FETCH_ASSOC);

    if ($existing) {
        $convId = (string)$existing['id'];
    } else {
        $pdo->beginTransaction();
        try {
            $convId = 'priv_' . uniqid() . '_' . bin2hex(random_bytes(4));
            
            $pdo->prepare("
                INSERT INTO chat_conversations (id, type, title, created_at)
                VALUES (?, 'private', ?, NOW())
            ")->execute([$convId, $title]);

            // Add creator
            $gm1Id = 'gm_' . uniqid() . '_1';
            $pdo->prepare("
                INSERT INTO chat_group_members (id, conversation_id, user_id, role, joined_at)
                VALUES (?, ?, ?, 'member', NOW())
            ")->execute([$gm1Id, $convId, $creatorId]);

            // Add other participant
            $gm2Id = 'gm_' . uniqid() . '_2';
            $pdo->prepare("
                INSERT INTO chat_group_members (id, conversation_id, user_id, role, joined_at)
                VALUES (?, ?, ?, 'member', NOW())
            ")->execute([$gm2Id, $convId, $otherUserId]);

            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    $otherUser = fetch_user_identity($pdo, $otherUserId, $creatorRole, $creatorId);

    $conversation = [
        'id' => $convId,
        'title' => $otherUser['display_name'] ?: $title,
        'display_name' => $otherUser['display_name'] ?? ($title ?: 'Campus User'),
        'full_name' => $otherUser['full_name'] ?? 'Campus User',
        'nickname' => $otherUser['nickname'] ?? '',
        'last_message' => '',
        'last_message_time' => date('Y-m-d H:i:s'),
        'unread_count' => 0,
        'type' => 'private',
        'is_online' => false,
        'profile_pic' => $otherUser['profile_pic'] ?? '',
        'role' => $otherUser['role'] ?? 'student',
        'is_teacher_role' => $otherUser['is_teacher_role'] ?? false,
        'member_ids' => [$creatorId, $otherUserId],
        'creator_id' => $creatorId,
    ];

    echo json_encode(['ok' => true, 'data' => [
        'conversation' => $conversation,
        'message' => 'Conversation created successfully',
    ]]);

} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'message' => 'Exception: ' . $e->getMessage()]);
}
