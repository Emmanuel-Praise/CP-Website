<?php
require_once '../includes/db.php';
require_once '../includes/auth.php';

requireRole('ea');

$user = currentUser();

$section = $_GET['section'] ?? 'dashboard.php';
$msg = $success_msg = $error_msg = '';

// Handle messages from session (PRG pattern)
if (isset($_SESSION['success_msg'])) {
    $success_msg = $_SESSION['success_msg'];
    unset($_SESSION['success_msg']);
}
if (isset($_SESSION['error_msg'])) {
    $error_msg = $_SESSION['error_msg'];
    unset($_SESSION['error_msg']);
}

// Handle Password Change
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['change_password'])) {
    $current_pw = $_POST['current_password'];
    $new_pw = $_POST['new_password'];
    $confirm_pw = $_POST['confirm_password'];
    
    if ($new_pw !== $confirm_pw) {
        $_SESSION['error_msg'] = "New passwords do not match.";
        header("Location: dashboard.php?section=profile");
        exit();
    } else {
        try {
            $stmt = $pdo->prepare("SELECT password_hash FROM users WHERE user_id = ?");
            $stmt->execute([$user['id']]);
            $hash = $stmt->fetchColumn();
            
            if (password_verify($current_pw, $hash)) {
                $new_hash = password_hash($new_pw, PASSWORD_DEFAULT);
                $pdo->prepare("UPDATE users SET password_hash = ?, needs_password_reset = 0 WHERE user_id = ?")->execute([$new_hash, $user['id']]);
                $_SESSION['success_msg'] = "Password updated successfully!";
                header("Location: dashboard.php?section=profile");
                exit();
            } else {
                $_SESSION['error_msg'] = "Incorrect current password.";
                header("Location: dashboard.php?section=profile");
                exit();
            }
        } catch (PDOException $e) {
            $_SESSION['error_msg'] = "Database error: " . $e->getMessage();
            header("Location: dashboard.php?section=profile");
            exit();
        }
    }
}


// Handle Reassign Student Course
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['reassign_student_course'])) {
    try {
        $eid = $_POST['enrollment_id'];
        $newSid = $_POST['target_section_id'];
        
        $pdo->prepare("UPDATE enrollments SET section_id = ? WHERE enrollment_id = ?")
            ->execute([$newSid, $eid]);
        $_SESSION['success_msg'] = "Student reassigned successfully!";
        header("Location: dashboard.php?section=enrollments");
        exit();
    } catch (PDOException $e) {
        $_SESSION['error_msg'] = "Error reassigning student: " . $e->getMessage();
        header("Location: dashboard.php?section=enrollments");
        exit();
    }
}

// ─── Handle Timetable Management ──────────────────────────────────────────

// 1. Add Timetable Slot
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_resit_slot'])) {
    try {
        $type = $_POST['rs_type'] ?? 'resit';
        $day = ($type === 'semester') ? ($_POST['rs_day'] ?? 'Monday') : null;
        $date = ($type === 'resit') ? ($_POST['rs_date'] ?? null) : null;
        
        $pdo->prepare("
            INSERT INTO resit_timetable (type, course_id, day_of_week, exam_date, start_time, end_time, venue, academic_year)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ")->execute([
            $type,
            trim($_POST['rs_course_id']),
            $day,
            $date,
            $_POST['rs_start'],
            $_POST['rs_end'],
            trim($_POST['rs_venue']),
            $globalYear
        ]);
        $_SESSION['success_msg'] = "Timetable slot added successfully!";
        header("Location: dashboard.php?section=timetables");
        exit();
    } catch (PDOException $e) {
        $_SESSION['error_msg'] = "Error adding slot: " . $e->getMessage();
        header("Location: dashboard.php?section=timetables");
        exit();
    }
}

// 2. Update Timetable Slot
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_resit_slot'])) {
    try {
        $slotId = (int)$_POST['slot_id'];
        $type = $_POST['rs_type'] ?? 'resit';
        $day = ($type === 'semester') ? ($_POST['rs_day'] ?? 'Monday') : null;
        $date = ($type === 'resit') ? ($_POST['rs_date'] ?? null) : null;
        
        $pdo->prepare("
            UPDATE resit_timetable 
            SET type = ?, course_id = ?, day_of_week = ?, exam_date = ?, start_time = ?, end_time = ?, venue = ?
            WHERE id = ?
        ")->execute([
            $type,
            trim($_POST['rs_course_id']),
            $day,
            $date,
            $_POST['rs_start'],
            $_POST['rs_end'],
            trim($_POST['rs_venue']),
            $slotId
        ]);
        $_SESSION['success_msg'] = "Timetable slot updated successfully!";
        header("Location: dashboard.php?section=timetables");
        exit();
    } catch (PDOException $e) {
        $_SESSION['error_msg'] = "Error updating slot: " . $e->getMessage();
        header("Location: dashboard.php?section=timetables");
        exit();
    }
}

// 3. Delete Timetable Slot
if (isset($_GET['delete_resit'])) {
    try {
        $pdo->prepare("DELETE FROM resit_timetable WHERE id = ?")->execute([(int)$_GET['delete_resit']]);
        $_SESSION['success_msg'] = "Timetable slot removed successfully!";
        header("Location: dashboard.php?section=timetables");
        exit();
    } catch (Exception $e) {
        $_SESSION['error_msg'] = "Error deleting slot: " . $e->getMessage();
        header("Location: dashboard.php?section=timetables");
        exit();
    }
}

// 4. Clear/Deduplicate Timetable
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['clear_all_timetable'])) {
        try {
            $pdo->exec("DELETE FROM resit_timetable");
            $_SESSION['success_msg'] = "All timetable slots cleared.";
            header("Location: dashboard.php?section=timetables");
            exit();
        } catch (Exception $e) {
            $_SESSION['error_msg'] = "Error clearing: " . $e->getMessage();
            header("Location: dashboard.php?section=timetables");
            exit();
        }
    }
    
    if (isset($_POST['deduplicate_timetable'])) {
        try {
            $deleted = $pdo->exec("
                DELETE rt FROM resit_timetable rt
                INNER JOIN (
                    SELECT MIN(id) as keep_id, type, course_id, exam_date, start_time
                    FROM resit_timetable
                    GROUP BY type, course_id, exam_date, start_time
                ) k ON rt.type = k.type AND rt.course_id = k.course_id AND rt.exam_date = k.exam_date AND rt.start_time = k.start_time
                WHERE rt.id != k.keep_id
            ");
            $_SESSION['success_msg'] = "Removed $deleted duplicate row(s) successfully!";
            header("Location: dashboard.php?section=timetables");
            exit();
        } catch (Exception $e) {
            $_SESSION['error_msg'] = "Error deduplicating: " . $e->getMessage();
            header("Location: dashboard.php?section=timetables");
            exit();
        }
    }
}

// 5. CSV Import
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['import_timetable_csv'])) {
    $file = $_FILES['timetable_csv'] ?? null;
    if ($file && $file['error'] === UPLOAD_ERR_OK) {
        try {
            $examType      = ($_POST['csv_exam_type'] ?? 'resit') === 'semester' ? 'semester' : 'resit';
            $weekStartStr  = trim($_POST['exam_week_start'] ?? '');
            $weekStart     = $weekStartStr ? new DateTime($weekStartStr) : null;
            $dayOffsets    = ['monday'=>0,'tuesday'=>1,'wednesday'=>2,'thursday'=>3,'friday'=>4,'saturday'=>5,'sunday'=>6];

            $handle = fopen($file['tmp_name'], 'r');
            $delim = ',';
            $firstLine = fgets($handle);
            if ($firstLine !== false) {
                if (substr_count($firstLine, ';') > substr_count($firstLine, ',')) $delim = ';';
            }
            rewind($handle);
            $bom = fread($handle, 3);
            if ($bom !== "\xEF\xBB\xBF") rewind($handle);

            $checkStmt  = $pdo->prepare("SELECT COUNT(*) FROM resit_timetable WHERE type=? AND course_id=? AND exam_date=? AND start_time=?");
            $insertStmt = $pdo->prepare("INSERT INTO resit_timetable (type, course_id, day_of_week, exam_date, start_time, end_time, venue, academic_year) VALUES (?,?,?,?,?,?,?,?)");
            
            $importCount = 0; $skipCount = 0; $venues = []; $headerFound = false; $lastDayName = '';

            while (($row = fgetcsv($handle, 0, $delim)) !== FALSE) {
                $row = array_map('trim', $row);
                if (empty(array_filter($row))) continue;

                if (!$headerFound) {
                    $c0 = strtolower($row[0] ?? '');
                    if (strpos($c0, 'day') !== false || strpos($c0, 'time') !== false || strpos($c0, 'date') !== false) {
                        $headerFound = true;
                        foreach ($row as $i => $cell) if ($i >= 2 && !empty($cell)) $venues[$i] = $cell;
                    }
                    continue;
                }

                if (count($row) < 2) continue;
                $dayName = strtolower($row[0] ?? '');
                if (!empty($dayName)) $lastDayName = $dayName; else $dayName = $lastDayName;
                if (empty($dayName)) continue;

                $examDate = null;
                if ($weekStart && isset($dayOffsets[$dayName])) {
                    $d = clone $weekStart; $d->modify('+' . $dayOffsets[$dayName] . ' days');
                    $examDate = $d->format('Y-m-d');
                }
                if (!$examDate) continue;

                $timeParsed = preg_split('/[\-–—]+/', $row[1] ?? '', 2);
                if (count($timeParsed) !== 2) continue;
                $start24 = date('H:i', strtotime(trim($timeParsed[0])));
                $end24   = date('H:i', strtotime(trim($timeParsed[1])));
                if (!$start24 || $start24 === '00:00') continue;

                foreach ($venues as $colIdx => $venue) {
                    $cellValue = trim($row[$colIdx] ?? '');
                    if (empty($cellValue)) continue;

                    $courseCode = '';
                    if (preg_match('/^([A-Z]{2,4}\s*\d{3,4})/i', $cellValue, $m)) {
                        $courseCode = strtoupper(preg_replace('/\s+/', ' ', trim($m[1])));
                    } else $courseCode = substr($cellValue, 0, 20);

                    $checkStmt->execute([$examType, $courseCode, $examDate, $start24]);
                    if ($checkStmt->fetchColumn() > 0) { $skipCount++; continue; }

                    $insertStmt->execute([$examType, $courseCode, ucfirst($dayName), $examDate, $start24, $end24, $venue, $globalYear]);
                    $importCount++;
                }
            }
            fclose($handle);
            $_SESSION['success_msg'] = "Successfully imported $importCount slot(s)! " . ($skipCount > 0 ? "($skipCount duplicates skipped)" : "");
            header("Location: dashboard.php?section=timetables");
            exit();
        } catch (Exception $e) {
            $_SESSION['error_msg'] = "Import error: " . $e->getMessage();
            header("Location: dashboard.php?section=timetables");
            exit();
        }
    }
}

// 6. Update Timetable Files/URLs
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_timetable_files'])) {
    try {
        $settingsStmt = $pdo->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
        
        $urls = [
            'timetable_semester_url' => trim($_POST['timetable_semester_url'] ?? ''),
            'timetable_resit_url'    => trim($_POST['timetable_resit_url'] ?? '')
        ];

        $uploadDir = '../uploads/timetables/';
        if (!is_dir($uploadDir)) mkdir($uploadDir, 0777, true);

        if (isset($_FILES['timetable_semester_file']) && $_FILES['timetable_semester_file']['error'] === UPLOAD_ERR_OK) {
            $ext = pathinfo($_FILES['timetable_semester_file']['name'], PATHINFO_EXTENSION);
            $fileName = 'semester_timetable_' . time() . '.' . $ext;
            if (move_uploaded_file($_FILES['timetable_semester_file']['tmp_name'], $uploadDir . $fileName)) {
                $urls['timetable_semester_url'] = 'uploads/timetables/' . $fileName;
            }
        }
        if (isset($_FILES['timetable_resit_file']) && $_FILES['timetable_resit_file']['error'] === UPLOAD_ERR_OK) {
            $ext = pathinfo($_FILES['timetable_resit_file']['name'], PATHINFO_EXTENSION);
            $fileName = 'resit_timetable_' . time() . '.' . $ext;
            if (move_uploaded_file($_FILES['timetable_resit_file']['tmp_name'], $uploadDir . $fileName)) {
                $urls['timetable_resit_url'] = 'uploads/timetables/' . $fileName;
            }
        }

        foreach ($urls as $key => $val) {
            if ($val !== '') $settingsStmt->execute([$key, $val]);
        }

        $_SESSION['success_msg'] = "Timetable files/URLs updated!";
        header("Location: dashboard.php?section=timetables");
        exit();
    } catch (Exception $e) {
        $_SESSION['error_msg'] = "Error updating files: " . $e->getMessage();
        header("Location: dashboard.php?section=timetables");
        exit();
    }
}

// Load global academic settings (set by admin)
$globalSem  = 'First';
$globalYear = '2025/2026';
try {
    $sysRows = $pdo->query("SELECT setting_key, setting_value FROM system_settings")->fetchAll(PDO::FETCH_KEY_PAIR);
    $globalSem  = $sysRows['current_semester'] ?? 'First';
    $globalYear = $sysRows['academic_year'] ?? '2025/2026';
} catch (Exception $e) { /* ignore */ }
$globalSemInt = ($globalSem === 'Second') ? 2 : 1;

// Determine variables for course filtering by EA
$filterYear = $_GET['year'] ?? $globalYear;
$filterSem  = $_GET['sem'] ?? $globalSem;
// Normalize semester to integer string '1' or '2'
$filterSem  = (strpos(strtolower($filterSem), 'second') !== false || $filterSem == '2') ? '2' : '1';
$filterSemInt = (int)$filterSem;

// Fetch distinct years available for results
$yStmt = $pdo->query("SELECT DISTINCT academic_year FROM class_sections ORDER BY academic_year DESC");
$years = $yStmt->fetchAll(PDO::FETCH_COLUMN);
if (!in_array($globalYear, $years)) $years[] = $globalYear;
rsort($years);

