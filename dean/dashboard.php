<?php
require_once '../includes/db.php';
require_once '../includes/auth.php';

// Require dean role
requireRole('dean');

// Identify user
$stmt = $pdo->prepare("SELECT * FROM users WHERE user_id = ?");
$stmt->execute([$_SESSION['user_id']]);
$user = $stmt->fetch();

if (!$user) {
    header("Location: ../index.php");
    exit();
}

$staffId = $user['user_id'];
$deanName = ($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? '');
$facultyId = $user['faculty_id'] ?? null;

// Ensure we have a staff record and faculty ID
try {
    $stmtS = $pdo->prepare("SELECT s.*, d.department_name, d.faculty_id as staff_faculty_id FROM staff s LEFT JOIN departments d ON s.department_id = d.department_id WHERE s.staff_id = ?");
    $stmtS->execute([$staffId]);
    $staff = $stmtS->fetch();
    if ($staff && !$facultyId) {
        $facultyId = $staff['staff_faculty_id'];
    }
} catch (Exception $e) { $staff = null; }

if (!$facultyId) {
    // Fallback search for a department they might be in
    try {
        $stmtD = $pdo->prepare("SELECT faculty_id FROM departments LIMIT 1");
        $stmtD->execute();
        $facultyId = $stmtD->fetchColumn();
    } catch (Exception $e) {}
}

// Force first-time password setup
if ($user['needs_password_reset']) {
    header("Location: setup_password.php");
    exit();
}

$section = $_GET['section'] ?? 'dashboard.php';
$title = 'Dean Dashboard - University Management System';
$css_file = 'dean-dashboard.css';
$extra_css = '<link rel="stylesheet" href="../assets/css/search.css"><link rel="stylesheet" href="../assets/css/birthday.css?v=' . time() . '">';

// Load global academic settings (set by admin)
$globalSem  = 'First';
$globalYear = '2025/2026';
try {
    $sysRows = $pdo->query("SELECT setting_key, setting_value FROM system_settings")->fetchAll(PDO::FETCH_KEY_PAIR);
    $globalSem  = $sysRows['current_semester'] ?? 'First';
    $globalYear = $sysRows['academic_year'] ?? '2025/2026';
} catch (Exception $e) { /* ignore */ }

// Determine variables for course filtering by staff
$filterYear = $_GET['year'] ?? $globalYear;
$filterSem  = $_GET['sem'] ?? $globalSem;
// Normalize semester to integer string '1' or '2'
$filterSem  = (strpos(strtolower($filterSem), 'second') !== false || $filterSem == '2') ? '2' : '1';
$filterSemInt = (int)$filterSem;

// Fetch distinct years for this faculty
$yStmt = $pdo->prepare("SELECT DISTINCT academic_year FROM class_sections WHERE faculty_id = ? ORDER BY academic_year DESC");
$yStmt->execute([$facultyId]);
$years = $yStmt->fetchAll(PDO::FETCH_COLUMN);
if (!in_array($globalYear, $years)) $years[] = $globalYear;
rsort($years);

// Initialize status messages
$msg = $success_msg = $error_msg = '';

// Handle messages from PRG redirects
if (isset($_GET['success'])) {
    if ($_GET['success'] === 'results_saved') $success_msg = "Attendance and CA marks saved successfully!";
    if ($_GET['success'] === 'password_updated') $success_msg = "Password updated successfully!";
}
if (isset($_GET['posted'])) $success_msg = "Announcement posted successfully!";
if (isset($_GET['updated'])) $success_msg = "Announcement updated successfully!";
if (isset($_GET['deleted'])) $success_msg = "Announcement deleted successfully.";
if (isset($_GET['bulk_deleted'])) $success_msg = "Selected announcements deleted successfully.";
if (isset($_GET['uploaded'])) $success_msg = "Material uploaded successfully!";
if (isset($_GET['deleted_material'])) $success_msg = "Material deleted successfully.";

if (isset($_SESSION['error_msg'])) {
    $error_msg = $_SESSION['error_msg'];
    unset($_SESSION['error_msg']);
}
$stats = [
    'courses' => 0,
    'students' => 0,
    'results_pending' => 0
];

// Handle Batch Result Submission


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
            $stmt->execute([$user['user_id']]);
            $hash = $stmt->fetchColumn();
            
            if (password_verify($current_pw, $hash)) {
                $new_hash = password_hash($new_pw, PASSWORD_DEFAULT);
                $pdo->prepare("UPDATE users SET password_hash = ?, needs_password_reset = 0 WHERE user_id = ?")->execute([$new_hash, $user['user_id']]);
                header("Location: dashboard.php?section=profile&success=password_updated");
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

// Handle Announcement Submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_announcement'])) {
    $title = $_POST['title'];
    $content = $_POST['content'];
    $courseIds = $_POST['course_ids'] ?? [];
    $expires_at = !empty($_POST['expires_at']) ? $_POST['expires_at'] : null;
    
    try {
        $pdo->beginTransaction();
        
        $stmt = $pdo->prepare("INSERT INTO announcements (announcement_id, title, content, author_id, is_published, created_at, expires_at) VALUES (UUID(), ?, ?, ?, 1, NOW(), ?)");
        $stmt->execute([$title, $content, $_SESSION['user_id'], $expires_at]);
        
        $annId = $pdo->query("SELECT announcement_id FROM announcements WHERE author_id = '" . $_SESSION['user_id'] . "' ORDER BY created_at DESC LIMIT 1")->fetchColumn();

        if (!empty($courseIds)) {
            $stmtCourse = $pdo->prepare("INSERT INTO announcement_courses (announcement_id, course_id) VALUES (?, ?)");
            foreach ($courseIds as $cid) {
                if (!empty($cid)) {
                    $stmtCourse->execute([$annId, $cid]);
                }
            }
        }
        
        $pdo->commit();
        header("Location: dashboard.php?section=announcements&posted=1");
        exit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $_SESSION['error_msg'] = "Error posting announcement: " . $e->getMessage();
        header("Location: dashboard.php?section=announcements");
        exit();
    }
}

// Handle Announcement Deletion
if (isset($_GET['delete_announcement'])) {
    $annId = $_GET['delete_announcement'];
    try {
        $pdo->beginTransaction();
        // Delete dependent records first
        $pdo->prepare("DELETE FROM announcement_courses WHERE announcement_id = ?")->execute([$annId]);
        $pdo->prepare("DELETE FROM announcement_reads WHERE announcement_id = ?")->execute([$annId]);
        $pdo->prepare("DELETE FROM announcement_roles WHERE announcement_id = ?")->execute([$annId]);
        
        // Delete announcement
        $pdo->prepare("DELETE FROM announcements WHERE announcement_id = ? AND author_id = ?")->execute([$annId, $_SESSION['user_id']]);
        $pdo->commit();
        header("Location: dashboard.php?section=announcements&deleted=1");
        exit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $_SESSION['error_msg'] = "Error deleting announcement: " . $e->getMessage();
        header("Location: dashboard.php?section=announcements");
        exit();
    }
}
// Handle Announcement Edit
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['edit_announcement'])) {
    $annId = $_POST['announcement_id'];
    $title = $_POST['title'];
    $content = $_POST['content'];
    $courseIds = $_POST['course_ids'] ?? [];
    $expires_at = !empty($_POST['expires_at']) ? $_POST['expires_at'] : null;

    try {
        $pdo->beginTransaction();
        
        // Update announcement
        $stmt = $pdo->prepare("UPDATE announcements SET title = ?, content = ?, expires_at = ? WHERE announcement_id = ? AND author_id = ?");
        $stmt->execute([$title, $content, $expires_at, $annId, $_SESSION['user_id']]);
        
        // Update targets (Sync)
        $pdo->prepare("DELETE FROM announcement_courses WHERE announcement_id = ?")->execute([$annId]);
        if (!empty($courseIds)) {
            $stmtCourse = $pdo->prepare("INSERT INTO announcement_courses (announcement_id, course_id) VALUES (?, ?)");
            foreach ($courseIds as $cid) {
                if (!empty($cid)) {
                    $stmtCourse->execute([$annId, $cid]);
                }
            }
        }
        
        $pdo->commit();
        header("Location: dashboard.php?section=announcements&updated=1");
        exit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $_SESSION['error_msg'] = "Error updating announcement: " . $e->getMessage();
        header("Location: dashboard.php?section=announcements");
        exit();
    }
}

// Handle Bulk Announcement Deletion
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['bulk_delete_announcements'])) {
    $ann_ids = $_POST['ann_ids'] ?? [];
    if (!empty($ann_ids)) {
        try {
            $pdo->beginTransaction();
            foreach ($ann_ids as $id) {
                // Delete dependent records
                $pdo->prepare("DELETE FROM announcement_courses WHERE announcement_id = ?")->execute([$id]);
                $pdo->prepare("DELETE FROM announcement_reads WHERE announcement_id = ?")->execute([$id]);
                $pdo->prepare("DELETE FROM announcement_roles WHERE announcement_id = ?")->execute([$id]);
                
                // Delete announcement
                $pdo->prepare("DELETE FROM announcements WHERE announcement_id = ? AND author_id = ?")->execute([$id, $staffId]);
            }
            $pdo->commit();
            header("Location: dashboard.php?section=announcements&bulk_deleted=1");
            exit();
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $_SESSION['error_msg'] = "Error during bulk delete: " . $e->getMessage();
            header("Location: dashboard.php?section=announcements");
            exit();
        }
    } else {
        header("Location: dashboard.php?section=announcements");
        exit();
    }
}


