<?php
require_once '../includes/db.php';
require_once '../includes/auth.php';
require_once '../includes/web_push.php';

requireLogin();
if (!in_array($_SESSION['role'] ?? '', ['staff', 'professor', 'department_head'], true)) {
    header("Location: ../index.php?error=unauthorized");
    exit();
}

$stmt = $pdo->prepare("SELECT * FROM users WHERE user_id = ?");
$stmt->execute([$_SESSION['user_id']]);
$user = $stmt->fetch();

if (!$user) {
    header("Location: ../index.php");
    exit();
}

$staffId = $user['user_id'];

if ($user['needs_password_reset']) {
    header("Location: dashboard.php?section=profile&force_reset=1");
    exit();
}

$courseId  = $_GET['course_id'] ?? '';
$sectionId = $_GET['section_id'] ?? '';
$classDate = $_GET['date'] ?? date('Y-m-d');
$viewDate  = $_GET['view_date'] ?? '';
$sessionNumber = (int)($_GET['session'] ?? $_POST['session_number'] ?? 1);
if ($sessionNumber < 1) $sessionNumber = 1;
if ($sessionNumber > 5) $sessionNumber = 5;
$successMsg = '';
$errorMsg   = '';

if ($courseId === '' || $sectionId === '') {
    header("Location: courses.php");
    exit();
}

