<?php
// Prevent PHP warnings/notices from corrupting the raw PDF binary output
error_reporting(0);
ini_set('display_errors', 0);
ob_start(); // Start output buffering at the absolute top

require_once '../includes/db.php';
require_once '../includes/auth.php';
require_once '../includes/fpdf.php';

// Require student role
requireRole('student');

$user = currentUser();
$userId = $user['id'];

// Get parameters
$filterYear = $_GET['year'] ?? null;
$filterSem  = $_GET['sem'] ?? null;

// Default to the CURRENT academic session when not specified
try {
    $sysRows = $pdo->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key IN ('academic_year','current_semester')")->fetchAll(PDO::FETCH_KEY_PAIR);
} catch (PDOException $e) {
    $sysRows = [];
}
if (!$filterYear) {
    $filterYear = $sysRows['academic_year'] ?? date('Y') . '/' . sprintf('%02d', (int)date('y') + 1);
}
if (!$filterSem) {
    $raw = $sysRows['current_semester'] ?? 'First';
    $filterSem = (stripos($raw, 'sec') === 0 || $raw === '2' || (int)$raw === 2) ? '2' : '1';
}

// Fetch student details
try {
    $stmt = $pdo->prepare("
        SELECT s.*, u.first_name, u.last_name, u.email, f.faculty_name, p.program_name
        FROM students s
        JOIN users u ON s.student_id = u.user_id
        LEFT JOIN programs p ON s.program_id = p.program_id
        LEFT JOIN departments d ON p.department_id = d.department_id
        LEFT JOIN faculties f ON d.faculty_id = f.faculty_id
        WHERE s.student_id = ?
    ");
    $stmt->execute([$userId]);
    $student = $stmt->fetch();

    if (!$student) {
        die("Student record not found.");
    }

    $studentId    = $student['student_id'];
    $studentNum   = $student['student_number'] ?? 'N/A';
    $levelDisplay = 'Level ' . ($student['current_year'] ?? 1);

    $currentYear = (int)($student['current_year'] ?? 1);
    
    // Fetch results - derive pass/fail from grade
    $stmtRes = $pdo->prepare("
        SELECT c.course_code, c.course_name, c.credits,
               e.ca_score, e.exam_score, e.total_score, e.grade, e.grade_points
        FROM enrollments e
        JOIN class_sections cs ON e.section_id = cs.section_id
        JOIN courses c ON cs.course_id = c.course_id
        WHERE e.student_id = ?
          AND cs.academic_year = ?
          AND cs.semester = ?
          " . ($currentYear >= 2 ? "AND e.total_score > 0 " : "") . "
        ORDER BY c.course_code ASC
    ");
    $stmtRes->execute([$studentId, $filterYear, $filterSem]);
    $results = $stmtRes->fetchAll();

} catch (Exception $e) {
    die("Database Error: " . $e->getMessage());
}

// Helper: convert grade to pass/fail label
function gradeStatus($grade) {
    $failGrades = ['F', 'E', 'D', 'D+'];
    if (empty($grade)) return 'Pending';
    return in_array(strtoupper($grade), $failGrades) ? 'Failed' : 'Passed';
}

// Extend FPDF for header and footer
class ResultPDF extends FPDF {
    protected $student;
    protected $year;
    protected $sem;
    protected $studentNum;
    protected $levelDisplay;

    function setData($student, $year, $sem, $studentNum, $levelDisplay) {
        $this->student      = $student;
        $this->year         = $year;
        $this->sem          = $sem;
        $this->studentNum   = $studentNum;
        $this->levelDisplay = $levelDisplay;
    }

    function Header() {
        // Logo - try PNG/JPG versions first, fallback to skip
        // Logo path logic - FPDF DOES NOT SUPPORT .WEBP
        $imageDir = dirname(__FILE__) . '/../assets/images/';
        $logoCandidates = [
            'CATUC_LOGO.png', 'CATUC_LOGO.jpg', 'CATUC_LOGO.jpeg',
            'catuc_logo.png', 'catuc_logo.jpg', 'catuc_logo.jpeg',
            'logo.png', 'logo.jpg'
        ];

        $logoPath = null;
        foreach ($logoCandidates as $candidate) {
            if (file_exists($imageDir . $candidate)) {
                $logoPath = $imageDir . $candidate;
                break;
            }
        }

        if ($logoPath) {
            $this->Image($logoPath, 10, 8, 28);
            $this->SetY(10);
            $this->SetX(42);
        }

        $this->SetFont('Arial', 'B', 15);
        $this->MultiCell(0, 8, 'CATHOLIC UNIVERSITY OF CAMEROON (CATUC), BAMENDA', 0, 'C');
        $this->SetFont('Arial', 'B', 11);
        $this->Cell(0, 8, 'OFFICIAL STUDENT RESULTS / TRANSCRIPT', 0, 1, 'C');
        $this->Ln(5);

        // Student Info Box
        $this->SetFont('Arial', 'B', 10);
        $this->SetFillColor(230, 240, 255);
        $this->Cell(0, 7, 'STUDENT INFORMATION', 1, 1, 'L', true);

        $this->SetFont('Arial', '', 9);
        $w1 = 35; $w2 = 60;

        $this->Cell($w1, 7, 'Full Name:', 1, 0);
        $this->Cell($w2, 7, strtoupper($this->student['first_name'] . ' ' . $this->student['last_name']), 1, 0);
        $this->Cell($w1, 7, 'Matricule:', 1, 0);
        $this->Cell($w2, 7, $this->studentNum, 1, 1);

        $this->Cell($w1, 7, 'Faculty:', 1, 0);
        $this->Cell($w2, 7, ($this->student['faculty_name'] ?? 'N/A'), 1, 0);
        $this->Cell($w1, 7, 'Level:', 1, 0);
        $this->Cell($w2, 7, $this->levelDisplay, 1, 1);

        $this->Cell($w1, 7, 'Program:', 1, 0);
        $this->Cell($w2, 7, ($this->student['program_name'] ?? 'N/A'), 1, 0);
        $this->Cell($w1, 7, 'Academic Year:', 1, 0);
        $this->Cell($w2, 7, $this->year, 1, 1);

        $this->Cell($w1, 7, 'Semester:', 1, 0);
        $this->Cell($w2, 7, ($this->sem == '1' ? 'First Semester' : 'Second Semester'), 1, 1);
        $this->Ln(8);

        // Table Header
        $this->SetFont('Arial', 'B', 9);
        $this->SetFillColor(200, 215, 240);
        $this->Cell(28, 8, 'Course Code', 1, 0, 'C', true);
        $this->Cell(80, 8, 'Course Title', 1, 0, 'C', true);
        $this->Cell(18, 8, 'Credits', 1, 0, 'C', true);
        $this->Cell(18, 8, 'CA', 1, 0, 'C', true);
        $this->Cell(18, 8, 'Exam', 1, 0, 'C', true);
        $this->Cell(18, 8, 'Total', 1, 0, 'C', true);
        $this->Cell(18, 8, 'Grade', 1, 0, 'C', true);
        $this->Cell(18, 8, 'Status', 1, 1, 'C', true);
    }

    function Footer() {
        $this->SetY(-15);
        $this->SetFont('Arial', 'I', 8);
        $this->Cell(0, 10, 'Page ' . $this->PageNo() . '/{nb} - Generated by CATUC Student Portal on ' . date('Y-m-d H:i:s'), 0, 0, 'C');
    }
}

// Create PDF
$pdf = new ResultPDF();
$pdf->setData($student, $filterYear, $filterSem, $studentNum, $levelDisplay);
$pdf->AliasNbPages();
$pdf->AddPage();
$pdf->SetFont('Arial', '', 9);

$totalCredits  = 0;
$totalPoints   = 0;

if (empty($results)) {
    $pdf->Cell(0, 10, 'No results found for this period.', 1, 1, 'C');
} else {
    foreach ($results as $row) {
        $status = gradeStatus($row['grade']);

        $pdf->Cell(28, 7, $row['course_code'], 1, 0, 'C');

        $title = $row['course_name'];
        if (strlen($title) > 45) $title = substr($title, 0, 42) . '...';
        $pdf->Cell(80, 7, $title, 1, 0, 'L');

        $pdf->Cell(18, 7, $row['credits'], 1, 0, 'C');
        $pdf->Cell(18, 7, (isset($row['ca_score']) ? number_format($row['ca_score'], 1) : '-'), 1, 0, 'C');
        $pdf->Cell(18, 7, (isset($row['exam_score']) ? number_format($row['exam_score'], 1) : '-'), 1, 0, 'C');
        $pdf->Cell(18, 7, (isset($row['total_score']) ? number_format($row['total_score'], 1) : '-'), 1, 0, 'C');
        $pdf->Cell(18, 7, ($row['grade'] ?: '-'), 1, 0, 'C');

        if ($status === 'Passed') {
            $pdf->SetTextColor(0, 128, 0);
        } elseif ($status === 'Failed') {
            $pdf->SetTextColor(200, 0, 0);
        } else {
            $pdf->SetTextColor(120, 120, 120);
        }
        $pdf->Cell(18, 7, $status, 1, 1, 'C');
        $pdf->SetTextColor(0, 0, 0);

        // GPA Accumulation
        if ($row['grade_points'] !== null && $row['grade_points'] !== '') {
            $totalPoints  += (float)$row['grade_points'] * (int)$row['credits'];
            $totalCredits += (int)$row['credits'];
        }
    }
}

$pdf->Ln(5);
$pdf->SetFont('Arial', 'B', 10);
$pdf->SetFillColor(245, 245, 245);

$sgpa = ($totalCredits > 0) ? round($totalPoints / $totalCredits, 2) : 0.00;

$pdf->Cell(162, 10, 'SEMESTER GPA (SGPA)', 1, 0, 'R', true);
$pdf->Cell(18, 10, number_format($sgpa, 2), 1, 1, 'C', true);

// Final filename construction
$rawFilename = "Result_Slip.pdf";
if (!empty($student['first_name'])) {
    $cleanName = preg_replace('/[^A-Za-z0-9]/', '', $student['first_name']);
    if ($cleanName) $rawFilename = "{$cleanName}_Result_Slip.pdf";
}

// Generate the raw PDF binary string
$pdfData = $pdf->Output('S');

// CRITICAL: Clear EVERY buffer level and ANY previously set headers (from auth/db)
while (ob_get_level()) {
    ob_end_clean();
}
header_remove();

// Send hardened binary download headers
header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="' . $rawFilename . '"');
header('Content-Transfer-Encoding: binary');
header('Content-Length: ' . strlen($pdfData));
header('Cache-Control: private, max-age=0, must-revalidate');
header('Pragma: public');
header('X-Content-Type-Options: nosniff');

// Output the binary data and exit immediately
echo $pdfData;
exit();
