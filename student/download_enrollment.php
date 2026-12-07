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
        SELECT s.*, u.first_name, u.last_name, u.email, u.profile_image_url, f.faculty_name,
               p.program_name, p.degree_type, p.program_code, d.department_name, d.department_code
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
    $levelDisplay = (int)($student['current_year'] ?? 1);
    // Slip header: left cell = Department (program name, e.g. Software Engineering),
    // right cell = Programme (degree type, e.g. BSc). Falls back to BSc when empty.
    $departmentDisplay = !empty($student['program_name']) ? $student['program_name'] : 'N/A';
    $degreeDisplay = trim((string)($student['degree_type'] ?? ''));
    if ($degreeDisplay === '') $degreeDisplay = 'BSc';
    $programDisplay = trim($degreeDisplay . ' ' . ($student['program_name'] ?? ''));
    if ($programDisplay === '') $programDisplay = 'N/A';
    $semDisplay = ($filterSem == '2') ? 'Second' : 'First';

    // Registration photograph — resolve the local file so it can be embedded in the PDF
    $photoPath = '';
    $photoUrl  = trim((string)($student['profile_image_url'] ?? ''));
    if ($photoUrl !== '') {
        $candidate = dirname(__FILE__) . '/../' . ltrim($photoUrl, '/');
        if (strpos($photoUrl, 'http') === 0) {
            $candidate = dirname(__FILE__) . '/' . basename($photoUrl);
        }
        if (@file_exists($candidate) && is_file($candidate)) {
            $photoPath = $candidate;
        }
    }

    // Fetch enrolled courses for this session/semester (active statuses only)
    // course_type is read from course_programs (per-program) rather than courses (global)
    $stmtEnr = $pdo->prepare("
        SELECT c.course_code,
               COALESCE(NULLIF(cp.course_name,''), c.course_name) AS course_name,
               c.credits, c.course_level,
               COALESCE(cp.course_type, 'core') AS course_type,
               e.enrollment_status, cs.section_code
        FROM enrollments e
        JOIN class_sections cs ON e.section_id = cs.section_id
        JOIN courses c ON cs.course_id = c.course_id
        LEFT JOIN course_programs cp ON cp.course_id = c.course_id AND cp.program_id = ?
        WHERE e.student_id = ?
          AND cs.academic_year = ?
          AND (cs.semester = ? OR (cs.semester = 'First' AND ? = '1') OR (cs.semester = 'Second' AND ? = '2'))
          AND e.enrollment_status IN ('enrolled', 'pending', 'completed')
        ORDER BY c.course_level ASC, c.course_code ASC
    ");
    $stmtEnr->execute([$student['program_id'], $userId, $filterYear, $filterSem, $filterSem, $filterSem]);
    $courses = $stmtEnr->fetchAll();

    // Mark each course as Core/Elective/Common (from the curriculum) and Carry-over/Fresh
    foreach ($courses as &$row) {
        $ct = strtolower((string)($row['course_type'] ?? 'core'));
        $row['is_core']      = ($ct === 'core');
        $row['is_common']    = ($ct === 'common');
        $row['is_carryover'] = ((int)($row['course_level'] ?: 0) / 100) < $levelDisplay;
    }
    unset($row);

    $hasRegistered = count($courses) > 0;

} catch (Exception $e) {
    die("Database Error: " . $e->getMessage());
}

/**
 * Clean, classic course-registration slip.
 */
class EnrollmentPDF extends FPDF {
    protected $student;
    protected $year;
    protected $sem;
    protected $studentNum;
    protected $levelDisplay;
    protected $departmentDisplay;
    protected $degreeDisplay;
    protected $programDisplay;
    protected $semDisplay;
    protected $hasRegistered;
    protected $photoPath = '';

    // Subtle classic palette (light gray accents only)
    private $bandFill = [236, 240, 245];   // section band + table header + totals fill
    private $labelBG  = [239, 242, 246];   // small label cells
    private $zebraBG  = [247, 248, 250];   // alternating course rows
    private $grayTxt  = [95, 100, 108];
    private $lineCol  = [70, 75, 82];