// ─── Dean: AJAX - Get Available Courses for Reassignment ────────────────────
if (isset($_GET['action']) && $_GET['action'] === 'get_available_courses') {
    header('Content-Type: application/json');
    $programId = $_GET['program_id'] ?? '';
    $level = intval($_GET['level'] ?? 1);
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

// ─── Dean: Full Exam Score Entry (EA-style) ──────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['batch_save_results'])) {
    $results   = $_POST['results'] ?? [];
    $sectionId = $_POST['section_id'] ?? null;
    try {
        $pdo->beginTransaction();
        $pdo->prepare("UPDATE courses c JOIN class_sections cs ON c.course_id = cs.course_id SET c.has_practical = 0 WHERE cs.section_id = ?")->execute([$sectionId]);
        $stmtCourse = $pdo->prepare("SELECT c.credits FROM class_sections cs JOIN courses c ON cs.course_id = c.course_id WHERE cs.section_id = ?");
        $stmtCourse->execute([$sectionId]);
        $courseCredits = (int)($stmtCourse->fetchColumn() ?: 0);
        $stmtUpdate = $pdo->prepare("
            INSERT INTO enrollments (enrollment_id, student_id, section_id, attendance_score, ca_score, practicals_score, exam_score, total_score, grade, grade_points, credits_earned, enrollment_status)
            VALUES (UUID(), ?, ?, ?, ?, 0, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                attendance_score  = VALUES(attendance_score),
                ca_score          = VALUES(ca_score),
                practicals_score  = 0,
                exam_score        = VALUES(exam_score),
                total_score       = VALUES(total_score),
                grade             = VALUES(grade),
                grade_points      = VALUES(grade_points),
                credits_earned    = VALUES(credits_earned),
                enrollment_status = VALUES(enrollment_status)
        ");
        foreach ($results as $studentId => $scores) {
            $att_val  = ($scores['attendance_score'] !== '') ? (float)$scores['attendance_score'] : 0;
            $ca_val   = ($scores['ca_score'] !== '') ? (float)$scores['ca_score'] : 0;
            $exam_val = ($scores['exam_score'] !== '') ? (float)$scores['exam_score'] : null;
            $is_complete = ($exam_val !== null);
            $status = $is_complete ? 'completed' : 'pending';
            $total  = $att_val + $ca_val + ($exam_val ?? 0);
            if ($is_complete) {
                $grade = 'F'; $gp = 0.0;
                if ($total >= 80)     { $grade = 'A';  $gp = 4.0; }
                elseif ($total >= 70) { $grade = 'B+'; $gp = 3.5; }
                elseif ($total >= 60) { $grade = 'B';  $gp = 3.0; }
                elseif ($total >= 55) { $grade = 'C+'; $gp = 2.5; }
                elseif ($total >= 50) { $grade = 'C';  $gp = 2.0; }
                elseif ($total >= 45) { $grade = 'D';  $gp = 1.0; }
                elseif ($total >= 35) { $grade = 'E';  $gp = 0.5; }
                $earned = ($gp >= 1.0) ? $courseCredits : 0;
            } else { $grade = null; $gp = null; $earned = 0; }
            $stmtUpdate->execute([$studentId, $sectionId, $att_val, $ca_val, $exam_val, $total, $grade, $gp, $earned, $status]);
        }
        $pdo->commit();
        header("Location: dashboard.php?section=exam_results&success=results_saved");
        exit;
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $_SESSION['error_msg'] = "Error saving results: " . $e->getMessage();
        header("Location: dashboard.php?section=exam_results");
        exit;
    }
}

// ─── Dean: Reassign Student Course ──────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['reassign_student_course'])) {
    $enrollmentId    = $_POST['enrollment_id'];
    $targetSectionId = $_POST['target_section_id'];
    try {
        $stmtCheck = $pdo->prepare("SELECT COUNT(*) FROM enrollments e1 JOIN enrollments e2 ON e1.student_id = e2.student_id WHERE e1.enrollment_id = ? AND e2.section_id = ?");
        $stmtCheck->execute([$enrollmentId, $targetSectionId]);
        if ($stmtCheck->fetchColumn() > 0) {
            $_SESSION['error_msg'] = "Student is already enrolled in that section.";
        } else {
            $pdo->prepare("UPDATE enrollments SET section_id = ? WHERE enrollment_id = ?")->execute([$targetSectionId, $enrollmentId]);
            $_SESSION['success_msg'] = "Student course reassigned successfully!";
        }
    } catch (PDOException $e) {
        $_SESSION['error_msg'] = "Error reassigning: " . $e->getMessage();
    }
    header("Location: dashboard.php?section=enrollments");
    exit;
}

// ─── Dean: Save Course (Create / Edit) ──────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_course'])) {
    $courseId      = trim($_POST['course_id'] ?? '');
    $courseCode    = trim($_POST['course_code']);
    $courseName    = trim($_POST['course_name']);
    $credits       = intval($_POST['credits'] ?? 3);
    $courseLevel   = intval($_POST['course_level'] ?? 100);
    $departmentId  = trim($_POST['department_id']);
    try {
        if ($courseId) {
            $pdo->prepare("UPDATE courses SET course_code=?, course_name=?, credits=?, course_level=?, department_id=? WHERE course_id=?")->execute([$courseCode, $courseName, $credits, $courseLevel, $departmentId, $courseId]);
            $_SESSION['success_msg'] = "Course updated successfully!";
        } else {
            $pdo->prepare("INSERT INTO courses (course_id, course_code, course_name, credits, course_level, department_id) VALUES (UUID(),?,?,?,?,?)")->execute([$courseCode, $courseName, $credits, $courseLevel, $departmentId]);
            $_SESSION['success_msg'] = "Course created successfully!";
        }
    } catch (PDOException $e) {
        $_SESSION['error_msg'] = "Error saving course: " . $e->getMessage();
    }
    header("Location: dashboard.php?section=manage_courses");
    exit;
}

// ─── Dean: Delete Course ─────────────────────────────────────────────────────
if (isset($_GET['delete_course'])) {
    $dCourseId = $_GET['delete_course'];
    try {
        $check = $pdo->prepare("SELECT COUNT(*) FROM class_sections WHERE course_id = ?");
        $check->execute([$dCourseId]);
        if ($check->fetchColumn() > 0) {
            $_SESSION['error_msg'] = "Cannot delete: course has existing sections/enrollments.";
        } else {
            $pdo->prepare("DELETE FROM courses WHERE course_id = ?")->execute([$dCourseId]);
            $_SESSION['success_msg'] = "Course deleted.";
        }
    } catch (PDOException $e) {
        $_SESSION['error_msg'] = "Error deleting course: " . $e->getMessage();
    }
    header("Location: dashboard.php?section=manage_courses");
    exit;
}

// ─── Dean: Assign Lecturer to Section ───────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['assign_lecturer'])) {
    $courseId  = trim($_POST['course_id']);
    $lecturerId = trim($_POST['lecturer_id']);
    $semInt    = $filterSemInt;
    $yr        = $filterYear;
    try {
        // Upsert section: if section exists for this course+year+sem, update lecturer; else create
        $existStmt = $pdo->prepare("SELECT section_id FROM class_sections WHERE course_id=? AND academic_year=? AND (semester=? OR semester=?)");
        $existStmt->execute([$courseId, $yr, $semInt, $filterSem]);
        $existingSection = $existStmt->fetchColumn();
        if ($existingSection) {
            $pdo->prepare("UPDATE class_sections SET faculty_id=? WHERE section_id=?")->execute([$lecturerId, $existingSection]);
        } else {
            $pdo->prepare("INSERT INTO class_sections (section_id, course_id, faculty_id, academic_year, semester, max_students) VALUES (UUID(),?,?,?,?,100)")->execute([$courseId, $lecturerId, $yr, $semInt]);
        }
        $_SESSION['success_msg'] = "Lecturer assigned successfully!";
    } catch (PDOException $e) {
        $_SESSION['error_msg'] = "Error assigning lecturer: " . $e->getMessage();
    }
    header("Location: dashboard.php?section=assign_lecturer");
    exit;
}

// ─── Dean: Unassign Lecturer from Section ───────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['unassign_lecturer'])) {
    $sectionId = trim($_POST['section_id']);
    try {
        // We delete the section record entirely as "unassigning" in this architecture 
        // means removing the link between course, lecturer, year and semester.
        // If there are enrollments, we should probably warn or block, but for now we follow simple unassign.
        $pdo->prepare("DELETE FROM class_sections WHERE section_id = ?")->execute([$sectionId]);
        $_SESSION['success_msg'] = "Lecturer unassigned successfully!";
    } catch (PDOException $e) {
        $_SESSION['error_msg'] = "Error unassigning lecturer: " . $e->getMessage();
    }
    header("Location: dashboard.php?section=assign_lecturer");
    exit;
}

// ─── Handle flash messages from PRG ─────────────────────────────────────────
if (isset($_SESSION['success_msg'])) { $success_msg = $_SESSION['success_msg']; unset($_SESSION['success_msg']); }
if (isset($_SESSION['error_msg']))   { $error_msg   = $_SESSION['error_msg'];   unset($_SESSION['error_msg']);   }



