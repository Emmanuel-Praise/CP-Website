<?php
// backend/apis/messaging_group_members.php
declare(strict_types=1);

require __DIR__ . '/config.php';
require_once __DIR__ . '/security_middleware.php';
require __DIR__ . '/utils.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'GET' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('Method not allowed', 405);
}

$groupId = $_GET['group_id'] ?? ($_POST['group_id'] ?? '');
$viewerUserId = $_GET['user_id'] ?? ($_POST['user_id'] ?? '');
$viewerUserId = messaging_require_user((string)$viewerUserId);
$viewerRole = (string)($_SESSION['role'] ?? ($_GET['role'] ?? ($_POST['role'] ?? 'student')));

if ($groupId === '') {
    json_error('group_id is required', 422);
}

try {
    messaging_require_conversation_access($pdo, (string)$groupId, $viewerUserId);
    $stmt = $pdo->prepare("
        SELECT 
            u.user_id,
            u.first_name,
            u.last_name,
            u.role,
            ex.virtual_id,
            ex.nickname,
            ex.profile_photo_url,
            gm.role as group_role
        FROM chat_group_members gm
        JOIN users u ON gm.user_id = u.user_id
        LEFT JOIN user_extended_info ex ON u.user_id = ex.user_id
        WHERE gm.conversation_id = ?
        ORDER BY gm.role DESC, gm.joined_at ASC
    ");
    $stmt->execute([$groupId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $members = [];
    foreach ($rows as $row) {
        $identity = build_identity_payload($row, $viewerRole, $viewerUserId);
        $members[] = [
            'id' => $row['user_id'],
            'display_name' => $identity['display_name'],
            'full_name' => $identity['full_name'],
            'nickname' => $identity['nickname'],
            'profile_pic' => $identity['profile_pic'],
            'virtual_number' => $row['virtual_id'] ?? '',
            'virtual_id' => $row['virtual_id'] ?? '',
            'role' => $identity['role'],
            'is_teacher_role' => $identity['is_teacher_role'],
            'group_role' => $row['group_role'] ?? 'member',
            'show_blue_ticks' => true,
        ];
    }

    json_success([
        'members' => $members,
        'count' => count($members),
    ]);

} catch (Throwable $e) {
    json_error("Unable to load group members. Please try again.", 500);
}