    function setData($student, $year, $sem, $studentNum, $levelDisplay, $programDisplay, $semDisplay, $hasRegistered, $photoPath = '', $departmentDisplay = '', $degreeDisplay = '') {
        $this->student        = $student;
        $this->year           = $year;
        $this->sem            = $sem;
        $this->studentNum     = $studentNum;
        $this->levelDisplay   = $levelDisplay;
        $this->programDisplay = $programDisplay;
        $this->departmentDisplay = $departmentDisplay !== '' ? $departmentDisplay : $programDisplay;
        $this->degreeDisplay  = $degreeDisplay !== '' ? $degreeDisplay : 'BSc';
        $this->semDisplay     = $semDisplay;
        $this->hasRegistered  = $hasRegistered;
        $this->photoPath      = $photoPath;
    }

    // Shrink the font (down to 6pt) until the text fits, then truncate if it still doesn't.
    public function fitText($text, $maxW) {
        $text = (string)$text;
        $size = 9;
        $this->SetFont('Arial', '', $size);
        while ($this->GetStringWidth($text) > $maxW && $size > 6) {
            $size -= 0.5;
            $this->SetFont('Arial', '', $size);
        }
        if ($this->GetStringWidth($text) > $maxW) {
            while (mb_strlen($text) > 0 && $this->GetStringWidth(substr($text, 0, -1) . '...') > $maxW) {
                $text = substr($text, 0, -1);
            }
            if ($text !== '') $text .= '...';
        }
        return $text;
    }

    private function findLogo() {
        $imageDir = dirname(__FILE__) . '/../assets/images/';
        foreach (['CATUC_LOGO.png','CATUC_LOGO.jpg','CATUC_LOGO.jpeg','catuc_logo.png','catuc_logo.jpg','catuc_logo.jpeg','logo.png','logo.jpg','logo.jpeg'] as $c) {
            if (file_exists($imageDir . $c)) return $imageDir . $c;
        }
        return null;
    }

    // Square photo box: the photo is cropped to a centred square (crop-to-fill) so
    // it completely fills the frame with NO white borders around it.
    private function drawPhotoBox($x, $y, $w, $h) {
        $has = ($this->photoPath !== '' && file_exists($this->photoPath));
        $innerX = $x + 0.8;
        $innerY = $y + 0.8;
        $innerW = $w - 1.6;
        $innerH = $h - 1.6;

        $this->SetLineWidth(0.5);
        $this->SetDrawColor(60, 66, 74);
        $this->Rect($x, $y, $w, $h);

        if ($has) {
            $square = $this->makeSquarePhoto($this->photoPath);
            if ($square !== null) {
                // Crop-to-fill: scale the square source to exactly the inner frame
                $this->Image($square, $innerX, $innerY, $innerW, $innerH);
                @unlink($square);
            } else {
                // GD unavailable / unsupported format: fall back to fitted image
                $this->SetFillColor(242, 244, 247);
                $this->Rect($innerX, $innerY, $innerW, $innerH, 'F');
                $info = @getimagesize($this->photoPath);
                if (is_array($info) && $info[0] > 0 && $info[1] > 0) {
                    $ar = $info[0] / $info[1];
                    if ($ar > 1) { $this->Image($this->photoPath, $innerX, $innerY, $innerW); }
                    else         { $this->Image($this->photoPath, $innerX, $innerY, 0, $innerH); }
                } else {
                    $this->Image($this->photoPath, $innerX, $innerY, $innerW);
                }
            }
        } else {
            $this->SetFillColor(242, 244, 247);
            $this->Rect($innerX, $innerY, $innerW, $innerH, 'F');
        }

        $this->SetLineWidth(0.2);
    }

    // Converts the source photo into a centred SQUARE JPEG (crop-to-fill) using GD.
    // Returns the path to a temporary file, or null if it cannot be processed.
    private function makeSquarePhoto($srcPath) {
        if (!function_exists('imagecreatetruecolor')) return null;

        $info = @getimagesize($srcPath);
        if (!is_array($info) || $info[0] <= 0 || $info[1] <= 0) return null;

        $type = $info[2];
        $src = null;
        switch ($type) {
            case IMAGETYPE_JPEG: $src = @imagecreatefromjpeg($srcPath); break;
            case IMAGETYPE_PNG:  $src = @imagecreatefrompng($srcPath);  break;
            case IMAGETYPE_GIF:  $src = @imagecreatefromgif($srcPath);  break;
            case IMAGETYPE_WEBP:
                if (function_exists('imagecreatefromwebp')) { $src = @imagecreatefromwebp($srcPath); }
                break;
        }
        if (!$src) return null;

        $sw = imagesx($src);
        $sh = imagesy($src);
        $side = min($sw, $sh);

        $cropX = (int)(($sw - $side) / 2);
        $cropY = (int)(($sh - $side) / 2);

        $out = imagecreatetruecolor($side, $side);
        imagecopyresampled($out, $src, 0, 0, $cropX, $cropY, $side, $side, $side, $side);
        imagedestroy($src);

        // Save to a temporary JPEG file
        $tmp = tempnam(sys_get_temp_dir(), 'sqphoto_') . '.jpg';
        $ok = imagejpeg($out, $tmp, 88);
        imagedestroy($out);
        if (!$ok) { @unlink($tmp); return null; }

        return $tmp;
    }

