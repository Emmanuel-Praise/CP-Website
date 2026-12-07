<?php
require_once '../includes/db.php';
require_once '../includes/auth.php';

// Teaching roles share the staff dashboard
requireLogin();
if (!in_array($_SESSION['role'] ?? '', ['staff', 'professor', 'department_head'], true)) {
    header("Location: ../index.php?error=unauthorized");
    exit();
}

// Identify user
$stmt = $pdo->prepare("SELECT * FROM users WHERE user_id = ?");
$stmt->execute([$_SESSION['user_id']]);
$user = $stmt->fetch();

if (!$user) {
    header("Location: ../index.php");
    exit();
}

$staffId = $user['user_id'];

// First-time password setup: send them to the inline profile/password
// section instead of the legacy setup_password.php file (which does not
// exist and caused a redirect loop for staff with needs_password_reset=1).
$forcePasswordReset = !empty($user['needs_password_reset']);
if ($forcePasswordReset && ($_GET['section'] ?? '') !== 'profile') {
    header("Location: dashboard.php?section=profile&force_reset=1");
    exit();
}

$showTeacherAppPrompt = !empty($_SESSION['teacher_app_prompt']);
unset($_SESSION['teacher_app_prompt']);

$section = $_GET['section'] ?? 'dashboard.php';
$title = 'Staff Dashboard - University Management System';
$css_file = 'staff-dashboard.css';
$extra_css = '<link rel="stylesheet" href="../assets/css/search.css"><link rel="stylesheet" href="../assets/css/birthday.css?v=' . time() . '"><link rel="stylesheet" href="../assets/css/staff-theme.css?v=' . time() . '">';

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

// Fetch distinct years the lecturer taught
$yStmt = $pdo->prepare("SELECT DISTINCT academic_year FROM class_sections WHERE faculty_id = ? ORDER BY academic_year DESC");
$yStmt->execute([$staffId]);
$years = $yStmt->fetchAll(PDO::FETCH_COLUMN);
if (!in_array($globalYear, $years)) $years[] = $globalYear;
rsort($years);

// Initialize status messages
$msg = $success_msg = $error_msg = '';

// Handle messages from PRG redirects
if (isset($_GET['success'])) {
    if ($_GET['success'] === 'results_saved') $success_msg = "Attendance and CA marks saved successfully!";
    if ($_GET['success'] === 'password_updated') $success_msg = "Password updated successfully!";
    if ($_GET['success'] === 'birthday_updated') $success_msg = "Birthday saved! You will now appear in Today's Birthdays.";
}
if (isset($_GET['posted'])) $success_msg = "Announcement posted successfully!";
if (isset($_GET['updated'])) $success_msg = "Announcement updated successfully!";
if (isset($_GET['deleted'])) $success_msg = "Announcement deleted successfully.";
if (isset($_GET['bulk_deleted'])) $success_msg = "Selected announcements deleted successfully.";
if (isset($_GET['uploaded'])) $success_msg = "Material uploaded successfully!";
if (isset($_GET['deleted_material'])) $success_msg = "Material deleted successfully.";
if (isset($_GET['dl_error'])) {
    $dlErr = $_GET['dl_error'];
    if ($dlErr === 'missing') $error_msg = "That file is missing on disk. Please re-upload the material.";
    elseif ($dlErr === 'unauthorized') $error_msg = "You are not authorized to download that material.";
    elseif ($dlErr === 'notfound') $error_msg = "Material not found.";
    else $error_msg = "Download failed. Please try again.";
}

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
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['batch_save_staff_results'])) {
    $results = $_POST['results'] ?? [];
    $sectionId = $_POST['section_id'] ?? null;

    try {
        // Ownership check: refuse scores for sections not assigned to this teacher
        $ownCheck = $pdo->prepare("SELECT COUNT(*) FROM class_sections WHERE section_id = ? AND faculty_id = ?");
        $ownCheck->execute([$sectionId, $staffId]);
        if (!$sectionId || (int)$ownCheck->fetchColumn() === 0) {
            throw new Exception("You are not assigned to this section.");
        }

        $pdo->beginTransaction();
        // Only update existing enrollments (never create score-only rows)
        $stmt = $pdo->prepare("
            UPDATE enrollments SET attendance_score = ?, ca_score = ?, enrollment_status = 'pending'
            WHERE student_id = ? AND section_id = ?
        ");

        foreach ($results as $studentId => $scores) {
            $att_raw = ($scores['attendance_score'] !== '' && $scores['attendance_score'] !== null) ? (float)$scores['attendance_score'] : 0;
            $ca_raw  = ($scores['ca_score'] !== '' && $scores['ca_score'] !== null) ? (float)$scores['ca_score'] : 0;
            // Server-side caps: attendance /10, CA /30
            $att_val = max(0, min(10, $att_raw));
            $ca_val  = max(0, min(30, $ca_raw));

            $stmt->execute([$att_val, $ca_val, $studentId, $sectionId]);
        }

        $pdo->commit();
        header("Location: dashboard.php?section=results&section_id=" . urlencode($sectionId) . "&success=results_saved");
        exit();
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $_SESSION['error_msg'] = "Failed to save results: " . $e->getMessage();
        header("Location: dashboard.php?section=results" . ($sectionId ? "&section_id=" . urlencode($sectionId) : ""));
        exit();
    }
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

// Handle Birthday Update (own date of birth only)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_birthday'])) {
    $dob = $_POST['dob'] ?? '';
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dob) || $dob > date('Y-m-d') || (int)substr($dob, 0, 4) < 1940) {
        $_SESSION['error_msg'] = "Please enter a valid date of birth.";
    } else {
        try {
            $pdo->prepare("UPDATE users SET date_of_birth = ? WHERE user_id = ?")->execute([$dob, $staffId]);
            header("Location: dashboard.php?section=profile&success=birthday_updated");
            exit();
        } catch (PDOException $e) {
            $_SESSION['error_msg'] = "Could not save birthday.";
        }
    }
    header("Location: dashboard.php?section=profile");
    exit();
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

        // Use the id of the row just inserted (no re-SELECT race)
        $annId = $pdo->query("SELECT LAST_INSERT_ID()")->fetchColumn();
        if (!$annId) {
            $annId = $pdo->query("SELECT announcement_id FROM announcements WHERE author_id = " . $pdo->quote($_SESSION['user_id']) . " ORDER BY created_at DESC LIMIT 1")->fetchColumn();
        }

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

// Handle Course Material Upload
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['upload_material'])) {
    $courseId = $_POST['course_id'];
    $title = trim($_POST['title']);
    $description = trim($_POST['description']);
    $file = $_FILES['material_file'];

    if (empty($title) || empty($file['name'])) {
        $_SESSION['error_msg'] = "Please provide both a title and a file.";
        header("Location: dashboard.php?section=notes&course_id=" . $courseId);
        exit();
    }

    $uploadDir = dirname(__DIR__) . '/uploads/materials/';
    if (!is_dir($uploadDir)) @mkdir($uploadDir, 0777, true);

    // Ownership check: teacher may only upload to their own assigned courses
    $ownCourse = $pdo->prepare("SELECT COUNT(*) FROM class_sections WHERE course_id = ? AND faculty_id = ?");
    $ownCourse->execute([$courseId, $staffId]);
    if ((int)$ownCourse->fetchColumn() === 0) {
        $_SESSION['error_msg'] = "You are not assigned to this course.";
        header("Location: dashboard.php?section=notes");
        exit();
    }

    // Validate file: 25 MB max, safe extensions only
    $allowedExts = ['pdf','doc','docx','ppt','pptx','xls','xlsx','txt','zip','jpg','jpeg','png'];
    $fileExt = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if (!in_array($fileExt, $allowedExts, true)) {
        $_SESSION['error_msg'] = "File type not allowed. Use PDF, Word, PowerPoint, Excel, TXT, ZIP or images.";
        header("Location: dashboard.php?section=notes&course_id=" . $courseId);
        exit();
    }
    if ($file['size'] > 25 * 1024 * 1024 || $file['error'] !== UPLOAD_ERR_OK) {
        $_SESSION['error_msg'] = "File upload failed or exceeds 25 MB.";
        header("Location: dashboard.php?section=notes&course_id=" . $courseId);
        exit();
    }

    $fileName = preg_replace("/[^a-zA-Z0-9._-]/", "_", $title) . "_" . time() . "." . $fileExt;
    $targetPath = $uploadDir . $fileName;

    if (move_uploaded_file($file['tmp_name'], $targetPath)) {
            try {
                $pdo->beginTransaction(); // Start transaction for material upload
                // Detect whether academic_year column exists (older DBs lack it)
                $hasYearCol = false;
                try {
                    $colCheck = $pdo->query("SHOW COLUMNS FROM course_materials LIKE 'academic_year'");
                    $hasYearCol = (bool)$colCheck->fetch();
                } catch (PDOException $e) { $hasYearCol = false; }
                if ($hasYearCol) {
                    $stmt = $pdo->prepare("INSERT INTO course_materials (material_id, course_id, staff_id, academic_year, title, description, file_name, file_path, file_type, file_size) VALUES (UUID(), ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                    $stmt->execute([
                        $courseId,
                        $staffId,
                        $globalYear,
                        $title,
                        $description,
                        $file['name'],
                        $fileName,
                        $file['type'],
                        $file['size']
                    ]);
                } else {
                    $stmt = $pdo->prepare("INSERT INTO course_materials (material_id, course_id, staff_id, title, description, file_name, file_path, file_type, file_size) VALUES (UUID(), ?, ?, ?, ?, ?, ?, ?, ?)");
                    $stmt->execute([
                        $courseId,
                        $staffId,
                        $title,
                        $description,
                        $file['name'],
                        $fileName,
                        $file['type'],
                        $file['size']
                    ]);
                }
                $pdo->commit();
                header("Location: dashboard.php?section=notes&course_id=" . $courseId . "&uploaded=1");
                exit();
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                @unlink($targetPath); // Remove file if DB fail
                $_SESSION['error_msg'] = "Database error: " . $e->getMessage();
                header("Location: dashboard.php?section=notes&course_id=" . $courseId);
                exit();
            }
        } else {
            $_SESSION['error_msg'] = "Failed to move uploaded file.";
            header("Location: dashboard.php?section=notes&course_id=" . $courseId);
            exit();
        }
}

