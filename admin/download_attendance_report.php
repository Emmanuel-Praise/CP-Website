<?php
/**
 * Admin: download the current attendance workbook.
 */
declare(strict_types=1);

require_once '../includes/db.php';
require_once '../includes/auth.php';
require_once '../includes/attendance_report.php';

requireRole('admin');

try {
    catucAttendanceEnsureSchema($pdo);
    $scope = catucAttendanceCurrentScope($pdo);
    $report = catucAttendanceFetchReport($pdo, [
        'include_all' => true,
        'academic_year' => $scope['academic_year'],
        'semester' => $scope['semester'],
    ]);
    $meta = [
        'title' => 'ATTENDANCE REPORT',
        'week_label' => $scope['label'],
        'scope' => 'All faculties - all active courses',
    ];

    $bytes = catucAttendanceBuildWorkbook($report, $meta)->toString();
    $fileName = catucAttendanceFilename($report);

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