    // One details row: label (shaded) + value, optionally a second pair.
    private function infoRow($label1, $value1, $label2 = null, $value2 = null) {
        $rowH = 9.5;
        $l1 = 30; $v1 = 66; $l2 = 20; $v2 = 38;
        $this->SetFont('Arial', 'B', 8.5);
        $this->SetFillColor($this->labelBG[0], $this->labelBG[1], $this->labelBG[2]);
        $this->SetTextColor($this->grayTxt[0], $this->grayTxt[1], $this->grayTxt[2]);
        $this->Cell($l1, $rowH, $label1, 1, 0, 'L', true);

        $this->SetFont('Arial', '', 9.5);
        $this->SetTextColor(15, 20, 26);
        $this->Cell($v1, $rowH, $this->fitText($value1, $v1 - 4), 1, 0, 'L');

        if ($label2 !== null) {
            $this->SetFont('Arial', 'B', 8.5);
            $this->SetFillColor($this->labelBG[0], $this->labelBG[1], $this->labelBG[2]);
            $this->SetTextColor($this->grayTxt[0], $this->grayTxt[1], $this->grayTxt[2]);
            $this->Cell($l2, $rowH, $label2, 1, 0, 'L', true);

            $this->SetFont('Arial', '', 9.5);
            $this->SetTextColor(15, 20, 26);
            $this->Cell($v2, $rowH, $this->fitText($value2, $v2 - 4), 1, 0, 'C');
        } else {
            $wide = $l2 + $v2;
            $this->Cell($wide, $rowH, ' ', 1, 0);
        }
        $this->Ln();
    }

    private function courseTableHeader() {
        $this->SetFillColor($this->bandFill[0], $this->bandFill[1], $this->bandFill[2]);
        $this->SetDrawColor($this->lineCol[0], $this->lineCol[1], $this->lineCol[2]);
        $this->SetTextColor(20, 25, 32);
        $this->SetFont('Arial', 'B', 8);
        $this->Cell(10, 8, '#', 1, 0, 'C', true);
        $this->Cell(28, 8, 'COURSE CODE', 1, 0, 'C', true);
        $this->Cell(74, 8, 'COURSE TITLE', 1, 0, 'C', true);
        $this->Cell(12, 8, 'LEVEL', 1, 0, 'C', true);
        $this->Cell(14, 8, 'CREDITS', 1, 0, 'C', true);
        $this->Cell(52, 8, 'STATUS', 1, 1, 'C', true);
        $this->SetDrawColor(0, 0, 0);
        $this->SetTextColor(0, 0, 0);
    }

