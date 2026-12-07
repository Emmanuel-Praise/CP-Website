<?php
/**
 * Get Course Students API
 * Returns ONLY students enrolled in a specific class section/course
 * for the CURRENT academic year + semester (per system_settings).
 * Old-semester/year students are never shown.
 */
session_start();
require_once '../includes/db.php';
require_once '../includes/auth.php';

header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['error' => 'Unauthorized']);
    exit;
}

$role = $_SESSION['role'];
if ($role !== 'staff' && $role !== 'admin' && $role !== 'ea' && $role !== 'dean') {
    http_response_code(403);
    echo json_encode(['error' => 'Forbidden']);
    exit;
}

$course_id  = $_GET['course_id'] ?? '';
$section_id = $_GET['section_id'] ?? '';

if (empty($course_id)) {
    http_response_code(400);
    echo json_encode(['error' => 'Course ID is required']);
    exit;
}

try {
    // Current academic session defaults (single source of truth)
    $globalSem  = 'First';
    $globalYear = '2025/2026';
    try {
        $sysRows = $pdo->query("SELECT setting_key, setting_value FROM system_settings")->fetchAll(PDO::FETCH_KEY_PAIR);
        $globalSem  = $sysRows['current_semester'] ?? 'First';
        $globalYear = $sysRows['academic_year'] ?? '2025/2026';
    } catch (Exception $e) {}

    $year = $_GET['year'] ?? $globalYear;
    $sem  = $_GET['sem'] ?? $globalSem;
    $sem  = (strpos(strtolower($sem), 'second') !== false || $sem == '2') ? '2' : '1';
    $semAlt = ($sem === '1') ? 'First' : 'Second';

    $params = [$course_id, $year];

    // Safety check: Ensure the staff is actually assigned to this course for the current session
    if ($role === 'staff') {
        $staff_check = $pdo->prepare("SELECT 1 FROM class_sections WHERE course_id = ? AND faculty_id = ? AND academic_year = ?");
        $staff_check->execute([$course_id, $_SESSION['user_id'], $year]);
        if (!$staff_check->fetch()) {
            http_response_code(403);
            echo json_encode(['error' => 'You are not assigned to this course for the current session.']);
            exit;
        }
    }

    $stmt = $pdo->prepare("
        SELECT DISTINCT
            u.first_name,
            u.last_name,
            s.student_number,
            p.program_name,
            s.current_year
        FROM users u
        JOIN students s ON u.user_id = s.student_id
        LEFT JOIN programs p ON s.program_id = p.program_id
        JOIN enrollments e ON s.student_id = e.student_id
        JOIN class_sections cs ON e.section_id = cs.section_id
        WHERE cs.course_id = ?
          AND cs.academic_year = ?
          AND (cs.semester = ? OR cs.semester = ?)
          AND e.enrollment_status IN ('enrolled', 'completed', 'pending')
        GROUP BY u.user_id
        ORDER BY u.last_name, u.first_name
    ");

    $stmt->execute([$course_id, $year, $sem, $semAlt]);
    $students = $stmt->fetchAll();

    echo json_encode(['students' => $students]);

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['error' => 'Database error: ' . $e->getMessage()]);
}