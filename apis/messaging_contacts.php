<?php
// backend/apis/messaging_contacts.php
declare(strict_types=1);

require __DIR__ . '/config.php';
require_once __DIR__ . '/security_middleware.php';
require __DIR__ . '/utils.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    json_error('Method not allowed', 405);
}

$userId = trim((string)($_GET['user_id'] ?? ''));
$userId = messaging_require_user($userId);
$userRole = trim((string)($_SESSION['role'] ?? ($_GET['role'] ?? 'student')));
$sectionId = trim((string)($_GET['section_id'] ?? ''));

try {
    // For teachers: get students from their courses
    if ($userRole === 'teacher' && $sectionId !== '') {
        $sql = "
            SELECT DISTINCT
                u.user_id,
                u.first_name,
                u.last_name,
                u.role,
                ex.virtual_id,
                ex.nickname,
                ex.profile_photo_url
            FROM enrollments e
            JOIN students s ON s.student_id = e.student_id
            JOIN users u ON u.user_id = s.student_id
            LEFT JOIN user_extended_info ex ON u.user_id = ex.user_id
            WHERE e.section_id = ?
              AND e.enrollment_status IN ('enrolled', 'completed')
            ORDER BY u.last_name, u.first_name
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$sectionId]);
    } else if ($userRole === 'teacher') {
        // Get all students from all courses taught by this teacher
        $sql = "
            SELECT DISTINCT
                u.user_id,
                u.first_name,
                u.last_name,
                u.role,
                ex.virtual_id,
                ex.nickname,
                ex.profile_photo_url
            FROM enrollments e
            JOIN class_sections cs ON cs.section_id = e.section_id
            JOIN students s ON s.student_id = e.student_id
            JOIN users u ON u.user_id = s.student_id
            LEFT JOIN user_extended_info ex ON u.user_id = ex.user_id
            WHERE cs.faculty_id = ?
              AND e.enrollment_status IN ('enrolled', 'completed')
            ORDER BY u.last_name, u.first_name
            LIMIT 200
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$userId]);
    } else {
        // For students: get all other users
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
            WHERE u.user_id != ?
            LIMIT 200
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$userId]);
    }

    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $contacts = [];
    foreach ($rows as $row) {
        $identity = build_identity_payload($row, $userRole, $userId);
        $contacts[] = [
            'id' => $row['user_id'],
            'display_name' => $identity['display_name'],
            'full_name' => $identity['full_name'],
            'nickname' => $identity['nickname'],
            'profile_pic' => $identity['profile_pic'],
            'virtual_number' => $row['virtual_id'] ?? '',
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
    json_error("Unable to load contacts. Please try again.", 500);
}