    function Header() {
        // Page 2+ gets a compact header with the course table header repeated.
        if ($this->PageNo() > 1) {
            $this->SetY(10);
            $this->SetFont('Arial', 'B', 11);
            $this->Cell(0, 7, 'CATHOLIC UNIVERSITY OF CAMEROON (CATUC), BAMENDA', 0, 1, 'C');
            $this->SetFont('Arial', 'I', 9);
            $this->SetTextColor($this->grayTxt[0], $this->grayTxt[1], $this->grayTxt[2]);
            $this->Cell(0, 6, 'ENROLLMENT SLIP - continued', 0, 1, 'C');
            $this->SetTextColor(0, 0, 0);
            $this->Ln(2);
            $this->courseTableHeader();
            return;
        }

        // ---- Page 1: centered classic header ----
        $logoPath = $this->findLogo();
        if ($logoPath) {
            $this->Image($logoPath, 95, 10, 20);
            $this->SetY(24);
        } else {
            $this->SetY(14);
        }

        $this->SetFont('Arial', 'B', 15);
        $this->Cell(0, 7, 'CATHOLIC UNIVERSITY OF CAMEROON', 0, 1, 'C');

        $this->SetFont('Arial', 'B', 12);
        $this->Cell(0, 6, '(CATUC) BAMENDA', 0, 1, 'C');

        $this->SetFont('Arial', 'B', 10);
        $this->Cell(0, 6, 'OFFICIAL COURSE REGISTRATION / ENROLLMENT SLIP', 0, 1, 'C');

        $this->SetFont('Arial', 'I', 9);
        $this->SetTextColor($this->grayTxt[0], $this->grayTxt[1], $this->grayTxt[2]);
        $this->Cell(0, 5, 'Academic Year: ' . $this->year . '    |    Semester: ' . $this->semDisplay, 0, 1, 'C');
        $this->SetTextColor(0, 0, 0);

        $this->Ln(2);
        $this->SetDrawColor($this->lineCol[0], $this->lineCol[1], $this->lineCol[2]);
        $this->SetLineWidth(0.5);
        $this->Line(10, $this->GetY(), 200, $this->GetY());
        $this->SetLineWidth(0.2);
        $this->Ln(3);

        // ---- Student information block (photo tucked into the top-right) ----
        $this->SetFont('Arial', 'B', 10.5);
        $this->SetFillColor($this->bandFill[0], $this->bandFill[1], $this->bandFill[2]);
        $this->Cell(0, 8, '  STUDENT INFORMATION', 1, 1, 'L', true);
        $this->SetFont('Arial', '', 9);

        $infoTop = $this->GetY();
        $rowH    = 9.5;

        // Square passport photo inside the block. The photo is crop-to-fill so it
        // fully fills the square frame with no white borders around it.
        $this->drawPhotoBox(166, $infoTop + 1.5, 33, 33);

        // Row 1
        $this->infoRow(
            'Full Name:',
            strtoupper($this->student['first_name'] . ' ' . $this->student['last_name']),
            'Matricule:',
            $this->studentNum
        );
        // Row 2: Department (program name) + Program (degree type, e.g. BSc)
        $this->infoRow(
            'Department:',
            $this->departmentDisplay !== '' ? $this->departmentDisplay : 'N/A',
            'Program:',
            $this->degreeDisplay !== '' ? $this->degreeDisplay : 'BSc'
        );
        // Row 3
        $this->infoRow(
            'Faculty:',
            $this->student['faculty_name'] ?? 'N/A',
            'Level:',
            $this->levelDisplay
        );
        // Row 4
        $this->infoRow(
            'Academic Year:',
            $this->year,
            'Semester:',
            $this->semDisplay
        );
        // Row 5 (status highlighted, full width)
        $regText  = $this->hasRegistered ? 'REGISTERED' : 'NOT REGISTERED';
        $regColor = $this->hasRegistered ? [11, 118, 63] : [192, 80, 12];
        $l1 = 30; $v1 = 66; $l2 = 20; $v2 = 38;
        $this->SetFont('Arial', 'B', 8.5);
        $this->SetFillColor($this->labelBG[0], $this->labelBG[1], $this->labelBG[2]);
        $this->SetTextColor($this->grayTxt[0], $this->grayTxt[1], $this->grayTxt[2]);
        $this->Cell($l1, $rowH, 'Status:', 1, 0, 'L', true);
        $this->SetFont('Arial', 'B', 9.5);
        $this->SetTextColor($regColor[0], $regColor[1], $regColor[2]);
        $this->Cell($v1, $rowH, $this->fitText($regText, $v1 - 4), 1, 0, 'L');
        $this->SetFont('Arial', 'B', 8.5);
        $this->SetFillColor($this->labelBG[0], $this->labelBG[1], $this->labelBG[2]);
        $this->SetTextColor($this->grayTxt[0], $this->grayTxt[1], $this->grayTxt[2]);
        $this->Cell($l2, $rowH, 'Printed:', 1, 0, 'L', true);
        $this->SetFont('Arial', '', 9.5);
        $this->SetTextColor(15, 20, 26);
        $this->Cell($v2, $rowH, $this->fitText(date('d M Y H:i'), $v2 - 4), 1, 0, 'C');
        $this->Ln();

        $this->Ln(7);

        // Course table header
        $this->courseTableHeader();
        $this->SetFont('Arial', '', 9);
    }

    function Footer() {
        $this->SetY(-15);
        $this->SetTextColor(130, 136, 144);
        $this->SetFont('Arial', 'I', 8);
        $this->Cell(0, 6, '-- Page ' . $this->PageNo() . ' of {nb} --', 0, 0, 'C');
        $this->SetY(-10);
        $this->SetFont('Arial', '', 7);
        $this->Cell(0, 5, 'Generated by CATUC Student Portal on ' . date('Y-m-d H:i:s'), 0, 0, 'C');
        $this->SetTextColor(0, 0, 0);
    }
}

