<?php
// backend/apis/messaging_search_contacts.php
declare(strict_types=1);

require __DIR__ . '/config.php';
require_once __DIR__ . '/security_middleware.php';
require __DIR__ . '/utils.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'GET' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('Method not allowed', 405);
}

$q = trim((string)($_GET['q'] ?? $_POST['q'] ?? ''));
$byVirtual = trim((string)($_GET['by_virtual'] ?? $_POST['by_virtual'] ?? ''));
$role = trim((string)($_GET['role'] ?? $_POST['role'] ?? ''));
$viewerUserId = trim((string)($_GET['user_id'] ?? $_POST['user_id'] ?? ''));
$viewerUserId = messaging_require_user($viewerUserId);
$role = (string)($_SESSION['role'] ?? $role);

try {
    $sql = "
        SELECT 
            u.user_id,
            u.first_name,
            u.last_name,
            u.role,
            ex.virtual_id,
            ex.nickname,
            ex.profile_photo_url
        FROM users u
        LEFT JOIN user_extended_info ex ON u.user_id = ex.user_id
        WHERE 1=1
    ";

    $params = [];

    if ($q !== '' && $byVirtual === '1') {
        $sql .= " AND ex.virtual_id = ?";
        $params[] = $q;
    } elseif ($q !== '') {
        $sql .= " AND (
            u.first_name LIKE ? 
            OR u.last_name LIKE ? 
            OR ex.nickname LIKE ?
            OR ex.virtual_id LIKE ?
        )";
        $likeQ = '%' . $q . '%';
        $params[] = $likeQ;
        $params[] = $likeQ;
        $params[] = $likeQ;
        $params[] = $likeQ;
    }

    if ($viewerUserId !== '') {
        $sql .= " AND u.user_id != ?";
        $params[] = $viewerUserId;
    }

    $sql .= " LIMIT 50";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $contacts = [];
    foreach ($rows as $row) {
        $identity = build_identity_payload($row, $role, $viewerUserId);
        $contacts[] = [
            'id' => $row['user_id'],
            'display_name' => $identity['display_name'],
            'full_name' => $identity['full_name'],
            'nickname' => $identity['nickname'],
            'profile_pic' => $identity['profile_pic'],
            'virtual_number' => $row['virtual_id'] ?? '',
            'virtual_id' => $row['virtual_id'] ?? '',
            'role' => $identity['role'],
            'is_teacher_role' => $identity['is_teacher_role'],
            'show_blue_ticks' => true,
        ];
    }

    json_success([
        'contacts' => $contacts,
        'count' => count($contacts),
    ]);

} catch (Throwable $e) {
    json_error("Unable to search contacts. Please try again.", 500);
}