// ─── AJAX Actions ───────────────────────────────────────────────────────────
if (isset($_GET['action']) && $_GET['action'] === 'get_available_courses') {
    header('Content-Type: application/json');
    $programId = $_GET['program_id'];
    $level = $_GET['level'];
    
    // Fetch courses for this program and level that have active sections
    $stmt = $pdo->prepare("
        SELECT cs.section_id, c.course_code, c.course_name
        FROM class_sections cs
        JOIN courses c ON cs.course_id = c.course_id
        JOIN course_programs cp ON c.course_id = cp.course_id
        WHERE cp.program_id = ? 
        AND (c.course_level / 100) = ?
        AND cs.academic_year = ? 
        AND (cs.semester = ? OR cs.semester = ?)
        ORDER BY c.course_code ASC
    ");
    $stmt->execute([$programId, $level, $filterYear, $filterSemInt, $filterSem]);
    echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
    exit;
}

// ─── Handle Batch Score Submission ──────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['batch_save_results'])) {
    $results = $_POST['results'] ?? [];
    $sectionId = $_POST['section_id'] ?? null;
    $hasPractical = isset($_POST['has_practical_toggle']) ? 1 : 0;
    
    try {
        $pdo->beginTransaction();

        // Standardized: has_practical is always 0
        $pdo->prepare("
            UPDATE courses c
            JOIN class_sections cs ON c.course_id = cs.course_id
            SET c.has_practical = 0
            WHERE cs.section_id = ?
        ")->execute([$sectionId]);
        
        // Fetch course credits for this section
        $stmtCourse = $pdo->prepare("
            SELECT c.credits 
            FROM class_sections cs 
            JOIN courses c ON cs.course_id = c.course_id 
            WHERE cs.section_id = ?
        ");
        $stmtCourse->execute([$sectionId]);
        $courseCredits = (int)($stmtCourse->fetchColumn() ?: 0);

        $stmtUpdate = $pdo->prepare("
            INSERT INTO enrollments (enrollment_id, student_id, section_id, attendance_score, ca_score, practicals_score, exam_score, total_score, grade, grade_points, credits_earned, enrollment_status)
            VALUES (UUID(), ?, ?, ?, ?, 0, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE 
                attendance_score = VALUES(attendance_score),
                ca_score         = VALUES(ca_score),
                practicals_score = 0,
                exam_score       = VALUES(exam_score),
                total_score      = VALUES(total_score),
                grade            = VALUES(grade),
                grade_points     = VALUES(grade_points),
                credits_earned   = VALUES(credits_earned),
                enrollment_status = VALUES(enrollment_status)
        ");

        $stmtFetch = $pdo->prepare("SELECT attendance_score, ca_score FROM enrollments WHERE student_id = ? AND section_id = ?");

        $creditsCache = [];
        foreach ($results as $studentId => $scores) {
            $currentSectionId = $scores['section_id'] ?? $sectionId; 
            
            if (!isset($creditsCache[$currentSectionId])) {
                $stmtCInfo = $pdo->prepare("
                    SELECT c.credits 
                    FROM class_sections cs 
                    JOIN courses c ON cs.course_id = c.course_id 
                    WHERE cs.section_id = ?
                ");
                $stmtCInfo->execute([$currentSectionId]);
                $creditsCache[$currentSectionId] = (int)($stmtCInfo->fetchColumn() ?: 0);
            }
            $itemCredits = $creditsCache[$currentSectionId];

            $att_val   = ($scores['attendance_score'] !== '') ? (float)$scores['attendance_score'] : 0;
            $ca_val    = ($scores['ca_score'] !== '') ? (float)$scores['ca_score'] : 0;
            $exam_val  = ($scores['exam_score'] !== '') ? (float)$scores['exam_score'] : null;

            $is_complete = ($exam_val !== null && $scores['exam_score'] !== '');
            $status = $is_complete ? 'completed' : 'pending';
            
            // Standardized 10+30+60
            $total = (float)$att_val + (float)$ca_val + (float)($exam_val ?? 0);

            // Only map grade if marks are complete or significant
            if ($is_complete) {
                // Grade mapping (CATUC Standard)
                $grade = 'F';
                $gp = 0.0;
                if ($total >= 80)      { $grade = 'A';  $gp = 4.0; }
                elseif ($total >= 70)  { $grade = 'B+'; $gp = 3.5; }
                elseif ($total >= 60)  { $grade = 'B';  $gp = 3.0; }
                elseif ($total >= 55)  { $grade = 'C+'; $gp = 2.5; }
                elseif ($total >= 50)  { $grade = 'C';  $gp = 2.0; }
                elseif ($total >= 45)  { $grade = 'D';  $gp = 1.0; }
                elseif ($total >= 35)  { $grade = 'E';  $gp = 0.5; }

                $earned = ($gp >= 1.0) ? $itemCredits : 0;
            } else {
                $grade = null;
                $gp = null;
                $earned = 0;
            }

            $stmtUpdate->execute([$studentId, $currentSectionId, $att_val, $ca_val, $exam_val, $total, $grade, $gp, $earned, $status]);
        }

        $pdo->commit();
        $success_msg = '<div class="alert success" style="display:block">All results saved successfully!</div>';
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error_msg = '<div class="alert error" style="display:block">Error: ' . $e->getMessage() . '</div>';
    }
}

// ─── Handle Course Reassignment ──────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['reassign_student_course'])) {
    $enrollmentId = $_POST['enrollment_id'];
    $targetSectionId = $_POST['target_section_id'];
    
    try {
        // Check if student is already in the target section
        $stmtCheck = $pdo->prepare("
            SELECT COUNT(*) 
            FROM enrollments e1
            JOIN enrollments e2 ON e1.student_id = e2.student_id
            WHERE e1.enrollment_id = ? AND e2.section_id = ?
        ");
        $stmtCheck->execute([$enrollmentId, $targetSectionId]);
        if ($stmtCheck->fetchColumn() > 0) {
            $error_msg = '<div class="alert error" style="display:block">Student is already enrolled in that section.</div>';
        } else {
            $stmtUpdate = $pdo->prepare("UPDATE enrollments SET section_id = ? WHERE enrollment_id = ?");
            $stmtUpdate->execute([$targetSectionId, $enrollmentId]);
            $success_msg = '<div class="alert success" style="display:block">Student course reassigned successfully!</div>';
        }
    } catch (PDOException $e) {
        $error_msg = '<div class="alert error" style="display:block">Error reassigning course: ' . $e->getMessage() . '</div>';
    }
}

// ─── Stats (Filtered by Session/Semester) ──────────────────────────────────
try {
    $totalSections = $pdo->prepare("
        SELECT COUNT(*) FROM class_sections cs
        JOIN courses c ON cs.course_id = c.course_id
        WHERE cs.academic_year = ? AND (cs.semester = ? OR cs.semester = ?)
          AND UPPER(c.course_code) NOT LIKE 'AN%'
          AND UPPER(c.course_code) NOT LIKE 'PH%'
    ");
    $totalSections->execute([$filterYear, $filterSemInt, $filterSem]);
    $totalSections = $totalSections->fetchColumn();

    // Total Students across all sections (actual enrollments)
    $totalEnrollmentsStmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM enrollments e
        JOIN class_sections cs ON e.section_id = cs.section_id
        JOIN courses c ON cs.course_id = c.course_id
        WHERE cs.academic_year = ? AND (cs.semester = ? OR cs.semester = ?)
          AND e.enrollment_status IN ('enrolled', 'pending', 'completed')
          AND UPPER(c.course_code) NOT LIKE 'AN%'
          AND UPPER(c.course_code) NOT LIKE 'PH%'
    ");
    $totalEnrollmentsStmt->execute([$filterYear, $filterSemInt, $filterSem]);
    $totalEnrollments = $totalEnrollmentsStmt->fetchColumn();

    $completedResults = $pdo->prepare("
        SELECT COUNT(*) FROM enrollments e
        JOIN class_sections cs ON e.section_id = cs.section_id
        JOIN courses c ON cs.course_id = c.course_id
        WHERE cs.academic_year = ? AND (cs.semester = ? OR cs.semester = ?)
        AND e.enrollment_status = 'completed'
          AND UPPER(c.course_code) NOT LIKE 'AN%'
          AND UPPER(c.course_code) NOT LIKE 'PH%'
    ");
    $completedResults->execute([$filterYear, $filterSemInt, $filterSem]);
    $completedResults = $completedResults->fetchColumn();

    $pendingResults = max(0, $totalEnrollments - $completedResults);

    // Fetch announcements for EA
    $stmtAnn = $pdo->prepare("
        SELECT a.* FROM announcements a
        JOIN announcement_roles ar ON a.announcement_id = ar.announcement_id
        WHERE ar.role = 'ea' OR ar.role = 'staff'
        ORDER BY a.created_at DESC LIMIT 5
    ");
    $stmtAnn->execute();
    $announcements = $stmtAnn->fetchAll();

} catch (PDOException $e) {
    $totalSections = $totalEnrollments = $pendingResults = $completedResults = 0;
    $announcements = [];
}

$selectedSectionId = $_GET['section_id'] ?? null;
$selectedCourseCode = $_GET['course_code'] ?? null;

// Birthday feature
require_once '../includes/birthday_helper.php';
$eaUserId = $user['user_id'] ?? $_SESSION['user_id'];
$todaysBirthdays = getTodaysBirthdays($pdo, $eaUserId);
$myBirthday = isBirthdayToday($pdo, $eaUserId);
$myBirthdayWishes = $myBirthday ? getBirthdayWishes($pdo, $eaUserId) : [];
$myBirthdayWishCount = count($myBirthdayWishes);
$hasAlreadyWishedMap = [];
foreach ($todaysBirthdays as $bp) {
    $hasAlreadyWishedMap[$bp['user_id']] = hasAlreadyWished($pdo, $eaUserId, $bp['user_id']);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>E.A. Dashboard – CATUC University</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="../assets/css/ea-dashboard.css?v=<?= time() ?>">
    <link rel="stylesheet" href="../assets/css/birthday.css?v=<?= time() ?>">

</head>


<body>
<div class="sidebar-overlay" id="sidebarOverlay"></div>



<!-- ===== SIDEBAR ===== -->
<aside class="sidebar">
    <div class="sidebar-header">
        <div class="user-avatar-lg">
            <?= strtoupper(substr($user['first_name'] ?? 'E', 0, 1) . substr($user['last_name'] ?? 'A', 0, 1)) ?>
        </div>
        <div class="sidebar-user-name">
            <?= htmlspecialchars(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? '')) ?>
        </div>
        <div class="sidebar-user-role">Examinations Authority</div>
    </div>

    <nav class="sidebar-nav">
        <a href="dashboard.php?section=dashboard.php" class="nav-link <?= $section === 'dashboard.php' ? 'active' : '' ?>">
            <i class="fas fa-columns"></i> Dashboard
        </a>
        <a href="dashboard.php?section=results" class="nav-link <?= $section === 'results' ? 'active' : '' ?>">
            <i class="fas fa-file-signature"></i> Exam Results
        </a>
        <a href="dashboard.php?section=timetables" class="nav-link <?= $section === 'timetables' ? 'active' : '' ?>">
            <i class="fas fa-calendar-alt"></i> University Timetable
        </a>
        <a href="dashboard.php?section=courses" class="nav-link <?= $section === 'courses' ? 'active' : '' ?>">
            <i class="fas fa-book"></i> Courses
        </a>
        <a href="dashboard.php?section=profile" class="nav-link <?= $section === 'profile' ? 'active' : '' ?>">
            <i class="fas fa-user-circle"></i> My Profile
        </a>
        <?php if (!empty($todaysBirthdays)): ?>
        <a href="javascript:void(0)" class="nav-link birthday-active" onclick="document.querySelector('.birthday-overlay')?.classList.add('active');" style="color: #ec4899;">
            <i class="fas fa-birthday-cake"></i> Birthdays
            <span class="birthday-sidebar-badge" style="margin-left: auto;"><?php echo count($todaysBirthdays); ?></span>
        </a>
        <?php endif; ?>
    </nav>
</aside>

<!-- ===== MAIN CONTENT ===== -->
<div class="main-content">

    <!-- Topbar -->
    <header class="topbar">
        <link rel="stylesheet" href="../assets/css/search.css">
        <div class="topbar-left">
            <button class="top-bar-toggle" id="sidebarToggle">

                <i class="fas fa-bars"></i>
            </button>

            <img src="../assets/images/CATUC_LOGO.webp" alt="CATUC Logo" style="height: 30px; margin-right: 10px; vertical-align: middle;">
            <h1 class="topbar-title">Examinations Portal</h1>
        </div>


        <div class="topbar-right">
            <a href="../logout.php" class="btn-logout">
                <i class="fas fa-sign-out-alt"></i> Logout
            </a>
        </div>
    </header>

    <!-- Page Content -->
    <main class="page-content">

        <?php if ($success_msg): ?>
            <div class="alert alert-success" style="display:block; margin-bottom:20px;">
                <i class="fas fa-check-circle"></i> <?= $success_msg ?>
            </div>
        <?php endif; ?>
        <?php if ($error_msg): ?>
            <div class="alert alert-error" style="display:block; margin-bottom:20px;">
                <i class="fas fa-exclamation-triangle"></i> <?= $error_msg ?>
            </div>
        <?php endif; ?>

        <!-- ══════════════════ DASHBOARD SECTION ══════════════════ -->
        <?php if ($section === 'dashboard.php'): ?>

            <div class="welcome-card">
                <div class="welcome-header">
                    <h2 class="welcome-title">
                        <i class="fas fa-user-graduate"></i>
                        Welcome, <?= htmlspecialchars($user['first_name'] ?? 'Officer') ?>!
                    </h2>
                    <p class="welcome-subtitle">Manage university examinations and track result processing status.</p>
                </div>

                <div class="welcome-stats">
                    <div class="stat-box">
                        <div class="stat-box-value"><?= $totalSections ?></div>
                        <div class="stat-box-label">Total Sections</div>
                    </div>
                    <div class="stat-box">
                        <div class="stat-box-value"><?= $totalEnrollments ?></div>
                        <div class="stat-box-label">Total Enrollments</div>
                    </div>
                    <div class="stat-box">
                        <div class="stat-box-value" style="color: #fca5a5;"><?= $pendingResults ?></div>
                        <div class="stat-box-label">Pending Scores</div>
                    </div>
                    <div class="stat-box">
                        <div class="stat-box-value" style="color: #6ee7b7;"><?= $completedResults ?></div>
                        <div class="stat-box-label">Completed</div>
                    </div>
                </div>
            </div>

            <div class="dashboard-grid">
                <!-- Main Activity Column -->
                <div class="dashboard-main">
                    <section class="content-card">
                        <div class="section-header">
            <h3 class="section-title"><i class="fas fa-clock"></i> Recent Pending Results</h3>
            <div class="search-box">
                <input type="text" class="tab-search" placeholder="Search by code or name..." style="padding: 8px 12px; border: 1px solid #e2e8f0; border-radius: 8px; width: 220px;">
            </div>
            <a href="dashboard.php?section=results" class="btn btn-outline btn-sm">View All</a>
        </div>
                        <div class="table-wrapper">
                            <table class="ea-table">
                                <thead>
                                    <tr>
                                        <th>Course</th>
                                        <th>Lecturer</th>
                                        <th>Pending</th>
                                        <th>Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php
                                    try {
                                        $stmt = $pdo->prepare("
                                            SELECT cs.section_id, c.course_code, c.course_name,
                                                   CONCAT(u.first_name, ' ', u.last_name) AS lecturer,
                                                   (SELECT COUNT(*) FROM enrollments e
                                                    WHERE e.section_id = cs.section_id
                                                       AND e.enrollment_status IN ('enrolled', 'pending')) AS pending_count
                                            FROM class_sections cs
                                            JOIN courses c ON cs.course_id = c.course_id
                                            LEFT JOIN users u ON cs.faculty_id = u.user_id
                                            WHERE cs.academic_year = ? AND (cs.semester = ? OR cs.semester = ?)
                                              AND UPPER(c.course_code) NOT LIKE 'AN%'
                                              AND UPPER(c.course_code) NOT LIKE 'PH%'
                                            HAVING pending_count > 0
                                            ORDER BY pending_count DESC
                                            LIMIT 5
                                        ");
                                        $stmt->execute([$filterYear, $filterSemInt, $filterSem]);
                                        $sectionRows = $stmt->fetchAll();
                                        if ($sectionRows) {
                                            foreach ($sectionRows as $sr) {
                                                echo '<tr>';
                                                echo '<td><strong>' . htmlspecialchars($sr['course_code']) . '</strong><br><small class="text-muted">' . htmlspecialchars($sr['course_name']) . '</small></td>';
                                                echo '<td>' . htmlspecialchars($sr['lecturer']) . '</td>';
                                                echo '<td><span class="status-pending">' . $sr['pending_count'] . ' pending</span></td>';
                                                echo '<td><a href="dashboard.php?section=results&section_id=' . $sr['section_id'] . '" class="btn btn-outline btn-sm"><i class="fas fa-edit"></i></a></td>';
                                                echo '</tr>';
                                            }
                                        } else {
                                            echo '<tr><td colspan="4" style="text-align:center; padding: 40px; color: var(--text-muted);"><i class="fas fa-check-circle" style="font-size: 2rem; display:block; margin-bottom:10px;"></i> All clear!</td></tr>';
                                        }
                                    } catch (PDOException $e) {
                                        echo '<tr><td colspan="4">Error loading sections.</td></tr>';
                                    }
                                    ?>
                                </tbody>
                            </table>
                        </div>
                    </section>
                </div>

                <!-- Sidebar Activity Column -->
                <div class="dashboard-side">
                    <section class="content-card">
                        <div class="card-header">
                            <h3 class="card-title"><i class="fas fa-bullhorn"></i> Announcements</h3>
                        </div>
                        <div class="announcement-list">
                            <?php if ($announcements): ?>
                                <?php foreach ($announcements as $ann): ?>
                                    <div class="announcement-item">
                                        <div class="announcement-item-title"><?= htmlspecialchars($ann['title']) ?></div>
                                        <div class="announcement-item-content"><?= nl2br(htmlspecialchars(substr($ann['content'], 0, 100))) ?>...</div>
                                        <small class="text-muted"><?= date('M j, Y', strtotime($ann['created_at'])) ?></small>
                                    </div>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <p class="text-muted" style="text-align:center; padding: 20px;">No new announcements.</p>
                            <?php endif; ?>
                        </div>
                    </section>
                </div>
            </div>

            <!-- My Birthday Banner -->
            <?php if ($myBirthday): ?>
            <div class="birthday-my-banner" onclick="toggleWishesViewer()" style="margin-top: 24px;">
                <div class="bmb-left">
                    <div class="bmb-cake">🎂</div>
                    <div class="bmb-text">
                        <h3>Happy Birthday, <?php echo htmlspecialchars($user['first_name'] ?? 'Officer'); ?>! 🎉</h3>
                        <p>Click here to see your birthday wishes</p>
                    </div>
                </div>
                <div class="bmb-count">
                    <?php echo $myBirthdayWishCount; ?>
                    <small><?php echo $myBirthdayWishCount === 1 ? 'Wish' : 'Wishes'; ?></small>
                </div>
            </div>
            <?php endif; ?>

            <!-- Today's Birthdays Section -->
            <?php if (!empty($todaysBirthdays)): ?>
            <div class="birthday-section" style="margin-top: 24px;">
                <div class="section-divider">
                    <span class="divider-title"><i class="fas fa-birthday-cake"></i> Today's Birthdays</span>
                    <span class="divider-line"></span>
                </div>
                <div class="birthday-cards-grid">
                    <?php foreach ($todaysBirthdays as $bp): ?>
                    <div class="birthday-dash-card">
                        <div class="bdc-avatar">
                            <?php if (!empty($bp['profile_image_url'])): ?>
                                <img src="<?php echo htmlspecialchars($bp['profile_image_url']); ?>" alt="">
                            <?php else: ?>
                                <?php echo strtoupper(substr($bp['first_name'], 0, 1)); ?>
                            <?php endif; ?>
                        </div>
                        <div class="bdc-info">
                            <div class="bdc-name"><?php echo htmlspecialchars($bp['first_name'] . ' ' . $bp['last_name']); ?></div>
                            <div class="bdc-role"><?php echo ucfirst(htmlspecialchars($bp['role'])); ?></div>
                        </div>
                        <div class="bdc-actions">
                            <?php if (!empty($hasAlreadyWishedMap[$bp['user_id']])): ?>
                            <button class="bdc-wish-btn" disabled data-user-id="<?php echo $bp['user_id']; ?>"><i class="fas fa-check"></i> Wished</button>
                            <?php else: ?>
                            <button class="bdc-wish-btn" data-user-id="<?php echo $bp['user_id']; ?>" onclick="openWishModalFromCard('<?php echo $bp['user_id']; ?>', '<?php echo htmlspecialchars($bp['first_name'] . ' ' . $bp['last_name'], ENT_QUOTES); ?>')"><i class="fas fa-gift"></i> Wish</button>
                            <?php endif; ?>
                            <button class="bdc-share-btn" onclick="shareCardDirect('<?php echo $bp['user_id']; ?>', '<?php echo htmlspecialchars($bp['first_name'] . ' ' . $bp['last_name'], ENT_QUOTES); ?>')"><i class="fab fa-whatsapp"></i></button>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>

            <!-- My Birthday Wishes Viewer -->
            <?php if ($myBirthday && $myBirthdayWishCount > 0): ?>
            <div id="birthdayWishesViewer" class="birthday-wishes-viewer" style="display:none; margin-top: 24px;">
                <div class="section-divider">
                    <span class="divider-title"><i class="fas fa-heart"></i> Your Birthday Wishes</span>
                    <span class="divider-line"></span>
                </div>
                <?php foreach ($myBirthdayWishes as $wish): ?>
                <div class="wish-item">
                    <div class="wish-header">
                        <div class="wish-avatar <?php echo $wish['is_anonymous'] ? 'anon' : ''; ?>">
                            <?php echo $wish['is_anonymous'] ? '?' : strtoupper(substr($wish['display_name'], 0, 1)); ?>
                        </div>
                        <div class="wish-sender <?php echo $wish['is_anonymous'] ? 'anon' : ''; ?>">
                            <?php echo htmlspecialchars($wish['display_name']); ?>
                        </div>
                        <div class="wish-time"><?php echo date('g:i A', strtotime($wish['created_at'])); ?></div>
                    </div>
                    <div class="wish-message"><?php echo htmlspecialchars($wish['message']); ?></div>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>

        <!-- ══════════════════ RESULTS SECTION ══════════════════ -->
        <?php elseif ($section === 'results'): ?>

            <?php if (!$selectedSectionId && !$selectedCourseCode): ?>
                <div class="card-header" style="padding:0; border:none; margin-bottom:32px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:15px;">
                    <h2 class="card-title" style="font-size:1.8rem; margin:0;"><i class="fas fa-folder-open"></i> Select Course Section</h2>
                    
                    <form method="GET" action="dashboard.php" class="results-filter-form" style="display:flex; gap:15px; align-items:center; flex-wrap:wrap;">
                        <input type="hidden" name="section" value="results">
                        
                        <div class="filter-group" style="display:flex; align-items:center; gap:5px;">
                            <label style="margin:0; font-weight:600;">Session:</label>
                            <select name="year" onchange="this.form.submit()" style="padding: 5px 10px; border-radius: 6px; border: 1px solid #cbd5e0; background: white; font-size: 0.9rem; color: var(--primary);">
                                <?php 
                                foreach ($years as $y) {
                                    $sel = ($filterYear === $y) ? 'selected' : '';
                                    echo "<option value=\"$y\" $sel>" . htmlspecialchars($y) . "</option>";
                                }
                                ?>
                            </select>
                        </div>

                        <div class="filter-group" style="display:flex; align-items:center; gap:5px;">
                            <select name="sem" onchange="this.form.submit()" style="padding: 5px 10px; border-radius: 6px; border: 1px solid #cbd5e0; background: white; font-size: 0.9rem; color: var(--primary);">
                                <?php 
                                $semMap = ['1' => 'First', '2' => 'Second'];
                                foreach ($semMap as $val => $label) {
                                    $sel = ($filterSem == $val) ? 'selected' : '';
                                    echo "<option value=\"$val\" $sel>$label Semester</option>";
                                }
                                ?>
                            </select>
                        </div>


                        <div class="filter-group" style="display:flex; align-items:center; gap:5px;">
                            <label style="margin:0; font-weight:600;">Level:</label>
                            <select name="level" onchange="this.form.submit()" style="padding: 5px 10px; border-radius: 6px; border: 1px solid #cbd5e0; background: white; font-size: 0.9rem; color: var(--primary);">
                                <option value="">All Levels</option>
                                <?php 
                                foreach ([1, 2, 3, 4] as $l) {
                                    $sel = (($_GET['level'] ?? '') == $l) ? 'selected' : '';
                                    echo "<option value=\"$l\" $sel>Level " . ($l) . "</option>";
                                }
                                ?>
                            </select>
                        </div>
                    </form>

                    <div class="search-box">
                        <input type="text" id="courseSearch" placeholder="Search by code or name..." style="padding: 10px 15px; border: 1px solid #e2e8f0; border-radius: 8px; width: 200px; font-size: 0.95rem;">
                    </div>
                </div>
                <div class="courses-grid" id="coursesGrid" style="display: grid; grid-template-columns: repeat(auto-fill, minmax(300px, 1fr)); gap: 20px;">
                    <?php
                    try {
                        $params = [$filterYear, $filterSemInt, $filterSem];
                        $whereSql = "WHERE cs.academic_year = ? AND (cs.semester = ? OR cs.semester = ?)
                            AND UPPER(c.course_code) NOT LIKE 'AN%'
                            AND UPPER(c.course_code) NOT LIKE 'PH%'";
                        
                        if (!empty($_GET['dept'])) {
                            $whereSql .= " AND c.department_id = ?";
                            $params[] = $_GET['dept'];
                        }
                        if (!empty($_GET['level'])) {
                            $whereSql .= " AND (c.course_level / 100) = ?";
                            $params[] = (int)$_GET['level'];
                        }

                        $stmt = $pdo->prepare("
                            SELECT 
                                GROUP_CONCAT(cs.section_id) as section_ids,
                                GROUP_CONCAT(cs.section_code) as section_codes,
                                c.course_code, 
                                c.course_name, 
                                c.has_practical,
                                cs.semester, 
                                cs.academic_year,
                                GROUP_CONCAT(DISTINCT CONCAT(u.first_name, ' ', u.last_name)) AS lecturers,
                                COALESCE(e_stats.total_students, 0) as total_students,
                                COALESCE(e_stats.completed_count, 0) as completed_count
                            FROM class_sections cs
                            JOIN courses c ON cs.course_id = c.course_id
                            LEFT JOIN departments d ON c.department_id = d.department_id
                            LEFT JOIN users u ON cs.faculty_id = u.user_id
                            LEFT JOIN (
                                SELECT 
                                    cs3.course_id, cs3.academic_year, cs3.semester,
                                    COUNT(DISTINCT CASE WHEN e2.enrollment_status IN ('enrolled', 'pending', 'completed') THEN e2.student_id END) as total_students,
                                    COUNT(DISTINCT CASE WHEN e2.enrollment_status = 'completed' THEN e2.student_id END) as completed_count
                                FROM enrollments e2
                                JOIN class_sections cs3 ON e2.section_id = cs3.section_id
                                GROUP BY cs3.course_id, cs3.academic_year, cs3.semester
                            ) e_stats ON c.course_id = e_stats.course_id 
                                      AND cs.academic_year = e_stats.academic_year 
                                      AND cs.semester = e_stats.semester
                            $whereSql
                            GROUP BY c.course_code, cs.semester, cs.academic_year
                            ORDER BY c.course_level, c.course_code
                        ");
                        $stmt->execute($params);

                        $resultCourses = $stmt->fetchAll();
                        $withStudents = array_filter($resultCourses, static fn($course) => (int)$course['total_students'] > 0);
                        $withoutStudents = array_filter($resultCourses, static fn($course) => (int)$course['total_students'] === 0);

                        foreach ([['Registered Courses', $withStudents], ['Courses Without Registered Students', $withoutStudents]] as [$groupLabel, $groupCourses]) {
                            if (!$groupCourses) continue;
                            echo '<div style="grid-column:1/-1; font-size:1rem; font-weight:800; color:var(--primary); padding:8px 2px 0;">'
                                . htmlspecialchars($groupLabel) . ' <span style="font-size:0.8rem; color:var(--text-muted);">(' . count($groupCourses) . ')</span></div>';
                            foreach ($groupCourses as $s) {
                            $total = (int)$s['total_students'];
                            $completed = (int)$s['completed_count'];
                            $pending_count = max(0, $total - $completed);
                            $statusLabel = '';
                            if ($total === 0) {
                                $statusLabel = '<span style="color:#718096; font-size:0.75rem;">No Enrollments</span>';
                            } elseif ($pending_count > 0) {
                                $statusLabel = '<span class="status-pending" style="font-size:0.75rem;">' . $pending_count . ' Pending</span>';
                            } else {
                                $statusLabel = '<span style="color:var(--green); font-size:0.75rem;"><i class="fas fa-check"></i> Complete</span>';
                            }

                            $lecturers = array_unique(explode(',', $s['lecturers'] ?: 'No lecturer assigned'));
                            $lecturerDisp = htmlspecialchars(implode(', ', $lecturers));

                            $courseLink = "dashboard.php?section=results&course_code=" . urlencode($s['course_code']) . "&year=" . urlencode($s['academic_year']) . "&sem=" . urlencode($s['semester']);

                            echo '<a href="' . $courseLink . '" class="content-card course-card" data-search="' . strtolower(htmlspecialchars($s['course_code'] . ' ' . $s['course_name'])) . '" style="transition:transform 0.2s; display:flex; flex-direction:column; border-top: 4px solid var(--accent); text-decoration:none; color:inherit;">';
                            echo '<div style="font-size:1.2rem; font-weight:800; color:var(--accent); margin-bottom:8px;">' . htmlspecialchars($s['course_code']) . '</div>';
                            echo '<div style="font-weight:600; margin-bottom:15px; min-height: 2.5em; overflow: hidden; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical;">' . htmlspecialchars($s['course_name']) . '</div>';
                            
                            echo '<div style="margin-top:auto;">';
                            echo '<div style="font-size:0.8rem; color:#475569; display:flex; align-items:center; gap:6px; margin-bottom:12px;"><i class="fas fa-chalkboard-teacher"></i> ' . $lecturerDisp . '</div>';
                            echo '<div style="display:flex; justify-content:space-between; align-items:center; background:#f8fafc; padding:10px; border-radius:10px; border:1px solid #e2e8f0;">';
                            echo '<small class="text-muted">' . $total . ' Students</small>';
                            echo $total > 0 ? $statusLabel : '<span style="color:#718096; font-size:0.75rem;">No Enrollments</span>';
                            echo '</div></div></a>';
                            }
                        }
                    } catch (PDOException $e) {
                        echo '<p>Error: ' . $e->getMessage() . '</p>';
                    }
                    ?>
                </div>

                <script>
                // Live search filtering for course cards
                document.getElementById('courseSearch')?.addEventListener('input', function(e) {
                    const term = e.target.value.toLowerCase();
                    const cards = document.querySelectorAll('.course-card');
                    cards.forEach(card => {
                        const searchData = card.getAttribute('data-search');
                        if (searchData.includes(term)) {
                            card.style.display = 'block';
                        } else {
                            card.style.display = 'none';
                        }
                    });
                });
                </script>

            <?php else: ?>
                <a href="dashboard.php?section=results" class="btn btn-outline" style="margin-bottom:24px;">
                    <i class="fas fa-arrow-left"></i> Back to Courses
                </a>

                <?php
                if ($selectedSectionId) {
                    $secInfo = $pdo->prepare("
                        SELECT cs.*, c.course_code, c.course_name, c.has_practical, CONCAT(u.first_name, ' ', u.last_name) AS lecturer
                        FROM class_sections cs
                        JOIN courses c ON cs.course_id = c.course_id
                        JOIN users u ON cs.faculty_id = u.user_id
                        WHERE cs.section_id = ?
                    ");
                    $secInfo->execute([$selectedSectionId]);
                    $sectionInfo = $secInfo->fetch();
                } else {
                    $secInfo = $pdo->prepare("
                        SELECT c.course_code, c.course_name, 
                               cs.academic_year, cs.semester,
                               GROUP_CONCAT(DISTINCT CONCAT(u.first_name, ' ', u.last_name)) AS lecturer
                        FROM courses c
                        JOIN class_sections cs ON c.course_id = cs.course_id
                        LEFT JOIN users u ON cs.faculty_id = u.user_id
                        WHERE c.course_code = ? AND cs.academic_year = ? AND (cs.semester = ? OR cs.semester = ?)
                        GROUP BY c.course_code
                    ");
                    $secInfo->execute([$selectedCourseCode, $filterYear, $filterSemInt, $filterSem]);
                    $sectionInfo = $secInfo->fetch();
                }
                ?>

                <section class="content-card">
                    <div class="card-header" style="flex-direction: column; align-items: flex-start; gap: 15px;">
                        <div style="display: flex; justify-content: space-between; align-items: center; width: 100%;">
                            <div class="section-header" style="border:none; padding:0; margin:0;">
                                <h3 class="section-title"><i class="fas fa-edit"></i> Manage Results: <?= htmlspecialchars($sectionInfo['course_code'] ?? 'Unknown Course') ?></h3>
                            </div>
                            <div class="search-box">
                                <input type="text" id="resultSearch" placeholder="Search students..." style="padding: 8px 12px; border: 1px solid #e2e8f0; border-radius: 8px; width: 250px;">
                            </div>
                        </div>
                        
                        <div class="text-muted" style="font-size:0.9rem;">
                            <?php 
                            $eaAy = $sectionInfo['academic_year'] ?? $filterYear; 
                            $rawEaSem = $sectionInfo['semester'] ?? $filterSem;
                            $dispEaSem = (strpos(strtolower($rawEaSem), 'semester') !== false) ? $rawEaSem : $rawEaSem . ' Semester';
                            ?>
                            Lecturer(s): <?= htmlspecialchars($sectionInfo['lecturer'] ?? 'None assigned') ?> | <?= htmlspecialchars($dispEaSem) ?> &mdash; Session <?= htmlspecialchars($eaAy) ?>
                        </div>
                    </div>

                    <?= $success_msg ?>
                    <?= $error_msg ?>

                    <form method="POST" id="resultsForm">
                        <?php if ($selectedSectionId): ?>
                            <input type="hidden" name="section_id" value="<?= $selectedSectionId ?>">
                        <?php endif; ?>
                        
                        <div class="table-wrapper">
                            <table class="ea-table no-practicals" id="gradingTable">
                                <thead>
                                    <tr>
                                        <th>#</th>
                                        <th>Student Name</th>
                                        <th>Level</th>
                                        <th>Atten. (10)</th>
                                        <th>CA (30)</th>
                                        <th id="examHeader">Exams (60)</th>
                                        <th style="color:var(--primary);">Total</th>
                                        <th>Grade</th>
                                    </tr>
                                </thead>

                                <tbody>
                                    <?php
                                    if ($selectedSectionId) {
                                        $sqlStu = "
                                            SELECT 
                                                u.first_name, u.last_name, 
                                                u.user_id as student_id,
                                                s.current_year,
                                                e.enrollment_id, e.section_id,
                                                e.attendance_score, e.ca_score, e.practicals_score, e.exam_score, 
                                                e.total_score, e.grade, e.enrollment_status
                                            FROM enrollments e
                                            JOIN users u ON e.student_id = u.user_id
                                            JOIN students s ON u.user_id = s.student_id
                                            WHERE e.section_id = ?
                                            ORDER BY u.last_name ASC, u.first_name ASC
                                        ";
                                        $stmtStu = $pdo->prepare($sqlStu);
                                        $stmtStu->execute([$selectedSectionId]);
                                    } else {
                                        $sqlStu = "
                                            SELECT 
                                                u.first_name, u.last_name, 
                                                u.user_id as student_id,
                                                s.current_year,
                                                MAX(e.enrollment_id) as enrollment_id, 
                                                MAX(e.section_id) as section_id,
                                                MAX(e.attendance_score) as attendance_score, 
                                                MAX(e.ca_score) as ca_score, 
                                                MAX(e.practicals_score) as practicals_score, 
                                                MAX(e.exam_score) as exam_score, 
                                                MAX(e.total_score) as total_score, 
                                                MAX(e.grade) as grade, 
                                                MAX(e.enrollment_status) as enrollment_status
                                            FROM enrollments e
                                            JOIN users u ON e.student_id = u.user_id
                                            JOIN students s ON u.user_id = s.student_id
                                            JOIN class_sections cs ON e.section_id = cs.section_id
                                            JOIN courses c ON cs.course_id = c.course_id
                                            WHERE c.course_code = ? AND cs.academic_year = ? AND (cs.semester = ? OR cs.semester = ?)
                                            GROUP BY u.user_id
                                            ORDER BY u.last_name ASC, u.first_name ASC
                                        ";
                                        $stmtStu = $pdo->prepare($sqlStu);
                                        $stmtStu->execute([$selectedCourseCode, $filterYear, $filterSemInt, $filterSem]);
                                    }

                                    $serial = 1;
                                    while ($stu = $stmtStu->fetch()) {
                                        $gradeClass = 'grade-' . str_replace('+', 'plus', $stu['grade'] ?? '');
                                        echo '<tr class="student-grading-row">';
                                        echo '<td>' . $serial++ . '</td>';
                                        echo '<td class="col-student-name"><strong>' . htmlspecialchars($stu['first_name'] . ' ' . $stu['last_name']) . '</strong></td>';
                                        echo '<td>Level ' . ($stu['current_year']) . '</td>';
                                        echo '<td>
                                                <input type="hidden" name="results[' . $stu['student_id'] . '][section_id]" value="' . $stu['section_id'] . '">
                                                <input type="number" step="0.5" name="results[' . $stu['student_id'] . '][attendance_score]" value="' . htmlspecialchars($stu['attendance_score'] ?? '') . '" class="score-input att-input">
                                              </td>';
                                        echo '<td><input type="number" step="0.5" name="results[' . $stu['student_id'] . '][ca_score]" value="' . htmlspecialchars($stu['ca_score'] ?? '') . '" class="score-input ca-input"></td>';
                                        echo '<td><input type="number" step="0.5" name="results[' . $stu['student_id'] . '][exam_score]" value="' . htmlspecialchars($stu['exam_score'] ?? '') . '" class="score-input exam-input"></td>';
                                        echo '<td><span class="live-total" style="font-weight:700; color:var(--primary);">' . ($stu['total_score'] !== null ? number_format($stu['total_score'], 2) : '0.00') . '</span></td>';
                                        echo '<td><span class="grade-pill ' . $gradeClass . '" id="grade-' . $stu['student_id'] . '">' . ($stu['grade'] ?? '') . '</span></td>';
                                        echo '</tr>';
                                    }
                                    ?>
                                </tbody>
                            </table>
                        </div>

                        <div style="margin-top:24px; text-align:right;">
                            <button type="submit" name="batch_save_results" class="save-btn" style="width:auto; padding:12px 24px; border-radius:12px;">
                                <i class="fas fa-save"></i> Save All Marks
                            </button>
                        </div>
                    </form>

                    <script>
                    document.getElementById('resultSearch')?.addEventListener('input', function(e) {
                        const term = e.target.value.toLowerCase();
                        const rows = document.querySelectorAll('.student-grading-row');
                        rows.forEach(row => {
                            const name = row.querySelector('.col-student-name').textContent.toLowerCase();
                            if (name.includes(term)) {
                                row.style.display = '';
                            } else {
                                row.style.display = 'none';
                            }
                        });
                    });
                    </script>
                </section>
            <?php endif; ?>
        <!-- ══════════════════ PROFILE SECTION ══════════════════ -->
        <?php elseif ($section === 'profile'): ?>
            <div class="section-header" style="margin-bottom:30px;">
                <h2 class="section-title"><i class="fas fa-user-circle"></i> My Profile</h2>
                <p class="text-muted">Manage your account settings and view professional details.</p>
            </div>

            <div class="dashboard-grid">
                <div class="dashboard-main">
                    <section class="content-card">
                        <div class="card-header">
                            <h3 class="card-title"><i class="fas fa-key"></i> Change Password</h3>
                        </div>
                        <div class="card-body" style="padding: 20px;">
                            <form method="POST">
                                <div class="form-group" style="margin-bottom: 20px;">
                                    <label style="display:block; margin-bottom:4px; font-weight:600;">Current Password</label>
                                    <input type="password" name="current_password" style="width:100%; padding:12px; border:1px solid #e2e8f0; border-radius:10px;" required>
                                </div>
                                <div class="form-group" style="margin-bottom: 20px;">
                                    <label style="display:block; margin-bottom:4px; font-weight:600;">New Password</label>
                                    <input type="password" name="new_password" style="width:100%; padding:12px; border:1px solid #e2e8f0; border-radius:10px;" required>
                                </div>
                                <div class="form-group" style="margin-bottom: 20px;">
                                    <label style="display:block; margin-bottom:4px; font-weight:600;">Confirm New Password</label>
                                    <input type="password" name="confirm_password" style="width:100%; padding:12px; border:1px solid #e2e8f0; border-radius:10px;" required>
                                </div>
                                <button type="submit" name="change_password" class="save-btn" style="width:auto; padding:12px 24px; border-radius:12px; cursor:pointer;">
                                    <i class="fas fa-save"></i> Update Password
                                </button>
                            </form>
                        </div>
                    </section>
                </div>

                <div class="dashboard-side">
                    <section class="content-card">
                        <div class="card-header">
                            <h3 class="card-title"><i class="fas fa-id-card"></i> Professional Details</h3>
                        </div>
                        <div class="card-body" style="padding: 20px;">
                            <div style="margin-bottom: 15px;">
                                <small class="text-muted" style="display:block; margin-bottom:4px;">Full Name</small>
                                <div style="font-weight:600; color:var(--primary);"><?= htmlspecialchars(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? '')) ?></div>
                            </div>
                            <div style="margin-bottom: 15px;">
                                <small class="text-muted" style="display:block; margin-bottom:4px;">Role</small>
                                <div style="font-weight:600; color:var(--primary);">Examinations Authority</div>
                            </div>
                            <div style="margin-bottom: 15px;">
                                <small class="text-muted" style="display:block; margin-bottom:4px;">Email Address</small>
                                <div style="font-weight:600; color:var(--primary);"><?= htmlspecialchars($user['email'] ?? 'N/A') ?></div>
                            </div>
                        </div>
                    </section>
                </div>
            </div>

        <!-- ══════════════════ TIMETABLES SECTION ══════════════════ -->
        <?php elseif ($section === 'timetables'): ?>
            <div class="section-header" style="margin-bottom:30px;">
                <h2 class="section-title"><i class="fas fa-calendar-alt"></i> University Timetables Management</h2>
                <p class="text-muted">Upload schedule files and manage individual timetable slots.</p>
            </div>

            <?php
            // Fetch Timetable URLs
            $ttSem = $pdo->query("SELECT setting_value FROM system_settings WHERE setting_key = 'timetable_semester_url'")->fetchColumn();
            $ttResit = $pdo->query("SELECT setting_value FROM system_settings WHERE setting_key = 'timetable_resit_url'")->fetchColumn();
            ?>

            <div class="dashboard-grid" style="grid-template-columns: repeat(auto-fit, minmax(320px, 1fr)); gap: 24px; margin-bottom: 32px;">
                <!-- Upload/URL Card -->
                <div class="content-card" style="padding: 0; border: none; overflow: hidden; box-shadow: var(--shadow-md); border-radius: 20px;">
                    <div style="background: linear-gradient(135deg, #6366f1 0%, #4338ca 100%); padding: 20px; color: white;">
                        <h3 style="margin: 0; font-size: 1.15rem; display: flex; align-items: center; gap: 10px;">
                            <i class="fas fa-file-pdf"></i> Timetable Files & URLs
                        </h3>
                        <p style="margin: 5px 0 0 0; font-size: 0.8rem; opacity: 0.9;">Manage official PDF/Image versions</p>
                    </div>
                    <div style="padding: 24px;">
                        <form method="POST" enctype="multipart/form-data">
                            <input type="hidden" name="update_timetable_files" value="1">
                            <div style="margin-bottom: 18px;">
                                <label style="display: block; margin-bottom: 6px; font-weight: 700; font-size: 0.8rem; color: #475569; text-transform: uppercase; letter-spacing: 0.5px;">Semester Timetable URL</label>
                                <input type="text" name="timetable_semester_url" class="form-control" style="width: 100%; padding: 10px; background: #f8fafc;" value="<?= htmlspecialchars($ttSem ?? '') ?>" placeholder="e.g. uploads/tt.pdf">
                            </div>
                            <div style="margin-bottom: 20px;">
                                <label style="display: block; margin-bottom: 6px; font-weight: 700; font-size: 0.8rem; color: #475569; text-transform: uppercase; letter-spacing: 0.5px;">Upload Semester PDF</label>
                                <div style="position: relative; overflow: hidden; display: inline-block; width: 100%;">
                                    <input type="file" name="timetable_semester_file" accept=".pdf,image/*" class="form-control" style="width: 100%; border-style: dashed;">
                                </div>
                            </div>
                            <div style="height: 1px; background: #f1f5f9; margin: 20px 0;"></div>
                            <div style="margin-bottom: 18px;">
                                <label style="display: block; margin-bottom: 6px; font-weight: 700; font-size: 0.8rem; color: #475569; text-transform: uppercase; letter-spacing: 0.5px;">Re-Sit Timetable URL</label>
                                <input type="text" name="timetable_resit_url" class="form-control" style="width: 100%; padding: 10px; background: #f8fafc;" value="<?= htmlspecialchars($ttResit ?? '') ?>" placeholder="e.g. uploads/resit.pdf">
                            </div>
                            <div style="margin-bottom: 20px;">
                                <label style="display: block; margin-bottom: 6px; font-weight: 700; font-size: 0.8rem; color: #475569; text-transform: uppercase; letter-spacing: 0.5px;">Upload Re-Sit PDF</label>
                                <input type="file" name="timetable_resit_file" accept=".pdf,image/*" class="form-control" style="width: 100%; border-style: dashed;">
                            </div>
                            <button type="submit" class="btn btn-primary" style="width: 100%; padding: 12px; border-radius: 12px; font-weight: 700; box-shadow: 0 4px 6px -1px rgba(79, 70, 229, 0.2);">
                                <i class="fas fa-save" style="margin-right: 8px;"></i> Update Files/URLs
                            </button>
                        </form>
                    </div>
                </div>

                <!-- CSV Import Card -->
                <div class="content-card" style="padding: 0; border: none; overflow: hidden; box-shadow: var(--shadow-md); border-radius: 20px;">
                    <div style="background: linear-gradient(135deg, #ec4899 0%, #db2777 100%); padding: 20px; color: white;">
                        <h3 style="margin: 0; font-size: 1.15rem; display: flex; align-items: center; gap: 10px;">
                            <i class="fas fa-file-csv"></i> Batch Import (CSV)
                        </h3>
                        <p style="margin: 5px 0 0 0; font-size: 0.8rem; opacity: 0.9;">Import entire weeks in seconds</p>
                    </div>
                    <div style="padding: 24px;">
                        <form method="POST" enctype="multipart/form-data">
                            <input type="hidden" name="import_timetable_csv" value="1">
                            <div style="margin-bottom: 18px;">
                                <label style="display: block; margin-bottom: 6px; font-weight: 700; font-size: 0.8rem; color: #475569; text-transform: uppercase; letter-spacing: 0.5px;">Exam Type</label>
                                <select name="csv_exam_type" class="form-control" style="width: 100%; padding: 10px; background: #f8fafc; font-weight: 600;">
                                    <option value="semester">Semester (Weekly)</option>
                                    <option value="resit" selected>Re-Sit (Dated)</option>
                                </select>
                            </div>
                            <div style="margin-bottom: 18px;">
                                <label style="display: block; margin-bottom: 6px; font-weight: 700; font-size: 0.8rem; color: #475569; text-transform: uppercase; letter-spacing: 0.5px;">Week Start Date (for Re-Sit)</label>
                                <input type="date" name="exam_week_start" class="form-control" style="width: 100%; padding: 10px; background: #f8fafc; font-weight: 600;" required>
                            </div>
                            <div style="margin-bottom: 24px;">
                                <label style="display: block; margin-bottom: 6px; font-weight: 700; font-size: 0.8rem; color: #475569; text-transform: uppercase; letter-spacing: 0.5px;">Select CSV File</label>
                                <input type="file" name="timetable_csv" accept=".csv" class="form-control" style="width: 100%; border-style: dashed; padding: 12px; height: auto;">
                                <div style="margin-top: 10px; background: #fdf2f8; padding: 12px; border-radius: 10px; border: 1px solid #fce7f3;">
                                    <small style="color: #be185d; font-weight: 600; font-size: 0.75rem;">
                                        <i class="fas fa-info-circle"></i> Format: Day, Time, Venue1, Venue2...
                                    </small>
                                </div>
                            </div>
                            <button type="submit" class="btn btn-accent" style="width: 100%; padding: 12px; border-radius: 12px; font-weight: 700; background: var(--accent); box-shadow: 0 4px 6px -1px rgba(246, 173, 85, 0.2);">
                                <i class="fas fa-cloud-upload-alt" style="margin-right: 8px;"></i> Import Schedule
                            </button>
                        </form>
                    </div>
                </div>

                <!-- Manual Add Card -->
                <div class="content-card" style="padding: 0; border: none; overflow: hidden; box-shadow: var(--shadow-md); border-radius: 20px;">
                    <div style="background: linear-gradient(135deg, #10b981 0%, #059669 100%); padding: 20px; color: white;">
                        <h3 style="margin: 0; font-size: 1.15rem; display: flex; align-items: center; gap: 10px;">
                            <i class="fas fa-plus-circle"></i> Add Single Slot
                        </h3>
                        <p style="margin: 5px 0 0 0; font-size: 0.8rem; opacity: 0.9;">Manually insert a single entry</p>
                    </div>
                    <div style="padding: 24px;">
                        <form method="POST">
                            <input type="hidden" name="add_resit_slot" value="1">
                            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 16px;">
                                <div style="grid-column: span 2;">
                                    <label style="display: block; margin-bottom: 6px; font-weight: 700; font-size: 0.8rem; color: #475569; text-transform: uppercase; letter-spacing: 0.5px;">Type</label>
                                    <select name="rs_type" id="add-rs-type" class="form-control" style="width: 100%; padding: 10px; background: #f8fafc; font-weight: 600;" onchange="toggleAddSlotDate(this.value)">
                                        <option value="semester">Semester (Weekly)</option>
                                        <option value="resit" selected>Re-Sit (Dated)</option>
                                    </select>
                                </div>
                                <div style="grid-column: span 2;">
                                    <label style="display: block; margin-bottom: 6px; font-weight: 700; font-size: 0.8rem; color: #475569; text-transform: uppercase; letter-spacing: 0.5px;">Course Code</label>
                                    <input type="text" name="rs_course_id" class="form-control" style="width: 100%; padding: 10px; background: #f8fafc;" required placeholder="e.g. CSC2101">
                                </div>
                                <div id="add-slot-day-group" style="display: none; grid-column: span 2;">
                                    <label style="display: block; margin-bottom: 6px; font-weight: 700; font-size: 0.8rem; color: #475569; text-transform: uppercase; letter-spacing: 0.5px;">Day (Weekly)</label>
                                    <select name="rs_day" class="form-control" style="width: 100%; padding: 10px; background: #f8fafc; font-weight: 600;">
                                        <option value="Monday">Monday</option><option value="Tuesday">Tuesday</option>
                                        <option value="Wednesday">Wednesday</option><option value="Thursday">Thursday</option>
                                        <option value="Friday">Friday</option><option value="Saturday">Saturday</option>
                                        <option value="Sunday">Sunday</option><option value="TBA">TBA</option>
                                    </select>
                                </div>
                                <div id="add-slot-date-group" style="grid-column: span 2;">
                                    <label style="display: block; margin-bottom: 6px; font-weight: 700; font-size: 0.8rem; color: #475569; text-transform: uppercase; letter-spacing: 0.5px;">Exam Date</label>
                                    <input type="date" name="rs_date" id="add-rs-date" class="form-control" style="width: 100%; padding: 10px; background: #f8fafc; font-weight: 600;" required>
                                </div>
                                <div>
                                    <label style="display: block; margin-bottom: 6px; font-weight: 700; font-size: 0.8rem; color: #475569; text-transform: uppercase; letter-spacing: 0.5px;">Start Time</label>
                                    <input type="time" name="rs_start" class="form-control" style="width: 100%; padding: 10px; background: #f8fafc;" required>
                                </div>
                                <div>
                                    <label style="display: block; margin-bottom: 6px; font-weight: 700; font-size: 0.8rem; color: #475569; text-transform: uppercase; letter-spacing: 0.5px;">End Time</label>
                                    <input type="time" name="rs_end" class="form-control" style="width: 100%; padding: 10px; background: #f8fafc;" required>
                                </div>
                                <div style="grid-column: span 2;">
                                    <label style="display: block; margin-bottom: 6px; font-weight: 700; font-size: 0.8rem; color: #475569; text-transform: uppercase; letter-spacing: 0.5px;">Venue / Hall</label>
                                    <input type="text" name="rs_venue" class="form-control" style="width: 100%; padding: 10px; background: #f8fafc;" placeholder="e.g. Hall 1">
                                </div>
                            </div>
                            <button type="submit" class="btn btn-primary" style="width: 100%; margin-top: 24px; padding: 12px; border-radius: 12px; font-weight: 700; background: #10b981; border: none; box-shadow: 0 4px 6px -1px rgba(16, 185, 129, 0.2);">
                                <i class="fas fa-calendar-plus" style="margin-right: 8px;"></i> Add to Schedule
                            </button>
                        </form>
                    </div>
                </div>
            </div>

            <!-- Action Toolbar -->
            <div style="margin-bottom:20px; display:flex; gap:10px; justify-content:flex-end;">
                <form method="POST" onsubmit="return confirm('Remove all duplicate timetable entries?');">
                    <button type="submit" name="deduplicate_timetable" class="btn btn-outline btn-sm">
                        <i class="fas fa-magic"></i> Deduplicate
                    </button>
                </form>
                <form method="POST" onsubmit="return confirm('WARNING: This will delete ALL timetable entries permanently! Proceed?');">
                    <button type="submit" name="clear_all_timetable" class="btn btn-sm" style="background:#fee2e2; color:#b91c1c; border:1px solid #fca5a5;">
                        <i class="fas fa-trash-alt"></i> Clear All Entries
                    </button>
                </form>
            </div>

            <div class="content-card">
                <div class="section-header" style="border-bottom: 1px solid #f1f5f9; padding-bottom:15px; margin-bottom:20px;">
                    <h3 class="section-title"><i class="fas fa-th"></i> Weekly Schedule Grid</h3>
                </div>

                <?php
                try {
                    // Fetch all slots
                    $slotsStmt = $pdo->prepare("SELECT rt.*, c.course_name FROM resit_timetable rt LEFT JOIN courses c ON rt.course_id = c.course_code COLLATE utf8mb4_general_ci OR REPLACE(rt.course_id,' ','') = REPLACE(c.course_code,' ','') COLLATE utf8mb4_general_ci ORDER BY rt.start_time ASC");
                    $slotsStmt->execute();
                    $eaSlots = $slotsStmt->fetchAll(PDO::FETCH_ASSOC);

                    if ($eaSlots) {
                        $semSlots = array_filter($eaSlots, fn($s) => $s['type'] === 'semester');
                        $resitSlots = array_filter($eaSlots, fn($s) => $s['type'] === 'resit');

                        // Render Semester Grid
                        if ($semSlots) {
                            $timeSlots = []; $grid = [];
                            foreach ($semSlots as $s) {
                                $tKey = date('H:i', strtotime($s['start_time'])) . '–' . date('H:i', strtotime($s['end_time']));
                                $day  = $s['day_of_week'] ?: 'TBA';
                                if (!in_array($tKey, $timeSlots)) $timeSlots[] = $tKey;
                                if (!isset($grid[$day][$tKey])) $grid[$day][$tKey] = [];
                                $grid[$day][$tKey][] = $s;
                            }
                            if (!in_array('12:00–13:00', $timeSlots)) $timeSlots[] = '12:00–13:00';
                            usort($timeSlots, fn($a, $b) => strcmp(explode('–', $a)[0], explode('–', $b)[0]));
                            $dayOrder = ['Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday','TBA'];
                            
                            echo '<div style="overflow-x:auto;">';
                            echo '<table style="width:100%; border-collapse:collapse; font-size:0.75rem; border:1px solid #e2e8f0; min-width:800px;">';
                            echo '<thead style="background:#f8fafc;"><tr><th style="padding:10px; border:1px solid #e2e8f0; text-align:left;">DAY / TIME</th>';
                            foreach ($timeSlots as $ts) echo '<th style="padding:10px; border:1px solid #e2e8f0; text-align:left;">' . $ts . '</th>';
                            echo '</tr></thead><tbody>';
                            foreach ($dayOrder as $day) {
                                if (!isset($grid[$day]) && $day !== 'TBA') continue;
                                echo '<tr><td style="padding:10px; border:1px solid #e2e8f0; font-weight:700; background:#f1f5f9;">' . strtoupper($day) . '</td>';
                                foreach ($timeSlots as $ts) {
                                    if ($ts === '12:00–13:00') {
                                        echo '<td style="padding:10px; border:1px solid #e2e8f0; background:#fff7ed; text-align:center; font-weight:700; font-size:0.6rem;">BREAK</td>';
                                    } else {
                                        echo '<td style="padding:8px; border:1px solid #e2e8f0; vertical-align:top; background:#fff;">';
                                        if (!empty($grid[$day][$ts])) {
                                            foreach ($grid[$day][$ts] as $cell) {
                                                echo '<div style="background:#eef2ff; color:#3730a3; padding:5px; border-radius:4px; margin-bottom:5px; border:1px solid #c7d2fe; position:relative;">';
                                                echo '<strong>' . htmlspecialchars($cell['course_id']) . '</strong><br>' . htmlspecialchars($cell['venue']);
                                                echo '<div style="margin-top:4px; border-top:1px solid #c7d2fe; padding-top:4px; display:flex; gap:5px;">';
                                                echo '<a href="javascript:void(0)" onclick=\'openTimetableEditModal(' . json_encode($cell) . ')\' style="color:#4f46e5; text-decoration:none;"><i class="fas fa-edit"></i></a>';
                                                echo '<a href="dashboard.php?section=timetables&delete_resit=' . $cell['id'] . '" onclick="return confirm(\'Delete this slot?\')" style="color:#ef4444; text-decoration:none;"><i class="fas fa-trash"></i></a>';
                                                echo '</div></div>';
                                            }
                                        }
                                        echo '</td>';
                                    }
                                }
                                echo '</tr>';
                            }
                            echo '</tbody></table></div>';
                        }

                        // Render Resit List
                        if ($resitSlots) {
                            echo '<h4 style="margin:25px 0 15px 0; color:var(--primary);"><i class="fas fa-list"></i> Re-Sit Schedule</h4>';
                            echo '<div class="table-wrapper"><table class="ea-table">';
                            echo '<thead><tr><th>Course</th><th>Exam Date</th><th>Time</th><th>Venue</th><th>Actions</th></tr></thead><tbody>';
                            foreach ($resitSlots as $rs) {
                                $dateStr = $rs['exam_date'] ? date('D, M j, Y', strtotime($rs['exam_date'])) : 'TBA';
                                $timeStr = date('H:i', strtotime($rs['start_time'])) . ' - ' . date('H:i', strtotime($rs['end_time']));
                                echo '<tr>';
                                echo '<td><strong>' . htmlspecialchars($rs['course_id']) . '</strong></td>';
                                echo '<td>' . $dateStr . '</td>';
                                echo '<td>' . $timeStr . '</td>';
                                echo '<td>' . htmlspecialchars($rs['venue'] ?: 'TBA') . '</td>';
                                echo '<td style="display:flex; gap:10px;">';
                                echo '<button onclick=\'openTimetableEditModal(' . json_encode($rs) . ')\' class="btn btn-outline btn-sm" style="padding:4px 8px;"><i class="fas fa-edit"></i></button>';
                                echo '<a href="dashboard.php?section=timetables&delete_resit=' . $rs['id'] . '" onclick="return confirm(\'Delete this slot?\')" class="btn btn-sm" style="padding:4px 8px; background:#fee2e2; color:#b91c1c;"><i class="fas fa-trash"></i></a>';
                                echo '</td></tr>';
                            }
                            echo '</tbody></table></div>';
                        }
                    } else {
                        echo '<div style="padding:40px; text-align:center; color:#94a3b8; border:1px dashed #e2e8f0; border-radius:12px;">No slots found. Use the forms above to add entries.</div>';
                    }
                } catch (Exception $e) { echo '<p class="text-danger">Error: ' . $e->getMessage() . '</p>'; }
                ?>
            </div>

        <!-- ══════════════════ PROFILE SECTION ══════════════════ -->
        <?php elseif ($section === 'profile'): ?>
            <div style="max-width: 600px; margin: 0 auto;">
                <section class="content-card">
                    <div style="text-align: center; margin-bottom: 32px;">
                        <div class="user-avatar-lg" style="width:100px; height:100px; font-size:40px; background:var(--accent); color:white; border:none; box-shadow:var(--shadow-lg);">
                            <?= strtoupper(substr($user['first_name'] ?? 'E', 0, 1) . substr($user['last_name'] ?? 'A', 0, 1)) ?>
                        </div>
                        <h2 style="font-size:1.8rem; font-weight:800;"><?= htmlspecialchars(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? '')) ?></h2>
                        <p class="text-muted">Examinations Authority Officer</p>
                    </div>

                    <div style="display:flex; flex-direction:column; gap:20px;">
                        <div style="display:flex; justify-content:space-between; padding-bottom:12px; border-bottom:1px solid #f1f5f9;">
                            <span class="text-muted">Username</span>
                            <span style="font-weight:600;"><?= htmlspecialchars($user['username']) ?></span>
                        </div>
                        <div style="display:flex; justify-content:space-between; padding-bottom:12px; border-bottom:1px solid #f1f5f9;">
                            <span class="text-muted">Email</span>
                            <span style="font-weight:600;"><?= htmlspecialchars($user['email']) ?></span>
                        </div>
                        <div style="display:flex; justify-content:space-between; padding-bottom:12px; border-bottom:1px solid #f1f5f9;">
                            <span class="text-muted">Work ID</span>
                            <span style="font-weight:600;"><?= substr($user['id'], 0, 8) ?>...</span>
                        </div>
                    </div>

                    <div style="margin-top:40px; border-top:2px solid #f1f5f9; padding-top:30px;">
                        <h4 style="margin-bottom:20px;"><i class="fas fa-key"></i> Change Password</h4>
                        <form method="POST">
                            <div class="form-group" style="margin-bottom:15px;">
                                <label style="display:block; margin-bottom:5px; font-size:0.9rem; color:#64748b;">Current Password</label>
                                <input type="password" name="current_password" style="width:100%; padding:10px; border:1px solid #e2e8f0; border-radius:8px;" required>
                            </div>
                            <div class="form-group" style="margin-bottom:15px;">
                                <label style="display:block; margin-bottom:5px; font-size:0.9rem; color:#64748b;">New Password</label>
                                <input type="password" name="new_password" style="width:100%; padding:10px; border:1px solid #e2e8f0; border-radius:8px;" required>
                            </div>
                            <div class="form-group" style="margin-bottom:20px;">
                                <label style="display:block; margin-bottom:5px; font-size:0.9rem; color:#64748b;">Confirm New Password</label>
                                <input type="password" name="confirm_password" style="width:100%; padding:10px; border:1px solid #e2e8f0; border-radius:8px;" required>
                            </div>
                            <button type="submit" name="change_password" style="background:var(--primary); color:white; border:none; padding:12px 20px; border-radius:10px; cursor:pointer; width:100%; font-weight:600;">
                                <i class="fas fa-save"></i> Update Password
                            </button>
                        </form>
                    </div>
                </section>
            </div>

        <!-- ══════════════════ COURSES PANEL SECTION ══════════════════ -->
        <?php elseif ($section === 'courses'): ?>
            <?php 
            $selLevel = $_GET['lvl'] ?? null;
            $selSem = $_GET['sm'] ?? null;
            $selCourseId = $_GET['cid'] ?? null;
            ?>

            <div class="section-header" style="margin-bottom:30px;">
                <h2 class="section-title"><i class="fas fa-book"></i> Courses Management</h2>
                <p class="text-muted">Browse courses by level and semester to manage attendance and student lists.</p>
            </div>

            <?php if (!$selLevel): ?>
                <!-- Step 1: Select Level -->
                <div class="courses-grid" style="display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 20px;">
                    <?php foreach ([100, 200, 300, 400] as $l): ?>
                        <a href="dashboard.php?section=courses&lvl=<?= $l ?>" class="content-card" style="text-align:center; padding:40px 20px; text-decoration:none; transition:transform 0.2s;">
                            <div style="font-size:3rem; color:var(--accent); margin-bottom:15px;"><i class="fas fa-layer-group"></i></div>
                            <h3 style="margin:0; color:var(--primary);">Level <?= $l ?></h3>
                            <p class="text-muted" style="margin-top:10px;">View courses for Year <?= $l/100 ?></p>
                        </a>
                    <?php endforeach; ?>
                </div>

            <?php elseif (!$selSem): ?>
                <!-- Step 2: Select Semester -->
                <div style="margin-bottom:20px;">
                    <a href="dashboard.php?section=courses" class="btn btn-outline btn-sm"><i class="fas fa-arrow-left"></i> Back to Levels</a>
                </div>
                <div class="courses-grid" style="display: grid; grid-template-columns: repeat(auto-fit, minmax(250px, 1fr)); gap: 20px;">
                    <a href="dashboard.php?section=courses&lvl=<?= $selLevel ?>&sm=1" class="content-card" style="text-align:center; padding:40px 20px; text-decoration:none;">
                        <div style="font-size:3rem; color:var(--accent); margin-bottom:15px;"><i class="fas fa-calendar-day"></i></div>
                        <h3 style="margin:0; color:var(--primary);">First Semester</h3>
                    </a>
                    <a href="dashboard.php?section=courses&lvl=<?= $selLevel ?>&sm=2" class="content-card" style="text-align:center; padding:40px 20px; text-decoration:none;">
                        <div style="font-size:3rem; color:var(--accent); margin-bottom:15px;"><i class="fas fa-calendar-alt"></i></div>
                        <h3 style="margin:0; color:var(--primary);">Second Semester</h3>
                    </a>
                </div>

            <?php elseif (!$selCourseId): ?>
                <!-- Step 3: List Courses -->
                <div style="margin-bottom:20px; display:flex; gap:10px; align-items:center;">
                    <a href="dashboard.php?section=courses&lvl=<?= $selLevel ?>" class="btn btn-outline btn-sm"><i class="fas fa-arrow-left"></i> Back to Semesters</a>
                    <span class="text-muted">Level <?= $selLevel ?> &bull; <?= $selSem == 1 ? 'First' : 'Second' ?> Semester</span>
                </div>

                <div style="margin-bottom:20px; display:flex; gap:15px; align-items:flex-end; flex-wrap:wrap;">
                    <div style="flex:1; min-width:250px; max-width:420px;">
                        <label style="display:block; font-size:0.75rem; font-weight:700; color:var(--text-muted); text-transform:uppercase; margin-bottom:4px; letter-spacing:0.5px;">Search Courses</label>
                        <div style="position:relative;">
                            <i class="fas fa-search" style="position:absolute; left:12px; top:50%; transform:translateY(-50%); color:var(--accent); font-size:0.9rem; pointer-events:none;"></i>
                            <input type="text" id="levelCourseSearch" placeholder="Search by course code or name..." autocomplete="off"
                                   style="width:100%; padding:10px 36px 10px 35px; border-radius:10px; border:1px solid #e2e8f0; background:#f8fafc; font-size:0.9rem; font-weight:600; color:var(--primary); outline:none; transition:all 0.2s; box-sizing:border-box;">
                            <button type="button" id="clearCourseSearch" title="Clear search"
                                    style="display:none; position:absolute; right:8px; top:50%; transform:translateY(-50%); border:none; background:transparent; color:#94a3b8; cursor:pointer; font-size:1rem; padding:4px; line-height:1;">
                                <i class="fas fa-times-circle"></i>
                            </button>
                        </div>
                    </div>
                    <div id="courseCount" style="padding-bottom:10px; font-size:0.85rem; font-weight:700; color:var(--text-muted); white-space:nowrap;"></div>
                    <button type="button" id="selectVisibleCourses" class="btn btn-outline" style="height:42px;">Select all shown</button>
                </div>

                <div style="display:flex; align-items:center; gap:12px; flex-wrap:wrap; margin-bottom:16px;">
                    <button type="submit" form="bulkPrintForm" id="bulkPrintButton" class="btn btn-primary" disabled style="background:var(--accent); border:none; opacity:0.6; cursor:not-allowed;">
                        <i class="fas fa-print"></i> Print Selected Courses
                    </button>
                    <span id="bulkPrintCount" class="text-muted">Select one or more courses to print together.</span>
                </div>

                <form method="POST" action="generate_attendance.php" target="_blank" id="bulkPrintForm">
                    <input type="hidden" name="year" value="<?= htmlspecialchars($filterYear, ENT_QUOTES) ?>">
                    <input type="hidden" name="sem" value="<?= htmlspecialchars((string)$selSem, ENT_QUOTES) ?>">
                    <div class="courses-grid" id="levelCoursesGrid" style="display: grid; grid-template-columns: repeat(auto-fill, minmax(300px, 1fr)); gap: 20px;">
                    <?php
                    $stmtC = $pdo->prepare("
                        SELECT c.*, cs.section_id,
                               COALESCE(enrolled.total_students, 0) AS registered_students
                        FROM courses c 
                        JOIN class_sections cs ON c.course_id = cs.course_id
                        LEFT JOIN (
                            SELECT section_id, COUNT(DISTINCT student_id) AS total_students
                            FROM enrollments
                            WHERE enrollment_status IN ('enrolled', 'pending', 'completed')
                            GROUP BY section_id
                        ) enrolled ON enrolled.section_id = cs.section_id
                        WHERE (c.course_level / 100) = ? 
                        AND (cs.semester = ? OR cs.semester = ?)
                        AND cs.academic_year = ?
                        AND UPPER(c.course_code) NOT LIKE 'AN%'
                        AND UPPER(c.course_code) NOT LIKE 'PH%'
                        ORDER BY c.course_code ASC
                    ");
                    $stmtC->execute([(int)($selLevel/100), $selSem, ($selSem == 1 ? 'First' : 'Second'), $filterYear]);
                    $courses = $stmtC->fetchAll();
                    
                    $registeredCourses = array_filter($courses, static fn($course) => (int)$course['registered_students'] > 0);
                    $unregisteredCourses = array_filter($courses, static fn($course) => (int)$course['registered_students'] === 0);
                    if ($courses):
                        foreach ([['Registered Courses', $registeredCourses], ['Courses Without Registered Students', $unregisteredCourses]] as [$groupTitle, $groupCourses]):
                            if (!$groupCourses) continue; ?>
                            <div style="grid-column:1/-1; font-size:1rem; font-weight:800; color:var(--primary); padding:8px 2px 0;">
                                <?= htmlspecialchars($groupTitle) ?> <span style="font-size:0.8rem; color:var(--text-muted);">(<?= count($groupCourses) ?>)</span>
                            </div>
                            <?php foreach ($groupCourses as $c): ?>
                                <div class="content-card course-card level-course-card" data-search="<?= strtolower(htmlspecialchars($c['course_code'] . ' ' . $c['course_name'])) ?>" style="border-top: 4px solid var(--accent);">
                                    <label style="display:flex; align-items:center; gap:8px; margin-bottom:12px; font-size:0.82rem; font-weight:700; color:var(--text-muted); cursor:pointer;">
                                        <input type="checkbox" name="course_ids[]" value="<?= htmlspecialchars($c['course_id'], ENT_QUOTES) ?>" class="bulk-course-check" style="width:17px; height:17px;">
                                        Include in bulk print
                                    </label>
                                    <a href="dashboard.php?section=courses&lvl=<?= urlencode((string)$selLevel) ?>&sm=<?= urlencode((string)$selSem) ?>&cid=<?= urlencode($c['course_id']) ?>" style="text-decoration:none; color:inherit;">
                                        <div style="font-weight:800; color:var(--accent); margin-bottom:5px;"><?= htmlspecialchars($c['course_code']) ?></div>
                                        <div style="font-weight:600;"><?= htmlspecialchars($c['course_name']) ?></div>
                                    </a>
                                    <div style="margin-top:12px; font-size:0.8rem; color:var(--text-muted);">
                                        <?= (int)$c['registered_students'] ?> registered student<?= (int)$c['registered_students'] === 1 ? '' : 's' ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        <?php endforeach;
                    else: ?>
                        <div class="content-card" style="grid-column: 1/-1; text-align:center; padding:40px;">
                            <p class="text-muted">No courses found for this selection.</p>
                        </div>
                    <?php endif; ?>
                    <div id="emptyCourseSearch" class="content-card" style="display:none; grid-column: 1/-1; text-align:center; padding:40px;">
                        <i class="fas fa-search" style="font-size:2.5rem; color:#e2e8f0; margin-bottom:12px; display:block;"></i>
                        <p class="text-muted" style="margin:0;">No courses match your search.</p>
                    </div>
                    </div>
                </form>

                <script>
                (function() {
                    const input = document.getElementById('levelCourseSearch');
                    const clearBtn = document.getElementById('clearCourseSearch');
                    const countEl = document.getElementById('courseCount');
                    const emptyEl = document.getElementById('emptyCourseSearch');
                    const printButton = document.getElementById('bulkPrintButton');
                    const printCount = document.getElementById('bulkPrintCount');
                    const selectVisible = document.getElementById('selectVisibleCourses');
                    if (!input) return;
                    const cards = Array.from(document.querySelectorAll('#levelCoursesGrid .level-course-card'));
                    const courseChecks = Array.from(document.querySelectorAll('#levelCoursesGrid .bulk-course-check'));
                    const total = cards.length;

                    function updatePrintButton() {
                        const selected = courseChecks.filter(check => check.checked).length;
                        if (printButton) {
                            printButton.disabled = selected === 0;
                            printButton.style.opacity = selected ? '1' : '0.6';
                            printButton.style.cursor = selected ? 'pointer' : 'not-allowed';
                        }
                        if (printCount) printCount.textContent = selected ? selected + ' course(s) selected.' : 'Select one or more courses to print together.';
                    }

                    function filterCourses() {
                        const term = input.value.trim().toLowerCase();
                        let shown = 0;
                        cards.forEach(card => {
                            const match = !term || (card.getAttribute('data-search') || '').includes(term);
                            card.style.display = match ? '' : 'none';
                            if (match) shown++;
                        });
                        if (emptyEl) emptyEl.style.display = (term && shown === 0 && total > 0) ? '' : 'none';
                        if (countEl) countEl.textContent = total ? shown + ' of ' + total + ' courses' : '';
                        if (clearBtn) clearBtn.style.display = term ? 'block' : 'none';
                        input.style.boxShadow = term ? 'inset 3px 0 0 var(--accent)' : 'none';
                    }

                    input.addEventListener('input', filterCourses);
                    courseChecks.forEach(check => check.addEventListener('change', updatePrintButton));
                    if (selectVisible) selectVisible.addEventListener('click', function() {
                        const visible = cards.filter(card => card.style.display !== 'none');
                        const select = visible.some(card => !card.querySelector('.bulk-course-check').checked);
                        visible.forEach(card => { card.querySelector('.bulk-course-check').checked = select; });
                        updatePrintButton();
                    });
                    if (clearBtn) clearBtn.addEventListener('click', function() {
                        input.value = '';
                        filterCourses();
                        input.focus();
                    });
                    filterCourses();
                    updatePrintButton();
                })();
                </script>

            <?php else: ?>
                <!-- Step 4: Student List -->
                <?php
                $stmtCInfo = $pdo->prepare("SELECT c.* FROM courses c
                    WHERE c.course_id = ?
                      AND UPPER(c.course_code) NOT LIKE 'AN%'
                      AND UPPER(c.course_code) NOT LIKE 'PH%'");
                $stmtCInfo->execute([$selCourseId]);
                $cDetails = $stmtCInfo->fetch();
                ?>
                <div style="margin-bottom:30px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:20px;">
                    <div>
                        <a href="dashboard.php?section=courses&lvl=<?= $selLevel ?>&sm=<?= $selSem ?>" class="btn btn-outline btn-sm" style="margin-bottom:10px;"><i class="fas fa-arrow-left"></i> Back to Courses</a>
                        <h3 style="margin:0;"><?= htmlspecialchars($cDetails['course_code']) ?>: <?= htmlspecialchars($cDetails['course_name']) ?></h3>
                        <p class="text-muted">Student Enrollment List</p>
                    </div>
                    <div style="display:flex; gap:10px; flex-wrap:wrap;">
                        <a href="generate_attendance.php?course_id=<?= urlencode($selCourseId) ?>&year=<?= urlencode($filterYear) ?>&sem=<?= urlencode((string)$selSem) ?>" target="_blank" class="btn btn-primary" style="background:var(--accent); border:none;">
                            <i class="fas fa-print"></i> Print Attendance Sheet
                        </a>
                        <a href="export_attendance_excel.php?course_id=<?= urlencode($selCourseId) ?>&year=<?= urlencode($filterYear) ?>&sem=<?= urlencode((string)$selSem) ?>" class="btn btn-outline">
                            <i class="fas fa-file-excel"></i> Download Excel
                        </a>
                    </div>
                </div>

                <div class="content-card">
                    <div class="table-wrapper">
                        <table class="ea-table">
                            <thead>
                                <tr>
                                    <th>#</th>
                                    <th>Matricule</th>
                                    <th>Student Name</th>
                                    <th>Program</th>
                                    <th>Level</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php
                                $stmtStu = $pdo->prepare("
                                    SELECT u.first_name, u.last_name, s.student_number, p.program_name, s.current_year
                                    FROM enrollments e
                                    JOIN class_sections cs ON e.section_id = cs.section_id
                                    JOIN users u ON e.student_id = u.user_id
                                    JOIN students s ON u.user_id = s.student_id
                                    LEFT JOIN programs p ON s.program_id = p.program_id
                                    WHERE cs.course_id = ? 
                                    AND cs.academic_year = ? 
                                    AND (cs.semester = ? OR cs.semester = ?)
                                    AND e.enrollment_status IN ('enrolled', 'pending', 'completed')
                                    ORDER BY u.last_name ASC, u.first_name ASC
                                ");
                                $stmtStu->execute([$selCourseId, $filterYear, $selSem, ($selSem == 1 ? 'First' : 'Second')]);
                                $serial = 1;
                                while ($stu = $stmtStu->fetch()): ?>
                                    <tr>
                                        <td><?= $serial++ ?></td>
                                        <td><code><?= htmlspecialchars($stu['student_number']) ?></code></td>
                                        <td><strong><?= htmlspecialchars($stu['first_name'] . ' ' . $stu['last_name']) ?></strong></td>
                                        <td><?= htmlspecialchars($stu['program_name'] ?? 'N/A') ?></td>
                                        <td>Level <?= $stu['current_year'] ?></td>
                                    </tr>
                                <?php endwhile; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php endif; ?>

        <?php elseif ($section === 'enrollments'): ?>
            <?php 
            $selectedLevel = $_GET['level'] ?? '';
            $selectedCourse = $_GET['course_id'] ?? '';
            ?>
            <div class="card-header" style="padding:0; border:none; margin-bottom:32px; display:flex; justify-content:space-between; align-items:flex-end; flex-wrap:wrap; gap:20px;">
                <div>
                    <h2 class="card-title" style="font-size:2rem; margin:0; color:var(--primary);"><i class="fas fa-user-edit"></i> Enrollment Manager</h2>
                    <p class="text-muted" style="margin-top:5px;">Administrative override for student course assignments.</p>
                </div>
                
                <form method="GET" action="dashboard.php" class="filter-bar-modern" style="display:flex; gap:15px; background: white; padding: 10px 20px; border-radius: 16px; border: 1px solid var(--border); box-shadow: var(--shadow-sm); align-items:center; flex-wrap:wrap;">
                    <input type="hidden" name="section" value="enrollments">
                    
                    <div class="filter-item-modern">
                        <label style="display:block; font-size:0.75rem; font-weight:700; color:var(--text-muted); text-transform:uppercase; margin-bottom:4px; letter-spacing:0.5px;">Level</label>
                        <div style="position:relative;">
                            <i class="fas fa-layer-group" style="position:absolute; left:12px; top:50%; transform:translateY(-50%); color:var(--accent); font-size:0.9rem;"></i>
                            <select name="level" onchange="this.form.submit()" class="form-select-modern" style="padding: 10px 12px 10px 35px; border-radius: 10px; border: 1px solid #e2e8f0; background: #f8fafc; font-size: 0.9rem; font-weight:600; color: var(--primary); min-width: 120px; cursor:pointer; outline:none; transition:all 0.2s;">
                                <option value="">All Levels</option>
                                <?php 
                                foreach ([1, 2, 3, 4] as $l) {
                                    $sel = ($selectedLevel == $l) ? 'selected' : '';
                                    echo "<option value=\"$l\" $sel>Level " . ($l) . "</option>";
                                }
                                ?>
                            </select>
                        </div>
                    </div>

                    <div style="height:35px; width:1px; background:#e2e8f0; margin-top:15px;"></div>

                    <div class="filter-item-modern">
                        <label style="display:block; font-size:0.75rem; font-weight:700; color:var(--text-muted); text-transform:uppercase; margin-bottom:4px; letter-spacing:0.5px;">Semester</label>
                        <div style="position:relative;">
                            <i class="fas fa-calendar-alt" style="position:absolute; left:12px; top:50%; transform:translateY(-50%); color:var(--accent); font-size:0.9rem;"></i>
                            <select name="sem" onchange="this.form.submit()" class="form-select-modern" style="padding: 10px 12px 10px 35px; border-radius: 10px; border: 1px solid #e2e8f0; background: #f8fafc; font-size: 0.9rem; font-weight:600; color: var(--primary); min-width: 140px; cursor:pointer; outline:none; transition:all 0.2s;">
                                <?php 
                                $semMap = ['1' => 'First', '2' => 'Second'];
                                foreach ($semMap as $val => $label) {
                                    $sel = ($filterSem == $val) ? 'selected' : '';
                                    echo "<option value=\"$val\" $sel>$label Sem</option>";
                                }
                                ?>
                            </select>
                        </div>
                    </div>

                    <div style="height:35px; width:1px; background:#e2e8f0; margin-top:15px;"></div>

                    <div class="filter-item-modern">
                        <label style="display:block; font-size:0.75rem; font-weight:700; color:var(--text-muted); text-transform:uppercase; margin-bottom:4px; letter-spacing:0.5px;">Course Selection</label>
                        <div style="position:relative;">
                            <i class="fas fa-book-open" style="position:absolute; left:12px; top:50%; transform:translateY(-50%); color:var(--accent); font-size:0.9rem;"></i>
                            <select name="course_id" onchange="this.form.submit()" class="form-select-modern" style="padding: 10px 12px 10px 35px; border-radius: 10px; border: 1px solid #e2e8f0; background: #f8fafc; font-size: 0.9rem; font-weight:600; color: var(--primary); min-width: 280px; cursor:pointer; outline:none; transition:all 0.2s;">
                                <option value="">Select a Course</option>
                                <?php 
                                $courseSql = "
                                    SELECT DISTINCT c.course_id, c.course_code, c.course_name 
                                    FROM courses c
                                    JOIN class_sections cs ON c.course_id = cs.course_id
                                    WHERE cs.academic_year = ? AND (cs.semester = ? OR cs.semester = ?)
                                      AND UPPER(c.course_code) NOT LIKE 'AN%'
                                      AND UPPER(c.course_code) NOT LIKE 'PH%'
                                ";
                                $courseParams = [$filterYear, $filterSemInt, $filterSem];
                                if ($selectedLevel) {
                                    $courseSql .= " AND (c.course_level / 100) = ?";
                                    $courseParams[] = (int)$selectedLevel;
                                }
                                $courseSql .= " ORDER BY c.course_code";
                                $stmtCourses = $pdo->prepare($courseSql);
                                $stmtCourses->execute($courseParams);
                                while ($c = $stmtCourses->fetch()) {
                                    $sel = ($selectedCourse == $c['course_id']) ? 'selected' : '';
                                    echo "<option value=\"{$c['course_id']}\" $sel>" . htmlspecialchars($c['course_code'] . ' - ' . $c['course_name']) . "</option>";
                                }
                                ?>
                            </select>
                        </div>
                    </div>

                    <div style="height:35px; width:1px; background:#e2e8f0; margin-top:15px;"></div>

                    <div class="filter-item-modern" style="flex:1; min-width:200px;">
                        <label style="display:block; font-size:0.75rem; font-weight:700; color:var(--text-muted); text-transform:uppercase; margin-bottom:4px; letter-spacing:0.5px;">Quick Search</label>
                        <div style="position:relative;">
                            <i class="fas fa-search" style="position:absolute; left:12px; top:50%; transform:translateY(-50%); color:var(--accent); font-size:0.9rem;"></i>
                            <input type="text" id="enrollmentSearch" placeholder="Search name or matricule..." style="width:100%; padding: 10px 12px 10px 35px; border-radius: 10px; border: 1px solid #e2e8f0; background: #f8fafc; font-size: 0.9rem; font-weight:600; color: var(--primary); outline:none; transition:all 0.2s;">
                        </div>
                    </div>
                </form>
            </div>

            <?php if ($selectedCourse): ?>
                <section class="content-card">
                    <div class="table-wrapper">
                        <table class="ea-table">
                            <thead>
                                <tr>
                                    <th>#</th>
                                    <th>Matricule</th>
                                    <th>Student Name</th>
                                    <th>Program</th>
                                    <th>Status</th>
                                    <th>Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php
                                $stmtStu = $pdo->prepare("
                                    SELECT 
                                        e.enrollment_id,
                                        u.first_name, u.last_name, 
                                        u.user_id as student_id,
                                        s.student_number as matricule,
                                        p.program_name,
                                        p.program_id,
                                        s.current_year,
                                        e.enrollment_status
                                    FROM enrollments e
                                    JOIN class_sections cs ON e.section_id = cs.section_id
                                    JOIN users u ON e.student_id = u.user_id
                                    JOIN students s ON u.user_id = s.student_id
                                    LEFT JOIN programs p ON s.program_id = p.program_id
                                    WHERE cs.course_id = ? AND cs.academic_year = ? AND (cs.semester = ? OR cs.semester = ?)
                                    ORDER BY u.last_name ASC, u.first_name ASC
                                ");
                                $stmtStu->execute([$selectedCourse, $filterYear, $filterSemInt, $filterSem]);
                                $serial = 1;
                                while ($stu = $stmtStu->fetch()) {
                                    echo '<tr class="enrollment-row">';
                                    echo '<td><span style="display:inline-flex; width:28px; height:28px; background:#f1f5f9; color:var(--text-muted); border-radius:8px; align-items:center; justify-content:center; font-size:0.8rem; font-weight:700;">' . $serial++ . '</span></td>';
                                    echo '<td class="col-matricule"><code style="background:#f1f5f9; padding:4px 8px; border-radius:6px; color:var(--accent); font-weight:700;">' . htmlspecialchars($stu['matricule']) . '</code></td>';
                                    echo '<td class="col-name"><div style="font-weight:700; color:var(--primary); font-size:1rem;">' . htmlspecialchars($stu['first_name'] . ' ' . $stu['last_name']) . '</div></td>';
                                    echo '<td><div style="font-weight:500; color:var(--text-secondary);"><i class="fas fa-graduation-cap" style="color:#cbd5e0; margin-right:5px;"></i>' . htmlspecialchars($stu['program_name'] ?? 'N/A') . '</div></td>';
                                    echo '<td><span class="status-' . $stu['enrollment_status'] . '" style="padding:6px 12px; border-radius:10px; font-size:0.75rem; font-weight:700; text-transform:uppercase; letter-spacing:0.5px;">' . ucfirst($stu['enrollment_status']) . '</span></td>';
                                    echo '<td style="text-align:right;">
                                            <button class="btn-modern-action" onclick="openReassignModal(\'' . $stu['enrollment_id'] . '\', \'' . $stu['first_name'] . ' ' . $stu['last_name'] . '\', \'' . $stu['program_id'] . '\', \'' . $stu['current_year'] . '\')" style="background:var(--accent); color:white; border:none; padding:8px 20px; border-radius:10px; font-weight:600; font-size:0.85rem; cursor:pointer; transition:all 0.2s; box-shadow: 0 4px 6px -1px rgba(102, 126, 234, 0.2);">
                                                <i class="fas fa-exchange-alt"></i> Reassign
                                            </button>
                                          </td>';
                                    echo '</tr>';
                                }
                                ?>
                            </tbody>
                        </table>
                    </div>
                </section>

                <!-- Reassign Modal -->
                <div id="reassignModal" class="modal-overlay" style="display:none; position: fixed; inset: 0; background: rgba(0,0,0,0.5); z-index: 9999; justify-content: center; align-items: center; padding: 20px;">
                    <div style="background: white; border-radius: 15px; width: 100%; max-width: 500px; padding: 30px; box-shadow: 0 10px 25px rgba(0,0,0,0.1);">
                        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom: 20px;">
                            <h3 style="margin:0; color:var(--primary);"><i class="fas fa-exchange-alt"></i> Reassign Course</h3>
                            <button onclick="closeReassignModal()" style="background:none; border:none; font-size:1.5rem; cursor:pointer; color:#94a3b8;">&times;</button>
                        </div>
                        <p style="margin-bottom: 20px; color:#475569;">Reassigning <strong><span id="targetStudentName"></span></strong> to a new course.</p>
                        
                        <form method="POST">
                            <input type="hidden" name="enrollment_id" id="reassignEnrollmentId">
                            <input type="hidden" name="reassign_student_course" value="1">
                            
                            <div class="form-group" style="margin-bottom: 25px;">
                                <label style="display:block; margin-bottom:8px; font-weight:600; color:#1e293b;">Select New Course:</label>
                                <select name="target_section_id" id="targetSectionId" style="width:100%; padding:12px; border:1px solid #e2e8f0; border-radius:10px; font-size:0.95rem;" required>
                                    <!-- Populated via JS -->
                                </select>
                            </div>
                            
                            <div style="text-align:right;">
                                <button type="button" onclick="closeReassignModal()" class="btn btn-outline" style="margin-right:10px;">Cancel</button>
                                <button type="submit" class="btn btn-primary" style="background:var(--accent); border:none; padding:12px 24px; border-radius:10px; color:white; font-weight:600; cursor:pointer;">Confirm Reassignment</button>
                            </div>
                        </form>
                    </div>
                </div>

                <script>
                function openReassignModal(enrollmentId, name, programId, level) {
                    document.getElementById('reassignEnrollmentId').value = enrollmentId;
                    document.getElementById('targetStudentName').innerText = name;
                    
                    const select = document.getElementById('targetSectionId');
                    select.innerHTML = '<option value="">Loading courses...</option>';
                    
                    document.getElementById('reassignModal').style.display = 'flex';
                    
                    // Fetch available courses for this program and level
                    fetch(`dashboard.php?action=get_available_courses&program_id=${programId}&level=${level}`)
                        .then(res => res.json())
                        .then(data => {
                            select.innerHTML = '';
                            if (data.length === 0) {
                                select.innerHTML = '<option value="">No alternative courses found</option>';
                            } else {
                                data.forEach(c => {
                                    const opt = document.createElement('option');
                                    opt.value = c.section_id;
                                    opt.innerText = `${c.course_code} - ${c.course_name}`;
                                    select.appendChild(opt);
                                });
                            }
                        });
                }
                function closeReassignModal() {
                    document.getElementById('reassignModal').style.display = 'none';
                }

                // Enrollment Search Logic
                document.getElementById('enrollmentSearch')?.addEventListener('input', function(e) {
                    const term = e.target.value.toLowerCase();
                    const rows = document.querySelectorAll('.enrollment-row');
                    rows.forEach(row => {
                        const matricule = row.querySelector('.col-matricule').textContent.toLowerCase();
                        const name = row.querySelector('.col-name').textContent.toLowerCase();
                        if (matricule.includes(term) || name.includes(term)) {
                            row.style.display = '';
                        } else {
                            row.style.display = 'none';
                        }
                    });
                });
                </script>
            <?php else: ?>
                <div style="text-align:center; padding: 60px; background: white; border-radius: 20px; box-shadow: var(--shadow-sm);">
                    <i class="fas fa-search" style="font-size: 3rem; color: #e2e8f0; margin-bottom: 20px;"></i>
                    <h3 style="color: #64748b;">Select a Level and Course to manage student assignments.</h3>
                </div>
            <?php endif; ?>
        <?php endif; ?>

    </main>
</div>

<script>
document.addEventListener('DOMContentLoaded', () => {
    // --- Batch summation logic ---
    document.querySelectorAll('.student-row').forEach(row => {
        const attInp = row.querySelector('.att-input');
        const caInp = row.querySelector('.ca-input');
        const examInp = row.querySelector('.exam-input');
        const totalSpan = row.querySelector('.live-total');
        const pill = row.querySelector('.grade-pill');
        
        const updateRow = () => {
            const aVal = parseFloat(attInp.value) || 0;
            const cVal = parseFloat(caInp.value) || 0;
            const eVal = examInp.value.trim();
            
            if (eVal === '') {
                totalSpan.textContent = (aVal + cVal).toFixed(2);
                pill.textContent = '';
                pill.className = 'grade-pill';
                return;
            }

            const e = parseFloat(eVal) || 0;
            const total = aVal + cVal + e;
            totalSpan.textContent = total.toFixed(2);
            
            let g = 'F';
            if (total >= 80) g = 'A';
            else if (total >= 70) g = 'B+';
            else if (total >= 60) g = 'B';
            else if (total >= 55) g = 'C+';
            else if (total >= 50) g = 'C';
            else if (total >= 45) g = 'D';
            else if (total >= 35) g = 'E';
            
            pill.textContent = g;
            pill.className = 'grade-pill grade-' + g.replace('+', 'plus');
        };

        if (attInp) attInp.addEventListener('input', updateRow);
        if (caInp) caInp.addEventListener('input', updateRow);
        if (examInp) examInp.addEventListener('input', updateRow);
    });

    // --- EA Sidebar Toggle Logic ---
    const sidebar = document.querySelector('.sidebar');
    const toggleBtn = document.getElementById('sidebarToggle');
    const overlay = document.getElementById('sidebarOverlay');
    
    function toggleSidebar(e) {
        if (e) {
            e.preventDefault();
            e.stopPropagation();
        }
        console.log('Sidebar toggle event triggered');
        
        if (sidebar) sidebar.classList.toggle('active');
        if (overlay) overlay.classList.toggle('active');
        
        const isActive = sidebar && sidebar.classList.contains('active');
        document.body.style.overflow = isActive ? 'hidden' : '';
    }

    if (toggleBtn) {
        toggleBtn.addEventListener('click', toggleSidebar);
    }

    if (overlay) {
        overlay.addEventListener('click', toggleSidebar);
    }
});
</script>

<!-- Edit Timetable Modal -->
<div id="edit-timetable-modal" style="display:none; position:fixed; top:0; left:0; width:100%; height:100%; background:rgba(0,0,0,0.55); z-index:9999; justify-content:center; align-items:center;">
    <div style="background:#fff; padding:32px; border-radius:16px; width:92%; max-width:500px; position:relative; box-shadow: 0 25px 50px -12px rgba(0,0,0,0.25);">
        <button onclick="closeTimetableModal()" style="position:absolute; top:16px; right:16px; background:none; border:none; font-size:1.3rem; cursor:pointer; color:#64748b;">&times;</button>
        <h2 style="margin:0 0 24px 0; color:#1e293b; font-size:1.2rem;"><i class="fas fa-edit" style="color:#4f46e5; margin-right:8px;"></i> Edit Timetable Slot</h2>
        <form method="POST">
            <input type="hidden" name="update_resit_slot" value="1">
            <input type="hidden" name="slot_id" id="edit-slot-id">
            <div style="display:grid; grid-template-columns:1fr 1fr; gap:16px;">
                <div style="grid-column:span 2;">
                    <label style="font-size:0.85rem; font-weight:700; color:#475569; display:block; margin-bottom:4px;">Type</label>
                    <select name="rs_type" id="edit-rs-type" class="form-control" style="width:100%;">
                        <option value="semester">Semester (Weekly)</option>
                        <option value="resit">Re-Sit (Dated)</option>
                    </select>
                </div>
                <div style="grid-column:span 2;">
                    <label style="font-size:0.85rem; font-weight:700; color:#475569; display:block; margin-bottom:4px;">Course Code</label>
                    <input type="text" name="rs_course_id" id="edit-rs-course-id" class="form-control" style="width:100%;" required>
                </div>
                <div style="grid-column:span 2;" id="edit-slot-day-group">
                    <label style="font-size:0.85rem; font-weight:700; color:#475569; display:block; margin-bottom:4px;">Day (Weekly)</label>
                    <select name="rs_day" id="edit-rs-day" class="form-control" style="width:100%;">
                        <option value="Monday">Monday</option><option value="Tuesday">Tuesday</option>
                        <option value="Wednesday">Wednesday</option><option value="Thursday">Thursday</option>
                        <option value="Friday">Friday</option><option value="Saturday">Saturday</option>
                        <option value="Sunday">Sunday</option><option value="TBA">TBA</option>
                    </select>
                </div>
                <div style="grid-column:span 2;" id="edit-slot-date-group">
                    <label style="font-size:0.85rem; font-weight:700; color:#475569; display:block; margin-bottom:4px;">Exam Date</label>
                    <input type="date" name="rs_date" id="edit-rs-date" class="form-control" style="width:100%;">
                </div>
                <div>
                    <label style="font-size:0.85rem; font-weight:700; color:#475569; display:block; margin-bottom:4px;">Start Time</label>
                    <input type="time" name="rs_start" id="edit-rs-start" class="form-control" style="width:100%;" required>
                </div>
                <div>
                    <label style="font-size:0.85rem; font-weight:700; color:#475569; display:block; margin-bottom:4px;">End Time</label>
                    <input type="time" name="rs_end" id="edit-rs-end" class="form-control" style="width:100%;" required>
                </div>
                <div style="grid-column:span 2;">
                    <label style="font-size:0.85rem; font-weight:700; color:#475569; display:block; margin-bottom:4px;">Venue</label>
                    <input type="text" name="rs_venue" id="edit-rs-venue" class="form-control" style="width:100%;">
                </div>
            </div>
            <div style="margin-top:24px; display:flex; gap:10px;">
                <button type="submit" class="btn btn-primary" style="flex:1;">Save Changes</button>
                <button type="button" onclick="closeTimetableModal()" class="btn btn-outline" style="flex:1;">Cancel</button>
            </div>
        </form>
    </div>
</div>

<script>
function toggleAddSlotDate(val) {
    var dateGrp = document.getElementById('add-slot-date-group');
    var dayGrp = document.getElementById('add-slot-day-group');
    var dateInp = document.getElementById('add-rs-date');
    if (val === 'semester') {
        dateGrp.style.display = 'none'; dayGrp.style.display = 'block'; dateInp.removeAttribute('required');
    } else {
        dateGrp.style.display = 'block'; dayGrp.style.display = 'none'; dateInp.setAttribute('required', 'required');
    }
}

function toggleEditSlotDate(val) {
    var dateGrp = document.getElementById('edit-slot-date-group');
    var dayGrp = document.getElementById('edit-slot-day-group');
    var dateInp = document.getElementById('edit-rs-date');
    if (val === 'semester') {
        dateGrp.style.display = 'none'; dayGrp.style.display = 'block'; dateInp.removeAttribute('required');
    } else {
        dateGrp.style.display = 'block'; dayGrp.style.display = 'none'; dateInp.setAttribute('required', 'required');
    }
}

document.getElementById('edit-rs-type').addEventListener('change', function() { toggleEditSlotDate(this.value); });

function openTimetableEditModal(slot) {
    const modal = document.getElementById('edit-timetable-modal');
    if (!modal) return;
    document.getElementById('edit-slot-id').value = slot.id;
    document.getElementById('edit-rs-type').value = slot.type;
    document.getElementById('edit-rs-course-id').value = slot.course_id;
    
    if (slot.type === 'semester') {
        document.getElementById('edit-rs-day').value = slot.day_of_week || 'Monday';
        document.getElementById('edit-rs-date').value = '';
    } else {
        document.getElementById('edit-rs-date').value = slot.exam_date || '';
        document.getElementById('edit-rs-day').value = 'Monday';
    }
    
    toggleEditSlotDate(slot.type);
    document.getElementById('edit-rs-start').value = slot.start_time ? slot.start_time.substring(0,5) : '';
    document.getElementById('edit-rs-end').value = slot.end_time ? slot.end_time.substring(0,5) : '';
    document.getElementById('edit-rs-venue').value = slot.venue || '';
    modal.style.display = 'flex';
    document.body.style.overflow = 'hidden';
}

function closeTimetableModal() {
    const modal = document.getElementById('edit-timetable-modal');
    if (modal) modal.style.display = 'none';
    document.body.style.overflow = 'auto';
}
</script>

<!-- Birthday Modal -->
<?php if (!empty($todaysBirthdays)): ?>
<div class="birthday-overlay" id="birthdayOverlay" onclick="if(event.target===this)closeBirthdayModal()">
    <div class="birthday-modal">
        <div class="birthday-modal-content">
            <button class="birthday-close" onclick="closeBirthdayModal()">&times;</button>
            <div class="birthday-cake-icon" id="birthdayCakeIcon"><i class="fas fa-birthday-cake"></i></div>
            <div class="birthday-happy-text">Happy Birthday!</div>
            <div class="birthday-person-name" id="birthdayPersonName"></div>
            <div class="birthday-subtitle">Wish them a wonderful day!</div>
            <div class="birthday-dots" id="birthdayDots"></div>
            <div class="birthday-wish-area" id="birthdayWishArea">
                <textarea id="birthdayMessage" placeholder="Write your birthday wish..."></textarea>
                <div class="birthday-anon-toggle">
                    <label><span class="birthday-toggle-switch"><input type="checkbox" id="birthdayAnonToggle"><span class="birthday-toggle-slider"></span></span> Send anonymously</label>
                </div>
            </div>
            <div class="birthday-wish-sent" id="birthdayWishSent" style="display:none;">
                <div class="check-icon"><i class="fas fa-check"></i></div>
                <h3>Wish Sent!</h3>
                <p>Your birthday wish has been delivered 🎉</p>
            </div>
            <div class="birthday-already-wished" id="birthdayAlreadyWished" style="display:none;">
                <i class="fas fa-heart"></i> You've already wished this person today!
            </div>
            <div class="birthday-actions" id="birthdayActions">
                <button class="birthday-btn-wish birthday-btn-send" id="birthdaySendBtn" onclick="sendBirthdayWish()"><i class="fas fa-paper-plane"></i> Send Wishes</button>
                <button class="birthday-btn-wish birthday-btn-whatsapp" onclick="var bp=birthdayState.birthdays[birthdayState.currentIndex]; if(bp) openShareCard(bp.user_id, bp.first_name);"><i class="fab fa-whatsapp"></i></button>
            </div>
            <button class="birthday-btn-skip" id="birthdaySkipBtn" onclick="nextBirthday()">Close</button>
        </div>
    </div>
</div>
<?php endif; ?>

<script src="../assets/js/birthday.js"></script>
<script>
var birthdayAlreadySent = <?php echo json_encode($hasAlreadyWishedMap); ?>;
initBirthday(
    <?php echo json_encode($todaysBirthdays); ?>,
    <?php echo $myBirthday ? 'true' : 'false'; ?>,
    <?php echo json_encode($myBirthdayWishes); ?>
);
</script>

</body>
</html>