// Create PDF
$pdf = new EnrollmentPDF();
$pdf->setData($student, $filterYear, $filterSem, $studentNum, $levelDisplay, $programDisplay, $semDisplay, $hasRegistered, $photoPath, $departmentDisplay, $degreeDisplay);
$pdf->AliasNbPages();
$pdf->AddPage();
$pdf->SetFont('Arial', '', 9);

$totalCredits = 0;
$counter      = 0;
$rowH = 7.5;

if (empty($courses)) {
    $pdf->SetFillColor(245, 244, 232);
    $pdf->SetFont('Arial', '', 9.5);
    $pdf->Cell(0, 12, 'No enrolled courses found for this period.', 1, 1, 'C', true);
    $pdf->Ln(2);
} else {
    foreach ($courses as $row) {
        $counter++;
        $totalCredits += (int)$row['credits'];
        $lvl = max(1, (int)round(((int)($row['course_level'] ?: 0)) / 100));

        $fill = ($counter % 2 === 0);
        $pdf->SetFillColor($fill ? 247 : 255, $fill ? 248 : 255, $fill ? 250 : 255);
        $pdf->SetDrawColor(120, 125, 132);

        $pdf->SetFont('Arial', '', 8.5);
        $pdf->SetDrawColor(120, 125, 132);
        $pdf->Cell(10, $rowH, $counter, 1, 0, 'C', $fill);
        $pdf->Cell(28, $rowH, $pdf->fitText($row['course_code'], 27), 1, 0, 'C', $fill);
        $pdf->Cell(74, $rowH, $pdf->fitText($row['course_name'], 72), 1, 0, 'L', $fill);
        $pdf->Cell(12, $rowH, $lvl, 1, 0, 'C', $fill);
        $pdf->Cell(14, $rowH, (int)$row['credits'], 1, 0, 'C', $fill);

        if ($row['is_common']) {
            $statusText = 'Common';
            $pdf->SetTextColor(16, 130, 80);
        } elseif ($row['is_core']) {
            $statusText = 'Core';
            $pdf->SetTextColor(20, 92, 178);
        } else {
            $statusText = 'Elective';
            $pdf->SetTextColor(122, 56, 178);
        }
        if ($row['is_carryover']) $statusText .= ' + C/O';
        $pdf->Cell(52, $rowH, $pdf->fitText($statusText, 50), 1, 0, 'C', $fill);
        $pdf->SetTextColor(0, 0, 0);
        $pdf->Ln();
    }

    $pdf->Ln(1.5);
    $pdf->SetFont('Arial', '', 7.5);
    $pdf->SetTextColor(120, 126, 134);
    $pdf->Cell(0, 6, 'Core = compulsory course   |   Common = university-wide required course   |   Elective = optional course   |   C/O = carry-over (course below your current level)', 0, 1, 'L');
    $pdf->SetTextColor(0, 0, 0);
}

$pdf->Ln(4);
$pdf->SetFont('Arial', 'B', 9.5);
$pdf->SetFillColor(236, 240, 245);
$pdf->SetDrawColor(120, 125, 132);
$pdf->Cell(152, 10, 'TOTAL CREDITS REGISTERED', 1, 0, 'R', true);
$pdf->SetFont('Arial', 'B', 11);
$pdf->Cell(44, 10, $totalCredits, 1, 1, 'C', true);
$pdf->SetFont('Arial', '', 9);

// Signature lines
$pdf->Ln(18);
$y = $pdf->GetY();
$pdf->SetDrawColor(60, 70, 85);
$pdf->SetLineWidth(0.3);
$pdf->Line(20, $y, 88, $y);
$pdf->Line(122, $y, 188, $y);
$pdf->SetLineWidth(0.2);

$pdf->SetY($y + 1.5);
$pdf->SetX(20);
$pdf->Cell(68, 6, "Student's Signature", 0, 0, 'C');
$pdf->SetX(122);
$pdf->Cell(66, 6, 'HOD / Academic Officer', 0, 1, 'C');

// Final filename construction
$rawFilename = "Enrollment_Slip.pdf";
if (!empty($student['first_name'])) {
    $cleanName = preg_replace('/[^A-Za-z0-9]/', '', $student['first_name']);
    if ($cleanName) $rawFilename = "{$cleanName}_Enrollment_Slip.pdf";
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