try {
    if ($facultyId) {
        
        // Count all active courses in this faculty for current session
        $stmtC = $pdo->prepare("
            SELECT COUNT(DISTINCT c.course_id) 
            FROM courses c
            JOIN departments d ON c.department_id = d.department_id
            JOIN class_sections cs ON c.course_id = cs.course_id
            WHERE d.faculty_id = ? AND cs.academic_year = ? AND (cs.semester = ? OR cs.semester = ?)
        ");
        $stmtC->execute([$facultyId, $filterYear, $filterSemInt, $filterSem]);
        $stats['courses'] = (int)$stmtC->fetchColumn();
        
        // Count total enrollments in this faculty for current session/sem
        $stmtS = $pdo->prepare("
            SELECT COUNT(*)
            FROM enrollments e
            JOIN class_sections cs ON e.section_id = cs.section_id
            JOIN courses c ON cs.course_id = c.course_id
            JOIN departments d ON c.department_id = d.department_id
            WHERE d.faculty_id = ? AND cs.academic_year = ? AND (cs.semester = ? OR cs.semester = ?)
        ");
        $stmtS->execute([$facultyId, $filterYear, $filterSemInt, $filterSem]);
        $stats['students'] = (int)$stmtS->fetchColumn();

        // Count pending results in this faculty
        $stmtP = $pdo->prepare("
            SELECT COUNT(*)
            FROM enrollments e
            JOIN class_sections cs ON e.section_id = cs.section_id
            JOIN courses c ON cs.course_id = c.course_id
            JOIN departments d ON c.department_id = d.department_id
            WHERE d.faculty_id = ? AND cs.academic_year = ? AND (cs.semester = ? OR cs.semester = ?)
            AND (e.grade IS NULL OR e.grade = '')
        ");
        $stmtP->execute([$facultyId, $filterYear, $filterSemInt, $filterSem]);
        $stats['results_pending'] = (int)$stmtP->fetchColumn();
    }
} catch (PDOException $e) {
    // Fail silently
}

// Birthday feature
require_once '../includes/birthday_helper.php';
$deanUserId = $user['user_id'] ?? $_SESSION['user_id'];
$todaysBirthdays = getTodaysBirthdays($pdo, $deanUserId);
$myBirthday = isBirthdayToday($pdo, $deanUserId);
$myBirthdayWishes = $myBirthday ? getBirthdayWishes($pdo, $deanUserId) : [];
$myBirthdayWishCount = count($myBirthdayWishes);
$hasAlreadyWishedMap = [];
foreach ($todaysBirthdays as $bp) {
    $hasAlreadyWishedMap[$bp['user_id']] = hasAlreadyWished($pdo, $deanUserId, $bp['user_id']);
}
?>
<?php include '../templates/header.php'; ?>
<script>
// Standardized toggleSidebar function
function toggleSidebar(e) {
    if (e) {
        e.stopPropagation();
        e.preventDefault();
    }
    const sidebar = document.querySelector('.sidebar');
    const mainContent = document.querySelector('.main-content');
    const overlay = document.getElementById('sidebarOverlay');
    
    if (sidebar) sidebar.classList.toggle('active');
    if (mainContent) mainContent.classList.toggle('sidebar-active');
    if (overlay) overlay.classList.toggle('active');
}


// Global course details toggle
function toggleDetails(targetId, rowElement) {
    console.log('Toggling:', targetId);
    const detailsRow = document.getElementById(targetId);
    if (detailsRow) {
        const isActive = detailsRow.classList.contains('active');
        if (!isActive) {
            detailsRow.classList.add('active');
            rowElement.classList.add('active');
        } else {
            detailsRow.classList.remove('active');
            rowElement.classList.remove('active');
        }
    } else {
        console.error('Details row not found:', targetId);
    }
}
</script>
<div class="sidebar-overlay" id="sidebarOverlay"></div>

<?php include '../templates/sidebar_dean.php'; ?>

<!-- Main Content -->
<div class="main-content" id="mainContent">
    <!-- Top Bar -->
    <div class="top-bar">
        <button class="top-bar-toggle" id="sidebarToggle">

            <i class="fas fa-bars"></i>
        </button>
        <div class="page-title">
            <img src="../assets/images/CATUC_LOGO.webp" alt="CATUC Logo" style="height: 30px; margin-right: 10px; vertical-align: middle;">
            <span><?php 
                $titles = [
                    'dashboard.php' => 'Dean dashboard.php',
                    'exam_results' => 'Academic Grading',
                    'enrollments' => 'Enrollment Manager',
                    'student_courses' => 'Student-Course View',
                    'manage_courses' => 'Course Management',
                    'assign_lecturer' => 'Lecturer Assignment',
                    'announcements' => 'Announcements',
                    'profile' => 'My Profile'
                ];
                echo $titles[$section] ?? 'Dean dashboard.php';
            ?></span>
        </div>
        <div class="user-actions">
            
            <a href="../logout.php" class="btn btn-logout">
                <i class="fas fa-sign-out-alt"></i>
                Logout
            </a>
        </div>
    </div>

    <!-- Alert Messages -->
    <div class="alert-container" style="padding: 20px 20px 0 20px;">
        <?php if (!empty($success_msg)): ?>
            <div class="alert alert-success" style="display: block; margin-bottom: 0;"><?php echo $success_msg; ?></div>
        <?php endif; ?>
        <?php if (!empty($error_msg)): ?>
            <div class="alert alert-danger" style="display: block; margin-bottom: 0;"><?php echo $error_msg; ?></div>
        <?php endif; ?>
    </div>

    <?php if ($section === 'dashboard.php'): ?>
    <div id="dashboard-section" class="dashboard-content active">
        <div class="welcome-section">
            <div class="welcome-header">
                <h2 class="welcome-title">
                    <i class="fas fa-graduation-cap"></i>
                    Dean Console: <?= htmlspecialchars($deanName) ?>
                </h2>
                <p class="welcome-subtitle">Overview and academic management for the Faculty of <?= htmlspecialchars($deanFacultyName ?? 'Applied Sciences') ?></p>
            </div>
            
            <div class="quick-stats">
                <div class="stat-card">
                    <div class="stat-value"><i class="fas fa-book-open"></i> <?= number_format($stats['courses']); ?></div>
                    <div class="stat-label">Faculty Courses</div>
                </div>
                <div class="stat-card">
                    <div class="stat-value"><i class="fas fa-users-cog"></i> <?= number_format($stats['students']); ?></div>
                    <div class="stat-label">Total Enrollments</div>
                </div>
                <div class="stat-card">
                    <div class="stat-value" style="color: #fbbf24;"><i class="fas fa-hourglass-half"></i> <?= number_format($stats['results_pending']); ?></div>
                    <div class="stat-label">Grading Pending</div>
                </div>
                <div class="stat-card">
                    <div class="stat-value" style="color: #34d399;"><i class="fas fa-check-double"></i> <?= number_format($stats['results_completed'] ?? 0); ?></div>
                    <div class="stat-label">Completed Results</div>
                </div>
            </div>
        </div>

        <div class="cards-grid">
            <a href="dashboard.php?section=exam_results" class="info-card premium-action-card">
                <div class="card-icon"><i class="fas fa-file-signature"></i></div>
                <div class="card-body">
                    <div class="card-title">Academic Grading</div>
                    <div class="card-content">Manage and compute final results for all courses within your faculty.</div>
                </div>
            </a>

            <a href="dashboard.php?section=enrollments" class="info-card premium-action-card">
                <div class="card-icon"><i class="fas fa-user-edit"></i></div>
                <div class="card-body">
                    <div class="card-title">Enrollment Manager</div>
                    <div class="card-content">Reassign students and oversee the enrollment status across faculty sections.</div>
                </div>
            </a>

            <a href="dashboard.php?section=student_courses" class="info-card premium-action-card">
                <div class="card-icon"><i class="fas fa-users"></i></div>
                <div class="card-body">
                    <div class="card-title">Student-Course View</div>
                    <div class="card-content">View a comprehensive list of students and their courses within the faculty.</div>
                </div>
            </a>

            <a href="dashboard.php?section=manage_courses" class="info-card premium-action-card">
                <div class="card-icon"><i class="fas fa-book-open"></i></div>
                <div class="card-body">
                    <div class="card-title">Course Management</div>
                    <div class="card-content">Create, edit, and manage all courses offered in your faculty departments.</div>
                </div>
            </a>

            <a href="dashboard.php?section=assign_lecturer" class="info-card premium-action-card">
                <div class="card-icon"><i class="fas fa-chalkboard-teacher"></i></div>
                <div class="card-body">
                    <div class="card-title">Lecturer Assignment</div>
                    <div class="card-content">Assign lecturers to specific courses and sections for the current semester.</div>
                </div>
            </a>
        </div>

        <!-- My Birthday Banner -->
        <?php if ($myBirthday): ?>
        <div class="birthday-my-banner" onclick="toggleWishesViewer()">
            <div class="bmb-left">
                <div class="bmb-cake">🎂</div>
                <div class="bmb-text">
                    <h3>Happy Birthday, <?php echo htmlspecialchars($user['first_name']); ?>! 🎉</h3>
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
        <div class="birthday-section" style="margin: 24px 0;">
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
        <div id="birthdayWishesViewer" class="birthday-wishes-viewer" style="display:none; margin: 24px 0;">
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

    <?php endif; ?>



    <?php if ($section === 'announcements'): ?>
    <div id="announcements-section" class="dashboard-content active">
        <!-- Profile content handles its own alerts if needed, but we unified it above -->
        <div class="section-header">
            <h3 class="section-title"><i class="fas fa-bullhorn"></i> Manage Announcements</h3>
            <div class="search-box">
                <input type="text" class="tab-search" placeholder="Search announcements..." style="padding: 8px 12px; border: 1px solid #e2e8f0; border-radius: 8px; width: 250px;">
            </div>
        </div>

        <!-- Post New Announcement Form -->
        <div class="info-card" style="margin-bottom: 30px;">
            <div class="card-title">Post New Announcement</div>
            <form method="POST">
                <div style="margin-bottom: 15px;">
                    <label>Title:</label>
                    <input type="text" name="title" class="form-control" required style="width: 100%; border: 1px solid #ddd; padding: 10px; border-radius: 5px;">
                </div>
                <div style="margin-bottom: 15px;">
                    <label>Target Courses (Select multiple if needed):</label>
                    <div style="border: 1px solid #ddd; padding: 15px; border-radius: 5px; max-height: 200px; overflow-y: auto;">
                        <label style="display: block; margin-bottom: 10px; font-weight: 500; color: #4a5568;">
                            <input type="checkbox" name="course_ids[]" value=""> Global (All Students)
                        </label>
                        <?php
                        // Get all courses in this Dean's faculty
                        if (!isset($facultyId)) {
                             $stmtF = $pdo->prepare("SELECT d.faculty_id FROM staff s JOIN departments d ON s.department_id = d.department_id WHERE s.staff_id = ?");
                             $stmtF->execute([$_SESSION['user_id']]);
                             $facultyId = $stmtF->fetchColumn();
                        }
                        $stmt = $pdo->prepare("
                            SELECT DISTINCT c.course_id, c.course_code, c.course_name 
                            FROM courses c
                            JOIN departments d ON c.department_id = d.department_id
                            WHERE d.faculty_id = ?
                        ");
                        $stmt->execute([$facultyId]);
                        $myCourses = $stmt->fetchAll();
                        foreach ($myCourses as $mc) {
                            echo '<label style="display: block; margin-bottom: 8px;">';
                            echo '<input type="checkbox" name="course_ids[]" value="' . $mc['course_id'] . '"> ';
                            echo '<strong>' . htmlspecialchars($mc['course_code']) . '</strong> - ' . htmlspecialchars($mc['course_name']);
                            echo '</label>';
                        }
                        ?>
                    </div>
                </div>
                <div style="margin-bottom: 15px;">
                    <label>Content:</label>
                    <textarea name="content" class="form-control" rows="4" required style="width: 100%; border: 1px solid #ddd; padding: 10px; border-radius: 5px;"></textarea>
                </div>
                <div style="margin-bottom: 15px;">
                    <label>Expiry Date (Optional):</label>
                    <input type="datetime-local" name="expires_at" class="form-control" style="width: 100%; border: 1px solid #ddd; padding: 10px; border-radius: 5px;">
                    <small style="color: #718096;">Announcement will automatically disappear after this date.</small>
                </div>
                <button type="submit" name="save_announcement" class="btn"><i class="fas fa-paper-plane"></i> Post Announcement</button>
            </form>
        </div>

        <div class="section-header">
            <h3 class="section-title">Previous Announcements</h3>
            <div class="bulk-actions" style="display: none;">
                <button type="submit" name="bulk_delete_announcements" form="bulk-delete-staff-ann-form" class="btn btn-danger" onclick="return confirm('Delete selected announcements?')">
                    <i class="fas fa-trash"></i> Delete Selected (<span class="selected-count">0</span>)
                </button>
            </div>
        </div>
        <form id="bulk-delete-staff-ann-form" method="POST">
        <div class="announcements-list">
            <div style="margin-bottom: 20px; background: white; padding: 10px 15px; border-radius: 8px; border: 1px solid #e2e8f0;">
                <label style="display: flex; align-items: center; gap: 10px; cursor: pointer; color: #4a5568; font-weight: 500;">
                    <input type="checkbox" class="select-all" data-target="ann-checkbox"> Select All Previous Announcements
                </label>
            </div>
            <?php
            try {
                // Show lecturer's own announcements with their targets
                $stmt = $pdo->prepare("
                    SELECT a.*, GROUP_CONCAT(c.course_code SEPARATOR ', ') as targets, GROUP_CONCAT(c.course_name SEPARATOR ' | ') as target_names
                    FROM announcements a 
                    LEFT JOIN announcement_courses ac ON a.announcement_id = ac.announcement_id
                    LEFT JOIN courses c ON ac.course_id = c.course_id
                    WHERE a.author_id = ? OR a.author_id IS NULL
                    GROUP BY a.announcement_id
                    ORDER BY a.created_at DESC
                ");
                $stmt->execute([$_SESSION['user_id']]);
                $anns = $stmt->fetchAll();
                foreach ($anns as $ann) {
                    $isExpired = $ann['expires_at'] && strtotime($ann['expires_at']) < time();
                    $targetStr = $ann['targets'] ? 'Targets: ' . htmlspecialchars($ann['targets']) : 'Target: Global';
                    $targetNames = $ann['target_names'] ? htmlspecialchars($ann['target_names']) : 'General Announcement';
                    $expiryStr = $ann['expires_at'] ? '<br><small style="color: ' . ($isExpired ? '#e53e3e' : '#718096') . ';">Expires: ' . date('M d, Y H:i', strtotime($ann['expires_at'])) . '</small>' : '';
                    $expiredBadge = $isExpired ? '<span class="status-badge expired" style="margin-left: 10px;">Expired</span>' : '';
                    
                    echo '<div class="info-card ' . ($isExpired ? 'expired' : '') . '" style="margin-bottom: 20px; position: relative;">';
                    echo '<div style="position: absolute; left: -30px; top: 15px;">';
                    echo '<input type="checkbox" name="ann_ids[]" value="' . $ann['announcement_id'] . '" class="select-item ann-select">';
                    echo '</div>';
                    echo '<div class="card-title" style="display:flex; justify-content:space-between; align-items: baseline;">';
                    echo '<span>' . htmlspecialchars($ann['title']) . $expiredBadge . '</span>';
                    echo '<div style="display: flex; gap: 8px; align-items: center;">';
                    echo '<small style="font-weight:normal; font-size:0.75em; color:#718096; text-align: right;">' . $targetStr . $expiryStr . '</small>';
                    echo '<button class="action-btn edit-ann-btn" 
                             style="color: #4a5568; margin-left:10px; border:none; background:none; cursor:pointer;"
                             data-id="' . $ann['announcement_id'] . '"
                             data-title="' . htmlspecialchars($ann['title']) . '"
                             data-content="' . htmlspecialchars($ann['content']) . '"
                             data-expires="' . ($ann['expires_at'] ? date('Y-m-d\TH:i', strtotime($ann['expires_at'])) : '') . '"
                             data-targets=\'' . htmlspecialchars(json_encode(explode(', ', $ann['targets'] ?? '')), ENT_QUOTES, 'UTF-8') . '\'>
                             <i class="fas fa-edit"></i></button>';
                    echo '<a href="dashboard.php?section=announcements&delete_announcement=' . $ann['announcement_id'] . '" 
                             class="action-btn delete-btn" 
                             style="color: #e53e3e;"
                             onclick="return confirm(\'Are you sure you want to delete this announcement?\')">
                             <i class="fas fa-trash"></i></a>';
                    echo '</div>';
                    echo '</div>';
                    echo '<div style="font-size: 0.8em; color: #6b46c1; margin-bottom: 10px; font-weight: 500;">' . $targetNames . '</div>';
                    echo '<div class="card-content">' . nl2br(htmlspecialchars($ann['content'])) . '</div>';
                    echo '</div>';
                }
            } catch (PDOException $e) {
                echo '<div class="alert alert-danger">Error loading announcements: ' . $e->getMessage() . '</div>';
            }
            ?>
        </div>
        </form>
    </div>
    <?php endif; ?>

    <?php if ($section === 'profile'): ?>
    <div id="profile-section" class="dashboard-content active">

        <div class="cards-grid">
            <div class="info-card">
                <div class="card-title"><i class="fas fa-key"></i> Change Password</div>
                <div class="card-content">
                    <form method="POST">
                        <div class="form-group">
                            <label>Current Password</label>
                            <input type="password" name="current_password" class="form-control" required>
                        </div>
                        <div class="form-group">
                            <label>New Password</label>
                            <input type="password" name="new_password" class="form-control" required>
                        </div>
                        <div class="form-group">
                            <label>Confirm New Password</label>
                            <input type="password" name="confirm_password" class="form-control" required>
                        </div>
                        <button type="submit" name="change_password" class="btn"><i class="fas fa-save"></i> Update Password</button>
                    </form>
                </div>
            </div>
            
            <div class="info-card">
                <div class="card-title"><i class="fas fa-id-card"></i> Professional Details</div>
                <div class="card-content">
                    <p>Name: <strong><?php echo htmlspecialchars($user['first_name'] . ' ' . $user['last_name']); ?></strong></p>
                    <p>Staff ID: <strong><?php echo htmlspecialchars($staff['staff_number'] ?? 'N/A'); ?></strong></p>
                    <p>Department: <strong><?php echo htmlspecialchars($staff['dept_name'] ?? 'General'); ?></strong></p>
                    <p>Position: <strong><?php echo htmlspecialchars($staff['position'] ?? 'Lecturer'); ?></strong></p>
                    <p>Email: <strong><?php echo htmlspecialchars($user['email']); ?></strong></p>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <?php if ($section === 'exam_results'): ?>
    <?php
    // Get dean faculty_id
    $deanFacultyId = null;
    try {
        $s = $pdo->prepare("SELECT faculty_id FROM users WHERE user_id = ?");
        $s->execute([$staffId]);
        $deanFacultyId = $s->fetchColumn();
    } catch (Exception $e) {}
    $selectedSectionId = $_GET['section_id'] ?? null;
    ?>
    <div id="exam-results-section" class="dashboard-content active">
        <?php if ($success_msg): ?><div class="alert success" style="display:block;margin-bottom:20px;"><?= htmlspecialchars($success_msg) ?></div><?php endif; ?>
        <?php if ($error_msg): ?><div class="alert error" style="display:block;margin-bottom:20px;"><?= htmlspecialchars($error_msg) ?></div><?php endif; ?>

        <?php if (!$selectedSectionId): ?>
            <div class="form-section">
                <div class="section-header">
                    <h3 class="section-title"><i class="fas fa-file-signature"></i> Exam Results Entry</h3>
                    <form method="GET" action="dashboard.php" style="display:flex;gap:10px;align-items:center;">
                        <input type="hidden" name="section" value="exam_results">
                        <?php $semMap2 = ['1'=>'First','2'=>'Second']; ?>
                        <select name="sem" onchange="this.form.submit()" class="form-control" style="width:auto;">
                            <?php foreach ($semMap2 as $v=>$l): $sel=($filterSem==$v)?'selected':''; ?>
                            <option value="<?= $v ?>" <?= $sel ?>><?= $l ?> Semester</option>
                            <?php endforeach; ?>
                        </select>
                        <select name="year" onchange="this.form.submit()" class="form-control" style="width:auto;">
                            <?php foreach ($years as $y): $sel=($filterYear===$y)?'selected':''; ?>
                            <option value="<?= htmlspecialchars($y) ?>" <?= $sel ?>><?= htmlspecialchars($y) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </form>
                </div>
                <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(280px,1fr));gap:20px;margin-top:20px;">
                    <?php
                    try {
                        $stmt = $pdo->prepare("
                            SELECT cs.section_id, c.course_code, c.course_name,
                                   CONCAT(u.first_name,' ',u.last_name) AS lecturer,
                                   COUNT(DISTINCT e.student_id) AS total_students,
                                   SUM(CASE WHEN e.enrollment_status='completed' THEN 1 ELSE 0 END) AS completed_count
                            FROM class_sections cs
                            JOIN courses c ON cs.course_id = c.course_id
                            JOIN departments d ON c.department_id = d.department_id
                            LEFT JOIN users u ON cs.faculty_id = u.user_id
                            LEFT JOIN enrollments e ON cs.section_id = e.section_id
                            WHERE cs.academic_year=? AND (cs.semester=? OR cs.semester=?)
                            AND (d.faculty_id=? OR ? IS NULL)
                            GROUP BY cs.section_id
                            HAVING total_students > 0
                            ORDER BY c.course_code
                        ");
                        $stmt->execute([$filterYear, $filterSemInt, $filterSem, $deanFacultyId, $deanFacultyId]);
                        while ($s = $stmt->fetch()) {
                            $pending = max(0, $s['total_students'] - $s['completed_count']);
                            $status_html = $pending > 0 ? "<span class='status-badge pending'>$pending Pending</span>" : "<span class='status-badge success'><i class='fas fa-check'></i> Complete</span>";
                            echo "<a href='dashboard.php?section=exam_results&section_id=".$s['section_id']."' class='info-card academic-result-card'>";
                            echo "<div class='card-header-flex'>";
                            echo "  <div class='course-code'>".htmlspecialchars($s['course_code'])."</div>";
                            echo "  $status_html";
                            echo "</div>";
                            echo "<div class='course-name'>".htmlspecialchars($s['course_name'])."</div>";
                            echo "<div class='card-footer'>";
                            echo "  <div class='lecturer-info'><i class='fas fa-user-tie'></i> ".htmlspecialchars($s['lecturer'] ?? 'Unassigned')."</div>";
                            echo "  <div class='student-count'>".$s['total_students']." Students</div>";
                            echo "</div>";
                            echo "</a>";
                        }
                    } catch (PDOException $e) { echo "<p>Error: ".$e->getMessage()."</p>"; }
                    ?>
                </div>
            </div>
        <?php else: ?>
            <a href="dashboard.php?section=exam_results" class="btn btn-secondary" style="margin-bottom:20px;"><i class="fas fa-arrow-left"></i> Back</a>
            <?php
            $secInfo = $pdo->prepare("SELECT cs.*,c.course_code,c.course_name,CONCAT(u.first_name,' ',u.last_name) AS lecturer FROM class_sections cs JOIN courses c ON cs.course_id=c.course_id LEFT JOIN users u ON cs.faculty_id=u.user_id WHERE cs.section_id=?");
            $secInfo->execute([$selectedSectionId]);
            $sectionInfo = $secInfo->fetch();
            ?>
            <div class="form-section">
                <div class="section-header">
                    <h3 class="section-title"><i class="fas fa-edit"></i> <?= htmlspecialchars($sectionInfo['course_code'].' - '.$sectionInfo['course_name']) ?></h3>
                    <span style="color:#718096;font-size:0.9rem;">Lecturer: <?= htmlspecialchars($sectionInfo['lecturer'] ?? 'N/A') ?></span>
                </div>
                <form method="POST">
                    <input type="hidden" name="section_id" value="<?= $selectedSectionId ?>">
                    <div class="table-container">
                        <table class="data-table">
                            <thead><tr><th>#</th><th>Student</th><th>Level</th><th>Atten.(10)</th><th>CA(30)</th><th>Exam(60)</th><th>Total</th><th>Grade</th></tr></thead>
                            <tbody>
                            <?php
                            $stmtStu = $pdo->prepare("SELECT u.first_name,u.last_name,u.user_id AS student_id,s.current_year,e.enrollment_id,e.attendance_score,e.ca_score,e.exam_score,e.total_score,e.grade,e.enrollment_status FROM enrollments e JOIN users u ON e.student_id=u.user_id JOIN students s ON u.user_id=s.student_id WHERE e.section_id=? ORDER BY u.last_name,u.first_name");
                            $stmtStu->execute([$selectedSectionId]);
                            $n = 1;
                            while ($stu = $stmtStu->fetch()) {
                                $gc = 'grade-'.str_replace('+','plus',$stu['grade']??'');
                                echo "<tr class='student-grading-row'><td>".($n++)."</td>";
                                echo "<td class='col-student-name'><strong>".htmlspecialchars($stu['first_name'].' '.$stu['last_name'])."</strong></td>";
                                echo "<td>Level ".($stu['current_year']*100)."</td>";
                                echo "<td><input type='number' step='0.5' max='10' name='results[".$stu['student_id']."][attendance_score]' value='".htmlspecialchars($stu['attendance_score']??'')."' class='score-input att-input' style='width:70px;padding:6px;border:1px solid #e2e8f0;border-radius:5px;'></td>";
                                echo "<td><input type='number' step='0.5' max='30' name='results[".$stu['student_id']."][ca_score]' value='".htmlspecialchars($stu['ca_score']??'')."' class='score-input ca-input' style='width:70px;padding:6px;border:1px solid #e2e8f0;border-radius:5px;'></td>";
                                echo "<td><input type='number' step='0.5' max='60' name='results[".$stu['student_id']."][exam_score]' value='".htmlspecialchars($stu['exam_score']??'')."' class='score-input exam-input' style='width:70px;padding:6px;border:1px solid #e2e8f0;border-radius:5px;'></td>";
                                echo "<td><span class='live-total' style='font-weight:700;color:#667eea;'>".($stu['total_score']!==null?number_format($stu['total_score'],2):'0.00')."</span></td>";
                                echo "<td><span class='grade-pill $gc' id='grade-".$stu['student_id']."'>".($stu['grade']??'')."</span></td></tr>";
                            }
                            ?>
                            </tbody>
                        </table>
                    </div>
                    <div style="text-align:right;margin-top:20px;">
                        <button type="submit" name="batch_save_results" class="btn"><i class="fas fa-save"></i> Save All Marks</button>
                    </div>
                </form>
            </div>
            <script>
            document.querySelectorAll('.student-grading-row').forEach(row => {
                const att = row.querySelector('.att-input'), ca = row.querySelector('.ca-input'), ex = row.querySelector('.exam-input');
                const tot = row.querySelector('.live-total'), grd = row.querySelector('.grade-pill');
                const compute = () => {
                    const a=parseFloat(att.value)||0, c=parseFloat(ca.value)||0, e=ex.value.trim();
                    if (!e) { tot.textContent=(a+c).toFixed(2); grd.textContent=''; grd.className='grade-pill'; return; }
                    const total=a+c+(parseFloat(e)||0); tot.textContent=total.toFixed(2);
                    let g='F';
                    if(total>=80)g='A'; else if(total>=70)g='B+'; else if(total>=60)g='B';
                    else if(total>=55)g='C+'; else if(total>=50)g='C'; else if(total>=45)g='D'; else if(total>=35)g='E';
                    grd.textContent=g; grd.className='grade-pill grade-'+g.replace('+','plus');
                };
                att.addEventListener('input',compute); ca.addEventListener('input',compute); ex.addEventListener('input',compute);
            });
            </script>
        <?php endif; ?>
    </div>

    <?php elseif ($section === 'enrollments'): ?>
    <?php
    if (!isset($deanFacultyId)) {
        $s = $pdo->prepare("SELECT faculty_id FROM users WHERE user_id = ?");
        $s->execute([$staffId]); $deanFacultyId = $s->fetchColumn();
    }
    $selectedLevel  = $_GET['level'] ?? '';
    $selectedCourse = $_GET['course_id'] ?? '';
    ?>
    <div id="enrollments-section" class="dashboard-content active">
        <?php if ($success_msg): ?><div class="alert success" style="display:block;margin-bottom:20px;"><?= htmlspecialchars($success_msg) ?></div><?php endif; ?>
        <?php if ($error_msg): ?><div class="alert error" style="display:block;margin-bottom:20px;"><?= htmlspecialchars($error_msg) ?></div><?php endif; ?>
        <div class="form-section">
            <div class="section-header">
                <h3 class="section-title"><i class="fas fa-user-edit"></i> Enrollment Manager</h3>
            </div>
            <form method="GET" action="dashboard.php" style="display:flex;gap:12px;align-items:flex-end;flex-wrap:wrap;margin-bottom:20px;">
                <input type="hidden" name="section" value="enrollments">
                <div class="form-group" style="margin:0;">
                    <label>Level</label>
                    <select name="level" onchange="this.form.submit()" class="form-control" style="width:130px;">
                        <option value="">All Levels</option>
                        <?php foreach ([1,2,3,4] as $l): $sel=($selectedLevel==$l)?'selected':''; ?>
                        <option value="<?= $l ?>" <?= $sel ?>>Level <?= $l*100 ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group" style="margin:0;">
                    <label>Semester</label>
                    <select name="sem" onchange="this.form.submit()" class="form-control" style="width:150px;">
                        <?php foreach (['1'=>'First','2'=>'Second'] as $v=>$l): $sel=($filterSem==$v)?'selected':''; ?>
                        <option value="<?= $v ?>" <?= $sel ?>><?= $l ?> Sem</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group" style="margin:0;flex:1;min-width:250px;">
                    <label>Course</label>
                    <?php
                    $cSql = "SELECT DISTINCT c.course_id,c.course_code,c.course_name FROM courses c JOIN class_sections cs ON c.course_id=cs.course_id JOIN departments d ON c.department_id=d.department_id WHERE cs.academic_year=? AND (cs.semester=? OR cs.semester=?) AND (d.faculty_id=? OR ? IS NULL)";
                    $cParams = [$filterYear,$filterSemInt,$filterSem,$deanFacultyId,$deanFacultyId];
                    if ($selectedLevel) { $cSql .= " AND (c.course_level/100)=?"; $cParams[]=(int)$selectedLevel; }
                    $cSql .= " ORDER BY c.course_code";
                    $stmtC = $pdo->prepare($cSql); $stmtC->execute($cParams);
                    $cList = $stmtC->fetchAll();
                    ?>
                    <select name="course_id" onchange="this.form.submit()" class="form-control">
                        <option value="">-- Select Course --</option>
                        <?php foreach ($cList as $c): $sel=($selectedCourse==$c['course_id'])?'selected':''; ?>
                        <option value="<?= $c['course_id'] ?>" <?= $sel ?>><?= htmlspecialchars($c['course_code'].' - '.$c['course_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group" style="margin:0;">
                    <label>Search</label>
                    <input type="text" id="enrollmentSearch" placeholder="Name or matricule..." class="form-control" style="width:200px;">
                </div>
            </form>

            <?php if ($selectedCourse): ?>
            <div class="table-container">
                <table class="data-table">
                    <thead><tr><th>#</th><th>Matricule</th><th>Student Name</th><th>Program</th><th>Status</th><th>Action</th></tr></thead>
                    <tbody>
                    <?php
                    $stmtStu = $pdo->prepare("SELECT e.enrollment_id,u.first_name,u.last_name,u.user_id AS student_id,s.student_number AS matricule,p.program_name,p.program_id,s.current_year,e.enrollment_status FROM enrollments e JOIN class_sections cs ON e.section_id=cs.section_id JOIN users u ON e.student_id=u.user_id JOIN students s ON u.user_id=s.student_id LEFT JOIN programs p ON s.program_id=p.program_id WHERE cs.course_id=? AND cs.academic_year=? AND (cs.semester=? OR cs.semester=?) ORDER BY u.last_name,u.first_name");
                    $stmtStu->execute([$selectedCourse,$filterYear,$filterSemInt,$filterSem]);
                    $n=1;
                    while ($stu = $stmtStu->fetch()) {
                        echo "<tr class='enrollment-row'><td>".($n++)."</td>";
                        echo "<td class='col-matricule'><code>".htmlspecialchars($stu['matricule'])."</code></td>";
                        echo "<td class='col-name'><strong>".htmlspecialchars($stu['first_name'].' '.$stu['last_name'])."</strong></td>";
                        echo "<td>".htmlspecialchars($stu['program_name']??'N/A')."</td>";
                        echo "<td><span class='action-btn' style='background:".($stu['enrollment_status']==='completed'?'#c6f6d5;color:#22543d':'#fefcbf;color:#744210')."'>".ucfirst($stu['enrollment_status'])."</span></td>";
                        echo "<td><button class='btn' style='padding:6px 14px;font-size:0.82rem;' onclick=\"openReassignModal('".$stu['enrollment_id']."','".addslashes($stu['first_name'].' '.$stu['last_name'])."','".$stu['program_id']."','".$stu['current_year']."')\"><i class='fas fa-exchange-alt'></i> Reassign</button></td></tr>";
                    }
                    ?>
                    </tbody>
                </table>
            </div>

            <!-- Reassign Modal -->
            <div id="reassignModal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,0.5);z-index:9999;align-items:center;justify-content:center;padding:20px;">
                <div style="background:white;border-radius:15px;max-width:480px;width:100%;padding:30px;box-shadow:0 10px 25px rgba(0,0,0,0.15);">
                    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:20px;">
                        <h3 style="margin:0;color:#667eea;"><i class="fas fa-exchange-alt"></i> Reassign Course</h3>
                        <button onclick="closeReassignModal()" style="background:none;border:none;font-size:1.5rem;cursor:pointer;color:#94a3b8;">&times;</button>
                    </div>
                    <p style="margin-bottom:20px;color:#475569;">Reassigning <strong><span id="targetStudentName"></span></strong> to a new course.</p>
                    <form method="POST">
                        <input type="hidden" name="enrollment_id" id="reassignEnrollmentId">
                        <input type="hidden" name="reassign_student_course" value="1">
                        <div class="form-group">
                            <label>Select New Course:</label>
                            <select name="target_section_id" id="targetSectionId" class="form-control" required></select>
                        </div>
                        <div style="text-align:right;margin-top:20px;display:flex;gap:10px;justify-content:flex-end;">
                            <button type="button" onclick="closeReassignModal()" class="btn btn-secondary">Cancel</button>
                            <button type="submit" class="btn">Confirm Reassignment</button>
                        </div>
                    </form>
                </div>
            </div>
            <script>
            function openReassignModal(eid,name,pid,level){
                document.getElementById('reassignEnrollmentId').value=eid;
                document.getElementById('targetStudentName').innerText=name;
                const sel=document.getElementById('targetSectionId');
                sel.innerHTML='<option>Loading...</option>';
                document.getElementById('reassignModal').style.display='flex';
                fetch('dashboard.php?action=get_available_courses&program_id='+pid+'&level='+level)
                    .then(r=>r.json()).then(data=>{
                        sel.innerHTML=data.length?'':'<option value="">No alternatives found</option>';
                        data.forEach(c=>{const o=document.createElement('option');o.value=c.section_id;o.innerText=c.course_code+' - '+c.course_name;sel.appendChild(o);});
                    });
            }
            function closeReassignModal(){ document.getElementById('reassignModal').style.display='none'; }
            document.getElementById('enrollmentSearch')?.addEventListener('input',function(e){
                const t=e.target.value.toLowerCase();
                document.querySelectorAll('.enrollment-row').forEach(r=>{
                    r.style.display=(r.querySelector('.col-matricule').textContent.toLowerCase().includes(t)||r.querySelector('.col-name').textContent.toLowerCase().includes(t))?'':'none';
                });
            });
            </script>
            <?php else: ?>
            <div style="text-align:center;padding:60px;color:#718096;">
                <i class="fas fa-search" style="font-size:3rem;color:#e2e8f0;display:block;margin-bottom:20px;"></i>
                <h4>Select a Course to manage student assignments</h4>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <?php elseif ($section === 'manage_courses'): ?>
    <?php
    if (!isset($deanFacultyId)) {
        $s = $pdo->prepare("SELECT faculty_id FROM users WHERE user_id = ?");
        $s->execute([$staffId]); $deanFacultyId = $s->fetchColumn();
    }
    // Get departments in dean's faculty
    $deptStmt = $pdo->prepare("SELECT department_id, department_name FROM departments WHERE faculty_id=? OR ? IS NULL ORDER BY department_name");
    $deptStmt->execute([$deanFacultyId, $deanFacultyId]);
    $depts = $deptStmt->fetchAll();
    // Edit mode
    $editCourse = null;
    if (!empty($_GET['edit_course'])) {
        $editStmt = $pdo->prepare("SELECT * FROM courses WHERE course_id=?");
        $editStmt->execute([$_GET['edit_course']]);
        $editCourse = $editStmt->fetch();
    }
    ?>
    <div id="manage-courses-section" class="dashboard-content active">
        <?php if ($success_msg): ?><div class="alert success" style="display:block;margin-bottom:20px;"><?= htmlspecialchars($success_msg) ?></div><?php endif; ?>
        <?php if ($error_msg): ?><div class="alert error" style="display:block;margin-bottom:20px;"><?= htmlspecialchars($error_msg) ?></div><?php endif; ?>

        <div class="dean-grid">
            <!-- Form -->
            <div class="form-section">
                <h3 class="section-title"><i class="fas fa-<?= $editCourse ? 'edit' : 'plus-circle' ?>"></i> <?= $editCourse ? 'Edit' : 'Create' ?> Course</h3>
                <form method="POST" style="margin-top:20px;">
                    <input type="hidden" name="save_course" value="1">
                    <input type="hidden" name="course_id" value="<?= htmlspecialchars($editCourse['course_id'] ?? '') ?>">
                    <div class="form-group">
                        <label>Course Code</label>
                        <input type="text" name="course_code" class="form-control" required value="<?= htmlspecialchars($editCourse['course_code'] ?? '') ?>">
                    </div>
                    <div class="form-group">
                        <label>Course Name</label>
                        <input type="text" name="course_name" class="form-control" required value="<?= htmlspecialchars($editCourse['course_name'] ?? '') ?>">
                    </div>
                    <div class="form-row">
                        <div class="form-group">
                            <label>Credits</label>
                            <input type="number" name="credits" class="form-control" min="1" max="10" value="<?= htmlspecialchars($editCourse['credits'] ?? 3) ?>">
                        </div>
                        <div class="form-group">
                            <label>Level</label>
                            <select name="course_level" class="form-control">
                                <?php foreach ([100,200,300,400] as $lv): $sel=($editCourse&&$editCourse['course_level']==$lv)?'selected':''; ?>
                                <option value="<?= $lv ?>" <?= $sel ?>><?= $lv ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="form-group">
                        <label>Department</label>
                        <select name="department_id" class="form-control" required>
                            <option value="">-- Select Department --</option>
                            <?php foreach ($depts as $d): $sel=($editCourse&&$editCourse['department_id']==$d['department_id'])?'selected':''; ?>
                            <option value="<?= $d['department_id'] ?>" <?= $sel ?>><?= htmlspecialchars($d['department_name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div style="display:flex;gap:10px;">
                        <button type="submit" class="btn" style="flex:1;"><i class="fas fa-save"></i> <?= $editCourse ? 'Update' : 'Create' ?> Course</button>
                        <?php if ($editCourse): ?><a href="dashboard.php?section=manage_courses" class="btn btn-secondary"><i class="fas fa-times"></i></a><?php endif; ?>
                    </div>
                </form>
            </div>
            <!-- Course List -->
            <div class="form-section">
                <div class="section-header">
                    <h3 class="section-title"><i class="fas fa-list"></i> Faculty Courses</h3>
                    <input type="text" id="courseSearch" placeholder="Search courses..." class="form-control" style="width:200px;">
                </div>
                <div class="table-container" style="margin-top:10px;">
                    <table class="data-table" id="coursesTable">
                        <thead><tr><th>Code</th><th>Name</th><th>Level</th><th>Credits</th><th>Department</th><th>Actions</th></tr></thead>
                        <tbody>
                        <?php
                        $cStmt = $pdo->prepare("SELECT c.*,d.department_name FROM courses c JOIN departments d ON c.department_id=d.department_id WHERE (d.faculty_id=? OR ? IS NULL) ORDER BY c.course_level,c.course_code");
                        $cStmt->execute([$deanFacultyId,$deanFacultyId]);
                        while ($c = $cStmt->fetch()) {
                            echo "<tr class='course-row'><td><strong>".htmlspecialchars($c['course_code'])."</strong></td>";
                            echo "<td>".htmlspecialchars($c['course_name'])."</td>";
                            echo "<td>".$c['course_level']."</td>";
                            echo "<td>".$c['credits']."</td>";
                            echo "<td>".htmlspecialchars($c['department_name'])."</td>";
                            echo "<td><a href='dashboard.php?section=manage_courses&edit_course=".$c['course_id']."' class='action-btn edit-btn'><i class='fas fa-edit'></i></a> ";
                            echo "<a href='dashboard.php?delete_course=".$c['course_id']."' class='action-btn delete-btn' onclick='return confirm(\"Delete this course?\")'><i class='fas fa-trash'></i></a></td></tr>";
                        }
                        ?>
                        </tbody>
                    </table>
                </div>
                <script>
                document.getElementById('courseSearch')?.addEventListener('input',function(){
                    const t=this.value.toLowerCase();
                    document.querySelectorAll('.course-row').forEach(r=>{r.style.display=r.textContent.toLowerCase().includes(t)?'':'none';});
                });
                </script>
            </div>
        </div>
    </div>

    <?php elseif ($section === 'assign_lecturer'): ?>
    <?php
    if (!isset($deanFacultyId)) {
        $s = $pdo->prepare("SELECT faculty_id FROM users WHERE user_id = ?");
        $s->execute([$staffId]); $deanFacultyId = $s->fetchColumn();
    }
    // Get lecturers in dean's faculty
    $lectStmt = $pdo->prepare("SELECT u.user_id,u.first_name,u.last_name FROM users u LEFT JOIN staff st ON u.user_id=st.staff_id LEFT JOIN departments d ON st.department_id=d.department_id WHERE u.role='staff' AND (d.faculty_id=? OR ? IS NULL) ORDER BY u.last_name");
    $lectStmt->execute([$deanFacultyId,$deanFacultyId]);
    $lecturers = $lectStmt->fetchAll();
    // Get available courses (unassigned) in faculty for current session
    $cStmt2 = $pdo->prepare("
        SELECT c.course_id,c.course_code,c.course_name,c.course_level 
        FROM courses c 
        JOIN departments d ON c.department_id=d.department_id 
        WHERE (d.faculty_id=? OR ? IS NULL) 
        AND c.course_id NOT IN (
            SELECT course_id FROM class_sections 
            WHERE academic_year = ? AND (semester = ? OR semester = ?) AND faculty_id IS NOT NULL
        )
        ORDER BY c.course_level,c.course_code
    ");
    $cStmt2->execute([$deanFacultyId, $deanFacultyId, $filterYear, $filterSemInt, $filterSem]);
    $allCourses = $cStmt2->fetchAll();
    // Existing assignments this semester
    $aSnmt = $pdo->prepare("SELECT cs.section_id,cs.course_id,cs.faculty_id,CONCAT(u.first_name,' ',u.last_name) AS lecturer FROM class_sections cs JOIN users u ON cs.faculty_id=u.user_id JOIN courses c ON cs.course_id=c.course_id JOIN departments d ON c.department_id=d.department_id WHERE cs.academic_year=? AND (cs.semester=? OR cs.semester=?) AND (d.faculty_id=? OR ? IS NULL) ORDER BY c.course_level,c.course_code");
    $aSnmt->execute([$filterYear,$filterSemInt,$filterSem,$deanFacultyId,$deanFacultyId]);
    $assignments = $aSnmt->fetchAll();
    ?>
    <div id="assign-lecturer-section" class="dashboard-content active">
        <?php if ($success_msg): ?><div class="alert success" style="display:block;margin-bottom:20px;"><?= htmlspecialchars($success_msg) ?></div><?php endif; ?>
        <?php if ($error_msg): ?><div class="alert error" style="display:block;margin-bottom:20px;"><?= htmlspecialchars($error_msg) ?></div><?php endif; ?>

        <div class="dean-grid">
            <!-- Assign form -->
            <div class="form-section">
                <h3 class="section-title"><i class="fas fa-chalkboard-teacher"></i> Assign Lecturer</h3>
                <form method="POST" style="margin-top:20px;">
                    <input type="hidden" name="assign_lecturer" value="1">
                    <div class="form-group">
                        <label>Course</label>
                        <select name="course_id" class="form-control" required>
                            <option value="">-- Select Course --</option>
                            <?php foreach ($allCourses as $c): ?>
                            <option value="<?= $c['course_id'] ?>"><?= htmlspecialchars($c['course_code'].' - '.$c['course_name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Lecturer</label>
                        <select name="lecturer_id" class="form-control" required>
                            <option value="">-- Select Lecturer --</option>
                            <?php foreach ($lecturers as $l): ?>
                            <option value="<?= $l['user_id'] ?>"><?= htmlspecialchars($l['first_name'].' '.$l['last_name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Semester / Year</label>
                        <div style="display:flex;gap:8px;">
                        <?php $semMap3=['1'=>'First','2'=>'Second']; ?>
                        <select name="sem" class="form-control">
                            <?php foreach ($semMap3 as $v=>$l): $sel=($filterSem==$v)?'selected':''; ?>
                            <option value="<?= $v ?>" <?= $sel ?>><?= $l ?></option>
                            <?php endforeach; ?>
                        </select>
                        <select name="year" class="form-control">
                            <?php foreach ($years as $y): $sel=($filterYear===$y)?'selected':''; ?>
                            <option value="<?= htmlspecialchars($y) ?>" <?= $sel ?>><?= htmlspecialchars($y) ?></option>
                            <?php endforeach; ?>
                        </select>
                        </div>
                    </div>
                    <button type="submit" class="btn" style="width:100%;"><i class="fas fa-user-check"></i> Assign</button>
                </form>
            </div>
            <!-- Current Assignments -->
            <div class="form-section">
                <h3 class="section-title"><i class="fas fa-list-alt"></i> Current Assignments (<?= ($filterSemInt==1?'First':'Second') ?> Semester <?= htmlspecialchars($filterYear) ?>)</h3>
                <div class="table-container" style="margin-top:10px;">
                    <table class="data-table">
                        <thead><tr><th>Course</th><th>Lecturer</th><th style="text-align:right;">Actions</th></tr></thead>
                        <tbody>
                        <?php if ($assignments): foreach ($assignments as $a): ?>
                        <tr>
                            <td><?php
                                $cc = $pdo->prepare("SELECT course_code,course_name FROM courses WHERE course_id=?");
                                $cc->execute([$a['course_id']]); $ci=$cc->fetch();
                                echo htmlspecialchars($ci['course_code'].' - '.$ci['course_name']);
                            ?></td>
                            <td><?= htmlspecialchars($a['lecturer']) ?></td>
                            <td style="text-align:right;">
                                <form method="POST" style="display:inline;" onsubmit="return confirm('Are you sure you want to unassign this lecturer?')">
                                    <input type="hidden" name="unassign_lecturer" value="1">
                                    <input type="hidden" name="section_id" value="<?= $a['section_id'] ?>">
                                    <button type="submit" class="btn btn-danger" style="padding: 4px 8px; font-size: 0.8rem;">
                                        <i class="fas fa-user-minus"></i> Unassign
                                    </button>
                                </form>
                            </td>
                        </tr>
                        <?php endforeach; else: ?>
                        <tr><td colspan="2" style="text-align:center;padding:30px;color:#718096;">No assignments yet for this semester.</td></tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <?php elseif ($section === 'student_courses'): ?>
    <?php
    if (!isset($deanFacultyId)) {
        $s = $pdo->prepare("SELECT faculty_id FROM users WHERE user_id = ?");
        $s->execute([$staffId]); $deanFacultyId = $s->fetchColumn();
    }
    $filterStudentLevel = $_GET['level'] ?? '';
    $filterStudentCourse = $_GET['course_id'] ?? '';
    ?>
    <div id="student-courses-section" class="dashboard-content active">
        <div class="form-section">
            <div class="section-header">
                <h3 class="section-title"><i class="fas fa-users"></i> Student-Course Overview</h3>
            </div>
            <form method="GET" action="dashboard.php" style="display:flex;gap:12px;flex-wrap:wrap;margin-bottom:20px;align-items:flex-end;">
                <input type="hidden" name="section" value="student_courses">
                <div class="form-group" style="margin:0;">
                    <label>Level</label>
                    <select name="level" onchange="this.form.submit()" class="form-control" style="width:130px;">
                        <option value="">All Levels</option>
                        <?php foreach ([1,2,3,4] as $lv): $sel=($filterStudentLevel==$lv)?'selected':''; ?>
                        <option value="<?= $lv ?>" <?= $sel ?>>Level <?= $lv*100 ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group" style="margin:0;">
                    <label>Semester</label>
                    <select name="sem" onchange="this.form.submit()" class="form-control" style="width:150px;">
                        <?php foreach (['1'=>'First','2'=>'Second'] as $v=>$l): $sel=($filterSem==$v)?'selected':''; ?>
                        <option value="<?= $v ?>" <?= $sel ?>><?= $l ?> Sem</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group" style="margin:0;flex:1;min-width:200px;">
                    <label>Course</label>
                    <?php
                    $c4Sql = "SELECT DISTINCT c.course_id,c.course_code,c.course_name FROM courses c JOIN class_sections cs ON c.course_id=cs.course_id JOIN departments d ON c.department_id=d.department_id WHERE cs.academic_year=? AND (cs.semester=? OR cs.semester=?) AND (d.faculty_id=? OR ? IS NULL)";
                    $c4Params = [$filterYear,$filterSemInt,$filterSem,$deanFacultyId,$deanFacultyId];
                    if ($filterStudentLevel) { $c4Sql .= " AND (c.course_level/100)=?"; $c4Params[]=(int)$filterStudentLevel; }
                    $c4Sql .= " ORDER BY c.course_code";
                    $stmtC4 = $pdo->prepare($c4Sql); $stmtC4->execute($c4Params); $cList4 = $stmtC4->fetchAll();
                    ?>
                    <select name="course_id" onchange="this.form.submit()" class="form-control">
                        <option value="">All Courses</option>
                        <?php foreach ($cList4 as $c4): $sel=($filterStudentCourse==$c4['course_id'])?'selected':''; ?>
                        <option value="<?= $c4['course_id'] ?>" <?= $sel ?>><?= htmlspecialchars($c4['course_code'].' - '.$c4['course_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group" style="margin:0;">
                    <label>Search</label>
                    <input type="text" id="studentSearch" placeholder="Name or matric..." class="form-control" style="width:180px;">
                </div>
            </form>
            <div class="table-container">
                <table class="data-table" id="studentsTable">
                    <thead><tr><th>#</th><th>Matricule</th><th>Student Name</th><th>Program</th><th>Level</th><th>Course</th><th>Lecturer</th><th>Status</th><th>Grade</th></tr></thead>
                    <tbody>
                    <?php
                    $sSql = "SELECT u.first_name,u.last_name,s.student_number AS matricule,p.program_name,s.current_year,c.course_code,c.course_name,CONCAT(lec.first_name,' ',lec.last_name) AS lecturer,e.enrollment_status,e.grade FROM enrollments e JOIN class_sections cs ON e.section_id=cs.section_id JOIN courses c ON cs.course_id=c.course_id JOIN departments d ON c.department_id=d.department_id JOIN users u ON e.student_id=u.user_id JOIN students s ON u.user_id=s.student_id LEFT JOIN programs p ON s.program_id=p.program_id LEFT JOIN users lec ON cs.faculty_id=lec.user_id WHERE cs.academic_year=? AND (cs.semester=? OR cs.semester=?) AND (d.faculty_id=? OR ? IS NULL)";
                    $sParams = [$filterYear,$filterSemInt,$filterSem,$deanFacultyId,$deanFacultyId];
                    if ($filterStudentLevel) { $sSql .= " AND s.current_year = ?"; $sParams[]=(int)$filterStudentLevel; }
                    if ($filterStudentCourse) { $sSql .= " AND c.course_id=?"; $sParams[]=$filterStudentCourse; }
                    $sSql .= " ORDER BY u.last_name,u.first_name,c.course_code";
                    $stmtS = $pdo->prepare($sSql); $stmtS->execute($sParams);
                    $n=1;
                    while ($row = $stmtS->fetch()) {
                        $gc = $row['grade'] ? 'grade-'.str_replace('+','plus',$row['grade']) : '';
                        echo "<tr class='student-row'><td>".($n++)."</td>";
                        echo "<td><code>".htmlspecialchars($row['matricule'])."</code></td>";
                        echo "<td class='col-sname'><strong>".htmlspecialchars($row['first_name'].' '.$row['last_name'])."</strong></td>";
                        echo "<td>".htmlspecialchars($row['program_name']??'N/A')."</td>";
                        echo "<td>Level ".($row['current_year']*100)."</td>";
                        echo "<td><strong>".htmlspecialchars($row['course_code'])."</strong><br><small style='color:#718096;'>".htmlspecialchars($row['course_name'])."</small></td>";
                        echo "<td>".htmlspecialchars($row['lecturer']??'Unassigned')."</td>";
                        echo "<td><span style='padding:4px 10px;border-radius:10px;font-size:0.75rem;font-weight:600;background:".($row['enrollment_status']==='completed'?'#c6f6d5;color:#22543d':'#fefcbf;color:#744210')."'>".ucfirst($row['enrollment_status'])."</span></td>";
                        echo "<td><span class='grade-pill $gc'>".(htmlspecialchars($row['grade']??''))."</span></td></tr>";
                    }
                    ?>
                    </tbody>
                </table>
            </div>
            <script>
            document.getElementById('studentSearch')?.addEventListener('input',function(){
                const t=this.value.toLowerCase();
                document.querySelectorAll('.student-row').forEach(r=>{r.style.display=r.textContent.toLowerCase().includes(t)?'':'none';});
            });
            </script>
        </div>
    </div>
    <?php endif; ?>

</div>


<!-- Course Detail Modal -->
<div id="courseModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <h3 class="modal-title" id="modalCourseTitle">Course Details</h3>
            <button class="close-btn" onclick="closeModal()">&times;</button>
        </div>
        <div id="modalBody" style="display: grid; gap: 20px;">
            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 20px;">
                <div class="profile-card">
                    <div class="profile-label">Course Code</div>
                    <div id="modalCourseCode" class="profile-value"></div>
                </div>
                <div class="profile-card">
                    <div class="profile-label">Credits</div>
                    <div id="modalCredits" class="profile-value"></div>
                </div>
            </div>
            <div class="profile-card">
                <div class="profile-label">Associated Programs</div>
                <div id="modalPrograms" class="profile-value" style="color: #6b46c1; font-weight: 500;"></div>
            </div>
            <div class="profile-card">
                <div class="profile-label">Prerequisites</div>
                <div id="modalPrereqs" class="profile-value"></div>
            </div>
            <div class="profile-card">
                <div class="profile-label">Description</div>
                <div id="modalDesc" class="profile-value" style="font-size: 0.9em; line-height: 1.6;"></div>
            </div>
        </div>
        
        <!-- Enrolled Students Section -->
        <div style="margin-top: 25px; border-top: 2px solid #f1f5f9; padding-top: 20px;">
            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 15px;">
                <h4 style="margin: 0; color: #1e293b;"><i class="fas fa-users"></i> Enrolled Students</h4>
                <div style="position: relative;">
                    <i class="fas fa-search" style="position: absolute; left: 10px; top: 50%; transform: translateY(-50%); color: #94a3b8; font-size: 0.8rem;"></i>
                    <input type="text" id="modalStudentSearch" placeholder="Filter students..." 
                           style="padding: 6px 10px 6px 30px; border: 1px solid #e2e8f0; border-radius: 6px; font-size: 0.8rem; width: 180px;">
                </div>
            </div>
            <div class="table-container" style="max-height: 300px; overflow-y: auto;">
                <table class="data-table" id="modalStudentsTable">
                    <thead>
                        <tr><th>Matricule</th><th>Name</th><th>Program</th><th>Level</th></tr>
                    </thead>
                    <tbody id="modalStudentsBody">
                        <tr><td colspan="4" style="text-align: center; padding: 20px; color: #94a3b8;">Loading students...</td></tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<!-- Edit Announcement Modal -->
<div id="editAnnModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <h3 class="modal-title">Edit Announcement</h3>
            <button class="close-btn" onclick="closeEditModal()">&times;</button>
        </div>
        <form method="POST">
            <input type="hidden" name="announcement_id" id="edit_ann_id">
            <div style="margin-bottom: 15px;">
                <label>Title:</label>
                <input type="text" name="title" id="edit_ann_title" class="form-control" required style="width: 100%; border: 1px solid #ddd; padding: 10px; border-radius: 5px;">
            </div>
            <div style="margin-bottom: 15px;">
                <label>Targets (Select multiple):</label>
                <select name="course_ids[]" id="edit_ann_targets" class="form-control" multiple style="width: 100%; border: 1px solid #ddd; padding: 10px; border-radius: 5px; height: 100px;">
                    <option value="">Global (All students)</option>
                    <?php
                    // Get courses assigned to this lecturer
                    $stmtCourses = $pdo->prepare("SELECT c.course_id, c.course_code, c.course_name FROM courses c JOIN course_assignments ca ON c.course_id = ca.course_id WHERE ca.staff_id = ?");
                    $stmtCourses->execute([$_SESSION['user_id']]);
                    $staffCourses = $stmtCourses->fetchAll();
                    foreach ($staffCourses as $sc) {
                        echo '<option value="'.$sc['course_id'].'">'.htmlspecialchars($sc['course_code'] . ' - ' . $sc['course_name']).'</option>';
                    }
                    ?>
                </select>
                <small style="color: #718096;">Hold Ctrl (Cmd) to select multiple.</small>
            </div>
            <div style="margin-bottom: 15px;">
                <label>Content:</label>
                <textarea name="content" id="edit_ann_content" class="form-control" rows="4" required style="width: 100%; border: 1px solid #ddd; padding: 10px; border-radius: 5px;"></textarea>
            </div>
            <div style="margin-bottom: 15px;">
                <label>Expiry Date (Optional):</label>
                <input type="datetime-local" name="expires_at" id="edit_ann_expires" class="form-control" style="width: 100%; border: 1px solid #ddd; padding: 10px; border-radius: 5px;">
            </div>
            <button type="submit" name="edit_announcement" class="btn"><i class="fas fa-save"></i> Save Changes</button>
        </form>
    </div>
</div>

<script>


function viewCourseDetails(data) {
    const fields = {
        'modalCourseTitle': data.name,
        'modalCourseCode': data.code,
        'modalCredits': data.credits,
        'modalPrograms': data.programs,
        'modalPrereqs': data.prereqs,
        'modalDesc': data.desc
    };
    
    for (const [id, value] of Object.entries(fields)) {
        const el = document.getElementById(id);
        if (el) el.innerText = value;
    }
    
    // Clear and show loading state for students
    const tbody = document.getElementById('modalStudentsBody');
    tbody.innerHTML = '<tr><td colspan="4" style="text-align: center; padding: 20px; color: #94a3b8;">Loading students...</td></tr>';
    
    const modal = document.getElementById('courseModal');
    if (modal) modal.style.display = 'flex';

    // Fetch students via API
    fetch(`../apis/get_course_students?course_id=${data.id}`)
        .then(response => response.json())
        .then(res => {
            if (res.students && res.students.length > 0) {
                // Store students globally for filtering
                window.currentModalStudents = res.students;
                renderModalStudents(res.students);
            } else {
                tbody.innerHTML = '<tr><td colspan="4" style="text-align: center; padding: 20px; color: #94a3b8;">No students enrolled yet.</td></tr>';
            }
        })
        .catch(err => {
            console.error('Fetch error:', err);
            tbody.innerHTML = '<tr><td colspan="4" style="text-align: center; padding: 20px; color: #e53e3e;">Failed to load students.</td></tr>';
        });
}

function renderModalStudents(students) {
    const tbody = document.getElementById('modalStudentsBody');
    tbody.innerHTML = students.map((s, index) => `
        <tr class="modal-student-row">
            <td>${index + 1}</td>
            <td><strong>${s.student_number}</strong></td>
            <td>${s.first_name} ${s.last_name}</td>
            <td><span class="badge" style="background:#edf2f7; color:#4a5568;">${s.program_name}</span></td>
            <td>Level ${s.current_year}</td>
        </tr>
    `).join('');
}

// Modal Student Search Logic
const modalSearch = document.getElementById('modalStudentSearch');
if (modalSearch) {
    modalSearch.addEventListener('input', function(e) {
        const term = e.target.value.toLowerCase();
        const students = window.currentModalStudents || [];
        const filtered = students.filter(s => 
            s.first_name.toLowerCase().includes(term) || 
            s.last_name.toLowerCase().includes(term) || 
            s.student_number.toLowerCase().includes(term) ||
            s.program_name.toLowerCase().includes(term)
        );
        renderModalStudents(filtered);
    });
}

// Event delegation for View Course buttons
document.addEventListener('click', function(e) {
    if (e.target.closest('.course-view-btn')) {
        const btn = e.target.closest('.course-view-btn');
        viewCourseDetails({
            id: btn.dataset.id,
            code: btn.dataset.code,
            name: btn.dataset.name,
            credits: btn.dataset.credits,
            programs: btn.dataset.programs,
            prereqs: btn.dataset.prereqs,
            desc: btn.dataset.desc
        });
    }
});

function closeModal() {
    const m = document.getElementById('courseModal');
    if (m) m.style.display = 'none';
}

function closeEditModal() {
    const m = document.getElementById('editAnnModal');
    if (m) m.style.display = 'none';
}

// Combined Dashboard Logic
document.addEventListener('DOMContentLoaded', function() {
    // 2. Announcements Search
    const annSearch = document.querySelector('.tab-search');
    if (annSearch) {
        annSearch.addEventListener('input', function() {
            const term = this.value.toLowerCase();
            document.querySelectorAll('.announcements-list .info-card').forEach(card => {
                card.style.display = card.textContent.toLowerCase().includes(term) ? '' : 'none';
            });
        });
    }

    // 2. Edit Announcement Logic
    document.querySelectorAll('.edit-ann-btn').forEach(btn => {
        btn.addEventListener('click', () => {
            try {
                const id = btn.dataset.id;
                const title = btn.dataset.title;
                const content = btn.dataset.content;
                const expires = btn.dataset.expires;
                const targets = JSON.parse(btn.dataset.targets || '[]');

                const setText = (targetId, val) => {
                    const el = document.getElementById(targetId);
                    if (el) el.value = val;
                };

                setText('edit_ann_id', id);
                setText('edit_ann_title', title);
                setText('edit_ann_content', content);
                setText('edit_ann_expires', expires);

                // Set multi-select targets
                const select = document.getElementById('edit_ann_targets');
                if (select) {
                    for (let i = 0; i < select.options.length; i++) {
                        select.options[i].selected = targets.includes(select.options[i].text.split(' - ')[0]);
                    }
                }

                const modal = document.getElementById('editAnnModal');
                if (modal) modal.style.display = 'flex';
            } catch (err) {
                console.error('Error parsing announcement data:', err);
                alert('Could not open edit modal due to a data error.');
            }
        });
    });

    // 3. Score Calculation
    const rows = document.querySelectorAll('.result-row');
    if (rows.length > 0) {
        rows.forEach(row => {
            const inputs = row.querySelectorAll('.score-input');
            const totalDisplay = row.querySelector('.total-display');
            const gradeDisplay = row.querySelector('.grade-display');

            const calculate = () => {
                let total = 0;
                inputs.forEach(input => {
                    total += parseFloat(input.value) || 0;
                });
                if (totalDisplay) totalDisplay.innerText = total.toFixed(1);
                if (gradeDisplay) gradeDisplay.innerText = getGrade(total);
            };

            inputs.forEach(input => input.addEventListener('input', calculate));
        });
    }

    // --- Sidebar Toggle Logic ---
    const sidebar = document.getElementById('sidebar');
    const toggleBtn = document.getElementById('sidebarToggle');
    const overlay = document.getElementById('sidebarOverlay');
    const mainContent = document.getElementById('mainContent');
    
    function toggleSidebar(e) {
        if (e) {
            e.preventDefault();
            e.stopPropagation();
        }
        
        if (sidebar) sidebar.classList.toggle('active');
        if (overlay) overlay.classList.toggle('active');
        
        const isActive = sidebar && sidebar.classList.contains('active');
        document.body.style.overflow = isActive ? 'hidden' : '';
    }

    if (toggleBtn) toggleBtn.onclick = toggleSidebar;
    if (overlay) overlay.onclick = toggleSidebar;
});

function getGrade(total) {
    if (total >= 80) return 'A';
    if (total >= 70) return 'B+';
    if (total >= 60) return 'B';
    if (total >= 55) return 'C+';
    if (total >= 50) return 'C';
    if (total >= 45) return 'D';
    if (total >= 35) return 'E';
    return 'F';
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

<?php include '../templates/footer.php'; ?>
