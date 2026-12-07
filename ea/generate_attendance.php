<?php
require_once '../includes/db.php';
require_once '../includes/auth.php';
require_once '../includes/fpdf.php';

requireRole('ea');

$year = (string)($_POST['year'] ?? $_GET['year'] ?? '');
$sem = (string)($_POST['sem'] ?? $_GET['sem'] ?? '');
$requestedCourseIds = $_POST['course_ids'] ?? [];
if (!is_array($requestedCourseIds) || !$requestedCourseIds) {
    $requestedCourseIds = [$_GET['course_id'] ?? ''];
}
$courseIds = array_values(array_unique(array_filter(array_map(static function ($id) {
    return is_scalar($id) ? trim((string)$id) : '';
}, $requestedCourseIds))));

if (!$courseIds || $year === '' || $sem === '') {
    die("Missing parameters.");
}

$sheets = [];
try {
    $stmtC = $pdo->prepare("SELECT DISTINCT c.* FROM courses c
        JOIN class_sections cs ON cs.course_id = c.course_id
        WHERE c.course_id = ?
          AND cs.academic_year = ?
          AND (cs.semester = ? OR cs.semester = ?)
          AND UPPER(c.course_code) NOT LIKE 'AN%'
          AND UPPER(c.course_code) NOT LIKE 'PH%'");
    $stmtStu = $pdo->prepare("SELECT e.enrollment_id, u.first_name, u.last_name, s.student_number
        FROM enrollments e
        JOIN class_sections cs ON e.section_id = cs.section_id
        JOIN users u ON e.student_id = u.user_id
        JOIN students s ON s.student_id = e.student_id
        WHERE cs.course_id = ? AND cs.academic_year = ?
          AND (cs.semester = ? OR cs.semester = ?)
          AND e.enrollment_status IN ('enrolled', 'pending', 'completed')
        ORDER BY u.last_name ASC, u.first_name ASC");

    foreach ($courseIds as $courseId) {
        $stmtC->execute([$courseId, $year, $sem, ($sem == 1 ? 'First' : 'Second')]);
        $course = $stmtC->fetch();
        if (!$course) {
            continue;
        }

        $stmtStu->execute([$courseId, $year, $sem, ($sem == 1 ? 'First' : 'Second')]);
        $students = $stmtStu->fetchAll();
        $attendanceByEnrollment = [];
        $sessionKeys = [];
        if ($students) {
            $enrollmentIds = array_column($students, 'enrollment_id');
            $placeholders = implode(',', array_fill(0, count($enrollmentIds), '?'));
            $stmtAttendance = $pdo->prepare("SELECT enrollment_id, class_date, session_number, status
                FROM attendance
                WHERE enrollment_id IN ($placeholders)
                ORDER BY class_date ASC, session_number ASC");
            $stmtAttendance->execute($enrollmentIds);
            foreach ($stmtAttendance->fetchAll() as $record) {
                $sessionKey = $record['class_date'] . '#' . $record['session_number'];
                $sessionKeys[$sessionKey] = true;
                $attendanceByEnrollment[$record['enrollment_id']][$sessionKey] = strtolower(trim($record['status']));
            }
            $sessionKeys = array_keys($sessionKeys);
        }
        $sheets[] = [
            'course' => $course,
            'students' => $students,
            'attendance' => $attendanceByEnrollment,
            'sessions' => $sessionKeys,
        ];
    }
    if (!$sheets) {
        http_response_code(404);
        die('No eligible courses were found for the selected academic year and semester.');
    }
} catch (PDOException $e) {
    die("Database error: " . $e->getMessage());
}

class AttendancePDF extends FPDF {
    public $courseInfo;
    public $academicInfo;
    public $sessionCount = 0;

    function Header() {
        // Logo
        if (file_exists('../assets/images/CATUC_LOGO.webp')) {
            // FPDF might not support WEBP natively depending on version/extension, 
            // but let's assume it works or just leave space. 
            // For safety, let's just use text if we aren't sure.
        }
        
        $this->SetFont('Arial', 'B', 16);
        $this->Cell(0, 10, 'CATHOLIC UNIVERSITY OF CAMEROON (CATUC), BAMENDA', 0, 1, 'C');
        $this->SetFont('Arial', 'B', 14);
        $this->Cell(0, 10, 'OFFICE OF THE REGISTRAR - EXAMINATIONS AUTHORITY', 0, 1, 'C');
        $this->Cell(0, 10, 'COURSE ATTENDANCE SHEET', 0, 1, 'C');
        
        $this->Ln(5);

        $this->SetFont('Arial', 'I', 8);
        $this->Cell(0, 5, 'Present = check mark   |   Absent = X   |   Recorded sessions: ' . $this->sessionCount, 0, 1, 'L');
        $this->Ln(2);
        
        $this->SetFont('Arial', 'B', 11);
        $this->Cell(40, 7, 'Course Code:', 0);
        $this->SetFont('Arial', '', 11);
        $this->Cell(60, 7, $this->courseInfo['course_code'], 0);
        $this->SetFont('Arial', 'B', 11);
        $this->Cell(40, 7, 'Academic Year:', 0);
        $this->SetFont('Arial', '', 11);
        $this->Cell(60, 7, $this->academicInfo['year'], 0, 1);
        
        $this->SetFont('Arial', 'B', 11);
        $this->Cell(40, 7, 'Course Name:', 0);
        $this->SetFont('Arial', '', 11);
        $this->Cell(130, 7, $this->courseInfo['course_name'], 0);
        $this->SetFont('Arial', 'B', 11);
        $this->Cell(40, 7, 'Semester:', 0);
        $this->SetFont('Arial', '', 11);
        $this->Cell(30, 7, ($this->academicInfo['sem'] == 1 ? 'First' : 'Second'), 0, 1);
        
        $this->Ln(5);
        
        // Table Header
        $this->SetFont('Arial', 'B', 9);
        $this->SetFillColor(230, 230, 230);
        $this->Cell(10, 10, '#', 1, 0, 'C', true);
        $this->Cell(25, 10, 'Matricule', 1, 0, 'C', true);
        $this->Cell(60, 10, 'Student Name', 1, 0, 'C', true);
        
        // 20 Weekly boxes
        $this->SetFont('Arial', 'B', 6.5);
        for ($i = 1; $i <= 20; $i++) {
            $this->Cell(9, 10, 'Week ' . $i, 1, 0, 'C', true);
        }
        $this->Ln();
    }

    function Footer() {
        $this->SetY(-15);
        $this->SetFont('Arial', 'I', 8);
        $this->Cell(0, 10, 'Page ' . $this->PageNo() . '/{nb}', 0, 0, 'C');
        $this->Cell(0, 10, 'Printed on: ' . date('Y-m-d H:i'), 0, 0, 'R');
    }
}

$pdf = new AttendancePDF('L', 'mm', 'A4');
$pdf->AliasNbPages();
$pdf->SetFont('Arial', '', 9);
foreach ($sheets as $sheetIndex => $sheet) {
    $course = $sheet['course'];
    $students = $sheet['students'];
    $attendanceByEnrollment = $sheet['attendance'];
    $sessionKeys = $sheet['sessions'];
    $pdf->courseInfo = $course;
    $pdf->academicInfo = ['year' => $year, 'sem' => $sem];
    $pdf->sessionCount = count($sessionKeys);
    $pdf->AddPage();

    if (!$students) {
        $pdf->Cell(275, 8, 'No registered students found for this course.', 1, 1, 'C');
        continue;
    }

    $serial = 1;
    foreach ($students as $stu) {
        if ($pdf->GetY() > 180) {
            $pdf->AddPage();
        }

        $pdf->Cell(10, 8, $serial++, 1, 0, 'C');
        $pdf->Cell(25, 8, $stu['student_number'], 1, 0, 'C');
        $name = $stu['first_name'] . ' ' . $stu['last_name'];
        if ($pdf->GetStringWidth($name) > 58) {
            $name = substr($name, 0, 30) . '...';
        }
        $pdf->Cell(60, 8, $name, 1, 0, 'L');

        for ($i = 1; $i <= 20; $i++) {
            $pdf->Cell(9, 8, '', 1, 0, 'C');
            $sessionKey = $sessionKeys[$i - 1] ?? null;
            $status = $sessionKey ? ($attendanceByEnrollment[$stu['enrollment_id']][$sessionKey] ?? '') : '';
            if (in_array($status, ['present', 'late', 'excused'], true)) {
                $x = $pdf->GetX() - 9;
                $y = $pdf->GetY();
                $pdf->Line($x + 2.2, $y + 4.2, $x + 3.8, $y + 6.0);
                $pdf->Line($x + 3.8, $y + 6.0, $x + 6.8, $y + 2.2);
            } elseif ($status === 'absent') {
                $x = $pdf->GetX() - 9;
                $y = $pdf->GetY();
                $pdf->SetFont('Arial', 'B', 9);
                $pdf->Text($x + 3.4, $y + 5.8, 'X');
                $pdf->SetFont('Arial', '', 9);
            }
        }
        $pdf->Ln();
    }
}

$pdfName = count($sheets) === 1
    ? 'Attendance_' . $sheets[0]['course']['course_code'] . '.pdf'
    : 'Attendance_Bulk_' . preg_replace('/[^A-Za-z0-9_-]+/', '_', $year) . '.pdf';
$pdf->Output('I', $pdfName);
?>