// Handle Course Material Deletion
if (isset($_GET['delete_material'])) {
    $materialId = $_GET['delete_material'];
    $courseId = $_GET['course_id'] ?? '';
    try {
        $pdo->beginTransaction(); // Start transaction for material deletion
        // Find file path first
        $stmt = $pdo->prepare("SELECT file_path FROM course_materials WHERE material_id = ? AND staff_id = ?");
        $stmt->execute([$materialId, $staffId]);
        $filePath = $stmt->fetchColumn();

        if ($filePath) {
            $fullPath = dirname(__DIR__) . '/uploads/materials/' . basename((string)$filePath);
            if (file_exists($fullPath)) @unlink($fullPath);
            
            $pdo->prepare("DELETE FROM course_materials WHERE material_id = ? AND staff_id = ?")->execute([$materialId, $staffId]);
            $pdo->commit();
            header("Location: dashboard.php?section=notes&course_id=" . $courseId . "&deleted_material=1");
            exit();
        } else {
            $_SESSION['error_msg'] = "Material not found or you don't have permission to delete it.";
            header("Location: dashboard.php?section=notes&course_id=" . $courseId);
            exit();
        }
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $_SESSION['error_msg'] = "Error deleting material: " . $e->getMessage();
        header("Location: dashboard.php?section=notes&course_id=" . $courseId);
        exit();
    }
}

