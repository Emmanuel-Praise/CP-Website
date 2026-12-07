<?php
/**
 * Global Search API
 * Provides role-based search results for the dashboard.
 */
session_start();
require_once '../includes/db.php';

header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['error' => 'Unauthorized']);
    exit;
}

$user_id = $_SESSION['user_id'];
$role = $_SESSION['role'];
$query = $_GET['q'] ?? '';

if (strlen($query) < 2) {
    echo json_encode(['results' => []]);
    exit;
}

$results = [];
$searchTerm = "%$query%";

try {
    if ($role === 'admin') {
        // Search Students & Staff
        $stmt = $pdo->prepare("SELECT u.user_id, u.first_name, u.last_name, u.email, u.role, s.student_number 
                               FROM users u 
                               LEFT JOIN students s ON u.user_id = s.student_id
                               WHERE (u.first_name LIKE ? OR u.last_name LIKE ? OR u.email LIKE ? OR s.student_number LIKE ?) LIMIT 10");
        $stmt->execute([$searchTerm, $searchTerm, $searchTerm, $searchTerm]);
        $users = $stmt->fetchAll();
        foreach ($users as $u) {
            $type = 'User (' . ucfirst($u['role']) . ')';
            if ($u['role'] === 'student' && !empty($u['student_number'])) {
                $type = 'Student';
                $subtitle = $u['email'] . ' | ID: ' . $u['student_number'];
            } else {
                $subtitle = $u['email'];
            }
            $results[] = [
                'type' => $type,
                'title' => $u['first_name'] . ' ' . $u['last_name'],
                'subtitle' => $subtitle,
                'url' => '#',
                'icon' => $u['role'] === 'student' ? 'fas fa-user-graduate' : 'fas fa-user'
            ];
        }

        // Search Courses
        $stmt = $pdo->prepare("SELECT course_id, course_code, course_name FROM courses 
                               WHERE (course_code LIKE ? OR course_name LIKE ?) LIMIT 5");
        $stmt->execute([$searchTerm, $searchTerm]);
        $courses = $stmt->fetchAll();
        foreach ($courses as $c) {
            $results[] = [
                'type' => 'Course',
                'title' => $c['course_code'] . ' - ' . $c['course_name'],
                'subtitle' => 'Curriculum Course',
                'url' => '#',
                'icon' => 'fas fa-book'
            ];
        }
    } 
    elseif ($role === 'staff') {
        // Search Students in their sections
        $stmt = $pdo->prepare("SELECT DISTINCT u.user_id, u.first_name, u.last_name, s.student_number 
                               FROM users u 
                               JOIN students s ON u.user_id = s.student_id
                               JOIN enrollments e ON s.student_id = e.student_id
                               JOIN class_sections cs ON e.section_id = cs.section_id
                               WHERE cs.faculty_id = ? 
                               AND (u.first_name LIKE ? OR u.last_name LIKE ? OR s.student_number LIKE ?) LIMIT 10");
        $stmt->execute([$user_id, $searchTerm, $searchTerm, $searchTerm]);
        $students = $stmt->fetchAll();
        foreach ($students as $s) {
            $results[] = [
                'type' => 'Student',
                'title' => $s['first_name'] . ' ' . $s['last_name'],
                'subtitle' => 'ID: ' . $s['student_number'],
                'url' => '#',
                'icon' => 'fas fa-user-graduate'
            ];
        }
    }
    elseif ($role === 'ea') {
        // Search all students and sections
        $stmt = $pdo->prepare("SELECT u.user_id, u.first_name, u.last_name, s.student_number 
                               FROM users u JOIN students s ON u.user_id = s.student_id
                               WHERE u.first_name LIKE ? OR u.last_name LIKE ? OR s.student_number LIKE ? LIMIT 5");
        $stmt->execute([$searchTerm, $searchTerm, $searchTerm]);
        $students = $stmt->fetchAll();
        foreach ($students as $s) {
            $results[] = [
                'type' => 'Student',
                'title' => $s['first_name'] . ' ' . $s['last_name'],
                'subtitle' => 'ID: ' . $s['student_number'],
                'url' => '#',
                'icon' => 'fas fa-user-graduate'
            ];
        }

        $stmt = $pdo->prepare("SELECT section_id, section_code, semester, academic_year FROM class_sections 
                               WHERE section_code LIKE ? LIMIT 5");
        $stmt->execute([$searchTerm]);
        $sections = $stmt->fetchAll();
        foreach ($sections as $sec) {
            $results[] = [
                'type' => 'Section',
                'title' => $sec['section_code'],
                'subtitle' => ((strpos(strtolower($sec['semester']), 'semester') !== false) ? $sec['semester'] : $sec['semester'] . ' Semester') . ' — ' . (($sec['academic_year'] ?? null) ? ($sec['academic_year'] - 1) . '/' . $sec['academic_year'] : '-'),
                'url' => 'dashboard.php?section=results&section_id=' . $sec['section_id'],
                'icon' => 'fas fa-chalkboard-teacher'
            ];
        }
    }
    elseif ($role === 'student') {
        // Search announcements and enrolled courses
        $stmt = $pdo->prepare("SELECT announcement_id, title FROM announcements 
                               WHERE title LIKE ? AND is_published = 1 LIMIT 5");
        $stmt->execute([$searchTerm]);
        foreach ($stmt->fetchAll() as $a) {
            $results[] = [
                'type' => 'Announcement',
                'title' => $a['title'],
                'subtitle' => 'News/Update',
                'url' => 'dashboard.php?section=announcements',
                'icon' => 'fas fa-bullhorn'
            ];
        }
    }

    echo json_encode(['results' => $results]);

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['error' => 'Database error: ' . $e->getMessage()]);
}