// --- Auto-migration: allow multiple attendances per day (date + session_number) ---
$migrationError = '';
try {
    $colCheck = $pdo->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'attendance' AND COLUMN_NAME = 'session_number'")->fetchColumn();
    if ((int)$colCheck === 0) {
        $pdo->exec("ALTER TABLE `attendance` ADD COLUMN `session_number` TINYINT NOT NULL DEFAULT 1 AFTER `class_date`");
    }
    // Ensure unique key is (enrollment_id, class_date, session_number).
    // ORDER MATTERS (tested, error 1553 otherwise): ADD the new key FIRST so the
    // FK `attendance_ibfk_1 (enrollment_id)` has an index, THEN drop the old key.
    // Old last-year rows keep session_number=1, no data is deleted.
    $idxCheck = $pdo->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'attendance' AND INDEX_NAME = 'uniq_enroll_date_session'")->fetchColumn();
    if ((int)$idxCheck === 0) {
        try { $pdo->exec("ALTER TABLE `attendance` ADD UNIQUE KEY `uniq_enroll_date_session` (`enrollment_id`, `class_date`, `session_number`)"); } catch (Exception $e) { $migrationError = $e->getMessage(); }
    }
    try {
        $dupIdx = $pdo->query("
            SELECT INDEX_NAME, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS cols
            FROM INFORMATION_SCHEMA.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'attendance' AND NON_UNIQUE = 0 AND INDEX_NAME != 'PRIMARY' AND INDEX_NAME != 'uniq_enroll_date_session'
            GROUP BY INDEX_NAME
            HAVING cols = 'enrollment_id,class_date'
        ")->fetchAll();
        foreach ($dupIdx as $di) {
            try { $pdo->exec("ALTER TABLE `attendance` DROP INDEX `" . str_replace('`','',$di['INDEX_NAME']) . "`"); } catch (Exception $e) { if ($migrationError === '') $migrationError = $e->getMessage(); }
        }
    } catch (Exception $e) {}
    // Backfill nulls just in case
    try { $pdo->exec("UPDATE `attendance` SET `session_number` = 1 WHERE `session_number` IS NULL OR `session_number` < 1"); } catch (Exception $e) {}
} catch (Exception $e) { $migrationError = $e->getMessage(); }

try {
    $stmtC = $pdo->prepare("
        SELECT c.*, cs.section_code, cs.academic_year, cs.semester AS section_semester,
               cs.room_number, cs.schedule
        FROM courses c
        JOIN class_sections cs ON c.course_id = cs.course_id
        WHERE c.course_id = ? AND cs.section_id = ? AND cs.faculty_id = ?
    ");
    $stmtC->execute([$courseId, $sectionId, $staffId]);
    $course = $stmtC->fetch();

    if (!$course) {
        header("Location: courses.php");
        exit();
    }

    $courseCode    = htmlspecialchars($course['course_code']);
    $courseName    = htmlspecialchars($course['course_name']);
    $sectionCode   = htmlspecialchars($course['section_code'] ?? '');
    $description   = htmlspecialchars($course['description'] ?? '');
    $academicYear  = htmlspecialchars($course['academic_year'] ?? '');
    $semesterVal   = htmlspecialchars($course['section_semester'] ?? '');
    $roomNumber    = htmlspecialchars($course['room_number'] ?? '');
    $schedule      = htmlspecialchars($course['schedule'] ?? '');
    $credits       = (int)($course['credits'] ?? 0);
    $courseLevel   = (int)($course['course_level'] ?? 0);
} catch (PDOException $e) {
    header("Location: courses.php");
    exit();
}

$levelLabel = $courseLevel > 0 ? "Level $courseLevel" : 'All Levels';
$semesterFmt = (strpos(strtolower($semesterVal), 'second') !== false || $semesterVal === '2') ? 'Second Semester' : 'First Semester';

// Handle attendance save (per date + session, so multiple attendances per day are allowed)
// NOTE: relies on hidden <input name="save_attendance">, NOT the submit button value,
// because JS disables buttons on submit (disabled buttons are excluded from POST).
// Once a date + session has been taken, teachers can no longer edit it.
$justSavedDate = '';
$justSavedSession = 0;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_attendance'])) {
    $postDate = $_POST['class_date'] ?? $classDate;
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $postDate)) $postDate = $classDate;
    $postSession = (int)($_POST['session_number'] ?? $sessionNumber);
    if ($postSession < 1) $postSession = 1;
    if ($postSession > 5) $postSession = 5;
    $statuses = $_POST['status'] ?? [];
    $classDate = $postDate;
    $sessionNumber = $postSession;

    if ($migrationError !== '') {
        $errorMsg = "Database upgrade needed for multiple sessions per day failed: " . $migrationError;
    } else {
        // Block edits to any attendance that has already been taken
        $alreadyTaken = false;
        $checkFailed = false;
        try {
            $preCheck = $pdo->prepare("
                SELECT COUNT(*) FROM attendance a
                JOIN enrollments e ON e.enrollment_id = a.enrollment_id
                WHERE e.section_id = ? AND a.class_date = ? AND a.session_number = ?
            ");
            $preCheck->execute([$sectionId, $postDate, $postSession]);
            $alreadyTaken = ((int)$preCheck->fetchColumn() > 0);
        } catch (Exception $e) {
            $checkFailed = true;
        }

        if ($alreadyTaken) {
            $errorMsg = "Attendance for $postDate (Session $postSession) has already been taken and can no longer be edited. Please contact the administrator if a correction is needed.";
        } elseif ($checkFailed) {
            $errorMsg = "Unable to verify attendance status. Please try again.";
        } elseif (empty($statuses)) {
            $errorMsg = "No students submitted. Please try again.";
        } else {
        try {
            WebPush::ensureTables($pdo);

            $pdo->beginTransaction();

            $getEnrId = $pdo->prepare("
                SELECT enrollment_id FROM enrollments WHERE student_id = ? AND section_id = ?
                AND enrollment_status IN ('enrolled','pending','completed')
            ");
            $checkAtt = $pdo->prepare("
                SELECT attendance_id, status FROM attendance WHERE enrollment_id = ? AND class_date = ? AND session_number = ?
            ");
            $insertAtt = $pdo->prepare("
                INSERT INTO attendance (attendance_id, enrollment_id, class_date, session_number, status, recorded_by)
                VALUES (UUID(), ?, ?, ?, ?, ?)
            ");
            $updatePct = $pdo->prepare("
                UPDATE enrollments
                SET attendance_percentage = (
                    SELECT ROUND(
                        (SUM(CASE WHEN a.status IN ('present','late','excused') THEN 1 ELSE 0 END) / COUNT(*)) * 100, 2
                    )
                    FROM attendance a WHERE a.enrollment_id = ?
                ),
                attendance_score = (
                    SELECT ROUND(
                        (SUM(CASE WHEN a.status IN ('present','late','excused') THEN 1 ELSE 0 END) / COUNT(*)) * 10, 2
                    )
                    FROM attendance a WHERE a.enrollment_id = ?
                )
                WHERE enrollment_id = ?
            ");

            $processedEnrollments = [];
            $queueAttendance = $pdo->prepare("INSERT INTO attendance_push_queue
                (attendance_id, user_id, attendance_status, class_date, course_code, course_name, delivery_status)
                VALUES (?, ?, ?, ?, ?, ?, 'pending')");

            foreach ($statuses as $studentId => $status) {
                $status = strtolower(trim($status));
                if (!in_array($status, ['present', 'absent'])) {
                    $status = 'present';
                }

                // Only students already enrolled (no ghost enrolments)
                $getEnrId->execute([$studentId, $sectionId]);
                $enrollmentId = $getEnrId->fetchColumn();

                if ($enrollmentId) {
                    $checkAtt->execute([$enrollmentId, $postDate, $postSession]);
                    $existingAtt = $checkAtt->fetch(PDO::FETCH_ASSOC);

                    // Safety net for a race: never overwrite an existing record
                    if ($existingAtt) {
                        throw new RuntimeException("Attendance for $postDate (Session $postSession) has already been taken and can no longer be edited.");
                    }

                    $insertAtt->execute([$enrollmentId, $postDate, $postSession, $status, $staffId]);
                    $checkAtt->execute([$enrollmentId, $postDate, $postSession]);
                    $newAttendanceId = $checkAtt->fetchColumn();
                    if ($newAttendanceId) $queueAttendance->execute([$newAttendanceId, $studentId, $status, $postDate, $course['course_code'], $course['course_name']]);

                    $processedEnrollments[] = $enrollmentId;
                }
            }

            foreach ($processedEnrollments as $eid) {
                $updatePct->execute([$eid, $eid, $eid]);
            }

            $pdo->commit();
            $justSavedDate = $postDate;
            $justSavedSession = $postSession;
            $successMsg = "Attendance saved for $postDate.";
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $errorMsg = $e instanceof RuntimeException
                ? $e->getMessage()
                : "Failed to save attendance: " . $e->getMessage();
        }
    }
    }
}

// Attendance records are locked after being taken, so deletion is not allowed
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_session'])) {
    $errorMsg = "Attendance records cannot be deleted once they have been taken. Please contact the administrator if a correction is needed.";
}

// Fetch students enrolled in this section
$students = [];
try {
    $stmtS = $pdo->prepare("
        SELECT u.user_id AS student_id, u.first_name, u.last_name, s.student_number,
               p.program_name, p.program_code, e.enrollment_id, e.attendance_percentage
        FROM users u
        JOIN students s ON u.user_id = s.student_id
        LEFT JOIN programs p ON s.program_id = p.program_id
        JOIN enrollments e ON s.student_id = e.student_id AND e.section_id = ?
        WHERE e.enrollment_status IN ('enrolled', 'pending', 'completed')
        ORDER BY p.program_code ASC, u.last_name ASC, u.first_name ASC
    ");
    $stmtS->execute([$sectionId]);
    $students = $stmtS->fetchAll();
} catch (PDOException $e) {
    $errorMsg = "Error loading students: " . $e->getMessage();
}

// Fetch existing attendance for selected date + session
$existingAttendance = [];
if (!empty($students)) {
    try {
        $stmtA = $pdo->prepare("
            SELECT a.enrollment_id, a.status
            FROM attendance a
            WHERE a.class_date = ? AND a.session_number = ? AND a.enrollment_id IN (
                SELECT enrollment_id FROM enrollments WHERE section_id = ?
            )
        ");
        $stmtA->execute([$classDate, $sessionNumber, $sectionId]);
        $attRows = $stmtA->fetchAll();
        foreach ($attRows as $ar) {
            $existingAttendance[$ar['enrollment_id']] = $ar['status'];
        }
    } catch (PDOException $e) {}
}

// Fetch previous attendance sessions (grouped by date + session so multiple per day are listed)
$sessions = [];
try {
    $stmtSess = $pdo->prepare("
        SELECT a.class_date,
               a.session_number,
               COUNT(*) AS total_students,
               SUM(CASE WHEN a.status = 'present' THEN 1 ELSE 0 END) AS present_count,
               SUM(CASE WHEN a.status = 'absent' THEN 1 ELSE 0 END) AS absent_count,
               SUM(CASE WHEN a.status = 'late' THEN 1 ELSE 0 END) AS late_count,
               SUM(CASE WHEN a.status = 'excused' THEN 1 ELSE 0 END) AS excused_count,
               MAX(a.recorded_at) AS recorded_at
        FROM attendance a
        JOIN enrollments e ON e.enrollment_id = a.enrollment_id
        WHERE e.section_id = ?
        GROUP BY a.class_date, a.session_number
        ORDER BY a.class_date DESC, a.session_number DESC
    ");
    $stmtSess->execute([$sectionId]);
    $sessions = $stmtSess->fetchAll();
} catch (PDOException $e) {}

// Group students by program code (SWE, CSC, CNS, ICT...) for dept tabs
$grouped = [];
foreach ($students as $s) {
    $code = strtoupper(trim($s['program_code'] ?? ''));
    if ($code === '') {
        // Fallback: derive initials from program name (e.g. "Software Engineering" -> "SE")
        $pname = trim($s['program_name'] ?? '');
        if ($pname !== '' && stripos($pname, 'other') === false) {
            $words = preg_split('/\s+/', preg_replace('/^(BSc|B\.Phil|MSc|BA|B\.?S\.?)\s+/i', '', $pname));
            $initials = '';
            foreach ($words as $w) {
                if ($w !== '' && ctype_alpha($w[0])) $initials .= strtoupper($w[0]);
                if (strlen($initials) >= 3) break;
            }
            $code = $initials !== '' ? $initials : 'OTHER';
        } else {
            $code = 'OTHER';
        }
    }
    $pname = !empty(trim($s['program_name'] ?? '')) ? trim($s['program_name']) : 'Other Programs';
    if (!isset($grouped[$code])) $grouped[$code] = ['name' => $pname, 'students' => []];
    $grouped[$code]['students'][] = $s;
}
// Locked = attendance for this date+session has already been taken (read-only)
$attendanceTaken = !empty($existingAttendance);
$todayStr = date('Y-m-d');
ksort($grouped);
foreach ($grouped as $code => $g) {
    $list = $g['students'];
    usort($list, function($a, $b) {
        $cmp = strcmp(strtolower($a['last_name']), strtolower($b['last_name']));
        return $cmp !== 0 ? $cmp : strcmp(strtolower($a['first_name']), strtolower($b['first_name']));
    });
    $grouped[$code]['students'] = $list;
}
// Active tab: ?tab=CODE (or ALL). Default = first department,
// i.e. the tab shown right after "All", so teachers land on a short list.
$tabKeys = array_keys($grouped);
$defaultTab = $tabKeys[0] ?? 'ALL';
$requestedTab = strtoupper(trim($_GET['tab'] ?? ''));
if ($requestedTab === 'ALL') {
    $activeTab = 'ALL';
} elseif ($requestedTab !== '' && isset($grouped[$requestedTab])) {
    $activeTab = $requestedTab;
} else {
    $activeTab = $defaultTab;
}

$title = "$courseCode - Attendance";
$css_file = 'staff-dashboard.css';
$extra_css = '<link rel="stylesheet" href="../assets/css/staff-courses.css?v=' . (@filemtime(__DIR__ . '/../assets/css/staff-courses.css') ?: time()) . '"><link rel="stylesheet" href="../assets/css/staff-theme.css?v=' . time() . '">';
?>
<?php include '../templates/header.php'; ?>

<div class="sidebar-overlay" id="sidebarOverlay"></div>
<?php include '../templates/sidebar_staff.php'; ?>

<div class="main-content" id="mainContent">
    <div class="top-bar att-topbar" data-no-push-bell>
        <div class="page-title att-title">
            <a href="courses.php" class="title-back" title="Back to Courses" aria-label="Back to Courses">
                <i class="fas fa-arrow-left"></i>
            </a>
            <span><?php echo $courseName; ?> <small><?php echo $courseCode; ?></small></span>
        </div>
    </div>

    <div class="attendance-container">
        <?php if ($successMsg): ?>
            <div class="alert alert-success"><?php echo $successMsg; ?></div>
        <?php endif; ?>
        <?php if ($errorMsg): ?>
            <div class="alert alert-danger"><?php echo $errorMsg; ?></div>
        <?php endif; ?>

        <div class="attendance-layout">
            <!-- Main Attendance Area -->
            <div class="attendance-main">
                <div class="card attendance-card">
                    <div class="card-header">
                        <div class="card-header-left">
                            <h3><?php echo $courseName; ?></h3>
                            <?php if ($attendanceTaken): ?>
                                <span class="badge badge-code" style="margin-left:8px;"><?php echo htmlspecialchars($classDate); ?></span>
                                <span class="badge" style="margin-left:8px; background:#fef3c7; color:#92400e; padding:4px 9px; border-radius:6px; font-weight:700;"><i class="fas fa-lock"></i> Locked</span>
                                <a href="?course_id=<?php echo $courseId; ?>&section_id=<?php echo $sectionId; ?>&date=<?php echo $todayStr; ?>&session=1&tab=<?php echo htmlspecialchars($activeTab); ?>" class="btn btn-secondary btn-sm" style="margin-left:8px; text-decoration:none;">
                                    <i class="fas fa-times"></i> Exit
                                </a>
                            <?php endif; ?>
                        </div>
                        <form method="GET" class="date-picker-form" id="datePickerForm">
                            <input type="hidden" name="course_id" value="<?php echo $courseId; ?>">
                            <input type="hidden" name="section_id" value="<?php echo $sectionId; ?>">
                            <input type="hidden" name="session" value="1">
                            <input type="hidden" name="tab" id="tabField" value="<?php echo htmlspecialchars($activeTab); ?>">
                            <div class="date-picker-group">
                                <i class="fas fa-calendar-alt"></i>
                                <input type="date" name="date" value="<?php echo $classDate; ?>"
                                       onchange="this.form.submit()" class="date-input">
                            </div>
                        </form>
                    </div>

                    <?php if ($attendanceTaken): ?>
                    <div class="alert alert-warning" style="margin:12px 16px 0; background:#fffbeb; border:1px solid #fde68a; color:#92400e; padding:10px 14px; border-radius:8px;">
                        <i class="fas fa-lock"></i> Attendance for <?php echo htmlspecialchars($classDate); ?> (Session <?php echo $sessionNumber; ?>) has already been taken. It is now read-only and can no longer be edited.
                    </div>
                    <?php endif; ?>

                    <?php if (empty($students)): ?>
                    <div class="empty-state">
                        <i class="fas fa-users-slash"></i>
                        <h3>No Students Enrolled</h3>
                        <p>There are no students enrolled in this course section.</p>
                    </div>
                    <?php else: ?>
                    <form method="POST" id="attendanceForm">
                        <?php if (!$attendanceTaken): ?>
                        <input type="hidden" name="save_attendance" value="1">
                        <?php endif; ?>
                        <input type="hidden" name="section_id" value="<?php echo $sectionId; ?>">
                        <input type="hidden" name="class_date" value="<?php echo $classDate; ?>">
                        <input type="hidden" name="session_number" value="<?php echo $sessionNumber; ?>">

                        <div class="attendance-toolbar" id="attToolbar">
                            <div class="toolbar-top">
                                <button type="button" class="filter-toggle" id="filterToggle"
                                        aria-expanded="false" aria-controls="toolbarFilters"
                                        onclick="toggleFilters()">
                                    <i class="fas fa-sliders-h"></i> Filters
                                    <i class="fas fa-chevron-down filter-chev"></i>
                                </button>
                                <?php if (!$attendanceTaken): ?>
                                <button type="submit" class="btn-save">
                                    <i class="fas fa-save"></i> Save
                                </button>
                                <?php endif; ?>
                            </div>
                            <div class="toolbar-filters" id="toolbarFilters">
                                <div class="attendance-summary">
                                    <span class="summary-total"><i class="fas fa-users"></i> <?php echo count($students); ?> students</span>
                                    <span class="summary-total summary-date"><i class="fas fa-clock"></i> <?php echo htmlspecialchars($classDate); ?></span>
                                </div>
                                <div class="attendance-actions">
                                    <div class="att-search">
                                        <i class="fas fa-search"></i>
                                        <input type="search" id="studentSearch" placeholder="Search name or ID…" autocomplete="off" oninput="filterStudents()">
                                    </div>
                                    <?php if (!$attendanceTaken): ?>
                                    <button type="button" class="btn-mark" data-status="present" onclick="markAll('present')" title="Mark all visible present">
                                        <i class="fas fa-check"></i> All ✓
                                    </button>
                                    <button type="button" class="btn-mark" data-status="absent" onclick="markAll('absent')" title="Mark all visible absent">
                                        <i class="fas fa-times"></i> All ✕
                                    </button>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>

                        <!-- Department tabs: All first, then departments; default active = first department -->
                        <div class="dept-tabs" role="tablist" aria-label="Departments">
                            <button type="button" role="tab"
                                class="dept-tab dept-tab-all <?php echo $activeTab === 'ALL' ? 'active' : ''; ?>"
                                data-tab="ALL" title="All departments"
                                aria-selected="<?php echo $activeTab === 'ALL' ? 'true' : 'false'; ?>"
                                onclick="switchDept('ALL')">
                                All <span class="dept-count"><?php echo count($students); ?></span>
                            </button>
                            <?php foreach ($grouped as $code => $g): ?>
                            <button type="button" role="tab"
                                class="dept-tab <?php echo $code === $activeTab ? 'active' : ''; ?>"
                                data-tab="<?php echo htmlspecialchars($code); ?>"
                                title="<?php echo htmlspecialchars($g['name']); ?>"
                                aria-selected="<?php echo $code === $activeTab ? 'true' : 'false'; ?>"
                                onclick="switchDept('<?php echo htmlspecialchars($code); ?>')">
                                <?php echo htmlspecialchars($code); ?>
                                <span class="dept-count"><?php echo count($g['students']); ?></span>
                            </button>
                            <?php endforeach; ?>
                        </div>

                        <div class="students-attendance-list" id="studentsList">
                            <?php foreach ($grouped as $code => $g):
                                $progStudents = $g['students'];
                            ?>
                            <div class="dept-panel" data-panel="<?php echo htmlspecialchars($code); ?>"
                                 style="<?php echo ($activeTab !== 'ALL' && $code !== $activeTab) ? 'display:none;' : ''; ?>">
                                <?php foreach ($progStudents as $student):
                                        $enrId = $student['enrollment_id'];
                                        $currentStatus = $existingAttendance[$enrId] ?? 'present';
                                        $studentId = $student['student_id'];
                                        $fullName = htmlspecialchars($student['last_name'] . ' ' . $student['first_name']);
                                        $matricule = htmlspecialchars($student['student_number'] ?? '');
                                        $attPct = $student['attendance_percentage'];
                                        $attPctText = $attPct !== null ? number_format((float)$attPct, 1) . '%' : '-';
                                    ?>
                                    <div class="student-row" data-enrollment="<?php echo $enrId; ?>"
                                         data-search="<?php echo strtolower(htmlspecialchars($student['last_name'] . ' ' . $student['first_name'] . ' ' . ($student['student_number'] ?? ''))); ?>">
                                        <div class="student-info">
                                            <span class="student-name"><?php echo $fullName; ?></span>
                                            <span class="student-matricule"><?php echo $matricule; ?></span>
                                        </div>
                                        <div class="student-stats">
                                            <span class="att-pct" title="Overall attendance"><?php echo $attPctText; ?></span>
                                        </div>
                                        <div class="status-toggle">
                                            <input type="hidden" name="status[<?php echo $studentId; ?>]"
                                                   id="status_<?php echo $studentId; ?>"
                                                   value="<?php echo $currentStatus; ?>">
                                            <button type="button"
                                                    class="tick-btn <?php echo $currentStatus === 'present' ? 'active present' : ''; ?>"
                                                    data-status="present"
                                                    data-student="<?php echo $studentId; ?>"
                                                    title="<?php echo $attendanceTaken ? 'Attendance locked' : 'Present'; ?>"
                                                    aria-label="<?php echo $fullName; ?> present"
                                                    <?php echo $attendanceTaken ? 'disabled style="opacity:.65; cursor:default;"' : ''; ?>
                                                    onclick="setStatus(this, '<?php echo $studentId; ?>', 'present')">
                                                <i class="fas fa-check"></i>
                                            </button>
                                            <button type="button"
                                                    class="tick-btn <?php echo $currentStatus === 'absent' ? 'active absent' : ''; ?>"
                                                    data-status="absent"
                                                    data-student="<?php echo $studentId; ?>"
                                                    title="<?php echo $attendanceTaken ? 'Attendance locked' : 'Absent'; ?>"
                                                    aria-label="<?php echo $fullName; ?> absent"
                                                    <?php echo $attendanceTaken ? 'disabled style="opacity:.65; cursor:default;"' : ''; ?>
                                                    onclick="setStatus(this, '<?php echo $studentId; ?>', 'absent')">
                                                <i class="fas fa-times"></i>
                                            </button>
                                        </div>
                                    </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php endforeach; ?>
                            <div class="empty-search" id="emptySearch" style="display:none;">
                                <i class="fas fa-search"></i>
                                <p>No students match your search.</p>
                            </div>
                        </div>

                        <?php if (!$attendanceTaken): ?>
                        <div class="attendance-bottom-bar">
                            <button type="submit" class="btn-save btn-save-large">
                                <i class="fas fa-save"></i> Save Attendance
                            </button>
                        </div>
                        <?php endif; ?>
                    </form>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Previous Sessions Sidebar -->
            <div class="attendance-sidebar">
                <div class="card sessions-card">
                    <div class="card-header">
                        <i class="fas fa-history"></i>
                        <h3>Previous Sessions</h3>
                    </div>
                    <div class="sessions-list">
                        <?php if (empty($sessions)): ?>
                            <div class="empty-sessions">
                                <i class="fas fa-calendar-times"></i>
                                <p>No attendance has been recorded yet.</p>
                            </div>
                        <?php else: ?>
                            <?php foreach ($sessions as $session):
                                $sessDate = $session['class_date'];
                                $sessNum  = (int)($session['session_number'] ?? 1);
                                $total    = (int)$session['total_students'];
                                $present  = (int)$session['present_count'];
                                $absent   = (int)$session['absent_count'];
                                $late     = (int)$session['late_count'];
                                $excused  = (int)$session['excused_count'];
                                $pct      = $total > 0 ? round(($present + $late + $excused) / $total * 100) : 0;
                                $isToday  = ($sessDate === date('Y-m-d'));
                                $isActive = ($sessDate === $classDate && $sessNum === $sessionNumber);
                            ?>
                            <div class="session-card-wrap">
                            <a href="?course_id=<?php echo $courseId; ?>&section_id=<?php echo $sectionId; ?>&date=<?php echo $sessDate; ?>&session=<?php echo $sessNum; ?>&tab=<?php echo htmlspecialchars($activeTab); ?>"
                               class="session-card <?php echo $isActive ? 'active' : ''; ?>">
                                <div class="session-date">
                                    <i class="fas fa-calendar-day"></i>
                                    <span><?php echo date('M d, Y', strtotime($sessDate)); ?></span>
                                    <?php if ($isToday): ?>
                                        <span class="today-badge">Today</span>
                                    <?php endif; ?>
                                </div>
                                <div class="session-stats-row">
                                    <div class="session-stat present">
                                        <i class="fas fa-user-check"></i> <?php echo $present + $late + $excused; ?>
                                    </div>
                                    <div class="session-stat absent">
                                        <i class="fas fa-user-times"></i> <?php echo $absent; ?>
                                    </div>
                                    <div class="session-stat total">
                                        <i class="fas fa-users"></i> <?php echo $total; ?>
                                    </div>
                                </div>
                                <div class="session-bar">
                                    <div class="session-bar-fill" style="width: <?php echo $pct; ?>%;"></div>
                                </div>
                            </a>
                            </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
function toggleSidebarMenu(e) {
    if (e) { e.stopPropagation(); e.preventDefault(); }
    const sidebar = document.querySelector('.sidebar');
    const mainContent = document.querySelector('.main-content');
    const overlay = document.getElementById('sidebarOverlay');
    if (sidebar) sidebar.classList.toggle('active');
    if (mainContent) mainContent.classList.toggle('sidebar-active');
    if (overlay) overlay.classList.toggle('active');
}

function setStatus(btn, studentId, status) {
    const parent = btn.closest('.status-toggle');
    parent.querySelectorAll('.tick-btn').forEach(b => {
        b.classList.remove('active', 'present', 'absent');
    });
    btn.classList.add('active', status);
    document.getElementById('status_' + studentId).value = status;
    updateDeptCounts();
}

function visiblePanels() {
    const panels = Array.from(document.querySelectorAll('.dept-panel'));
    const visible = panels.filter(p => p.style.display !== 'none');
    return visible.length ? visible : panels;
}

function markAll(status) {
    const panels = visiblePanels();
    panels.forEach(panel => {
        panel.querySelectorAll('.student-row:not([style*="none"]) .tick-btn[data-status="' + status + '"]').forEach(btn => {
            const studentId = btn.getAttribute('data-student');
            setStatus(btn, studentId, status);
        });
    });
}

function switchDept(code) {
    document.querySelectorAll('.dept-tab').forEach(t => {
        const on = t.getAttribute('data-tab') === code;
        t.classList.toggle('active', on);
        t.setAttribute('aria-selected', on ? 'true' : 'false');
    });
    const tabField = document.getElementById('tabField');
    if (tabField) tabField.value = code;
    if (code === 'ALL') {
        document.querySelectorAll('.dept-panel').forEach(p => { p.style.display = ''; });
    } else {
        document.querySelectorAll('.dept-panel').forEach(p => {
            p.style.display = (p.getAttribute('data-panel') === code) ? '' : 'none';
        });
    }
    const search = document.getElementById('studentSearch');
    if (search) search.value = '';
    filterStudents();
    try {
        const url = new URL(window.location.href);
        url.searchParams.set('tab', code);
        window.history.replaceState({}, '', url);
    } catch (e) {}
}

function filterStudents() {
    const q = (document.getElementById('studentSearch')?.value || '').trim().toLowerCase();
    let anyVisible = false;
    visiblePanels().forEach(panel => {
        panel.querySelectorAll('.student-row').forEach(row => {
            const hay = row.getAttribute('data-search') || '';
            const show = q === '' || hay.includes(q);
            row.style.display = show ? '' : 'none';
            if (show) anyVisible = true;
        });
    });
    const empty = document.getElementById('emptySearch');
    if (empty) empty.style.display = anyVisible ? 'none' : 'block';
}

function updateDeptCounts() {
    document.querySelectorAll('.dept-tab').forEach(tab => {
        const code = tab.getAttribute('data-tab');
        let present = 0, total = 0;
        const panels = code === 'ALL'
            ? Array.from(document.querySelectorAll('.dept-panel'))
            : [document.querySelector('.dept-panel[data-panel="' + code + '"]')].filter(Boolean);
        panels.forEach(p => {
            p.querySelectorAll('.student-row').forEach(row => {
                const hidden = row.querySelector('input[type="hidden"]');
                if (!hidden) return;
                total++;
                if (hidden.value === 'present') present++;
            });
        });
        let badge = tab.querySelector('.dept-sub');
        if (!badge) {
            badge = document.createElement('span');
            badge.className = 'dept-sub';
            tab.appendChild(badge);
        }
        badge.textContent = total ? present + '/' + total + ' ✓' : '';
    });
}

function toggleFilters() {
    const toolbar = document.getElementById('attToolbar');
    const toggle = document.getElementById('filterToggle');
    if (!toolbar) return;
    const open = toolbar.classList.toggle('open');
    if (toggle) toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
}

// Filters panel stays closed by default (teacher opens it only when needed)
document.addEventListener('DOMContentLoaded', function() {
    updateDeptCounts();
});

document.getElementById('attendanceForm')?.addEventListener('submit', function(e) {
    // Disable buttons AFTER submit so the clicked button's value is still sent.
    // (Save detection uses hidden input, but this avoids double-clicks safely.)
    const btns = this.querySelectorAll('button[type="submit"]');
    setTimeout(function() { btns.forEach(b => { b.disabled = true; }); }, 50);
});
</script>

<?php include '../templates/footer.php'; ?>