try {
    // Get staff record using correct ID key
    $stmt = $pdo->prepare("SELECT s.*, d.department_name FROM staff s LEFT JOIN departments d ON s.department_id = d.department_id WHERE s.staff_id = ?");
    $stmt->execute([$staffId]);
    $staff = $stmt->fetch();

    // Own date of birth for the birthday card prefill
    $staffDob = '';
    try {
        $dobStmt = $pdo->prepare("SELECT date_of_birth FROM users WHERE user_id = ?");
        $dobStmt->execute([$staffId]);
        $staffDob = (string)($dobStmt->fetchColumn() ?? '');
        if ($staffDob === '0000-00-00') $staffDob = '';
    } catch (PDOException $e) { $staffDob = ''; }

    if ($staff) {
        // Count assigned courses (own sections in the selected year/semester)
        try {
            $stmtC = $pdo->prepare("
                SELECT COUNT(DISTINCT cs.course_id)
                FROM class_sections cs
                WHERE cs.faculty_id = ?
                AND cs.academic_year = ?
                AND (cs.semester = ? OR (cs.semester = 'First' AND ? = '1') OR (cs.semester = 'Second' AND ? = '2'))
                AND cs.is_active = 1
            ");
            $stmtC->execute([$staffId, $filterYear, $filterSem, $filterSem, $filterSem]);
            $stats['courses'] = (int)$stmtC->fetchColumn();
        } catch (PDOException $e) {
            echo "<!-- STATS SQL ERROR: " . $e->getMessage() . " -->";
            $stats['courses'] = 0;
        }
        
        // Count actual enrollments across all assigned sections
        $stmtS = $pdo->prepare("
            SELECT COUNT(*)
            FROM enrollments e
            JOIN class_sections cs ON e.section_id = cs.section_id
            WHERE cs.faculty_id = ? AND cs.academic_year = ? AND (cs.semester = ? OR cs.semester = ?)
            AND e.enrollment_status IN ('enrolled','pending','completed')
        ");
        $stmtS->execute([$staffId, $filterYear, $filterSemInt, $filterSem]);
        $stats['students'] = (int)$stmtS->fetchColumn();

        // Pending = active enrollments with no exam score recorded yet
        $stmtP = $pdo->prepare("
            SELECT COUNT(*)
            FROM enrollments e
            JOIN class_sections cs ON e.section_id = cs.section_id
            WHERE cs.faculty_id = ? AND cs.academic_year = ? AND (cs.semester = ? OR cs.semester = ?)
            AND e.enrollment_status IN ('enrolled','pending')
            AND (e.exam_score IS NULL OR e.exam_score = 0)
        ");
        $stmtP->execute([$staffId, $filterYear, $filterSemInt, $filterSem]);
        $stats['results_pending'] = (int)$stmtP->fetchColumn();
    }
} catch (PDOException $e) {
    // Fail silently or log error
}

// Birthday feature
require_once '../includes/birthday_helper.php';
$staffUserId = $user['user_id'] ?? $_SESSION['user_id'];
$todaysBirthdays = getTodaysBirthdays($pdo, $staffUserId);
$myBirthday = isBirthdayToday($pdo, $staffUserId);
$myBirthdayWishes = $myBirthday ? getBirthdayWishes($pdo, $staffUserId) : [];
$myBirthdayWishCount = count($myBirthdayWishes);
$hasAlreadyWishedMap = [];
foreach ($todaysBirthdays as $bp) {
    $hasAlreadyWishedMap[$bp['user_id']] = hasAlreadyWished($pdo, $staffUserId, $bp['user_id']);
}
?>
<?php include '../templates/header.php'; ?>

<script>
// Define toggle function IMMEDIATELY to avoid ReferenceError
function toggleSidebarMenu(e) {
    if (e) {
        e.stopPropagation();
        e.preventDefault();
    }
    const sidebar = document.querySelector('.sidebar');
    const mainContent = document.querySelector('.main-content');
    const overlay = document.getElementById('sidebarOverlay');
    
    console.log('Failsafe Toggle Triggered');
    if (sidebar) sidebar.classList.toggle('active');
    if (mainContent) mainContent.classList.toggle('sidebar-active');
    if (overlay) overlay.classList.toggle('active');
}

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

<?php include '../templates/sidebar_staff.php'; ?>

<!-- Main Content -->
<div class="main-content" id="mainContent">
    <!-- Top Bar -->
    <div class="top-bar">
        <button class="top-bar-toggle" id="sidebarToggle" onclick="toggleSidebarMenu(event)">
            <i class="fas fa-bars"></i>
        </button>
        <div class="page-title">
            <img src="../assets/images/CATUC_LOGO.webp" alt="CATUC Logo" style="height: 30px; margin-right: 10px; vertical-align: middle;">
            <span><?php 
                $titles = [
                    'dashboard.php' => 'Staff dashboard.php',
                    'courses' => 'My Courses',
                    'results' => 'Manage Results',
                    'attendance' => 'Attendance Management',
                    'announcements' => 'Announcements',
                    'notes' => 'Course Notes',
                    'timetable' => 'University Timetable',
                    'profile' => 'My Profile'
                ];
                echo $titles[$section] ?? 'Staff dashboard.php';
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
            <div class="welcome-title">
                <i class="fas fa-hand-sparkles"></i>
                Welcome, <?php echo htmlspecialchars(trim($user['first_name'] . ' ' . $user['last_name'])); ?>!
            </div>
            <div class="welcome-subtitle">
                Access your assigned courses, manage student results, and communicate with your departments.
            </div>

            <div class="quick-stats">
                <div class="stat-card">
                    <div class="stat-value"><?php echo number_format($stats['courses']); ?></div>
                    <div class="stat-label">Assigned Courses</div>
                </div>
                <div class="stat-card">
                    <div class="stat-value"><?php echo number_format($stats['students']); ?></div>
                    <div class="stat-label">Total Student Enrollments</div>
                </div>
                <div class="stat-card">
                    <div class="stat-value"><?php echo number_format($stats['results_pending']); ?></div>
                    <div class="stat-label">Results Pending</div>
                </div>
            </div>
        </div>

        <div class="cards-grid">
            <a href="dashboard.php?section=courses" class="info-card" style="text-decoration: none; color: inherit;">
                <div class="card-title">
                    <i class="fas fa-book-reader"></i>
                    Course Materials
                </div>
                <div class="card-content">
                    Upload and manage lecture notes, assignments, and curriculum resources for your students.
                </div>
            </a>

            <a href="dashboard.php?section=results" class="info-card" style="text-decoration: none; color: inherit;">
                <div class="card-title">
                    <i class="fas fa-poll-h"></i>
                    Result Entry
                </div>
                <div class="card-content">
                    Submit and review student exam scores, continuous assessments, and final grades.
                </div>
            </a>
        </div>

        <!-- Enrollment Breakdown -->
        <div class="info-card" style="margin-top: 30px;">
            <div class="card-title" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:15px;">
                <span><i class="fas fa-users"></i> Course Enrollment Breakdown</span>
                <div style="display:flex; gap:10px; align-items:center; flex-wrap:wrap;">
                    <form method="GET" style="display:flex; gap:8px; align-items:center;">
                        <input type="hidden" name="section" value="dashboard.php">
                        <select name="year" class="form-control" onchange="this.form.submit()" style="padding:6px 10px; border-radius:8px; border:1px solid #e2e8f0; font-size:0.8rem;">
                            <?php foreach ($years as $y): ?>
                                <option value="<?php echo htmlspecialchars($y); ?>" <?php echo $y === $filterYear ? 'selected' : ''; ?>><?php echo htmlspecialchars($y); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <select name="sem" class="form-control" onchange="this.form.submit()" style="padding:6px 10px; border-radius:8px; border:1px solid #e2e8f0; font-size:0.8rem;">
                            <option value="1" <?php echo $filterSem === '1' ? 'selected' : ''; ?>>First Semester</option>
                            <option value="2" <?php echo $filterSem === '2' ? 'selected' : ''; ?>>Second Semester</option>
                        </select>
                    </form>
                    <div style="position:relative; width: 200px;">
                        <i class="fas fa-search" style="position:absolute; left:12px; top:50%; transform:translateY(-50%); color:var(--accent); font-size:0.85rem;"></i>
                        <input type="text" id="breakdownSearch" placeholder="Filter courses..." style="width:100%; padding: 8px 10px 8px 32px; border-radius: 8px; border: 1px solid #e2e8f0; background: #f8fafc; font-size: 0.85rem; outline:none;">
                    </div>
                </div>
            </div>
            <div class="card-content">
                <div class="table-container" style="border: none; box-shadow: none; margin-top: 10px;">
                    <table class="data-table" style="width: 100%;">
                        <thead>
                            <tr>
                                <th>Course</th>
                                <th>Sections</th>
                                <th>Students Enrolled</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php
                            // One row per course for the selected year/semester only.
                            // Counts active enrollments (enrolled/pending/completed), not dropped.
                            $stmtB = $pdo->prepare("
                                SELECT c.course_code, c.course_name,
                                COUNT(DISTINCT cs.section_id) AS section_count,
                                GROUP_CONCAT(DISTINCT cs.section_code ORDER BY cs.section_code SEPARATOR ', ') AS sections,
                                COUNT(DISTINCT CASE WHEN e.enrollment_status IN ('enrolled','pending','completed') THEN e.student_id END) AS student_count
                                FROM courses c
                                JOIN class_sections cs ON c.course_id = cs.course_id
                                LEFT JOIN enrollments e ON e.section_id = cs.section_id
                                WHERE cs.faculty_id = ?
                                AND cs.academic_year = ?
                                AND (cs.semester = ? OR (cs.semester = 'First' AND ? = '1') OR (cs.semester = 'Second' AND ? = '2'))
                                AND cs.is_active = 1
                                GROUP BY c.course_id
                                ORDER BY c.course_code
                            ");
                            $stmtB->execute([$staffId, $filterYear, $filterSem, $filterSem, $filterSem]);
                            $breakdown = $stmtB->fetchAll();
                            if (!$breakdown) {
                                echo '<tr><td colspan="3" style="text-align:center; color:#94a3b8; padding:18px;">No courses assigned for ' . htmlspecialchars($filterYear) . ' Semester ' . htmlspecialchars($filterSem) . '.</td></tr>';
                            }
                            foreach ($breakdown as $b) {
                                echo '<tr class="breakdown-row">';
                                echo '<td class="col-course-name"><strong>' . htmlspecialchars($b['course_code']) . '</strong> - ' . htmlspecialchars($b['course_name']) . '</td>';
                                echo '<td><span style="font-size:0.8rem; color:#475569;">' . htmlspecialchars($b['sections'] ?? '') . '</span> <span class="badge" style="background:#f0fdf4; color:#166534; padding:2px 8px; border-radius:10px; font-size:0.7rem; font-weight:700;">' . (int)$b['section_count'] . '</span></td>';
                                echo '<td><span class="badge" style="background:#edf2f7; color:#2d3748; padding: 4px 10px; border-radius: 6px; font-weight: 600;">' . (int)$b['student_count'] . ' Students</span></td>';
                                echo '</tr>';
                            }
                            ?>
                        </tbody>
                    </table>
                </div>

                <script>
                document.getElementById('breakdownSearch')?.addEventListener('input', function(e) {
                    const term = e.target.value.toLowerCase();
                    const rows = document.querySelectorAll('.breakdown-row');
                    rows.forEach(row => {
                        const name = row.querySelector('.col-course-name').textContent.toLowerCase();
                        if (name.includes(term)) {
                            row.style.display = '';
                        } else {
                            row.style.display = 'none';
                        }
                    });
                });
                </script>
            </div>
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

    <?php if ($section === 'courses'): ?>
    <div id="courses-section" class="dashboard-content active">
        <div class="section-header" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:15px; margin-bottom: 25px;">
            <h3 class="section-title" style="margin:0;">
                <i class="fas fa-book"></i>
                My Assigned Courses
            </h3>
            
            <form method="GET" action="dashboard.php" class="results-filter-form" style="display:flex; gap:15px; align-items:center;">
                <input type="hidden" name="section" value="courses">
                
                <div class="filter-group" style="display:flex; align-items:center; gap:5px;">
                    <label style="margin:0; font-weight:600;">Session:</label>
                    <select name="year" onchange="this.form.submit()" style="padding: 5px 10px; border-radius: 6px; border: 1px solid #cbd5e0; background: white; font-size: 0.9rem; color: var(--primary);">
                        <?php 
                        // Fetch distinct years the lecturer taught (moved to top of file)
                        foreach ($years as $y) {
                            $sel = ($filterYear === $y) ? 'selected' : '';
                            echo "<option value=\"$y\" $sel>" . htmlspecialchars($y) . "</option>";
                        }
                        ?>
                    </select>
                </div>

                <div class="filter-group" style="display:flex; align-items:center; gap:5px;">
                    <label style="margin:0; font-weight:600;">Semester:</label>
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
            </form>
        </div>

        <div class="table-container">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Course Code</th>
                        <th>Level</th>
                        <th>Course Title</th>
                        <th>Credits</th>
                        <th>Students</th>
                    </tr>
                </thead>
                <tbody>
                    <?php
                    try {
                        $stmt = $pdo->prepare("
                            SELECT c.*, 
                                   COALESCE(e_stats.student_count, 0) as student_count,
                                   GROUP_CONCAT(DISTINCT p.program_name SEPARATOR ', ') as programs
                            FROM courses c
                            JOIN class_sections cs ON c.course_id = cs.course_id
                            LEFT JOIN course_programs cp ON c.course_id = cp.course_id
                            LEFT JOIN programs p ON cp.program_id = p.program_id
                            LEFT JOIN (
                                SELECT 
                                    e.section_id,
                                    COUNT(*) as student_count
                                FROM enrollments e
                                GROUP BY e.section_id
                            ) e_stats ON cs.section_id = e_stats.section_id
                            WHERE cs.faculty_id = ? AND cs.academic_year = ? AND (cs.semester = ? OR cs.semester = ?)
                            GROUP BY c.course_id
                            ORDER BY c.course_code ASC
                        ");
                        $stmt->execute([$staffId, $filterYear, $filterSemInt, $filterSem]);
                        $courses = $stmt->fetchAll();
                        
                        if ($courses) {
                            foreach ($courses as $course) {
                                $courseId = $course['course_id'];
                                // Fetch students list for this course specifically to minimize initial load
                                // Only fetching basic info as requested
                                try {
                                    $stmtStudents = $pdo->prepare("
                                        SELECT u.first_name, u.last_name, s.student_number as matricule, p.program_name
                                        FROM enrollments e
                                        JOIN users u ON e.student_id = u.user_id
                                        JOIN students s ON u.user_id = s.student_id
                                        LEFT JOIN programs p ON s.program_id = p.program_id
                                        WHERE e.section_id = (SELECT section_id FROM class_sections WHERE course_id = ? AND faculty_id = ? AND academic_year = ? AND (semester = ? OR semester = ?) LIMIT 1)
                                        ORDER BY u.last_name ASC, u.first_name ASC
                                    ");
                                    $stmtStudents->execute([$courseId, $staffId, $filterYear, $filterSemInt, $filterSem]);
                                    $courseStudents = $stmtStudents->fetchAll();
                                } catch (PDOException $e) {
                                    $courseStudents = [];
                                }

                                echo '<tr class="expandable-row" onclick="toggleDetails(\'course-' . $courseId . '\', this)">';
                                echo '<td><i class="fas fa-chevron-right"></i> ' . htmlspecialchars($course['course_code']) . '</td>';
                                echo '<td>' . htmlspecialchars($course['course_level']) . '</td>';
                                echo '<td>' . htmlspecialchars($course['course_name']) . '</td>';
                                echo '<td>' . htmlspecialchars($course['credits']) . '</td>';
                                echo '<td>' . htmlspecialchars($course['student_count']) . '</td>';
                                echo '</tr>';

                                echo '<tr class="details-row" id="course-' . $courseId . '">';
                                echo '<td colspan="5" style="padding: 0;">';
                                echo '<div class="student-list-container">';
                                if ($courseStudents) {
                                    echo '<table class="student-list-table">';
                                    echo '<thead>';
                                    echo '<tr><th>#</th><th>Student Name</th><th>Matricule</th><th>Program</th></tr>';
                                    echo '</thead>';
                                    echo '<tbody>';
                                    foreach ($courseStudents as $idx => $st) {
                                        echo '<tr>';
                                        echo '<td>' . ($idx + 1) . '</td>';
                                        echo '<td>' . htmlspecialchars($st['first_name'] . ' ' . $st['last_name']) . '</td>';
                                        echo '<td>' . htmlspecialchars($st['matricule']) . '</td>';
                                        echo '<td>' . htmlspecialchars($st['program_name'] ?? 'General') . '</td>';
                                        echo '</tr>';
                                    }
                                    echo '</tbody>';
                                    echo '</table>';
                                } else {
                                    echo '<p style="text-align:center; padding: 15px; color: #718096; font-size: 0.9rem;">No students found for this course.</p>';
                                }
                                echo '</div>';
                                echo '</td>';
                                echo '</tr>';
                            }
                        } else {
                            echo '<tr><td colspan="5" style="text-align: center; padding: 20px;">No courses assigned yet.</td></tr>';
                        }
                    } catch (PDOException $e) {
                        echo '<tr><td colspan="5" style="text-align: center; padding: 20px;">Error loading courses.</td></tr>';
                    }
                    ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php endif; ?>

    <?php if ($section === 'notes'): ?>
    <?php 
        $selectedCourseId = $_GET['course_id'] ?? null;
        $selectedCourse = null;
        if ($selectedCourseId) {
            // Only the teacher's own assigned courses may be opened here
            $stmt = $pdo->prepare("SELECT DISTINCT c.* FROM courses c
                JOIN class_sections cs ON c.course_id = cs.course_id
                WHERE c.course_id = ? AND cs.faculty_id = ? LIMIT 1");
            $stmt->execute([$selectedCourseId, $staffId]);
            $selectedCourse = $stmt->fetch();
        }
    ?>
    <div id="notes-section" class="dashboard-content active">
        <div class="materials-container">
            <?php if ($selectedCourse): ?>
                <!-- Course Details & Upload -->
                <div class="materials-header">
                    <div>
                        <a href="dashboard.php?section=notes" class="btn btn-secondary" style="margin-bottom: 20px; display: inline-flex; align-items: center; gap: 8px; text-decoration: none;">
                            <i class="fas fa-arrow-left"></i> Back to Courses
                        </a>
                        <h2 class="section-title">
                            <i class="fas fa-file-pdf"></i> 
                            Materials: <?php echo htmlspecialchars($selectedCourse['course_code'] . ' - ' . $selectedCourse['course_name']); ?>
                        </h2>
                    </div>
                </div>

                <div class="upload-section">
                    <h3 style="margin-bottom: 20px; color: #4a5568;">
                        <i class="fas fa-upload"></i> Upload New Note
                    </h3>
                    <form action="dashboard.php?section=notes&course_id=<?php echo $selectedCourseId; ?>" method="POST" enctype="multipart/form-data" class="upload-form">
                        <input type="hidden" name="course_id" value="<?php echo $selectedCourseId; ?>">
                        <div class="form-group">
                            <label>Title</label>
                            <input type="text" name="title" class="form-control" placeholder="e.g. Chapter 1: Introduction" required>
                        </div>
                        <div class="form-group">
                            <label>File (PDF, Doc, Image)</label>
                            <label class="file-input-label">
                                <i class="fas fa-cloud-upload-alt"></i>
                                <span>Choose a file...</span>
                                <input type="file" name="material_file" required style="display:none;" onchange="this.previousElementSibling.innerText = this.files[0].name || 'Choose a file...'">
                            </label>
                        </div>
                        <div class="form-group full-width">
                            <label>Description (Optional)</label>
                            <textarea name="description" class="form-control" style="height: 100px;" placeholder="Brief summary of the material..."></textarea>
                        </div>
                        <button type="submit" name="upload_material" class="btn btn-primary" style="grid-column: span 2;">
                            <i class="fas fa-plus"></i> Upload Material
                        </button>
                    </form>
                </div>

                <div class="materials-grid">
                    <?php
                    try {
                        $stmt = $pdo->prepare("SELECT * FROM course_materials WHERE course_id = ? AND staff_id = ? ORDER BY upload_date DESC");
                        $stmt->execute([$selectedCourseId, $staffId]);
                        $materials = $stmt->fetchAll();

                        if ($materials):
                            foreach ($materials as $mat):
                                $ext = strtolower(pathinfo($mat['file_name'], PATHINFO_EXTENSION));
                                $iconClass = 'other-icon';
                                if (in_array($ext, ['pdf'])) $iconClass = 'pdf-icon';
                                elseif (in_array($ext, ['doc', 'docx'])) $iconClass = 'word-icon';
                                elseif (in_array($ext, ['png', 'jpg', 'jpeg'])) $iconClass = 'image-icon';
                                $matFileExists = file_exists(dirname(__DIR__) . '/uploads/materials/' . basename((string)($mat['file_path'] ?? '')));
                        ?>
                            <div class="material-card">
                                <div class="material-icon <?php echo $iconClass; ?>">
                                    <i class="far <?php 
                                        if ($ext == 'pdf') echo 'fa-file-pdf';
                                        elseif (in_array($ext, ['png','jpg','jpeg'])) echo 'fa-file-image';
                                        else echo 'fa-file-alt';
                                    ?>"></i>
                                </div>
                                <div class="material-info">
                                    <h4><?php echo htmlspecialchars($mat['title']); ?></h4>
                                    <p><?php echo htmlspecialchars($mat['description']); ?></p>
                                </div>
                                <div class="material-meta">
                                    <span><?php echo date('M d, Y', strtotime($mat['upload_date'])); ?></span>
                                    <?php if (!$matFileExists): ?>
                                        <span style="font-size:12px;color:#b45309;font-weight:600;">File missing on disk — please re-upload</span>
                                    <?php endif; ?>
                                    <div style="display: flex; gap: 8px;">
                                        <a href="../student/download_material.php?id=<?php echo urlencode($mat['material_id']); ?>" class="action-btn view-btn" title="Download">
                                            <i class="fas fa-download"></i>
                                        </a>
                                        <a href="dashboard.php?section=notes&course_id=<?php echo $selectedCourseId; ?>&delete_material=<?php echo $mat['material_id']; ?>" 
                                           class="action-btn delete-btn" title="Delete" 
                                           onclick="return confirm('Are you sure you want to delete this material?')">
                                            <i class="fas fa-trash"></i>
                                        </a>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; else: ?>
                            <div style="grid-column: 1 / -1; text-align: center; padding: 40px; background: white; border-radius: 12px; box-shadow: 0 2px 10px rgba(0,0,0,0.05);">
                                <i class="fas fa-folder-open" style="font-size: 50px; color: #e2e8f0; margin-bottom: 15px;"></i>
                                <p style="color: #718096;">No materials uploaded yet for this course.</p>
                            </div>
                        <?php endif; 
                    } catch (PDOException $e) {
                         echo '<p class="alert error" style="display: block;">Error loading materials.</p>';
                    }
                    ?>
                </div>

            <?php else: ?>
                <!-- Course Selection List -->
                <div class="materials-header">
                    <h2 class="section-title">
                        <i class="fas fa-file-pdf"></i> Manage Course Notes
                    </h2>
                </div>
                <p style="margin-bottom: 25px; color: #718096;">Select a course below to upload or manage its lecture notes and materials.</p>
                <div class="materials-grid">
                    <?php
                    try {
                        // One card per OWN course in the selected year/semester;
                        // count shows this teacher's own uploads (matches the list).
                        $stmt = $pdo->prepare("
                            SELECT DISTINCT c.course_id, c.course_code, c.course_name,
                            (SELECT COUNT(*) FROM course_materials WHERE course_id = c.course_id AND staff_id = ?) as material_count
                            FROM courses c
                            JOIN class_sections cs ON c.course_id = cs.course_id
                            WHERE cs.faculty_id = ?
                            AND cs.academic_year = ?
                            AND (cs.semester = ? OR (cs.semester = 'First' AND ? = '1') OR (cs.semester = 'Second' AND ? = '2'))
                            AND cs.is_active = 1
                            ORDER BY c.course_code
                        ");
                        $stmt->execute([$staffId, $staffId, $filterYear, $filterSem, $filterSem, $filterSem]);
                        $activeCourses = $stmt->fetchAll();

                        if ($activeCourses) {
                            foreach ($activeCourses as $c): ?>
                                <div class="info-card note-course-card" onclick="window.location.href='dashboard.php?section=notes&course_id=<?php echo $c['course_id']; ?>'">
                                    <div class="card-title">
                                        <i class="fas fa-book"></i>
                                        <?php echo htmlspecialchars($c['course_code']); ?>
                                    </div>
                                    <div class="card-content">
                                        <p><strong><?php echo htmlspecialchars($c['course_name']); ?></strong></p>
                                        <p style="margin-top: 10px; font-size: 14px;">
                                            <i class="fas fa-paperclip"></i> <?php echo $c['material_count']; ?> Materials Uploaded
                                        </p>
                                    </div>
                                </div>
                            <?php endforeach;
                        } else {
                            echo '<p style="grid-column:1/-1; text-align:center; padding:40px; color:#718096;">No courses assigned for the current semester.</p>';
                        }
                    } catch (PDOException $e) {
                        $errorMsg = htmlspecialchars($e->getMessage());
                        echo '<p class="alert error" style="display: block;">Error loading courses: ' . $errorMsg . '</p>';
                    }
                    ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>

    <?php if ($section === 'results'): ?>
    <?php
        $selectedSectionId = $_GET['section_id'] ?? null;
        // Ownership check: teachers may only open their own sections
        $sectionOwned = false;
        if ($selectedSectionId) {
            $ownCheck = $pdo->prepare("SELECT COUNT(*) FROM class_sections WHERE section_id = ? AND faculty_id = ?");
            $ownCheck->execute([$selectedSectionId, $staffId]);
            $sectionOwned = ((int)$ownCheck->fetchColumn() > 0);
        }
    ?>
    <div id="results-section" class="dashboard-content active">
        <div class="section-header" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:15px; margin-bottom: 25px;">
            <h3 class="section-title" style="margin:0;">
                <i class="fas fa-poll-h"></i>
                Manage Academic Results
            </h3>
            
            <?php if (!$selectedSectionId): ?>
            <form method="GET" action="dashboard.php" class="results-filter-form" style="display:flex; gap:15px; align-items:center;">
                <input type="hidden" name="section" value="results">
                
                <div class="filter-group" style="display:flex; align-items:center; gap:5px;">
                    <label style="margin:0; font-weight:600;">Session:</label>
                    <select name="year" onchange="this.form.submit()" style="padding: 5px 10px; border-radius: 6px; border: 1px solid #cbd5e0; background: white; font-size: 0.9rem; color: var(--primary);">
                        <?php 
                        foreach ($years as $y) {
                            $sel = ($filterYear == $y) ? 'selected' : '';
                            echo "<option value=\"$y\" $sel>" . htmlspecialchars($y) . "</option>";
                        }
                        ?>
                    </select>
                </div>

                <div class="filter-group" style="display:flex; align-items:center; gap:5px;">
                    <label style="margin:0; font-weight:600;">Semester:</label>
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
            </form>
            <?php endif; ?>

            <div class="search-box">
                <input type="text" id="staffCourseSearch" placeholder="Search courses..." style="padding: 10px 15px; border: 1px solid #e2e8f0; border-radius: 8px; width: 280px; font-size: 0.95rem;">
            </div>
        </div>

        <?php if (!$selectedSectionId || !$sectionOwned): ?>
            <?php if ($selectedSectionId && !$sectionOwned): ?>
            <div class="alert error" style="display:block; margin-bottom:18px;">You are not assigned to this section.</div>
            <?php endif; ?>
            <!-- Show Section List -->
            <div class="cards-grid">
                <?php
                try {
                    // Strict: one card per OWN section in the selected year/semester.
                    // Counts active enrollments only (dropped excluded).
                    $stmt = $pdo->prepare("
                        SELECT c.course_code, c.course_name, cs.section_code, cs.section_id, cs.semester, cs.academic_year,
                               COUNT(DISTINCT CASE WHEN e.enrollment_status IN ('enrolled','pending','completed') THEN e.student_id END) as total_students,
                               COUNT(DISTINCT CASE WHEN e.enrollment_status = 'completed' THEN e.student_id END) as completed_count
                        FROM class_sections cs
                        JOIN courses c ON c.course_id = cs.course_id
                        LEFT JOIN enrollments e ON e.section_id = cs.section_id
                        WHERE cs.faculty_id = ?
                        AND cs.academic_year = ?
                        AND (cs.semester = ? OR (cs.semester = 'First' AND ? = '1') OR (cs.semester = 'Second' AND ? = '2'))
                        AND cs.is_active = 1
                        GROUP BY cs.section_id
                        ORDER BY c.course_code ASC
                    ");
                    $stmt->execute([$staffId, $filterYear, $filterSem, $filterSem, $filterSem]);
                    $sections = $stmt->fetchAll();

                    if ($sections) {
                        foreach ($sections as $s) {
                            $total = (int)$s['total_students'];
                            $completed = (int)$s['completed_count'];
                            $pending_count = max(0, $total - $completed);

                            echo '<a href="dashboard.php?section=results&section_id=' . $s['section_id'] . '" class="info-card staff-course-card" data-search="' . strtolower(htmlspecialchars($s['course_code'] . ' ' . $s['course_name'])) . '" style="text-decoration: none; color: inherit;">';
                            echo '<div class="card-title">' . htmlspecialchars($s['course_code']) . ' - ' . htmlspecialchars($s['course_name']) . '</div>';
                            echo '<div class="card-content">';
                            
                            $staffAy = $s['academic_year'] ?? '-';
                            $rawStaffSem = $s['semester'] ?? '-';
                            $staffSemFmt = (strpos(strtolower($rawStaffSem), 'semester') !== false) ? $rawStaffSem : $rawStaffSem . ' Semester';
                            
                            echo '<div style="font-size:0.95rem; margin-bottom:8px; line-height:1.5;">';
                            echo '<strong>' . htmlspecialchars($staffAy) . '</strong> &mdash; <strong>' . htmlspecialchars($staffSemFmt) . '</strong>';
                            echo '</div>';
                            
                            echo '<div style="display:flex; justify-content:space-between; align-items:center; margin-top:10px;">';
                            echo '<span>' . $total . ' Enrolled</span>';
                            
                            if ($total === 0) {
                                echo '<span class="status-badge" style="background:#edf2f7; color:#4a5568;"><i class="fas fa-info-circle"></i> No Students</span>';
                            } elseif ($pending_count > 0) {
                                echo '<span class="status-badge status-pending">' . $pending_count . ' Pending</span>';
                            } else {
                                echo '<span class="status-badge status-complete"><i class="fas fa-check"></i> Complete</span>';
                            }
                            echo '</div></div></a>';
                        }
                    } else {
                        echo '<p style="text-align: center; color: #718096; width: 100%; padding: 20px;">No course sections assigned for results entry in this semester.</p>';
                    }
                } catch (PDOException $e) {
                    echo '<div class="alert alert-error">Error loading sections.</div>';
                }
                ?>
            </div>
            
            <script>
            // Live search filtering for Staff Courses
            document.getElementById('staffCourseSearch')?.addEventListener('input', function(e) {
                const term = e.target.value.toLowerCase();
                const cards = document.querySelectorAll('.staff-course-card');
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
            <!-- Show Student List for Section -->
            <div class="section-actions" style="margin-bottom: 20px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:15px;">
                <a href="dashboard.php?section=results" class="btn btn-secondary">
                    <i class="fas fa-arrow-left"></i> Back to Sections
                </a>
                <div style="position:relative; width:300px;">
                    <i class="fas fa-search" style="position:absolute; left:12px; top:50%; transform:translateY(-50%); color:var(--accent); font-size:0.9rem;"></i>
                    <input type="text" id="staffResultSearch" placeholder="Search student name..." style="width:100%; padding: 10px 12px 10px 35px; border-radius: 10px; border: 1px solid #e2e8f0; background: white; font-size: 0.9rem; font-weight:600; color: var(--primary); outline:none; transition:all 0.2s;">
                </div>
            </div>

            <form method="POST">
                <input type="hidden" name="section_id" value="<?= $selectedSectionId ?>">
                <div class="table-container">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>#</th>
                                <th>Student Name</th>
                                <th>Program</th>
                                <th>Level</th>
                                <th title="Max: 10">Atten (10)</th>
                                <th title="Max: 30">CA (30)</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php
                            try {
                                // Query students actually enrolled in this section
                                $stmt = $pdo->prepare("
                                    SELECT 
                                        u.first_name, u.last_name, 
                                        u.user_id as student_id,
                                        p.program_name, 
                                        s.current_year,
                                        e.enrollment_id, 
                                        e.attendance_score, e.ca_score, e.practicals_score, e.exam_score, 
                                        e.total_score, e.grade, e.enrollment_status
                                    FROM users u
                                    JOIN students s ON u.user_id = s.student_id
                                    LEFT JOIN programs p ON s.program_id = p.program_id
                                    JOIN enrollments e ON s.student_id = e.student_id AND e.section_id = ?
                                    ORDER BY u.last_name ASC, u.first_name ASC
                                ");
                                $stmt->execute([$selectedSectionId]);
                                $enrollments = $stmt->fetchAll();
                                if ($enrollments) {
                                    $serial = 1;
                                    foreach ($enrollments as $enr) {
                                        echo '<tr class="result-row">';
                                        echo '<td>' . $serial++ . '</td>';
                                        echo '<td class="col-student-name">' . htmlspecialchars($enr['first_name'] . ' ' . $enr['last_name']) . '</td>';
                                        echo '<td><small>' . htmlspecialchars($enr['program_name'] ?? 'N/A') . '</small></td>';
                                        echo '<td>L' . $enr['current_year'] . '</td>';
                                        echo '<td><input type="number" step="0.5" max="10" name="results[' . $enr['student_id'] . '][attendance_score]" value="' . ($enr['attendance_score'] !== null ? $enr['attendance_score'] : '') . '" class="form-control score-input" style="width: 80px; padding: 5px;"></td>';
                                        echo '<td><input type="number" step="0.5" max="30" name="results[' . $enr['student_id'] . '][ca_score]" value="' . ($enr['ca_score'] !== null ? $enr['ca_score'] : '') . '" class="form-control score-input" style="width: 80px; padding: 5px;"></td>';
                                        echo '<td>';
                                        if (isset($enr['enrollment_status']) && in_array($enr['enrollment_status'], ['pending', 'completed'])) {
                                            echo '<span style="color:var(--green); font-weight:600;"><i class="fas fa-check-circle"></i> Entered</span>';
                                        } else {
                                            echo '<span style="color:#64748b;"><i class="far fa-circle"></i> Pending</span>';
                                        }
                                        echo '</td>';
                                        echo '</tr>';
                                    }
                                } else {
                                    echo '<tr><td colspan="7" style="text-align: center; padding: 20px;">No students enrolled in this section.</td></tr>';
                                }
                            } catch (PDOException $e) {
                                echo '<tr><td colspan="7" style="text-align: center; padding: 20px;">Error loading students.</td></tr>';
                            }
                            ?>
                        </tbody>
                    </table>
                </div>
                <?php if ($enrollments): ?>
                <div style="margin-top: 24px; text-align: right;">
                    <button type="submit" name="batch_save_staff_results" class="btn btn-primary" style="padding: 12px 24px; font-weight: 600;">
                        <i class="fas fa-save" style="margin-right: 8px;"></i> Save All Changes
                    </button>
                </div>
                <?php endif; ?>
            </form>

            <script>
            document.getElementById('staffResultSearch')?.addEventListener('input', function(e) {
                const term = e.target.value.toLowerCase();
                const rows = document.querySelectorAll('.result-row');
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
        <?php endif; ?>
    <?php endif; ?>

    <?php if ($section === 'attendance'): ?>
    <!-- Attendance moved: teachers take attendance via My Courses -> Attendance button
         (course_attendance.php with the Present/Absent switch). -->
    <div id="attendance-section" class="dashboard-content active">
        <div class="info-card" style="text-align:center; padding:50px 20px;">
            <i class="fas fa-check-square" style="font-size:2.5rem; color:#16a34a; margin-bottom:12px;"></i>
            <h3 style="margin-bottom:8px;">Attendance has moved</h3>
            <p style="color:#64748b; margin-bottom:20px;">Go to <strong>My Courses</strong> and click <strong>Attendance</strong> on a course to mark Present / Absent.</p>
            <a href="courses.php" class="btn" style="text-decoration:none;"><i class="fas fa-book"></i> Go to My Courses</a>
        </div>
    </div>
    <script>window.location.replace('courses.php');</script>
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
                        // Courses assigned to this lecturer in the current year
                        $stmt = $pdo->prepare("
                            SELECT DISTINCT c.course_id, c.course_code, c.course_name
                            FROM courses c
                            JOIN class_sections cs ON c.course_id = cs.course_id
                            WHERE cs.faculty_id = ? AND cs.academic_year = ? AND cs.is_active = 1
                            ORDER BY c.course_code
                        ");
                        $stmt->execute([$_SESSION['user_id'], $filterYear]);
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
                // Only this lecturer's own announcements (system rows belong to admin)
                $stmt = $pdo->prepare("
                    SELECT a.*, GROUP_CONCAT(c.course_code SEPARATOR ', ') as targets, GROUP_CONCAT(c.course_name SEPARATOR ' | ') as target_names
                    FROM announcements a
                    LEFT JOIN announcement_courses ac ON a.announcement_id = ac.announcement_id
                    LEFT JOIN courses c ON ac.course_id = c.course_id
                    WHERE a.author_id = ?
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
                             data-targets=\'' . json_encode(explode(', ', $ann['targets'] ?? '')) . '\'>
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
        <script>
        document.querySelector('#announcements-section .tab-search')?.addEventListener('input', function(e) {
            const term = e.target.value.toLowerCase();
            document.querySelectorAll('#announcements-section .announcements-list .info-card').forEach(card => {
                card.style.display = card.textContent.toLowerCase().includes(term) ? '' : 'none';
            });
        });
        </script>
    </div>
    <?php endif; ?>
    <?php if ($section === 'timetable'): ?>
    <?php
    // Fetch university timetable URLs from system_settings
    $sysValStmt = $pdo->prepare("SELECT setting_key, setting_value FROM system_settings WHERE setting_key IN ('timetable_semester_url', 'timetable_resit_url')");
    $sysValStmt->execute();
    $sysTT = $sysValStmt->fetchAll(PDO::FETCH_KEY_PAIR);
    
    $curTTKey = ($filterSem == '2') ? 'timetable_resit_url' : 'timetable_semester_url';
    $curTTPattern = ($filterSem == '2') ? 'Re-Sit' : 'Semester';
    $ttUrl = $sysTT[$curTTKey] ?? null;
    ?>
    <div id="timetable-section" class="dashboard-content active">
        <div class="section-header" style="margin-bottom: 25px;">
            <h3 class="section-title"><i class="fas fa-calendar-alt"></i> <?php echo $curTTPattern; ?> Timetable</h3>
        </div>

        <?php 
        // Check if file actually exists on disk
        $ttFileExists = false;
        if ($ttUrl) {
            $isExternalUrl = preg_match('/^https?:\/\//i', $ttUrl);
            if ($isExternalUrl) {
                $ttFileExists = true;
            } else {
                $localPath = dirname(__DIR__) . '/' . ltrim($ttUrl, '/');
                $ttFileExists = file_exists($localPath);
            }
        }
        ?>
        <?php if ($ttUrl && $ttFileExists): ?>
            <!-- Full University Timetable Card -->
            <div class="info-card" style="margin-bottom: 25px; border-top: 5px solid var(--accent);">
                <div class="card-title" style="display: flex; justify-content: space-between; align-items: center;">
                    <span><i class="fas fa-file-invoice"></i> Full University Timetable (<?php echo $curTTPattern; ?>)</span>
                    <a href="../<?php echo htmlspecialchars($ttUrl); ?>" target="_blank" class="btn btn-sm" style="background: var(--accent); color: white; border-radius: 8px; padding: 8px 16px; font-size: 0.85rem; display: flex; align-items: center; gap: 8px; text-decoration:none;">
                        <i class="fas fa-external-link-alt"></i> Open in New Tab
                    </a>
                </div>
                <div class="card-content" style="padding: 0;">
                    <?php 
                    $ext = strtolower(pathinfo($ttUrl, PATHINFO_EXTENSION));
                    if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp'])): ?>
                        <div style="max-height: 500px; overflow-y: auto; text-align: center; background: #f8fafc; padding: 20px;">
                            <img src="../<?php echo htmlspecialchars($ttUrl); ?>" alt="University Timetable" style="max-width: 100%; height: auto; border-radius: 8px; box-shadow: 0 4px 6px rgba(0,0,0,0.1);">
                        </div>
                    <?php elseif ($ext === 'pdf'): ?>
                        <div style="height: 600px; overflow: hidden; border-radius: 0 0 12px 12px;">
                            <iframe src="../<?php echo htmlspecialchars($ttUrl); ?>#toolbar=0" width="100%" height="100%" style="border: none;"></iframe>
                        </div>
                    <?php else: ?>
                        <div style="padding: 30px; text-align: center; color: #718096;">
                            <i class="fas fa-file-alt" style="font-size: 3rem; margin-bottom: 15px; opacity: 0.5;"></i>
                            <p>Full Timetable is available for download.</p>
                            <a href="../<?php echo htmlspecialchars($ttUrl); ?>" download class="btn" style="margin-top: 15px;">
                                <i class="fas fa-download"></i> Download Timetable
                            </a>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        <?php else: ?>
            <!-- No timetable uploaded yet -->
            <div class="info-card" style="margin-bottom: 25px; border-top: 5px solid #e2e8f0; background: #f8fafc;">
                <div class="card-content" style="padding: 30px; text-align: center; color: #718096;">
                    <i class="fas fa-calendar-times" style="font-size: 2.5rem; margin-bottom: 12px; display: block; opacity: 0.4;"></i>
                    <strong style="display: block; margin-bottom: 8px; color: #4a5568;">No <?php echo $curTTPattern; ?> Timetable Uploaded</strong>
                    <p style="font-size: 0.9rem;">The administrator has not yet uploaded the <?php echo $curTTPattern; ?> timetable. Please check back later.</p>
                </div>
            </div>
        <?php endif; ?>

        <!-- Lecturer's Personal Teaching Schedule -->
        <?php $typeFilter = $_GET['tt_type'] ?? 'semester'; // Default to weekly semester timetable ?>
        <div class="info-card" style="border-left: 5px solid var(--primary);">
            <div class="card-title" style="display:flex; justify-content:space-between; align-items:center;">
                <span><i class="fas fa-chalkboard-teacher"></i> My Teaching Schedule</span>
                <div style="display:flex; gap:10px;">
                    <a href="?section=timetable&tt_type=semester" style="font-size:0.75rem; text-decoration:none; color:<?php echo ($typeFilter === 'semester' ? '#fff' : '#4f46e5'); ?>; background:<?php echo ($typeFilter === 'semester' ? '#4f46e5' : '#ebf4ff'); ?>; padding:5px 12px; border-radius:15px; font-weight:700; border:1px solid #4f46e5;">Weekly</a>
                    <a href="?section=timetable&tt_type=resit" style="font-size:0.75rem; text-decoration:none; color:<?php echo ($typeFilter === 'resit' ? '#fff' : '#ea580c'); ?>; background:<?php echo ($typeFilter === 'resit' ? '#ea580c' : '#fff7ed'); ?>; padding:5px 12px; border-radius:15px; font-weight:700; border:1px solid #ea580c;">Exam</a>
                </div>
            </div>
            <div class="card-content">
                <?php
                try {
                    // Fetch courses assigned to this lecturer for the filtered period
                    $stmtMyCourses = $pdo->prepare("
                        SELECT DISTINCT c.course_code 
                        FROM class_sections cs 
                        JOIN courses c ON cs.course_id = c.course_id 
                        WHERE cs.faculty_id = ? AND cs.academic_year = ? AND (cs.semester = ? OR cs.semester = ?)
                    ");
                    $stmtMyCourses->execute([$staffId, $filterYear, $filterSemInt, $filterSem]);
                    $myCourseCodes = $stmtMyCourses->fetchAll(PDO::FETCH_COLUMN);

                    if ($myCourseCodes) {
                        $isStaffSemester = ($typeFilter === 'semester');
                        $placeholders = implode(',', array_fill(0, count($myCourseCodes), '?'));
                        $dayOrder = "FIELD(rt.day_of_week,'Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday')";
                        $orderBy = $isStaffSemester ? "$dayOrder, rt.start_time ASC" : "rt.exam_date ASC, rt.start_time ASC";
                        $normCodes = array_map(function($c){ return str_replace(' ', '', $c); }, $myCourseCodes);
                        $stmtMySlots = $pdo->prepare("
                            SELECT rt.*, c.course_name
                            FROM resit_timetable rt
                            LEFT JOIN courses c ON (REPLACE(rt.course_id, ' ', '') COLLATE utf8mb4_general_ci) = (REPLACE(c.course_code, ' ', '') COLLATE utf8mb4_general_ci)
                            WHERE (rt.type COLLATE utf8mb4_general_ci) = ?
                            AND (REPLACE(rt.course_id, ' ', '') COLLATE utf8mb4_general_ci) IN ($placeholders)
                            ORDER BY $orderBy
                        ");
                        $stmtMySlots->execute(array_merge([$typeFilter], $normCodes));
                        $mySlots = $stmtMySlots->fetchAll(PDO::FETCH_ASSOC);

                        if ($mySlots) {
                            if ($isStaffSemester) {
                                // ===== SEMESTER: Weekly Grid (Day × Time) =====
                                $timeSlots = [];
                                $grid = [];
                                foreach ($mySlots as $slot) {
                                    $tKey = date('H:i', strtotime($slot['start_time'])) . '–' . date('H:i', strtotime($slot['end_time']));
                                    $day  = $slot['day_of_week'] ?: 'TBA';
                                    if (!in_array($tKey, $timeSlots)) $timeSlots[] = $tKey;
                                    if (!isset($grid[$day][$tKey])) $grid[$day][$tKey] = [];
                                    $grid[$day][$tKey][] = ['code' => $slot['course_id'], 'name' => $slot['course_name'] ?? '', 'venue' => $slot['venue'] ?? ''];
                                }
                                // Inject Lunch Break (12:00 - 13:00)
                                if (!in_array('12:00–13:00', $timeSlots)) $timeSlots[] = '12:00–13:00';

                                // Sort time slots by start time
                                usort($timeSlots, function($a, $b) {
                                    return strcmp(explode('–', $a)[0], explode('–', $b)[0]);
                                });
                                $dayOrderArr = ['Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday','TBA'];
                                uksort($grid, fn($a,$b) => array_search($a,$dayOrderArr) - array_search($b,$dayOrderArr));
                                $nowDay = date('l'); $nowTime = date('H:i:s');
                                $thS = 'padding:10px 14px;font-weight:700;font-size:0.82rem;text-transform:uppercase;color:#1e293b;background:#f8fafc;border:1px solid #e2e8f0;white-space:nowrap;';
                                $tdDS = 'padding:10px 14px;font-weight:700;font-size:0.88rem;text-transform:uppercase;background:#eef2ff;border:1px solid #c7d2fe;white-space:nowrap;color:#3730a3;';
                                $tdS = 'padding:9px 12px;border:1px solid #e2e8f0;vertical-align:top;min-width:90px;background:#fff;';
                                $tdEs = 'padding:9px 12px;border:1px solid #e2e8f0;background:#f8fafc;';
                                echo '<div style="overflow-x:auto;margin-bottom:20px;">';
                                echo '<table style="border-collapse:collapse;width:100%;font-size:0.9rem;">';
                                echo '<thead><tr><th style="' . $thS . '">DAY / TIME</th>';
                                foreach ($timeSlots as $tKey) echo '<th style="' . $thS . '">' . htmlspecialchars($tKey) . '</th>';
                                echo '</tr></thead><tbody>';
                                foreach ($grid as $day => $slots) {
                                    $isToday = ($day === $nowDay);
                                    $rowDs = $tdDS . ($isToday ? 'background:#dbeafe;color:#1d4ed8;' : '');
                                    $displayDay = htmlspecialchars(strtoupper($day ?: 'TBA'));
                                    echo '<tr><td style="' . $rowDs . '">' . $displayDay . ($isToday ? ' <span style="font-size:0.65rem;background:#1d4ed8;color:#fff;padding:2px 5px;border-radius:99px;">TODAY</span>' : '') . '</td>';
                                    foreach ($timeSlots as $tKey) {
                                        if ($tKey === '12:00–13:00') {
                                            echo '<td style="' . $tdEs . ' text-align:center; vertical-align:middle; background:#fff7ed; color:#9a3412; font-weight:700; font-size:0.75rem; letter-spacing:0.1em;">LUNCH BREAK</td>';
                                        } elseif (!empty($slots[$tKey])) {
                                            $html = '';
                                            foreach ($slots[$tKey] as $e) {
                                                $html .= '<div style="font-weight:700;color:#1e293b;">' . htmlspecialchars($e['code']) . '</div>';
                                                if ($e['name']) $html .= '<div style="font-size:0.78rem;color:#64748b;">' . htmlspecialchars($e['name']) . '</div>';
                                                if ($e['venue']) $html .= '<div style="font-size:0.75rem;color:#94a3b8;">📍' . htmlspecialchars($e['venue']) . '</div>';
                                            }
                                            echo '<td style="' . $tdS . '">' . $html . '</td>';
                                        } else {
                                            echo '<td style="' . $tdEs . '"></td>';
                                        }
                                    }
                                    echo '</tr>';
                                }
                                echo '</tbody></table></div>';
                            } else {
                                // ===== RESIT: List with specific exam dates =====
                                echo '<div class="table-container" style="border:none;box-shadow:none;">';
                                echo '<table class="data-table" style="width:100%;">';
                                echo '<thead><tr><th>Course</th><th>Exam Date</th><th>Time</th><th>Venue</th></tr></thead><tbody>';
                                foreach ($mySlots as $slot) {
                                    $timeStr = date('H:i', strtotime($slot['start_time'])) . ' – ' . date('H:i', strtotime($slot['end_time']));
                                    $dateStr = $slot['exam_date'] ? date('D, M j, Y', strtotime($slot['exam_date'])) : 'TBA';
                                    echo '<tr>';
                                    echo '<td><strong>' . htmlspecialchars($slot['course_id']) . '</strong><br><small>' . htmlspecialchars($slot['course_name'] ?? 'N/A') . '</small></td>';
                                    echo '<td>' . $dateStr . '</td>';
                                    echo '<td>' . $timeStr . '</td>';
                                    echo '<td>' . htmlspecialchars($slot['venue'] ?? 'TBA') . '</td>';
                                    echo '</tr>';
                                }
                                echo '</tbody></table></div>';
                            }
                        } else {
                            echo '<div style="padding: 30px; text-align: center; color: #718096; background: #f8fafc; border-radius: 8px; border: 1px dashed #cbd5e1;">';
                            echo '<i class="fas fa-calendar-times" style="font-size: 2.5rem; margin-bottom: 10px; opacity: 0.5;"></i>';
                            echo '<p>No specific timetable slots found for your assigned courses in this ' . $curTTPattern . '.</p>';
                            echo '</div>';
                        }
                    } else {
                        echo '<p style="color:#718096;"><i class="fas fa-info-circle"></i> No courses assigned to you for this period.</p>';
                    }
                } catch (Exception $e) {
                    echo '<p class="text-danger">Error fetching schedule: ' . htmlspecialchars($e->getMessage()) . '</p>';
                }
                ?>
            </div>
        </div>
    </div>
    <?php elseif ($section === 'profile'): ?>
    <div id="profile-section" class="dashboard-content active">

        <?php if (isset($_GET['force_reset'])): ?>
        <div class="alert error" style="display:block; margin-bottom:18px; background:#fff7ed; border:1px solid #fdba74; color:#9a3412; padding:12px 16px; border-radius:10px; font-weight:600;">
            <i class="fas fa-triangle-exclamation"></i>
            First-time setup required: please set a new password below to activate your staff account.
        </div>
        <?php endif; ?>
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
                    <p>Department: <strong><?php echo htmlspecialchars($staff['department_name'] ?? 'General'); ?></strong></p>
                    <p>Position: <strong><?php echo htmlspecialchars($staff['position'] ?? 'Lecturer'); ?></strong></p>
                    <p>Email: <strong><?php echo htmlspecialchars($user['email']); ?></strong></p>
                </div>
            </div>

            <div class="info-card">
                <div class="card-title"><i class="fas fa-birthday-cake"></i> My Birthday</div>
                <div class="card-content">
                    <p style="color:#64748b; font-size:0.85rem; margin-bottom:12px;">Add your date of birth to appear in Today's Birthdays and receive wishes.</p>
                    <form method="POST">
                        <div class="form-group">
                            <label>Date of Birth</label>
                            <input type="date" name="dob" class="form-control" required
                                max="<?php echo date('Y-m-d'); ?>"
                                value="<?php echo htmlspecialchars($staffDob ?? ''); ?>">
                        </div>
                        <button type="submit" name="update_birthday" class="btn"><i class="fas fa-save"></i> Save Birthday</button>
                    </form>
                </div>
            </div>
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
                    $stmtCourses = $pdo->prepare("SELECT DISTINCT c.course_id, c.course_code, c.course_name FROM courses c JOIN class_sections cs ON c.course_id = cs.course_id WHERE cs.faculty_id = ?");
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

// Edit Announcement Logic
document.querySelectorAll('.edit-ann-btn').forEach(btn => {
    btn.addEventListener('click', () => {
        const id = btn.dataset.id;
        const title = btn.dataset.title;
        const content = btn.dataset.content;
        const expires = btn.dataset.expires;
        const targets = JSON.parse(btn.dataset.targets);

        const setText = (id, val) => {
            const el = document.getElementById(id);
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
    });
});



// Combined Dashboard Logic
    // 2. Score Calculation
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

<?php if ($showTeacherAppPrompt): ?>
<div id="teacherAppPrompt" role="dialog" aria-modal="true" aria-labelledby="teacherAppPromptTitle" style="position:fixed;inset:0;z-index:10000;display:flex;align-items:center;justify-content:center;padding:20px;background:rgba(15,23,42,.65);">
    <div style="width:min(440px,100%);padding:28px;border-radius:16px;background:#fff;box-shadow:0 20px 60px rgba(0,0,0,.25);text-align:center;">
        <h2 id="teacherAppPromptTitle" style="margin:0 0 10px;color:#172554;">Teach smarter with CATUC Portal</h2>
        <p style="margin:0 0 22px;color:#475569;">Use the app for quicker access to your courses, announcements, and teaching tools.</p>
        <a id="teacherAppOpenLink" href="#" style="display:none;margin:0 0 12px;padding:12px 18px;border-radius:8px;background:#1d4ed8;color:#fff;text-decoration:none;font-weight:600;">Open CATUC Portal app</a>
        <button type="button" id="teacherAppContinue" style="display:block;width:100%;padding:11px 18px;border:1px solid #cbd5e1;border-radius:8px;background:#fff;color:#334155;cursor:pointer;">Continue on the website</button>
    </div>
</div>
<script>
(function () {
    var prompt = document.getElementById('teacherAppPrompt');
    var openLink = document.getElementById('teacherAppOpenLink');
    var storeUrl = 'https://play.google.com/store/apps/details?id=com.catuc.cloud';
    if (/Android/i.test(navigator.userAgent)) {
        openLink.href = 'intent:#Intent;package=com.catuc.cloud;action=android.intent.action.MAIN;category=android.intent.category.LAUNCHER;S.browser_fallback_url=' + encodeURIComponent(storeUrl) + ';end';
        openLink.style.display = 'inline-block';
    }
    document.getElementById('teacherAppContinue').addEventListener('click', function () {
        prompt.remove();
    });
})();
</script>
<?php endif; ?>

<?php include '../templates/footer.php'; ?>
