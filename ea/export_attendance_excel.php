<?php
/**
 * Examinations Authority: download an Excel attendance workbook for one course.
 *
 * Parameters: course_id, year, sem (same as the printable attendance sheet).
 */
declare(strict_types=1);

require_once '../includes/db.php';
require_once '../includes/auth.php';
require_once '../includes/attendance_report.php';

requireRole('ea');

$courseId = (string)($_GET['course_id'] ?? '');
$year = (string)($_GET['year'] ?? '');
$sem = (string)($_GET['sem'] ?? '');

if ($courseId === '') {
    http_response_code(400);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Missing course.';
    exit;
}

try {
    $stmt = $pdo->prepare("SELECT c.course_code, c.course_name
        FROM courses c
        WHERE c.course_id = ?
          AND UPPER(c.course_code) NOT LIKE 'AN%'
          AND UPPER(c.course_code) NOT LIKE 'PH%'");
    $stmt->execute([$courseId]);
    $course = $stmt->fetch();
    if (!$course) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Course not found.';
        exit;
    }

    $report = catucAttendanceFetchReport($pdo, [
        'course_id' => $courseId,
        'academic_year' => $year !== '' ? $year : null,
        'semester' => $sem !== '' ? $sem : null,
        'include_empty' => true,
        'include_all' => true,
    ]);

    $scope = $course['course_code'] . ': ' . $course['course_name'];
    if ($year !== '') {
        $scope .= ' - ' . $year;
    }
    if ($sem !== '') {
        $scope .= ' - ' . catucAttendanceSemesterLabel($sem);
    }

    $meta = [
        'title' => 'COURSE ATTENDANCE REPORT',
        'week_label' => trim(($year !== '' ? $year : '') . ' - ' . ($sem !== '' ? catucAttendanceSemesterLabel($sem) : ''), ' -'),
        'scope' => $scope,
        'include_empty_details' => true,
    ];

    $bytes = catucAttendanceBuildWorkbook($report, $meta)->toString();
    $safeCode = preg_replace('/[^A-Za-z0-9_-]+/', '_', (string)$course['course_code']) ?: 'Course';
    $fileName = 'CATUC_Attendance_' . $safeCode . ($year !== '' ? '_' . preg_replace('/[^0-9]/', '', $year) : '') . '.xlsx';

    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $fileName . '"');
    header('Content-Length: ' . strlen($bytes));
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('Pragma: no-cache');
    echo $bytes;
} catch (Throwable $e) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Unable to generate the attendance workbook: ' . $e->getMessage();
}
