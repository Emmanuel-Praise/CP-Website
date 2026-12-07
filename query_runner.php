<?php
error_reporting(E_ALL);
ini_set('display_errors', '1');
set_time_limit(60);
// Database connection
try {
    $pdo = new PDO('mysql:host=127.0.0.1;port=3306;dbname=catpt', 'root', '');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
} catch (PDOException $e) {
    echo 'Connection failed: ' . $e->getMessage() . PHP_EOL;
    exit(1);
}
function run_query($pdo, $label, $sql) {
    echo '=== ' . $label . ' ===' . PHP_EOL;
    echo str_repeat('-', 90) . PHP_EOL;
    try {
        $stmt = $pdo->query($sql);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (empty($rows)) {
            echo '(No results found)' . PHP_EOL;
        }
        foreach ($rows as $row) {
            echo json_encode($row) . PHP_EOL;
        }
    } catch (PDOException $e) {
        echo 'SQL ERROR: ' . $e->getMessage() . PHP_EOL;
    }
    echo PHP_EOL;
}

run_query($pdo, 'Query 1: What is SWE3103 in the courses table?', "SELECT course_code, course_name FROM courses WHERE course_code = 'SWE3103'");

run_query($pdo, 'Query 2: What is SWE3103 in course_programs for SWE?', "SELECT cp.course_name, cp.course_type, p.program_code FROM course_programs cp JOIN courses c ON c.course_id = cp.course_id JOIN programs p ON p.program_id = cp.program_id WHERE c.course_code = 'SWE3103'");

run_query($pdo, 'Query 3: What is SWE3103 in course_programs for CSC?', "SELECT cp.course_name, cp.course_type, p.program_code FROM course_programs cp JOIN courses c ON c.course_id = cp.course_id JOIN programs p ON p.program_id = cp.program_id WHERE c.course_code = 'SWE3103' AND p.program_code = 'CSC'");

run_query($pdo, 'Query 4: SWE L3 courses (all Year 3 SWE courses)', "SELECT c.course_code, cp.course_name, cp.course_type, cp.program_name FROM course_programs cp JOIN courses c ON c.course_id = cp.course_id JOIN programs p ON p.program_id = cp.program_id WHERE p.program_code = 'SWE' AND cp.course_name IS NOT NULL ORDER BY c.course_code");
run_query($pdo, 'Query 5: Enrollments in SWE3103', "SELECT s.student_number, u.first_name, u.last_name, e.grade, e.total_score, e.ca_score, e.exam_score, e.enrollment_status, cs.section_code, cs.academic_year, cs.semester FROM enrollments e JOIN class_sections cs ON cs.section_id = e.section_id JOIN courses c ON c.course_id = cs.course_id JOIN students s ON s.student_id = e.student_id JOIN users u ON u.user_id = s.user_id WHERE c.course_code = 'SWE3103' ORDER BY s.student_number");

run_query($pdo, 'Query 6: Courses with "Web Programming" in their name', "SELECT course_code, course_name FROM courses WHERE course_name LIKE '%Web Programming%'");

run_query($pdo, 'Query 7: BSc programs Year 3 elective courses with enrollment counts', "SELECT p.program_code, c.course_code, cp.course_name, cp.course_type, COUNT(e.enrollment_id) AS enrolled FROM course_programs cp JOIN courses c ON c.course_id = cp.course_id JOIN programs p ON p.program_id = cp.program_id LEFT JOIN class_sections cs ON cs.course_id = c.course_id LEFT JOIN enrollments e ON e.section_id = cs.section_id WHERE p.program_code IN ('CNS','CSC','ICT','SWE') AND cp.course_type = 'elective' GROUP BY p.program_code, c.course_code, cp.course_name, cp.course_type ORDER BY p.program_code, c.course_code");

echo '=== All queries completed ===' . PHP_EOL;
