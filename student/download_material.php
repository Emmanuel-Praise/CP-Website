<?php
// Secure course-material download for students (also usable by staff).
// Fixes: raw ../uploads/materials/ links (no encoding, bare 404s, inline
// rendering of docx/mp4) by serving files with proper download headers,
// enrollment/assignment checks, and missing-file handling.
error_reporting(0);
ini_set('display_errors', 0);

require_once '../includes/db.php';
require_once '../includes/auth.php';

requireLogin();

$userId = $_SESSION['user_id'] ?? null;
$role   = $_SESSION['role'] ?? null;
if (!$userId) {
    header('Location: ../index.php');
    exit();
}

$materialId = $_GET['id'] ?? '';
if (empty($materialId)) {
    header('Location: dashboard.php?section=courses&dl_error=invalid');
    exit();
}

try {
    $stmt = $pdo->prepare('SELECT * FROM course_materials WHERE material_id = ? LIMIT 1');
    $stmt->execute([$materialId]);
    $mat = $stmt->fetch(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $mat = false;
}

if (!$mat) {
    $dest = ($role === 'student') ? 'dashboard.php?section=courses&dl_error=notfound' : '../staff/dashboard.php?section=notes&dl_error=notfound';
    header('Location: ' . $dest);
    exit();
}

$courseId    = $mat['course_id'];
$materialYear = $mat['academic_year'] ?? null;

// --- Access control ---
$allowed = false;
try {
    if ($role === 'student') {
        // Prefer a same-year enrollment match; fall back to any enrollment
        // in the course so legacy rows stay reachable.
        if (!empty($materialYear)) {
            $chk = $pdo->prepare("
                SELECT COUNT(*) FROM enrollments e
                JOIN class_sections cs ON e.section_id = cs.section_id
                WHERE e.student_id = ? AND cs.course_id = ? AND cs.academic_year = ?
            ");
            $chk->execute([$userId, $courseId, $materialYear]);
            $allowed = ((int)$chk->fetchColumn() > 0);
        }
        if (!$allowed) {
            $chk = $pdo->prepare("
                SELECT COUNT(*) FROM enrollments e
                JOIN class_sections cs ON e.section_id = cs.section_id
                WHERE e.student_id = ? AND cs.course_id = ?
            ");
            $chk->execute([$userId, $courseId]);
            $allowed = ((int)$chk->fetchColumn() > 0);
        }
    } elseif (in_array($role, ['staff', 'professor', 'department_head'], true)) {
        // Owner of the upload, or currently assigned to the course.
        if (($mat['staff_id'] ?? null) === $userId) {
            $allowed = true;
        } else {
            $chk = $pdo->prepare('SELECT COUNT(*) FROM class_sections WHERE course_id = ? AND faculty_id = ?');
            $chk->execute([$courseId, $userId]);
            $allowed = ((int)$chk->fetchColumn() > 0);
        }
    } elseif (in_array($role, ['admin', 'dean', 'ea'], true)) {
        $allowed = true;
    }
} catch (PDOException $e) {
    $allowed = false;
}

if (!$allowed) {
    $dest = ($role === 'student')
        ? 'dashboard.php?section=courses&course_id=' . urlencode($courseId) . '&dl_error=unauthorized'
        : '../staff/dashboard.php?section=notes&course_id=' . urlencode($courseId) . '&dl_error=unauthorized';
    header('Location: ' . $dest);
    exit();
}

// Cloud hosted materials must also pass through this endpoint so the student's
// download is authorized and Cloudinary uses the original uploaded filename.
$storedPath = trim((string)($mat['file_path'] ?? ''));
if (preg_match('#^https?://#i', $storedPath)) {
    $remoteHost = strtolower((string)parse_url($storedPath, PHP_URL_HOST));
    if ($remoteHost !== 'res.cloudinary.com' || !filter_var($storedPath, FILTER_VALIDATE_URL)) {
        header('Location: dashboard.php?section=courses&dl_error=missing');
        exit();
    }

    // Fetch the original Cloudinary URL. Raw uploads can have public IDs that
    // do not include an extension, so a delivery transformation can fail.
    $tempPath = tempnam(sys_get_temp_dir(), 'course-material-');
    if ($tempPath === false) {
        header('Location: dashboard.php?section=courses&dl_error=missing');
        exit();
    }

    $remoteFile = fopen($tempPath, 'wb');
    $curl = curl_init($storedPath);
    curl_setopt_array($curl, [
        CURLOPT_FILE => $remoteFile,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 3,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT => 180,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_FAILONERROR => true,
    ]);
    $downloaded = curl_exec($curl);
    $httpCode = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);
    fclose($remoteFile);

    if (!$downloaded || $httpCode < 200 || $httpCode >= 300 || filesize($tempPath) === 0) {
        @unlink($tempPath);
        header('Location: dashboard.php?section=courses&dl_error=missing');
        exit();
    }

    $downloadName = basename(str_replace('\\', '/', (string)($mat['file_name'] ?? '')));
    $downloadName = str_replace(["\r", "\n", '"', "\\"], '', $downloadName);
    if ($downloadName === '') $downloadName = 'course-material';
    $asciiName = preg_replace('/[^A-Za-z0-9._-]/', '_', $downloadName);
    if ($asciiName === '') $asciiName = 'course-material';

    while (ob_get_level()) { ob_end_clean(); }
    header_remove();
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . $asciiName . '"; filename*=UTF-8\'\'' . rawurlencode($downloadName));
    header('Content-Length: ' . filesize($tempPath));
    header('Cache-Control: private, max-age=0, must-revalidate');
    header('X-Content-Type-Options: nosniff');
    readfile($tempPath);
    @unlink($tempPath);
    exit();
}

// --- Resolve file safely (basename guard + realpath containment) ---
$baseDir  = realpath(dirname(__DIR__) . '/uploads/materials');
$safeName = basename((string)($mat['file_path'] ?? ''));
$fullPath = $baseDir ? ($baseDir . DIRECTORY_SEPARATOR . $safeName) : null;
$realPath = ($fullPath && file_exists($fullPath)) ? realpath($fullPath) : false;

if (!$baseDir || $realPath === false || strpos($realPath, $baseDir) !== 0 || !is_file($realPath)) {
    // Hide broken files from students (list skips them); staff get a warning flag.
    $dest = ($role === 'student')
        ? 'dashboard.php?section=courses&course_id=' . urlencode($courseId) . '&dl_error=missing'
        : '../staff/dashboard.php?section=notes&course_id=' . urlencode($courseId) . '&dl_error=missing';
    header('Location: ' . $dest);
    exit();
}

// --- Serve with download headers ---
while (ob_get_level()) { ob_end_clean(); }
header_remove();

$downloadName = basename((string)($mat['file_name'] ?? $safeName));
$downloadName = str_replace(["\r", "\n", '"', "\\"], '', $downloadName);
if ($downloadName === '') $downloadName = $safeName;

// The browser supplied upload MIME is often missing or inaccurate (especially
// for Office files). Use the actual stored file extension to preserve its type.
$extension = strtolower(pathinfo($safeName, PATHINFO_EXTENSION));
$mimeTypes = [
    'pdf' => 'application/pdf',
    'doc' => 'application/msword',
    'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    'ppt' => 'application/vnd.ms-powerpoint',
    'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
    'xls' => 'application/vnd.ms-excel',
    'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    'txt' => 'text/plain; charset=utf-8',
    'zip' => 'application/zip',
    'jpg' => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'png' => 'image/png',
];
$contentType = $mimeTypes[$extension] ?? '';
if ($contentType === '') {
    $detected = function_exists('mime_content_type') ? @mime_content_type($realPath) : false;
    $contentType = $detected ?: 'application/octet-stream';
}
$asciiName = preg_replace('/[^A-Za-z0-9._-]/', '_', $downloadName);
if ($asciiName === '') $asciiName = $safeName;

header('Content-Type: ' . $contentType);
header('Content-Disposition: attachment; filename="' . $asciiName . '"; filename*=UTF-8\'\'' . rawurlencode($downloadName));
header('Content-Transfer-Encoding: binary');
header('Content-Length: ' . filesize($realPath));
header('Cache-Control: private, max-age=0, must-revalidate');
header('Pragma: public');
header('X-Content-Type-Options: nosniff');

readfile($realPath);
exit();
