<?php
require_once '../includes/db.php';
require_once '../includes/auth.php';

// Require student role
requireRole('student');

// Get logged in user safely
$user = currentUser();

// DEFENSIVE: Redirect if session is lost or keys are missing
if (!$user || !isset($user['id'])) {
    header("Location: ../index.php");
    exit;
}

$userId    = $user['id'];

// --- Helper Functions ---
function normalizeSemester($sem) {
    return (strpos(strtolower($sem), 'second') !== false || $sem == '2') ? '2' : '1';
}

function getAttendanceSummary(PDO $pdo, $enrollmentId, $sectionId = null) {
    static $sessionKey = null;
    static $sectionTotals = [];
    if ($sessionKey === null) {
        $sessionKey = false;
        try {
            if ($pdo->query("SHOW TABLES LIKE 'attendance'")->fetchColumn()) {
                $hasSessionNumber = (bool)$pdo->query("SHOW COLUMNS FROM attendance LIKE 'session_number'")->fetch();
                $sessionKey = $hasSessionNumber
                    ? "CONCAT(DATE(a.class_date), '#', COALESCE(a.session_number, 1))"
                    : "DATE(a.class_date)";
            }
        } catch (PDOException $e) {
            $sessionKey = false;
        }
    }

    $empty = ['total_sessions' => 0, 'attended_sessions' => 0];
    if ($sessionKey === false || empty($enrollmentId)) return $empty;

    try {
        // Total = how many times attendance was carried out for the section
        if (!empty($sectionId)) {
            if (!array_key_exists($sectionId, $sectionTotals)) {
                $totStmt = $pdo->prepare("SELECT COUNT(DISTINCT $sessionKey) FROM attendance a
                    JOIN enrollments e ON e.enrollment_id = a.enrollment_id
                    WHERE e.section_id = ?");
                $totStmt->execute([$sectionId]);
                $sectionTotals[$sectionId] = (int)$totStmt->fetchColumn();
            }
            $totalSessions = $sectionTotals[$sectionId];
        } else {
            $totStmt = $pdo->prepare("SELECT COUNT(DISTINCT $sessionKey) FROM attendance a WHERE a.enrollment_id = ?");
            $totStmt->execute([$enrollmentId]);
            $totalSessions = (int)$totStmt->fetchColumn();
        }

        // Attended = how many times this student was present/late/excused
        $stmt = $pdo->prepare("SELECT COUNT(DISTINCT CASE WHEN a.status IN ('present', 'late', 'excused') THEN $sessionKey END)
            FROM attendance a WHERE a.enrollment_id = ?");
        $stmt->execute([$enrollmentId]);
        $attendedSessions = (int)$stmt->fetchColumn();
    } catch (PDOException $e) {
        return $empty;
    }

    return [
        'total_sessions'    => $totalSessions,
        'attended_sessions' => $attendedSessions,
    ];
}

function abbreviateProgram($name) {
    if (!$name) return 'N/A';
    if (strlen($name) <= 15) return $name;
    $mappings = [
        'Computer Networking and Security' => 'CNS',
        'Computer Science' => 'CSC',
        'Software Engineering' => 'SWE',
        'Information and Communication Technology' => 'ICT'
    ];
    if (isset($mappings[$name])) return $mappings[$name];
    $words = explode(' ', str_replace(['&', '-'], ' ', $name));
    $abbr = '';
    foreach ($words as $w) {
        if (in_array(strtolower($w), ['and', 'of', 'in', 'the', 'for'])) continue;
        if (!empty($w)) $abbr .= strtoupper($w[0]);
    }
    return (strlen($abbr) > 1) ? $abbr : substr($name, 0, 12) . '...';
}

// Load global academic settings
$globalSem  = 'First';
$globalYear = '2025/2026';
try {
    $sysRows = $pdo->query("SELECT setting_key, setting_value FROM system_settings")->fetchAll(PDO::FETCH_KEY_PAIR);
    $globalSem  = $sysRows['current_semester'] ?? 'First';
    $globalYear = $sysRows['academic_year'] ?? '2025/2026';
} catch (Exception $e) { /* ignore */ }
$globalSemNormalized = normalizeSemester($globalSem);


// Check if profile is complete (DOB, Phone, Gender required)
$profileIncomplete = false;
try {
    $stmt = $pdo->prepare("SELECT date_of_birth, gender, phone_number FROM users WHERE user_id = ?");
    $stmt->execute([$userId]);
    $pCheck = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$pCheck || empty($pCheck['date_of_birth']) || empty($pCheck['gender']) || empty($pCheck['phone_number'])) {
        $profileIncomplete = true;
    }
} catch (PDOException $e) {
    // Fail silently or handle error
}

// Handle Password Change
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['change_password'])) {
    $current_pw = $_POST['current_password'];
    $new_pw = $_POST['new_password'];
    $confirm_pw = $_POST['confirm_password'];
    
    if ($new_pw !== $confirm_pw) {
        $error_msg = "New passwords do not match.";
    } else {
        try {
            $stmt = $pdo->prepare("SELECT password_hash FROM users WHERE user_id = ?");
            $stmt->execute([$userId]);
            $hash = $stmt->fetchColumn();
            
            if (password_verify($current_pw, $hash)) {
                $new_hash = password_hash($new_pw, PASSWORD_DEFAULT);
                $pdo->prepare("UPDATE users SET password_hash = ? WHERE user_id = ?")->execute([$new_hash, $userId]);
                $success_msg = "Password updated successfully!";
            } else {
                $error_msg = "Incorrect current password.";
            }
        } catch (PDOException $e) {
            $error_msg = "Database error: " . $e->getMessage();
        }
    }
}

// Default stats initialization before calculation
$stats = [
    'courses'    => 0,
    'gpa'        => 0.00,
    'session'    => 'N/A',
    'semester'   => 1,
    'level'      => 1,
    'faculty'    => 'N/A'
];

$studentId = null;
$student = null;
$isCompleted = false; // True when academic_status marks the programme as finished
$unreadCount = 0; // Initialize outside if block so it's always available
try {
    // Fetch student record with academic details early for dependency
    $stmt = $pdo->prepare("
        SELECT s.*, f.faculty_name, p.program_name, d.department_name
        FROM students s
        LEFT JOIN programs p ON s.program_id = p.program_id
        LEFT JOIN departments d ON p.department_id = d.department_id
        LEFT JOIN faculties f ON d.faculty_id = f.faculty_id
        WHERE s.student_id = ?
    ");
    $stmt->execute([$userId]);
    $student = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($student) {
        $studentId = $student['student_id'];
        $isCompleted = in_array(strtolower($student['academic_status'] ?? ''), ['completed', 'graduated']);
        $globalSemInt = (int)$globalSemNormalized;
        $stmtCoursesCount = $pdo->prepare("
            SELECT COUNT(DISTINCT c.course_id)
            FROM enrollments e
            JOIN class_sections cs ON e.section_id = cs.section_id
            JOIN courses c ON cs.course_id = c.course_id
            WHERE e.student_id = ?
              AND cs.academic_year = ?
              AND cs.semester = ?
        ");
        $stmtCoursesCount->execute([$studentId, $globalYear, $globalSemInt]);
        $stats['courses'] = (int) $stmtCoursesCount->fetchColumn();

        $stmtGPA = $pdo->prepare("
            SELECT e.grade_points, c.credits
            FROM enrollments e
            JOIN class_sections cs ON e.section_id = cs.section_id
            JOIN courses c ON cs.course_id = c.course_id
            WHERE e.student_id = ?
              AND e.enrollment_status = 'completed'
              AND e.grade_points IS NOT NULL
              AND e.grade_points > 0
        ");
        $stmtGPA->execute([$userId]);
        $grades = $stmtGPA->fetchAll();
        
        $totalPoints = 0;
        $totalCredits = 0;
        foreach ($grades as $g) {
            $totalPoints += ((float)$g['grade_points'] * (int)$g['credits']);
            $totalCredits += (int)$g['credits'];
        }
        $stats['gpa'] = ($totalCredits > 0) ? round($totalPoints / $totalCredits, 2) : 0.00;
        $stats['session'] = $globalYear;
        $stats['semester'] = $globalSemNormalized;
        $stats['level'] = (int)($student['current_year'] ?? 1);
        if ($student['program_name']) $stats['program'] = $student['program_name'];
        if (!empty($student['faculty_name'])) $stats['faculty'] = $student['faculty_name'];

        try {
            $stmtUnread = $pdo->prepare("
                SELECT COUNT(DISTINCT a.announcement_id)
                FROM announcements a
                LEFT JOIN announcement_courses ac ON a.announcement_id = ac.announcement_id
                LEFT JOIN announcement_reads ar ON a.announcement_id = ar.announcement_id AND ar.user_id = ?
                WHERE a.is_published = 1 
                  AND (a.expires_at IS NULL OR a.expires_at > NOW())
                  AND ar.user_id IS NULL
                  AND (
                      ac.course_id IS NULL 
                      OR ac.course_id IN (
                          SELECT cs.course_id FROM enrollments e 
                          JOIN class_sections cs ON e.section_id = cs.section_id 
                          WHERE e.student_id = ?
                      )
                  )
            ");
            $stmtUnread->execute([$userId, $userId]);
            $unreadCount = (int)$stmtUnread->fetchColumn();
        } catch (Exception $e) { $unreadCount = 0; }

        // Calculate current semester enrolled units for global use
        $currentSemUnits = 0;
        try {
            $stmtUnits = $pdo->prepare("
                SELECT SUM(c.credits) 
                FROM enrollments e
                JOIN class_sections cs ON e.section_id = cs.section_id
                JOIN courses c ON cs.course_id = c.course_id
                WHERE e.student_id = ? 
                  AND cs.academic_year = ? 
                  AND (cs.semester = ? OR (cs.semester = 'First' AND ? = '1') OR (cs.semester = 'Second' AND ? = '2'))
            ");
            $stmtUnits->execute([$userId, $globalYear, $globalSemNormalized, $globalSemNormalized, $globalSemNormalized]);
            $currentSemUnits = (int)$stmtUnits->fetchColumn();
            $stats['current_units'] = $currentSemUnits;
        } catch (Exception $e) {
            $stats['current_units'] = 0;
        }
    }
} catch (PDOException $e) {}

$filterYear = $_GET['year'] ?? $globalYear;
$filterSem  = normalizeSemester($_GET['sem'] ?? $globalSem);

// Handle Course Enrollment
// Accept either the submit button's key or a bare course_ids payload — some
// browser flows exclude the (possibly disabled) submit button from the body.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['enroll_courses']) || isset($_POST['course_ids']))) {
    $courseIds = $_POST['course_ids'] ?? [];
    $enrollSem = normalizeSemester($_POST['enroll_sem'] ?? $globalSem);
    
    if ($isCompleted) {
        $error_msg = "Your programme is marked as Complete. Course enrollment is closed — you can still view your past results.";
    } elseif (empty($courseIds)) {
        $error_msg = "Please select at least one course to enroll.";
    } elseif (!$student || empty($student['program_id'])) {
        $error_msg = "You must be assigned to a program to enroll in courses.";
    } else {
        try {
            // 1. Get current credits for the selected semester
            $stmtCurr = $pdo->prepare("
                SELECT COALESCE(SUM(c.credits), 0)
                FROM enrollments e
                JOIN class_sections cs ON e.section_id = cs.section_id
                JOIN courses c ON cs.course_id = c.course_id
                WHERE e.student_id = ?
                  AND cs.academic_year = ?
                  AND (cs.semester = ? OR (cs.semester = 'First' AND ? = '1') OR (cs.semester = 'Second' AND ? = '2'))
            ");
            $stmtCurr->execute([$userId, $globalYear, $enrollSem, $enrollSem, $enrollSem]);
            $currentCredits = (int)$stmtCurr->fetchColumn();

            // 2. Get credits for selected courses and validate they belong to student's program AND allowed level
            $maxAllowedLevel = (int)($student['current_year'] ?? 1) * 100;
            $placeholders = implode(',', array_fill(0, count($courseIds), '?'));
            $stmtNew = $pdo->prepare("
                SELECT c.course_id, c.credits, c.course_code, c.course_name, c.course_level
                FROM courses c
                JOIN course_programs cp ON c.course_id = cp.course_id
                WHERE c.course_id IN ($placeholders) 
                  AND cp.program_id = ?
                  AND c.course_level <= ?
            ");
            $stmtNew->execute(array_merge($courseIds, [$student['program_id'], $maxAllowedLevel]));
            $selectedCourses = $stmtNew->fetchAll(PDO::FETCH_ASSOC);

            if (count($selectedCourses) !== count($courseIds)) {
                $error_msg = "Some selected courses are not part of your program or are above your current level.";
            } else {
                $newCredits = array_sum(array_column($selectedCourses, 'credits'));

                // 3. Check unit limit
                if (($currentCredits + $newCredits) > 36) {
                    $error_msg = "Enrollment failed: Total units for the semester would be " . ($currentCredits + $newCredits) . ", which exceeds the maximum limit of 36.";
                } else {
                    $pdo->beginTransaction();
                    $enrolledCount = 0;
                    $skippedCount = 0;
                    $failedCourses = [];

                    foreach ($selectedCourses as $course) {
                        $cid = $course['course_id'];
                        
                        // Skip prerequisite check (prerequisites field is TEXT, not properly implemented)

                        // 5. Find or create class_section
                        $stmtS = $pdo->prepare("
                            SELECT section_id FROM class_sections 
                            WHERE course_id = ? 
                              AND academic_year = ? 
                              AND (semester = ? OR (semester='First' AND ?='1') OR (semester='Second' AND ?='2')) 
                            LIMIT 1
                        ");
                        $stmtS->execute([$cid, $globalYear, $enrollSem, $enrollSem, $enrollSem]);
                        $sectionId = $stmtS->fetchColumn();

                        if (!$sectionId) {
                            // Create new section
                            $sectionId = bin2hex(random_bytes(16));
                            $sCode = $course['course_code'] . '-' . strtoupper(substr(bin2hex(random_bytes(2)), 0, 4));
                            $stmtInsertS = $pdo->prepare("
                                INSERT INTO class_sections (section_id, section_code, course_id, academic_year, semester) 
                                VALUES (?, ?, ?, ?, ?)
                            ");
                            $stmtInsertS->execute([$sectionId, $sCode, $cid, $globalYear, $enrollSem]);
                        }

                        // 6. Check if already enrolled
                        $stmtCheckE = $pdo->prepare("SELECT COUNT(*) FROM enrollments WHERE student_id = ? AND section_id = ?");
                        $stmtCheckE->execute([$userId, $sectionId]);
                        
                        if ($stmtCheckE->fetchColumn() == 0) {
                            // Create enrollment
                            $enrollmentId = bin2hex(random_bytes(16));
                            $stmtInsertE = $pdo->prepare("
                                INSERT INTO enrollments (enrollment_id, student_id, section_id, enrollment_date, enrollment_status) 
                                VALUES (?, ?, ?, CURDATE(), 'enrolled')
                            ");
                            $stmtInsertE->execute([$enrollmentId, $userId, $sectionId]);
                            $enrolledCount++;
                        } else {
                            $skippedCount++;
                        }
                    }
                    
                    $pdo->commit();
                    
                    // Build success message
                    if ($enrolledCount > 0) {
                        $success_msg = "Successfully enrolled in $enrolledCount course(s).";
                        if ($skippedCount > 0) {
                            $success_msg .= " ($skippedCount already enrolled)";
                        }
                        if (!empty($failedCourses)) {
                            $success_msg .= " Failed: " . implode(', ', $failedCourses);
                        }
                    } else {
                        if (!empty($failedCourses)) {
                            $error_msg = "Enrollment failed: " . implode(', ', $failedCourses);
                        } else {
                            $error_msg = "No new enrollments were created. You may already be enrolled in the selected courses.";
                        }
                    }
                }
            }
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $error_msg = "Enrollment error: " . $e->getMessage();
        }
    }
}

// Handle Enrollment Deletion
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_enrollment'])) {
    $enrollmentId = $_POST['enrollment_id'] ?? '';
    
    if (empty($enrollmentId)) {
        $error_msg = "Invalid enrollment ID.";
    } else {
        try {
            // Security check: Ensure the enrollment belongs to the logged-in student
            $stmtCheck = $pdo->prepare("
                SELECT e.enrollment_status, c.course_code 
                FROM enrollments e
                JOIN class_sections cs ON e.section_id = cs.section_id
                JOIN courses c ON cs.course_id = c.course_id
                WHERE e.enrollment_id = ? AND e.student_id = ?
            ");
            $stmtCheck->execute([$enrollmentId, $userId]);
            $enrollment = $stmtCheck->fetch(PDO::FETCH_ASSOC);
            
            if ($enrollment) {
                // Allow deletion of enrolled, pending, or dropped status
                // Only block deletion of completed courses
                if ($enrollment['enrollment_status'] === 'completed') {
                    $error_msg = "Cannot remove completed course enrollments.";
                } else {
                    $stmtDel = $pdo->prepare("DELETE FROM enrollments WHERE enrollment_id = ?");
                    $stmtDel->execute([$enrollmentId]);
                    $success_msg = "Course enrollment for " . htmlspecialchars($enrollment['course_code']) . " removed successfully.";
                }
            } else {
                $error_msg = "Unauthorized or invalid enrollment ID.";
            }
        } catch (Exception $e) {
            $error_msg = "Error removing enrollment: " . $e->getMessage();
        }
    }
}

$firstName = htmlspecialchars($user['first_name'] ?? 'Student');

$section   = $_GET['section'] ?? 'dashboard.php';
$title     = 'Student Dashboard - University Management System';
$css_file  = 'student-dashboard.css';

// Birthday feature
require_once '../includes/birthday_helper.php';
$todaysBirthdays = getTodaysBirthdays($pdo, $userId);
$myBirthday = isBirthdayToday($pdo, $userId);
$myBirthdayWishes = $myBirthday ? getBirthdayWishes($pdo, $userId) : [];
$myBirthdayWishCount = count($myBirthdayWishes);
$hasAlreadyWishedMap = [];
foreach ($todaysBirthdays as $bp) {
    $hasAlreadyWishedMap[$bp['user_id']] = hasAlreadyWished($pdo, $userId, $bp['user_id']);
}

// Fetch messaging data for sidebar badge
$messagingUnread = 0;
try {
    $stmtUnreadMsg = $pdo->prepare("
        SELECT COUNT(*) FROM chat_messages cm
        JOIN chat_conversations cc ON cm.conversation_id = cc.id
        JOIN chat_group_members cgm ON cc.id = cgm.conversation_id
        WHERE cgm.user_id = ? AND cm.sender_id != ? AND cm.status = 'sent'
    ");
    $stmtUnreadMsg->execute([$userId, $userId]);
    $messagingUnread = (int)$stmtUnreadMsg->fetchColumn();
} catch (Exception $e) {}
// Also check user_extended_info for the current user
$studentNickname = '';
$studentProfilePic = '';
try {
    $stmtEx = $pdo->prepare("SELECT nickname, profile_photo_url FROM user_extended_info WHERE user_id = ?");
    $stmtEx->execute([$userId]);
    $exInfo = $stmtEx->fetch();
    if ($exInfo) {
        $studentNickname = $exInfo['nickname'];
        $studentProfilePic = $exInfo['profile_photo_url'];
    }
} catch (Exception $e) {}








$yStmt = $pdo->query("SELECT DISTINCT academic_year FROM class_sections ORDER BY academic_year DESC");
$allYears = $yStmt->fetchAll(PDO::FETCH_COLUMN);
if (!in_array($globalYear, $allYears)) $allYears[] = $globalYear;
rsort($allYears);


include '../templates/header.php';
include '../templates/sidebar_student.php';
?>

<div class="main-content" id="mainContent">

    <!-- Top Bar -->
    <div class="top-bar">
        <link rel="stylesheet" href="../assets/css/search.css">
        <link rel="stylesheet" href="../assets/css/birthday.css?v=<?php echo time(); ?>">
        <div class="page-title">
            <img src="../assets/images/CATUC_LOGO.webp" alt="CATUC Logo" style="height: 30px; margin-right: 10px; vertical-align: middle;">
            <span>
                <?php
                $titles = [
                    'dashboard.php'          => 'Home',
                    'courses'            => 'My Courses',
                    'course_detail'      => 'Course Details',
                    'results'            => 'My Results',
                    'timetables'         => 'Time Tables',
                    'announcements'      => 'Latest Announcements',
                    'profile'            => 'My Profile',
                    'enrollment'         => 'Course Enrollment',
                    'messaging'          => 'Messaging',
                ];
                $current_title = $titles[$section] ?? 'Student dashboard.php';
                echo $current_title;
                if ($section === 'announcements' && isset($unreadCount) && $unreadCount > 0) {
                    echo ' <span style="background: #ef4444; color: white; padding: 2px 8px; border-radius: 12px; font-size: 0.75rem; vertical-align: middle; margin-left: 8px;">' . $unreadCount . '</span>';
                }
                ?>
            </span>
        </div>


        <div class="user-actions">
            <?php if ($unreadCount > 0): ?>
            <a href="dashboard.php?section=announcements" class="notification-bell">
                <i class="fas fa-bell"></i>
                <div class="badge pulse"><?php echo min($unreadCount, 99); ?></div>
            </a>
            <?php else: ?>
            <a href="dashboard.php?section=announcements" class="notification-bell">
                <i class="fas fa-bell"></i>
            </a>
            <?php endif; ?>
            <?php if ($messagingUnread > 0): ?>
            <a href="dashboard.php?section=messaging" class="notification-bell">
                <i class="fas fa-comments"></i>
                <div class="badge" style="background:var(--primary);"><?php echo min($messagingUnread, 99); ?></div>
            </a>
            <?php endif; ?>
            <a href="../logout.php" class="btn btn-sm btn-logout">
                <i class="fas fa-sign-out-alt"></i> Logout
            </a>
        </div>
    </div>

    <?php if ($profileIncomplete): ?>
    <!-- Profile Completion Banner -->
    <div style="background: linear-gradient(135deg, #f59e0b, #d97706); margin: 20px 0 0; padding: 16px 24px; border-radius: 12px; display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 12px; box-shadow: 0 4px 15px rgba(245, 158, 11, 0.3);">
        <div style="display: flex; align-items: center; gap: 12px;">
            <div style="width: 40px; height: 40px; background: rgba(255,255,255,0.2); border-radius: 50%; display: flex; align-items: center; justify-content: center;">
                <i class="fas fa-user-edit" style="color: white; font-size: 18px;"></i>
            </div>
            <div>
                <div style="color: white; font-weight: 700; font-size: 15px;">Complete Your Profile</div>
                <div style="color: rgba(255,255,255,0.85); font-size: 13px;">Set your date of birth, phone number, and gender to access all features.</div>
            </div>
        </div>
        <a href="profile_setup.php" style="background: white; color: #d97706; padding: 8px 20px; border-radius: 8px; text-decoration: none; font-weight: 700; font-size: 14px; transition: transform 0.2s;"
           onmouseover="this.style.transform='scale(1.05)'" onmouseout="this.style.transform='scale(1)'">
            <i class="fas fa-arrow-right"></i> Complete Now
        </a>
    </div>
    <?php endif; ?>

    <?php if ($section === 'dashboard.php'): ?>

        <?php
        // Motivational quotes
        $quotes = [
            '"The secret of getting ahead is getting started." — Mark Twain',
            '"Education is the most powerful weapon which you can use to change the world." — Nelson Mandela',
            '"Success is not final, failure is not fatal: it is the courage to continue that counts." — Winston Churchill',
            '"The future belongs to those who believe in the beauty of their dreams." — Eleanor Roosevelt',
            '"It always seems impossible until it is done." — Nelson Mandela',
            '"You don\'t have to be great to start, but you have to start to be great." — Zig Ziglar',
            '"The expert in anything was once a beginner." — Helen Hayes',
            '"Believe you can and you\'re halfway there." — Theodore Roosevelt',
        ];
        $dailyQuote = $quotes[array_rand($quotes)];

        $gpaVal = $stats['gpa'] ?? 0;
        $gpaColor = $gpaVal >= 3.0 ? '#10b981' : ($gpaVal >= 2.0 ? '#f59e0b' : '#ef4444');
        $currentUnits = $stats['current_units'] ?? 0;
        $coursesCount = $stats['courses'] ?? 0;
        ?>

        <div class="dashboard-content active">

            <?php if ($isCompleted): ?>
            <div class="alert success" style="display:flex; align-items:center; gap:14px; margin-bottom:25px; padding:18px 22px;">
                <i class="fas fa-graduation-cap" style="font-size:1.6rem;"></i>
                <div>
                    <strong style="font-size:1.05rem;">Programme Complete!</strong>
                    <div style="font-size:0.85rem; opacity:0.9;">Congratulations — you have successfully completed your programme. Course enrollment is closed, but all your results remain available under My Results.</div>
                </div>
            </div>
            <?php endif; ?>

            <div class="welcome-section">
                <div class="welcome-content">
                    <div style="display: flex; align-items: center; gap: 15px;">
                        <div class="welcome-badge">Welcome Back!</div>
                        <?php if ($unreadCount > 0): ?>
                            <a href="?section=announcements" style="text-decoration: none; display: flex; align-items: center; gap: 6px; background: #ef4444; color: white; padding: 4px 12px; border-radius: 20px; font-size: 0.75rem; font-weight: 700; box-shadow: 0 4px 10px rgba(239, 68, 68, 0.3); animation: pulse 2s infinite;">
                                <i class="fas fa-bell"></i>
                                <?php echo $unreadCount; ?> NEW
                            </a>
                        <?php endif; ?>
                    </div>
                    <h1 class="welcome-title">Hi, <?php echo $firstName; ?>!</h1>
                </div>

                <div class="welcome-quote" onclick="this.style.opacity='0.6';setTimeout(()=>{this.style.opacity='1'},200)" title="Click for another quote">
                    <i class="fas fa-quote-left"></i>
                    <?php echo htmlspecialchars($dailyQuote); ?>
                </div>

                <div class="quick-stats">
                    <div class="stat-card">
                        <div class="stat-value"><?php echo htmlspecialchars($stats['session']); ?></div>
                        <div class="stat-label">Session</div>
                    </div>
                    <div class="stat-card">
                        <div class="stat-value"><?php echo $isCompleted ? 'Complete' : htmlspecialchars($stats['level']); ?></div>
                        <div class="stat-label"><?php echo $isCompleted ? 'Status' : 'Level'; ?></div>
                    </div>
                    <div class="stat-card">
                        <div class="stat-value"><?php echo $coursesCount; ?></div>
                        <div class="stat-label">Courses</div>
                    </div>
                    <div class="stat-card">
                        <div class="stat-value"><?php echo $currentUnits; ?></div>
                        <div class="stat-label">Units</div>
                    </div>
                    <div class="stat-card">
                        <div class="stat-value" style="font-size: 0.75rem; word-break: break-word;"><?php echo htmlspecialchars(abbreviateProgram($student['program_name'] ?? 'N/A')); ?></div>
                        <div class="stat-label">Program</div>
                    </div>
                </div>
            </div>

            <!-- Quick Actions Grid -->
            <div class="section-divider">
                <span class="divider-title">Quick Actions</span>
                <span class="divider-line"></span>
            </div>
            <div class="quick-actions-grid">
                <a href="dashboard.php?section=results" class="quick-action-card">
                    <div class="qac-icon blue"><i class="fas fa-poll"></i></div>
                    <div class="qac-label">Results</div>
                    <div class="qac-sub">View your grades</div>
                </a>
                <a href="dashboard.php?section=timetables" class="quick-action-card">
                    <div class="qac-icon green"><i class="fas fa-calendar-alt"></i></div>
                    <div class="qac-label">Timetable</div>
                    <div class="qac-sub">Class schedule</div>
                </a>
                <?php if (!$isCompleted): ?>
                <a href="dashboard.php?section=enrollment" class="quick-action-card">
                    <div class="qac-icon orange"><i class="fas fa-user-plus"></i></div>
                    <div class="qac-label">Enroll</div>
                    <div class="qac-sub">Manage courses</div>
                </a>
                <?php endif; ?>
                <a href="dashboard.php?section=announcements" class="quick-action-card">
                    <div class="qac-icon purple"><i class="fas fa-bullhorn"></i></div>
                    <div class="qac-label">Announcements</div>
                    <div class="qac-sub">Latest updates</div>
                </a>
            </div>

            <!-- My Birthday Banner -->
            <?php if ($myBirthday): ?>
            <div class="birthday-my-banner" onclick="toggleWishesViewer()">
                <div class="bmb-left">
                    <div class="bmb-cake">🎂</div>
                    <div class="bmb-text">
                        <h3>Happy Birthday, <?php echo $firstName; ?>! 🎉</h3>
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
            <div class="birthday-section">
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
            <div id="birthdayWishesViewer" class="birthday-wishes-viewer" style="display:none;">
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

            <!-- Today's Courses -->
            <div class="today-courses-card">
                <div class="tcc-header">
                    <div class="tcc-title"><i class="fas fa-book-open"></i> Today's Courses</div>
                    <div class="tcc-date"><i class="far fa-calendar"></i> <?php echo date('l, F j, Y'); ?></div>
                </div>
                <div class="tcc-body">
                    <?php
                    try {
                        $todayName = date('l');
                        $semVal = $globalSemNormalized;
                        $semAlt = ($semVal === '1') ? 'First' : 'Second';

                        // Get student's enrolled courses for current semester
                        $stmtEnrolled = $pdo->prepare("
                            SELECT DISTINCT c.course_code, c.course_name
                            FROM enrollments e
                            JOIN class_sections cs ON e.section_id = cs.section_id
                            JOIN courses c ON cs.course_id = c.course_id
                            WHERE e.student_id = ?
                              AND cs.academic_year = ?
                              AND (cs.semester = ? OR cs.semester = ?)
                              AND e.enrollment_status IN ('enrolled','completed','pending')
                        ");
                        $stmtEnrolled->execute([$studentId, $globalYear, $semVal, $semAlt]);
                        $myCourses = $stmtEnrolled->fetchAll(PDO::FETCH_ASSOC);

                        $todayCourses = [];

                        if ($myCourses) {
                            $courseCodes = array_column($myCourses, 'course_code');
                            $courseNames = array_column($myCourses, 'course_name', 'course_code');
                            $placeholders = implode(',', array_fill(0, count($courseCodes), '?'));

                            // Try resit_timetable for today
                            $stmtRt = $pdo->prepare("
                                SELECT rt.course_id, TIME_FORMAT(rt.start_time, '%H:%i') AS start_time,
                                       TIME_FORMAT(rt.end_time, '%H:%i') AS end_time, rt.venue
                                FROM resit_timetable rt
                                WHERE rt.type = 'semester'
                                  AND rt.day_of_week = ?
                                  AND (REPLACE(rt.course_id, ' ', '') COLLATE utf8mb4_general_ci) IN ($placeholders)
                                ORDER BY rt.start_time ASC
                            ");
                            $stmtRt->execute(array_merge([$todayName], $courseCodes));
                            $rtSlots = $stmtRt->fetchAll(PDO::FETCH_ASSOC);

                            foreach ($rtSlots as $slot) {
                                $code = $slot['course_id'];
                                $todayCourses[] = [
                                    'code' => $code,
                                    'name' => $courseNames[ str_replace(' ', '', $code) ] ?? $courseNames[$code] ?? $code,
                                    'start_time' => $slot['start_time'] ?? '--:--',
                                    'end_time' => $slot['end_time'] ?? '--:--',
                                    'venue' => $slot['venue'] ?? '',
                                    'day' => $todayName,
                                ];
                            }

                            if (!empty($todayCourses)):
                                $nowTime = date('H:i:s');
                                foreach ($todayCourses as $tc):
                                    $start = $tc['start_time'] !== '--:--' ? $tc['start_time'] . ':00' : '00:00:00';
                                    $end = $tc['end_time'] !== '--:--' ? $tc['end_time'] . ':00' : '23:59:00';
                                    $isOngoing = ($start <= $nowTime && $nowTime <= $end);
                                    $isDone = ($end < $nowTime);
                                    $status = $isOngoing ? 'ongoing' : ($isDone ? 'done' : 'upcoming');
                                    $statusLabel = $isOngoing ? 'Ongoing' : ($isDone ? 'Done' : 'Upcoming');
                                ?>
                                <div class="course-item">
                                    <div class="ci-dot <?php echo $status; ?>"></div>
                                    <div class="ci-info">
                                        <div class="ci-code"><?php echo htmlspecialchars($tc['code']); ?></div>
                                        <div class="ci-name"><?php echo htmlspecialchars($tc['name']); ?></div>
                                        <div class="ci-meta">
                                            <?php if (!empty($tc['venue'])): ?>
                                                <span><i class="fas fa-map-marker-alt"></i> <?php echo htmlspecialchars($tc['venue']); ?></span>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                    <div class="ci-time">
                                        <?php if ($tc['start_time'] !== '--:--'): ?>
                                            <?php echo $tc['start_time']; ?>
                                            <?php if ($tc['end_time'] !== '--:--') echo ' – ' . $tc['end_time']; ?>
                                        <?php endif; ?>
                                        <span class="ci-status-badge <?php echo $status; ?>"><?php echo $statusLabel; ?></span>
                                    </div>
                                </div>
                                <?php endforeach;
                            else: ?>
                                <div class="tcc-empty">
                                    <i class="fas fa-calendar-day"></i>
                                    <p>No courses scheduled for today. Enjoy your day!</p>
                                </div>
                            <?php endif;
                        } else { ?>
                            <div class="tcc-empty">
                                <i class="fas fa-calendar-day"></i>
                                <p>No courses found for this semester.</p>
                            </div>
                        <?php }
                    } catch (PDOException $e) { ?>
                        <div class="tcc-empty">
                            <i class="fas fa-exclamation-circle"></i>
                            <p>Unable to load today's schedule.</p>
                        </div>
                    <?php } ?>
                </div>
            </div>

            <!-- Announcements -->
            <div class="today-courses-card" onclick="window.location.href='?section=announcements'" style="cursor:pointer;">
                <div class="tcc-header">
                    <div class="tcc-title"><i class="fas fa-bullhorn"></i> Latest Announcements</div>
                    <div style="font-size:12px;color:var(--text-muted);display:flex;align-items:center;gap:6px;">
                        <span>View all</span>
                        <i class="fas fa-arrow-right" style="font-size:10px;"></i>
                    </div>
                </div>
                <div class="tcc-body">
                    <?php
                    try {
                        $stmt = $pdo->prepare("
                            SELECT DISTINCT a.title, a.created_at, a.content
                            FROM announcements a
                            LEFT JOIN announcement_courses ac ON a.announcement_id = ac.announcement_id
                            WHERE a.is_published = 1 
                              AND (a.expires_at IS NULL OR a.expires_at > NOW())
                              AND (
                                  ac.course_id IS NULL 
                                  OR ac.course_id IN (
                                      SELECT cs.course_id FROM enrollments e 
                                      JOIN class_sections cs ON e.section_id = cs.section_id 
                                      WHERE e.student_id = ?
                                  )
                              )
                            ORDER BY a.created_at DESC
                            LIMIT 3
                        ");
                        $stmt->execute([$studentId]);
                        $announcements = $stmt->fetchAll(PDO::FETCH_ASSOC);

                        if ($announcements):
                            foreach ($announcements as $ann):
                                $tease = strip_tags($ann['content']);
                                if (strlen($tease) > 100) $tease = substr($tease, 0, 100) . '...';
                    ?>
                        <div style="padding:14px 0;border-bottom:1px solid var(--border-light);">
                            <div style="font-weight:600;color:var(--text);font-size:0.95rem;margin-bottom:4px;"><?php echo htmlspecialchars($ann['title']); ?></div>
                            <div style="color:var(--text-secondary);font-size:0.85rem;line-height:1.4;margin-bottom:6px;"><?php echo htmlspecialchars($tease); ?></div>
                            <div style="font-size:0.75rem;color:var(--text-muted);display:flex;align-items:center;gap:6px;">
                                <i class="far fa-calendar-alt"></i> <?php echo date('M d, Y', strtotime($ann['created_at'])); ?>
                            </div>
                        </div>
                    <?php endforeach;
                        else: ?>
                        <div class="tcc-empty">
                            <i class="fas fa-check-circle"></i>
                            <p>No new updates right now.</p>
                        </div>
                    <?php endif;
                    } catch (PDOException $e) { ?>
                        <p style="color:red;font-size:0.85rem;">Announcements unavailable.</p>
                    <?php } ?>
                </div>
            </div>

        </div>

    <?php endif; ?>

        <?php if ($section === 'courses'): ?>
        <?php
        $coursesSubTab = $_GET['sub'] ?? 'list';
        $selectedCourseId = $_GET['course_id'] ?? null;
        $detailYear = $_GET['year'] ?? $filterYear;
        $detailSem = (int)($_GET['sem'] ?? $filterSem);

        // Sub-tab navigation
        if (!$selectedCourseId): ?>
        <div class="section-header">
            <h3 class="section-title"><i class="fas fa-book"></i> My Courses</h3>
            <div style="display:flex;gap:8px;background:var(--bg);padding:4px;border-radius:10px;">
                <a href="dashboard.php?section=courses&sub=list" class="btn btn-sm <?= $coursesSubTab !== 'enroll' ? 'btn-secondary' : 'btn-ghost' ?>">My Courses</a>
                <a href="dashboard.php?section=courses&sub=enroll" class="btn btn-sm <?= $coursesSubTab === 'enroll' ? 'btn-secondary' : 'btn-ghost' ?>">Enrollment</a>
            </div>
        </div>
        <?php endif; ?>

        <?php if ($coursesSubTab === 'enroll' && !$selectedCourseId): ?>
        <?php include 'enrollment.php'; ?>
        <?php endif; ?>

        <?php if ($selectedCourseId):
        // ===== COURSE DETAIL VIEW =====
        $courseDetail = null;
        $enrollmentData = null;
        $courseMaterials = [];
        if ($selectedCourseId):
            // Fetch course details
            try {
                // Verify student is enrolled and get course info
                $stmt = $pdo->prepare("
                    SELECT c.*, cs.section_id, cs.semester as section_sem, cs.academic_year,
                           u.first_name as lec_first, u.last_name as lec_last,
                           e.enrollment_id, e.attendance_score, e.ca_score, e.practicals_score, e.exam_score,
                           e.total_score, e.grade, e.grade_points, e.enrollment_status
                    FROM courses c
                    JOIN class_sections cs ON c.course_id = cs.course_id
                    JOIN enrollments e ON cs.section_id = e.section_id
                    LEFT JOIN users u ON cs.faculty_id = u.user_id AND u.role = 'staff'
                    WHERE c.course_id = ? AND e.student_id = ?
                      AND cs.academic_year = ? AND cs.semester = ?
                    ORDER BY e.enrollment_id DESC
                    LIMIT 1
                ");
                $stmt->execute([$selectedCourseId, $userId, $detailYear, $detailSem]);
                $courseDetail = $stmt->fetch(PDO::FETCH_ASSOC);

                // Recalculate attendance from this student's own records only.
                // Score = (times present / total attendance taken) * 10
                if ($courseDetail) {
                    $attendance = getAttendanceSummary($pdo, $courseDetail['enrollment_id'] ?? null, $courseDetail['section_id'] ?? null);
                    $totalSessions = $attendance['total_sessions'];
                    $attendedSessions = $attendance['attended_sessions'];
                    $courseDetail['attendance_taken'] = $totalSessions;
                    $courseDetail['attendance_attended'] = $attendedSessions;
                    if ($totalSessions > 0) {
                        $courseDetail['attendance_percentage'] = round(($attendedSessions / $totalSessions) * 100, 2);
                        $courseDetail['attendance_score'] = round(($attendedSessions / $totalSessions) * 10, 2);
                    }
                }

                // Fetch course materials for THIS academic year only.
                // Falls back gracefully on older DBs without academic_year.
                $matYear = $courseDetail['academic_year'] ?? ($filterYear ?? ($globalYear ?? null));
                try {
                    $hasYearCol = (bool)$pdo->query("SHOW COLUMNS FROM course_materials LIKE 'academic_year'")->fetch();
                } catch (PDOException $e) { $hasYearCol = false; }
                if ($hasYearCol && !empty($matYear)) {
                    $stmtMat = $pdo->prepare("SELECT * FROM course_materials WHERE course_id = ? AND (academic_year = ? OR academic_year IS NULL) ORDER BY upload_date DESC");
                    $stmtMat->execute([$selectedCourseId, $matYear]);
                } else {
                    $stmtMat = $pdo->prepare("SELECT * FROM course_materials WHERE course_id = ? ORDER BY upload_date DESC");
                    $stmtMat->execute([$selectedCourseId]);
                }
                $courseMaterials = $stmtMat->fetchAll();
            } catch (PDOException $e) {}
            endif;
        ?>
        <div class="dashboard-content active">
            <a href="dashboard.php?section=courses&year=<?= urlencode($filterYear) ?>&sem=<?= urlencode($filterSem) ?>&level=<?= urlencode($_GET['level'] ?? ($student['current_year'] * 100)) ?>" class="btn btn-secondary" style="margin-bottom: 20px; display: inline-flex; align-items: center; gap: 8px; text-decoration: none; padding: 8px 18px;">
                <i class="fas fa-arrow-left"></i> Back to Courses
            </a>
            <?php if (isset($_GET['dl_error'])): ?>
                <div class="alert" style="display:block;margin-bottom:20px;padding:14px 18px;border-radius:10px;background:#fef2f2;border:1px solid #fecaca;color:#b91c1c;font-size:14px;">
                    <?php
                    $dlErr = $_GET['dl_error'];
                    if ($dlErr === 'missing') echo 'That file is currently unavailable. Please try again later or contact your lecturer.';
                    elseif ($dlErr === 'unauthorized') echo 'You are not enrolled in this course.';
                    else echo 'Download failed. Please try again.';
                    ?>
                </div>
            <?php endif; ?>

            <?php if ($courseDetail): ?>
                <!-- Course Header Card -->
                <div class="course-detail-header" style="background: white; border-radius: 16px; padding: 30px; margin-bottom: 30px; box-shadow: 0 1px 3px rgba(0,0,0,0.06); border-left: 5px solid #1d4ed8;">
                    <div style="display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 20px;">
                        <div>
                            <div style="display: flex; align-items: center; gap: 12px; margin-bottom: 8px;">
                                <span style="background: #1d4ed8; color: white; padding: 4px 14px; border-radius: 6px; font-weight: 700; font-size: 13px; letter-spacing: 0.5px;"><?= htmlspecialchars($courseDetail['course_code']) ?></span>
                                <span style="background: #f59e0b; color: white; padding: 4px 12px; border-radius: 6px; font-weight: 600; font-size: 12px;"><?= htmlspecialchars($courseDetail['credits']) ?> Credits</span>
                            </div>
                            <h2 style="font-size: 24px; font-weight: 700; color: #1e293b; margin-bottom: 6px;"><?= htmlspecialchars($courseDetail['course_name']) ?></h2>
                            <p style="color: #64748b; font-size: 14px;">
                                <i class="fas fa-chalkboard-teacher" style="color: #1d4ed8; margin-right: 6px;"></i>
                                <?= !empty($courseDetail['lec_first']) ? htmlspecialchars($courseDetail['lec_first'] . ' ' . $courseDetail['lec_last']) : 'TBD' ?>
                                <span style="margin: 0 10px; color: #cbd5e1;">|</span>
                                <i class="fas fa-calendar-alt" style="color: #1d4ed8; margin-right: 6px;"></i>
                                <?= htmlspecialchars($courseDetail['section_sem'] == '1' ? 'First' : 'Second') ?> Semester — <?= htmlspecialchars($courseDetail['academic_year']) ?>
                                <span style="margin: 0 10px; color: #cbd5e1;">|</span>
                                <i class="fas fa-layer-group" style="color: #1d4ed8; margin-right: 6px;"></i>
                                Level <?= htmlspecialchars($courseDetail['course_level']) ?>
                            </p>
                        </div>
                        <?php if ($courseDetail['enrollment_status'] === 'completed' && !empty($courseDetail['grade'])): ?>
                            <div style="text-align: center; background: #f8fafc; padding: 15px 25px; border-radius: 12px; border: 1px solid #e2e8f0;">
                                <div style="font-size: 12px; color: #64748b; font-weight: 600; text-transform: uppercase; letter-spacing: 0.5px; margin-bottom: 4px;">Grade</div>
                                <div style="font-size: 36px; font-weight: 800; color: <?= in_array($courseDetail['grade'], ['A', 'B+', 'B', 'C+', 'C']) ? '#16a34a' : '#dc2626' ?>;"><?= htmlspecialchars($courseDetail['grade']) ?></div>
                                <div style="font-size: 12px; color: <?= in_array($courseDetail['grade'], ['A', 'B+', 'B', 'C+', 'C']) ? '#16a34a' : '#dc2626' ?>; font-weight: 600;">
                                    <?= in_array($courseDetail['grade'], ['A', 'B+', 'B', 'C+', 'C']) ? 'PASSED' : 'FAILED' ?>
                                </div>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="course-detail-layout" style="display: grid; grid-template-columns: 1fr 1fr; gap: 30px;">
                    <!-- Performance / Scores Card -->
                    <div class="course-detail-card" style="background: white; border-radius: 16px; box-shadow: 0 1px 3px rgba(0,0,0,0.06); overflow: hidden;">
                        <div style="background: #1d4ed8; padding: 18px 24px;">
                            <h3 style="color: white; font-size: 16px; font-weight: 700; display: flex; align-items: center; gap: 10px;">
                                <i class="fas fa-chart-simple"></i> My Performance
                            </h3>
                        </div>
                        <div style="padding: 24px;">
                            <?php if ($courseDetail['attendance_score'] !== null || $courseDetail['ca_score'] !== null || $courseDetail['exam_score'] !== null): ?>
                                <div class="course-performance-grid" style="display: grid; grid-template-columns: 1fr 1fr; gap: 15px;">
                                    <div class="score-item" style="background: #f8fafc; border-radius: 12px; padding: 18px; text-align: center; border: 1px solid #e2e8f0;">
                                        <div style="font-size: 12px; color: #64748b; font-weight: 600; text-transform: uppercase; letter-spacing: 0.3px;">Attendance</div>
                                        <div style="font-size: 26px; font-weight: 800; color: #1d4ed8; margin: 6px 0;"><?= $courseDetail['attendance_score'] !== null ? htmlspecialchars($courseDetail['attendance_score']) : '-' ?></div>
                                        <div style="font-size: 12px; color: #94a3b8;">/ 10</div>
                                        <div style="font-size: 11px; color: #64748b; font-weight: 600; margin-top: 8px;">
                                            <?php if ((int)($courseDetail['attendance_taken'] ?? 0) > 0): ?>
                                                Attendance taken: <?= (int)$courseDetail['attendance_taken'] ?> time<?= (int)$courseDetail['attendance_taken'] === 1 ? '' : 's' ?> &middot; Present: <?= (int)$courseDetail['attendance_attended'] ?> time<?= (int)$courseDetail['attendance_attended'] === 1 ? '' : 's' ?>
                                            <?php else: ?>
                                                No attendance taken yet
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                    <div class="score-item" style="background: #f8fafc; border-radius: 12px; padding: 18px; text-align: center; border: 1px solid #e2e8f0;">
                                        <div style="font-size: 12px; color: #64748b; font-weight: 600; text-transform: uppercase; letter-spacing: 0.3px;">CA Score</div>
                                        <div style="font-size: 26px; font-weight: 800; color: #1d4ed8; margin: 6px 0;"><?= $courseDetail['ca_score'] !== null ? htmlspecialchars($courseDetail['ca_score']) : '-' ?></div>
                                        <div style="font-size: 12px; color: #94a3b8;">/ 30</div>
                                    </div>
                                    <div class="score-item" style="background: #f8fafc; border-radius: 12px; padding: 18px; text-align: center; border: 1px solid #e2e8f0;">
                                        <div style="font-size: 12px; color: #64748b; font-weight: 600; text-transform: uppercase; letter-spacing: 0.3px;">Exam Score</div>
                                        <div style="font-size: 26px; font-weight: 800; color: #1d4ed8; margin: 6px 0;"><?= $courseDetail['exam_score'] !== null ? htmlspecialchars($courseDetail['exam_score']) : '-' ?></div>
                                        <div style="font-size: 12px; color: #94a3b8;">/ 60</div>
                                    </div>
                                    <div class="score-item" style="background: #f8fafc; border-radius: 12px; padding: 18px; text-align: center; border: 1px solid #e2e8f0; <?= !empty($courseDetail['total_score']) ? 'border-color: #bbf7d0; background: #f0fdf4;' : '' ?>">
                                        <div style="font-size: 12px; color: #64748b; font-weight: 600; text-transform: uppercase; letter-spacing: 0.3px;">Total Score</div>
                                        <div style="font-size: 26px; font-weight: 800; color: <?= !empty($courseDetail['total_score']) && $courseDetail['total_score'] >= 40 ? '#16a34a' : '#64748b' ?>; margin: 6px 0;"><?= !empty($courseDetail['total_score']) ? htmlspecialchars($courseDetail['total_score']) : '-' ?></div>
                                        <div style="font-size: 12px; color: #94a3b8;">/ 100</div>
                                    </div>
                                </div>
                                <?php if (!empty($courseDetail['grade'])): ?>
                                    <div style="margin-top: 18px; padding: 15px 20px; background: #f8fafc; border-radius: 10px; border: 1px solid #e2e8f0; display: flex; justify-content: space-between; align-items: center;">
                                        <span style="font-weight: 600; color: #475569;">Grade Points:</span>
                                        <span style="font-weight: 800; font-size: 18px; color: #1d4ed8;"><?= htmlspecialchars($courseDetail['grade_points'] ?? '-') ?></span>
                                    </div>
                                <?php endif; ?>
                            <?php else: ?>
                                <div style="text-align: center; padding: 30px; color: #94a3b8;">
                                    <i class="fas fa-clock" style="font-size: 40px; margin-bottom: 12px; display: block; opacity: 0.5;"></i>
                                    <p>Results are not yet available for this course.</p>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- Course Notes / Materials Card -->
                    <div class="course-detail-card" style="background: white; border-radius: 16px; box-shadow: 0 1px 3px rgba(0,0,0,0.06); overflow: hidden;">
                        <div style="background: #f59e0b; padding: 18px 24px;">
                            <h3 style="color: white; font-size: 16px; font-weight: 700; display: flex; align-items: center; gap: 10px;">
                                <i class="fas fa-file-alt"></i> Course Materials & Notes
                            </h3>
                        </div>
                        <div style="padding: 24px;">
                            <?php if ($courseMaterials): ?>
                                <div style="display: flex; flex-direction: column; gap: 12px;">
                                    <?php foreach ($courseMaterials as $mat):
                                        $ext = strtolower(pathinfo($mat['file_name'], PATHINFO_EXTENSION));
                                        $iconClass = 'fa-file-alt';
                                        $iconBg = '#f1f5f9';
                                        $iconColor = '#64748b';
                                        if (in_array($ext, ['pdf'])) { $iconClass = 'fa-file-pdf'; $iconBg = '#fee2e2'; $iconColor = '#ef4444'; }
                                        elseif (in_array($ext, ['doc', 'docx'])) { $iconClass = 'fa-file-word'; $iconBg = '#dbeafe'; $iconColor = '#1d4ed8'; }
                                        elseif (in_array($ext, ['png', 'jpg', 'jpeg', 'webp'])) { $iconClass = 'fa-file-image'; $iconBg = '#fef3c7'; $iconColor = '#f59e0b'; }
                                        elseif (in_array($ext, ['mp4', 'avi', 'mov'])) { $iconClass = 'fa-file-video'; $iconBg = '#fce7f3'; $iconColor = '#ec4899'; }
                                    ?>
                                        <a href="download_material.php?id=<?= urlencode($mat['material_id']) ?>" style="display: flex; align-items: center; gap: 15px; padding: 14px 16px; background: #f8fafc; border-radius: 10px; text-decoration: none; border: 1px solid #e2e8f0; transition: all 0.2s ease;">
                                            <div style="width: 44px; height: 44px; background: <?= $iconBg ?>; border-radius: 10px; display: flex; align-items: center; justify-content: center; flex-shrink: 0;">
                                                <i class="fas <?= $iconClass ?>" style="color: <?= $iconColor ?>; font-size: 18px;"></i>
                                            </div>
                                            <div style="flex: 1; min-width: 0;">
                                                <div style="font-weight: 600; color: #1e293b; font-size: 14px; margin-bottom: 2px;"><?= htmlspecialchars($mat['title']) ?></div>
                                                <?php if (!empty($mat['description'])): ?>
                                                    <div style="font-size: 13px; color: #64748b; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;"><?= htmlspecialchars($mat['description']) ?></div>
                                                <?php endif; ?>
                                                <div style="font-size: 12px; color: #94a3b8; margin-top: 2px;"><?= date('M d, Y', strtotime($mat['upload_date'])) ?></div>
                                            </div>
                                            <i class="fas fa-download" style="color: #1d4ed8; font-size: 16px; flex-shrink: 0;"></i>
                                        </a>
                                    <?php endforeach; ?>
                                </div>
                            <?php else: ?>
                                <div style="text-align: center; padding: 30px; color: #94a3b8;">
                                    <i class="fas fa-folder-open" style="font-size: 40px; margin-bottom: 12px; display: block; opacity: 0.5;"></i>
                                    <p>No materials have been uploaded for this course yet.</p>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

            <?php else: ?>
                <div style="text-align: center; padding: 60px; background: white; border-radius: 16px;">
                    <i class="fas fa-exclamation-circle" style="font-size: 48px; color: #f59e0b; margin-bottom: 15px; display: block;"></i>
                    <p style="color: #64748b; font-size: 16px;">Course not found or you are not enrolled in this course.</p>
                    <a href="dashboard.php?section=courses" class="btn" style="margin-top: 15px; display: inline-flex; width: auto;"><i class="fas fa-arrow-left"></i> Back to Courses</a>
                </div>
            <?php endif; ?>
        </div>

        <?php else: ?>
        <!-- ===== COURSE LISTING VIEW ===== -->
        <div class="dashboard-content active">
            <?php
            $programCourses = [];
            $availableLevels = [];
            $viewLevel = 'all';
            try {
                $stmtP = $pdo->prepare("SELECT program_id FROM students WHERE student_id = ?");
                $stmtP->execute([$userId]);
                $progId = $stmtP->fetchColumn();

                if ($progId) {
                    $viewSemInt = (int)$filterSem;
                    $stmtLevels = $pdo->prepare("
                        SELECT DISTINCT c.course_level
                        FROM enrollments e
                        JOIN class_sections cs ON e.section_id = cs.section_id
                        JOIN courses c ON cs.course_id = c.course_id
                        WHERE e.student_id = ?
                          AND cs.academic_year = ?
                          AND cs.semester = ?
                          AND c.course_level IS NOT NULL
                        ORDER BY c.course_level DESC
                    ");
                    $stmtLevels->execute([$userId, $filterYear, $viewSemInt]);
                    $availableLevels = array_map('intval', $stmtLevels->fetchAll(PDO::FETCH_COLUMN));

                    $requestedLevel = $_GET['level'] ?? 'all';
                    $viewLevel = ctype_digit((string)$requestedLevel)
                        && in_array((int)$requestedLevel, $availableLevels, true)
                        ? (string)(int)$requestedLevel
                        : 'all';

                    try {
                        $hasMatYearCol = (bool)$pdo->query("SHOW COLUMNS FROM course_materials LIKE 'academic_year'")->fetch();
                    } catch (PDOException $e) { $hasMatYearCol = false; }
                    $matCountExpr = $hasMatYearCol
                        ? "(SELECT COUNT(*) FROM course_materials cm WHERE cm.course_id = c.course_id AND (cm.academic_year = cs.academic_year OR cm.academic_year IS NULL)) as material_count,"
                        : "(SELECT COUNT(*) FROM course_materials WHERE course_id = c.course_id) as material_count,";
                    $levelFilter = $viewLevel === 'all' ? '' : 'AND c.course_level = ?';
                    $stmt = $pdo->prepare("
                        SELECT 
                            c.*,
                            cs.semester as section_sem,
                            " . $matCountExpr . "
                            MAX(CASE WHEN u.role = 'staff' THEN CONCAT(TRIM(u.first_name), ' ', TRIM(u.last_name)) END) AS lecturer_name
                        FROM enrollments e
                        JOIN class_sections cs ON e.section_id = cs.section_id
                        JOIN courses c ON cs.course_id = c.course_id
                        LEFT JOIN users u ON cs.faculty_id = u.user_id AND u.role = 'staff'
                        WHERE e.student_id = ?
                          AND cs.academic_year = ?
                          AND cs.semester = ?
                          $levelFilter
                        GROUP BY c.course_id
                        ORDER BY c.course_code ASC
                    ");
                    $courseParams = [$userId, $filterYear, $viewSemInt];
                    if ($viewLevel !== 'all') {
                        $courseParams[] = (int)$viewLevel;
                    }
                    $stmt->execute($courseParams);
                    $programCourses = $stmt->fetchAll(PDO::FETCH_ASSOC);
                }
            } catch (PDOException $e) {}
            ?>

            <div class="section-header">
                <h3 class="section-title">
                    <i class="fas fa-book"></i>
                    My Courses
                </h3>
                <form method="GET" action="dashboard.php" class="filter-form" style="display:flex; gap:10px; flex-wrap: wrap;">
                    <input type="hidden" name="section" value="courses">
                    <select name="year" class="form-control" onchange="this.form.submit()" style="padding: 6px 15px; border-radius: 8px; border: 1px solid #bee3f8; background: #ebf4ff; color: var(--primary); font-weight: 600;">
                        <?php foreach ($allYears as $y): ?>
                            <option value="<?= htmlspecialchars($y) ?>" <?= $filterYear === $y ? 'selected' : '' ?>><?= htmlspecialchars($y) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <select name="sem" class="form-control" onchange="this.form.submit()" style="padding: 6px 15px; border-radius: 8px; border: 1px solid #bee3f8; background: #ebf4ff; color: var(--primary); font-weight: 600;">
                        <option value="1" <?= $filterSem == '1' ? 'selected' : '' ?>>First Semester</option>
                        <option value="2" <?= $filterSem == '2' ? 'selected' : '' ?>>Second Semester</option>
                    </select>
                    <select name="level" class="form-control" onchange="this.form.submit()" style="padding: 6px 15px; border-radius: 8px; border: 1px solid #bee3f8; background: #ebf4ff; color: var(--primary); font-weight: 600;">
                        <option value="all" <?= $viewLevel === 'all' ? 'selected' : '' ?>>All enrolled levels</option>
                        <?php foreach ($availableLevels ?? [] as $level): ?>
                            <option value="<?= (int)$level ?>" <?= $viewLevel === (string)(int)$level ? 'selected' : '' ?>>Level <?= (int)$level ?></option>
                        <?php endforeach; ?>
                    </select>
                </form>
                <div class="search-box">
                    <input type="text" class="tab-search" placeholder="Filter courses..." style="padding: 8px 12px; border: 1px solid #e2e8f0; border-radius: 8px; width: 220px;">
                </div>
            </div>

            <div style="margin-bottom: 25px; display: flex; align-items: center; gap: 15px; flex-wrap: wrap;">
                <div style="background: #1d4ed8; padding: 10px 20px; border-radius: 10px; color: white; display: inline-flex; align-items: center; gap: 12px; box-shadow: 0 4px 12px rgba(29, 78, 216, 0.2);">
                    <i class="fas fa-book-open" style="font-size: 1.1rem; opacity: 0.9;"></i>
                    <div>
                        <span style="font-size: 0.75rem; font-weight: 500; opacity: 0.85; text-transform: uppercase; letter-spacing: 0.5px;">Enrolled:</span>
                        <span style="font-size: 1.2rem; font-weight: 800; margin-left: 5px;"><?php echo count($programCourses); ?></span>
                        <span style="font-size: 0.8rem; margin-left: 2px; opacity: 0.8;">Active</span>
                    </div>
                </div>
                <div style="font-size: 13px; color: #64748b;">
                    <i class="fas fa-info-circle"></i> Click a course to view details, scores, and materials
                </div>
            </div>

            <div class="cards-grid">
                <?php
                if ($programCourses) {
                    foreach ($programCourses as $c) {
                        $hasMaterials = ($c['material_count'] ?? 0) > 0;
                        echo '<a href="dashboard.php?section=courses&course_id=' . $c['course_id'] . '&year=' . urlencode($filterYear) . '&sem=' . urlencode($filterSem) . '&level=' . urlencode($viewLevel) . '" class="info-card clickable" style="text-decoration: none; display: block;">';
                        echo '<div class="card-title">';
                        echo '<span><i class="fas fa-book-open"></i> ' . htmlspecialchars($c['course_code']) . '</span>';
                        if ($hasMaterials) {
                            echo '<span style="background: #f59e0b; color: white; padding: 2px 10px; border-radius: 12px; font-size: 11px; font-weight: 600;"><i class="fas fa-file-alt"></i> ' . $c['material_count'] . '</span>';
                        }
                        echo '</div>';
                        echo '<div class="card-content">';
                        echo '<div style="font-weight: 600; margin-bottom: 10px; color: #1e293b; font-size: 15px;">' . htmlspecialchars($c['course_name']) . '</div>';
                        $lecturerHtml = !empty($c['lecturer_name'])
                            ? ' &nbsp;|&nbsp; <i class="fas fa-chalkboard-teacher" style="margin-right:3px;"></i>' . htmlspecialchars($c['lecturer_name'])
                            : ' &nbsp;|&nbsp; <i class="fas fa-chalkboard-teacher" style="margin-right:3px;"></i>TBD';
                        echo '<div style="font-size: 0.9em; color: #64748b; margin-bottom: 5px;">Credits: ' . htmlspecialchars($c['credits']) . $lecturerHtml . '</div>';
                        echo '</div>';
                        echo '<div class="card-footer">';
                        echo '<span style="color: #1d4ed8; font-weight: 600; font-size: 13px;">View Details <i class="fas fa-chevron-right" style="font-size: 11px;"></i></span>';
                        echo '</div>';
                        echo '</a>';
                    }
                } else {
                    echo '<div class="info-card"><div class="card-content" style="text-align: center; padding: 30px; color: #94a3b8;">No courses found matching your criteria.</div></div>';
                }
                ?>
            </div>
        </div>
        <?php endif; ?>
    <?php endif; ?>

    <?php if ($section === 'results'): ?>
        <?php
        // Fetch available years and semesters for filters
        $availResults = [];
        try {
            $stmt = $pdo->prepare("
                SELECT DISTINCT cs.academic_year, cs.semester 
                FROM class_sections cs 
                JOIN enrollments e ON cs.section_id = e.section_id 
                WHERE e.student_id = ? 
                ORDER BY cs.academic_year DESC, cs.semester DESC
            ");
            $stmt->execute([$studentId]);
            $availResults = $stmt->fetchAll();
        } catch (PDOException $e) {}

        // Default to the CURRENT session so students land on their new level,
        // not last session's results. Past years remain selectable below.
        $filterYear = $_GET['year'] ?? $globalYear;
        $filterSem  = normalizeSemester($_GET['sem'] ?? $globalSem);

        // Year options = years with past enrollments + current session year
        $yearOptions = [];
        foreach ($availResults as $opt) {
            if (!in_array($opt['academic_year'], $yearOptions)) $yearOptions[] = $opt['academic_year'];
        }
        if (!in_array($globalYear, $yearOptions)) $yearOptions[] = $globalYear;
        usort($yearOptions, function ($a, $b) { return strcmp($b, $a); }); // newest first

        // Get unique years for academic history
        $allResultYears = [];
        try {
            $stmtY = $pdo->prepare("
                SELECT DISTINCT cs.academic_year 
                FROM enrollments e 
                JOIN class_sections cs ON e.section_id = cs.section_id 
                WHERE e.student_id = ? AND cs.semester = '1'
                ORDER BY cs.academic_year DESC
            ");
            $stmtY->execute([$studentId]);
            $allResultYears = $stmtY->fetchAll(PDO::FETCH_COLUMN);
        } catch (PDOException $e) {}
        ?>
        <div class="dashboard-content active">

            <?php if ($isCompleted): ?>
            <div class="alert success" style="display:flex; align-items:center; gap:14px; margin-bottom:25px; padding:18px 22px;">
                <i class="fas fa-graduation-cap" style="font-size:1.6rem;"></i>
                <div>
                    <strong style="font-size:1.05rem;">Programme Complete!</strong>
                    <div style="font-size:0.85rem; opacity:0.9;">Your full academic history is available below.</div>
                </div>
            </div>
            <?php endif; ?>

            <!-- Header with Filters -->
            <div class="section-header" style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 15px;">
                <h3 class="section-title" style="margin: 0;"><i class="fas fa-poll"></i> My Results</h3>
                <div style="display: flex; align-items: center; gap: 12px; flex-wrap: wrap;">
                    <form method="GET" action="dashboard.php" style="display: flex; align-items: center; gap: 8px;">
                        <input type="hidden" name="section" value="results">
                        <select name="year" onchange="this.form.submit()" style="padding: 6px 12px; border-radius: 8px; border: 1px solid #cbd5e0; background: white; font-size: 0.85rem; color: #1e293b; font-weight: 500;">
                            <?php foreach ($yearOptions as $optYear): ?>
                                <option value="<?= htmlspecialchars($optYear) ?>" <?= $filterYear == $optYear ? 'selected' : '' ?>><?= htmlspecialchars($optYear) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <select name="sem" onchange="this.form.submit()" style="padding: 6px 12px; border-radius: 8px; border: 1px solid #cbd5e0; background: white; font-size: 0.85rem; color: #1e293b; font-weight: 500;">
                            <option value="1" <?= $filterSem == '1' ? 'selected' : '' ?>>First Semester</option>
                            <option value="2" <?= $filterSem == '2' ? 'selected' : '' ?>>Second Semester</option>
                        </select>
                    </form>
                    <a href="download_results?year=<?= urlencode($filterYear) ?>&sem=<?= urlencode($filterSem) ?>" class="btn" target="_blank" style="padding: 8px 16px; font-size: 13px; white-space: nowrap;">
                        <i class="fas fa-file-pdf"></i> Download PDF
                    </a>
                </div>
            </div>

            <?php
            // Fetch results data once for both desktop table and mobile cards
            $resultsData = [];
            $sgpaPoints = 0;
            $sgpaCredits = 0;
            $sgpa = null;
            try {
                if ($studentId && $filterYear && $filterSem && $filterYear !== 'N/A') {
                    $filterSemInt = (int)$filterSem;
                    $stmt = $pdo->prepare("
                        SELECT
                            c.course_code, c.course_name, c.credits,
                            e.enrollment_id, e.section_id, e.attendance_score, e.ca_score, e.practicals_score, e.exam_score,
                            e.total_score, e.grade, e.grade_points, e.enrollment_status,
                            cs.section_code, c.semester, cs.academic_year
                        FROM enrollments e
                        JOIN class_sections cs ON e.section_id = cs.section_id
                        JOIN courses c ON cs.course_id = c.course_id
                        WHERE e.student_id = ?
                          AND cs.academic_year = ?
                          AND cs.semester = ?
                          AND (e.total_score IS NOT NULL AND e.total_score > 0)
                        ORDER BY c.course_code ASC
                    ");
                    $stmt->execute([$studentId, $filterYear, $filterSemInt]);
                    $resultsData = $stmt->fetchAll(PDO::FETCH_ASSOC);

                    foreach ($resultsData as $idx => $row) {
                        $attendance = getAttendanceSummary($pdo, $row['enrollment_id'] ?? null, $row['section_id'] ?? null);
                        $resultsData[$idx]['attendance_taken'] = $attendance['total_sessions'];
                        $resultsData[$idx]['attendance_attended'] = $attendance['attended_sessions'];
                        if ($attendance['total_sessions'] > 0) {
                            $resultsData[$idx]['attendance_score'] = round(($attendance['attended_sessions'] / $attendance['total_sessions']) * 10, 2);
                        }
                        if ($row['grade_points'] !== null && $row['grade_points'] !== '' && $row['grade_points'] > 0) {
                            $sgpaPoints  += (float)$row['grade_points'] * (int)$row['credits'];
                            $sgpaCredits += (int)$row['credits'];
                        }
                    }
                    $sgpa = ($sgpaCredits > 0) ? round($sgpaPoints / $sgpaCredits, 2) : null;
                }
            } catch (PDOException $e) { $resultsData = []; }
            ?>

            <!-- Results Table -->
            <div class="results-card" style="background: white; border-radius: 16px; box-shadow: 0 4px 20px rgba(0,0,0,0.06); overflow: hidden; border: 1px solid #e2e8f0; margin-bottom: 30px;">
                <div style="background: linear-gradient(135deg, #1d4ed8, #2563eb); padding: 18px 24px; display: flex; justify-content: space-between; align-items: center;">
                    <span style="font-weight: 700; color: white; font-size: 15px; display: flex; align-items: center; gap: 10px;">
                        <i class="fas fa-calendar-check" style="font-size: 18px;"></i>
                        <?= htmlspecialchars($filterYear) ?> — <?= $filterSem == '1' ? 'First' : 'Second' ?> Semester
                    </span>
                    <div class="search-box">
                        <input type="text" class="tab-search" placeholder="Search..." style="padding: 8px 14px; border: 1px solid rgba(255,255,255,0.2); border-radius: 8px; width: 180px; font-size: 13px; background: rgba(255,255,255,0.12); color: white; outline: none;">
                    </div>
                </div>

                <!-- ===== DESKTOP TABLE VIEW ===== -->
                <div class="results-desktop-only">
                    <div class="table-container" style="margin:0 !important; border:none !important; box-shadow:none !important;">
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th style="min-width: 100px; background: #f1f5f9; padding: 14px 18px;">Course Code</th>
                                    <th style="background: #f1f5f9; padding: 14px 18px;">Course Title</th>
                                    <th style="text-align: center; width: 70px; background: #f1f5f9; padding: 14px 18px;">Credits</th>
                                    <th style="text-align: center; width: 80px; background: #f1f5f9; padding: 14px 18px;">Atten. <small style="font-weight:400;opacity:0.7;">(10)</small></th>
                                    <th style="text-align: center; width: 70px; background: #f1f5f9; padding: 14px 18px;">CA <small style="font-weight:400;opacity:0.7;">(30)</small></th>
                                    <th style="text-align: center; width: 80px; background: #f1f5f9; padding: 14px 18px;">Exam <small style="font-weight:400;opacity:0.7;">(60)</small></th>
                                    <th style="text-align: center; width: 70px; background: #f1f5f9; padding: 14px 18px;">Total <small style="font-weight:400;opacity:0.7;">(100)</small></th>
                                    <th style="text-align: center; width: 75px; background: #f1f5f9; padding: 14px 18px;">Grade</th>
                                    <th style="text-align: center; width: 100px; background: #f1f5f9; padding: 14px 18px;">Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if ($resultsData): $rowNum = 0; foreach ($resultsData as $row): $rowNum++; ?>
                                    <?php
                                    $grade = $row['grade'] ?? '-';
                                    $grade_class = !empty($row['grade']) ? 'grade-' . str_replace('+', 'plus', $row['grade']) : 'grade-Pending';
                                    $rowBg = ($rowNum % 2 === 0) ? '#fafbfc' : '#ffffff';
                                    $hasGrade = !empty($row['grade']) && $row['grade'] !== '-';
                                    $hasTotalScore = !empty($row['total_score']) && (float)$row['total_score'] > 0;
                                    $hasAnyScores = (!empty($row['ca_score']) || !empty($row['attendance_score']) || !empty($row['exam_score']));
                                    if ($hasGrade && $hasTotalScore) {
                                        $isPass = in_array($row['grade'], ['A', 'B+', 'B', 'C+', 'C']);
                                        $display_status = $isPass
                                            ? '<span class="status-passed"><i class="fas fa-check-circle"></i> Passed</span>'
                                            : '<span class="status-failed"><i class="fas fa-times-circle"></i> Failed</span>';
                                    } elseif ($hasAnyScores) {
                                        $display_status = '<span class="badge-status badge-partial"><i class="fas fa-edit"></i> Partial</span>';
                                    } else {
                                        $display_status = '<span class="badge-status badge-pending"><i class="fas fa-clock"></i> Pending</span>';
                                    }
                                    $has_exam = ($row['exam_score'] !== null && $row['exam_score'] !== '' && (float)$row['exam_score'] > 0);
                                    $totalStyle = (!empty($row['total_score']) && (float)$row['total_score'] >= 40) ? 'color: #16a34a; font-weight: 700;' : 'color: #dc2626; font-weight: 700;';
                                    ?>
                                    <tr style="background: <?= $rowBg ?>; transition: background 0.2s;">
                                        <td style="font-weight: 600; color: #1d4ed8;"><?= htmlspecialchars($row['course_code']) ?></td>
                                        <td style="color: #1e293b;"><?= htmlspecialchars($row['course_name']) ?></td>
                                        <td style="text-align: center; font-weight: 600;"><?= htmlspecialchars($row['credits']) ?></td>
                                        <td style="text-align: center;">
                                            <?= htmlspecialchars($row['attendance_score'] ?? '-') ?>
                                            <?php if (!empty($row['attendance_taken'])): ?>
                                                <div style="font-size: 10px; color: #94a3b8; font-weight: 500; white-space: nowrap;" title="Attendance taken: <?= (int)$row['attendance_taken'] ?>; Present: <?= (int)$row['attendance_attended'] ?>">Taken: <?= (int)$row['attendance_taken'] ?> &middot; Present: <?= (int)$row['attendance_attended'] ?></div>
                                            <?php endif; ?>
                                        </td>
                                        <td style="text-align: center;"><?= htmlspecialchars($row['ca_score'] ?? '-') ?></td>
                                        <td style="text-align: center;"><?= $has_exam ? htmlspecialchars($row['exam_score']) : '-' ?></td>
                                        <td style="text-align: center; <?= $totalStyle ?>"><?= !empty($row['total_score']) ? htmlspecialchars($row['total_score']) : '-' ?></td>
                                        <td style="text-align: center;"><div class="grade-badge <?= $row['grade'] ? $grade_class : 'grade-Pending' ?>"><?= $row['grade'] ?: '-' ?></div></td>
                                        <td style="text-align: center;"><?= $display_status ?></td>
                                    </tr>
                                <?php endforeach; ?>
                                    <tr style="background: <?= $sgpa !== null && $sgpa >= 2.0 ? '#f0fdf4' : ($sgpa !== null ? '#fef2f2' : '#f8fafc') ?>; font-weight: 700; border-top: 2px solid <?= $sgpa !== null && $sgpa >= 2.0 ? '#bbf7d0' : ($sgpa !== null ? '#fecaca' : '#e2e8f0') ?>;">
                                        <td colspan="2" style="text-align: right; padding: 16px 20px; color: #1e293b; font-size: 0.9rem;">Semester GPA (SGPA):</td>
                                        <td style="padding: 16px 20px; text-align: center; color: #475569;"><?= $sgpaCredits ?> Cr.</td>
                                        <td colspan="6" style="padding: 16px 20px; text-align: left; font-size: 1.1rem; color: <?= $sgpa !== null && $sgpa >= 2.0 ? '#16a34a' : ($sgpa !== null ? '#dc2626' : '#64748b') ?>;">
                                            <?php if ($sgpa !== null): ?>
                                                <strong><?= number_format($sgpa, 2) ?></strong> <span style="font-weight: 400; color: #94a3b8;">/ 4.00</span>
                                                <span style="font-size: 0.75rem; font-weight: 600; margin-left: 8px; padding: 2px 10px; border-radius: 6px; background: <?= $sgpa >= 2.0 ? '#dcfce7' : '#fee2e2' ?>; color: <?= $sgpa >= 2.0 ? '#16a34a' : '#dc2626' ?>;"><?= $sgpa >= 2.0 ? 'Good Standing' : 'Below Average' ?></span>
                                            <?php else: ?>
                                                <span style="color: #94a3b8; font-weight: 400; font-size: 0.9rem;"><i class="fas fa-spinner fa-pulse"></i> Results pending</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php else: ?>
                                    <tr><td colspan="10" style="text-align:center; padding:60px; color:#94a3b8;"><div style="max-width: 300px; margin: 0 auto;"><i class="fas fa-folder-open" style="font-size: 3rem; margin-bottom: 16px; display: block; opacity: 0.4;"></i><p style="font-size: 1rem; font-weight: 600; color: #64748b; margin-bottom: 6px;">No results recorded</p><p style="font-size: 0.85rem; color: #94a3b8;">Your grades will appear here once they are published.</p></div></td></tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- ===== MOBILE CARD VIEW ===== -->
                <div class="results-mobile-only">
                    <?php if ($resultsData): ?>
                        <?php foreach ($resultsData as $row):
                            $grade = $row['grade'] ?? '-';
                            $grade_class = !empty($row['grade']) ? 'grade-' . str_replace('+', 'plus', $row['grade']) : 'grade-Pending';
                            $hasGrade = !empty($row['grade']) && $row['grade'] !== '-';
                            $hasTotalScore = !empty($row['total_score']) && (float)$row['total_score'] > 0;
                            $hasAnyScores = (!empty($row['ca_score']) || !empty($row['attendance_score']) || !empty($row['exam_score']));
                            if ($hasGrade && $hasTotalScore) {
                                $isPass = in_array($row['grade'], ['A', 'B+', 'B', 'C+', 'C']);
                                $display_status = $isPass
                                    ? '<span class="status-passed"><i class="fas fa-check-circle"></i> Passed</span>'
                                    : '<span class="status-failed"><i class="fas fa-times-circle"></i> Failed</span>';
                                $statusBadge = $isPass
                                    ? '<span class="mc-status mc-passed">Passed</span>'
                                    : '<span class="mc-status mc-failed">Failed</span>';
                            } elseif ($hasAnyScores) {
                                $display_status = '<span class="badge-status badge-partial"><i class="fas fa-edit"></i> Partial</span>';
                                $statusBadge = '<span class="mc-status mc-partial">Partial</span>';
                            } else {
                                $display_status = '<span class="badge-status badge-pending"><i class="fas fa-clock"></i> Pending</span>';
                                $statusBadge = '<span class="mc-status mc-pending">Pending</span>';
                            }
                            $totalScore = !empty($row['total_score']) ? (float)$row['total_score'] : 0;
                            $totalColor = $totalScore >= 40 ? '#16a34a' : '#dc2626';
                        ?>
                        <div class="result-mobile-card" onclick="this.classList.toggle('expanded')">
                            <div class="mc-top">
                                <div class="mc-code"><?= htmlspecialchars($row['course_code']) ?></div>
                                <?= $statusBadge ?>
                            </div>
                            <div class="mc-title"><?= htmlspecialchars($row['course_name']) ?></div>
                            <div class="mc-summary">
                                <div class="mc-grade">
                                    <div class="grade-badge <?= $grade_class ?>" style="font-size: 18px; padding: 6px 16px;"><?= $row['grade'] ?: '-' ?></div>
                                </div>
                                <div class="mc-total" style="color: <?= $totalColor ?>;">
                                    <span class="mc-total-label">Total</span>
                                    <span class="mc-total-value"><?= $totalScore ?: '-' ?></span>
                                </div>
                                <div class="mc-credits">
                                    <span class="mc-total-label">Credits</span>
                                    <span class="mc-total-value"><?= (int)$row['credits'] ?></span>
                                </div>
                                <div class="mc-expand-icon">
                                    <i class="fas fa-chevron-down"></i>
                                </div>
                            </div>
                            <div class="mc-details">
                                <div class="mc-detail-row">
                                    <span class="mcd-label">Attendance <small>(10)</small></span>
                                    <span class="mcd-value">
                                        <?= htmlspecialchars($row['attendance_score'] ?? '-') ?>
                                        <?php if (!empty($row['attendance_taken'])): ?>
                                            <small style="display: block; color: #94a3b8; font-size: 11px; font-weight: 500;">Taken: <?= (int)$row['attendance_taken'] ?> &middot; Present: <?= (int)$row['attendance_attended'] ?></small>
                                        <?php endif; ?>
                                    </span>
                                </div>
                                <div class="mc-detail-row">
                                    <span class="mcd-label">CA Score <small>(30)</small></span>
                                    <span class="mcd-value"><?= htmlspecialchars($row['ca_score'] ?? '-') ?></span>
                                </div>
                                <div class="mc-detail-row">
                                    <span class="mcd-label">Exam Score <small>(60)</small></span>
                                    <span class="mcd-value"><?= ($row['exam_score'] !== null && $row['exam_score'] !== '' && (float)$row['exam_score'] > 0) ? htmlspecialchars($row['exam_score']) : '-' ?></span>
                                </div>
                                <div class="mc-detail-row">
                                    <span class="mcd-label">Grade Points</span>
                                    <span class="mcd-value"><?= htmlspecialchars($row['grade_points'] ?? '-') ?></span>
                                </div>
                            </div>
                        </div>
                        <?php endforeach; ?>

                        <!-- Mobile SGPA Row -->
                        <div class="result-mobile-sgpa" style="background: <?= $sgpa !== null && $sgpa >= 2.0 ? '#f0fdf4' : ($sgpa !== null ? '#fef2f2' : '#f8fafc') ?>; border-top: 2px solid <?= $sgpa !== null && $sgpa >= 2.0 ? '#bbf7d0' : ($sgpa !== null ? '#fecaca' : '#e2e8f0') ?>;">
                            <div class="sgpa-left">
                                <span class="sgpa-label">Semester GPA</span>
                                <span class="sgpa-credits"><?= $sgpaCredits ?> Credits</span>
                            </div>
                            <div class="sgpa-right">
                                <?php if ($sgpa !== null): ?>
                                    <span class="sgpa-value" style="color: <?= $sgpa >= 2.0 ? '#16a34a' : '#dc2626' ?>;"><?= number_format($sgpa, 2) ?></span>
                                    <span class="sgpa-total">/ 4.00</span>
                                    <span class="sgpa-badge" style="background: <?= $sgpa >= 2.0 ? '#dcfce7' : '#fee2e2' ?>; color: <?= $sgpa >= 2.0 ? '#16a34a' : '#dc2626' ?>;"><?= $sgpa >= 2.0 ? 'Good Standing' : 'Below Average' ?></span>
                                <?php else: ?>
                                    <span style="color: #94a3b8; font-size: 0.85rem;"><i class="fas fa-spinner fa-pulse"></i> Pending</span>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php else: ?>
                        <div style="text-align:center; padding:60px; color:#94a3b8;">
                            <div style="max-width: 300px; margin: 0 auto;">
                                <i class="fas fa-folder-open" style="font-size: 3rem; margin-bottom: 16px; display: block; opacity: 0.4;"></i>
                                <p style="font-size: 1rem; font-weight: 600; color: #64748b; margin-bottom: 6px;">No results recorded</p>
                                <p style="font-size: 0.85rem; color: #94a3b8;">No published results for this semester yet. Select a previous year and semester above to view your past results.</p>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Academic History -->
            <div style="background: white; border-radius: 16px; box-shadow: 0 4px 20px rgba(0,0,0,0.06); overflow: hidden; border: 1px solid #e2e8f0;">
                <div style="background: linear-gradient(135deg, #f8fafc, #f1f5f9); padding: 16px 24px; border-bottom: 1px solid #e2e8f0;">
                    <h3 style="font-size: 16px; font-weight: 700; color: #1e293b; display: flex; align-items: center; gap: 10px;">
                        <i class="fas fa-history" style="color: #1d4ed8;"></i> Academic History
                    </h3>
                </div>
                <div style="padding: 24px;">
                    <?php if ($allResultYears): ?>
                        <div style="display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap: 15px;">
                            <?php foreach ($allResultYears as $year):
                                $yearParts = explode('/', $year);
                                $yearEnd = (int)end($yearParts);
                                $yearStart = $yearEnd - 1;
                                $isActive = ($filterYear == $year);
                            ?>
                                <a href="dashboard.php?section=results&year=<?= urlencode($year) ?>&sem=<?= urlencode($filterSem) ?>"
                                   style="display: block; padding: 20px; background: <?= $isActive ? '#eff6ff' : '#f8fafc' ?>; border-radius: 12px; text-decoration: none; border: 1px solid <?= $isActive ? '#bfdbfe' : '#e2e8f0' ?>; transition: all 0.2s ease; <?= $isActive ? 'border-left: 4px solid #1d4ed8;' : '' ?>">
                                    <div style="font-size: 11px; color: #64748b; font-weight: 600; text-transform: uppercase; letter-spacing: 0.5px; margin-bottom: 4px;">Academic Year</div>
                                    <div style="font-size: 20px; font-weight: 800; color: <?= $isActive ? '#1d4ed8' : '#1e293b' ?>;"><?= htmlspecialchars($yearStart . '/' . $yearEnd) ?></div>
                                    <div style="font-size: 12px; color: #1d4ed8; font-weight: 600; margin-top: 10px; display: flex; align-items: center; gap: 6px;">
                                        View Results <i class="fas fa-arrow-right" style="font-size: 10px;"></i>
                                    </div>
                                </a>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <div style="text-align: center; padding: 30px; color: #94a3b8;">
                            <i class="fas fa-info-circle" style="font-size: 24px; margin-bottom: 10px; display: block; opacity: 0.5;"></i>
                            <p style="font-weight: 500;">No academic history available.</p>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

        </div>
    <?php endif; ?>

    <?php if ($section === 'timetables'): ?>
    <?php
    $ttTab = $_GET['tt_tab'] ?? 'semester';
    $filterYear = $_GET['year'] ?? $globalYear;
    $filterSem  = normalizeSemester($_GET['sem'] ?? $globalSem);
    ?>
    <div class="dashboard-content active">

        <!-- Tabs -->
        <div style="display: flex; gap: 0; margin-bottom: 25px; background: white; border-radius: 12px; overflow: hidden; box-shadow: 0 1px 3px rgba(0,0,0,0.06); border: 1px solid #e2e8f0;">
            <a href="dashboard.php?section=timetables&tt_tab=semester&year=<?= urlencode($filterYear) ?>&sem=<?= urlencode($filterSem) ?>"
               style="flex: 1; padding: 14px 20px; text-align: center; text-decoration: none; font-weight: 700; font-size: 14px; transition: all 0.2s ease;
               <?= $ttTab === 'semester' ? 'background: #1d4ed8; color: white;' : 'background: white; color: #64748b; border-bottom: 3px solid transparent;' ?>">
                <i class="fas fa-calendar-week"></i> Semester Timetable
            </a>
            <a href="dashboard.php?section=timetables&tt_tab=resit&year=<?= urlencode($filterYear) ?>&sem=<?= urlencode($filterSem) ?>"
               style="flex: 1; padding: 14px 20px; text-align: center; text-decoration: none; font-weight: 700; font-size: 14px; transition: all 0.2s ease;
               <?= $ttTab === 'resit' ? 'background: #1d4ed8; color: white;' : 'background: white; color: #64748b; border-bottom: 3px solid transparent;' ?>">
                <i class="fas fa-redo-alt"></i> Re-Sit Timetable
            </a>
        </div>

        <?php
        $isSemester   = ($ttTab === 'semester');
        $ttLabel      = $isSemester ? 'Semester' : 'Re-Sit';
        $ttIcon       = $isSemester ? 'fa-calendar-week' : 'fa-redo-alt';
        $ttColor      = $isSemester ? '#1d4ed8' : '#dc7a2b';
        $ttSettingKey = $isSemester ? 'timetable_semester_url' : 'timetable_resit_url';

        // Filter form (only for semester)
        if ($isSemester): ?>
        <div style="display: flex; justify-content: flex-end; margin-bottom: 20px;">
            <form method="GET" action="dashboard.php" style="display:flex; gap:10px; flex-wrap: wrap;">
                <input type="hidden" name="section" value="timetables">
                <input type="hidden" name="tt_tab" value="semester">
                <select name="year" class="form-control" onchange="this.form.submit()" style="padding: 6px 15px; border-radius: 8px; border: 1px solid #cbd5e0; font-weight: 600;">
                    <?php foreach ($allYears as $y): ?>
                        <option value="<?= htmlspecialchars($y) ?>" <?= $filterYear === $y ? 'selected' : '' ?>><?= htmlspecialchars($y) ?></option>
                    <?php endforeach; ?>
                </select>
                <select name="sem" class="form-control" onchange="this.form.submit()" style="padding: 6px 15px; border-radius: 8px; border: 1px solid #cbd5e0; font-weight: 600;">
                    <option value="1" <?= $filterSem == '1' ? 'selected' : '' ?>>First Semester</option>
                    <option value="2" <?= $filterSem == '2' ? 'selected' : '' ?>>Second Semester</option>
                </select>
            </form>
        </div>
        <?php endif; ?>

        <?php
        // Full University Timetable
        $ttUrl = null;
        try {
            $stmtTT = $pdo->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?");
            $stmtTT->execute([$ttSettingKey]);
            $ttUrl = $stmtTT->fetchColumn() ?: null;
        } catch (PDOException $e) {}

        $ttFileExists = false;
        if ($ttUrl) {
            $isExternalUrl = preg_match('/^https?:\/\//i', $ttUrl);
            $ttFileExists = $isExternalUrl ? true : file_exists(dirname(__DIR__) . '/' . ltrim($ttUrl, '/'));
        }

        if ($ttUrl && $ttFileExists): ?>
            <div class="info-card" style="margin-bottom: 25px; border-top: 5px solid <?= $ttColor ?>;">
                <div class="card-title" style="display: flex; justify-content: space-between; align-items: center;">
                    <span><i class="fas fa-file-invoice"></i> Full University <?= $ttLabel ?> Timetable</span>
                    <a href="../<?= htmlspecialchars($ttUrl) ?>" target="_blank" class="btn btn-sm" style="background: <?= $ttColor ?>; color: white; border-radius: 8px; padding: 8px 16px; font-size: 0.85rem; display: flex; align-items: center; gap: 8px;">
                        <i class="fas fa-external-link-alt"></i> Open
                    </a>
                </div>
                <div class="card-content" style="padding: 0;">
                    <?php
                    $ext = strtolower(pathinfo($ttUrl, PATHINFO_EXTENSION));
                    if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp'])): ?>
                        <div style="max-height: 500px; overflow-y: auto; text-align: center; background: #f8fafc; padding: 20px;">
                            <img src="../<?= htmlspecialchars($ttUrl) ?>" alt="Timetable" style="max-width: 100%; height: auto; border-radius: 8px; box-shadow: 0 4px 12px rgba(0,0,0,0.1);">
                        </div>
                    <?php elseif ($ext === 'pdf'): ?>
                        <div style="height: 600px;">
                            <iframe src="../<?= htmlspecialchars($ttUrl) ?>#toolbar=0&navpanes=0&scrollbar=0" width="100%" height="100%" style="border: none;"></iframe>
                        </div>
                    <?php else: ?>
                        <div style="padding: 30px; text-align: center; color: #64748b;">
                            <i class="fas fa-file-alt" style="font-size: 3rem; margin-bottom: 15px; opacity: 0.5;"></i>
                            <p>Full Timetable is available.</p>
                            <a href="../<?= htmlspecialchars($ttUrl) ?>" download class="btn" style="margin-top: 15px; width: auto; display: inline-flex;"><i class="fas fa-download"></i> Download</a>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>

        <!-- Personalized Schedule -->
        <div class="info-card" style="border-left: 5px solid <?= $ttColor ?>;">
            <div class="card-title">
                <span><i class="fas <?= $isSemester ? 'fa-user-clock' : 'fa-exclamation-triangle' ?>" style="color: <?= $ttColor ?>;"></i> My Personal <?= $ttLabel ?> Schedule</span>
                <?php if (!$isSemester): ?>
                    <span style="font-size: 0.8rem; background: #eff6ff; color: #1d4ed8; padding: 4px 12px; border-radius: 20px; font-weight: 600;">Semester 1 Debts</span>
                <?php endif; ?>
            </div>
            <div class="card-content">
                <?php
                try {
                    if ($isSemester) {
                        $semAlt1 = $filterSem;
                        $semAlt2 = ($filterSem === '1') ? 'First' : 'Second';
                        $stmtCourses = $pdo->prepare("
                            SELECT DISTINCT c.course_code, c.course_name
                            FROM enrollments e
                            JOIN class_sections cs ON e.section_id = cs.section_id
                            JOIN courses c ON cs.course_id = c.course_id
                            WHERE e.student_id = ? AND cs.academic_year = ? 
                            AND (cs.semester = ? OR cs.semester = ?)
                            AND e.enrollment_status IN ('enrolled','completed','pending')
                        ");
                        $stmtCourses->execute([$studentId, $filterYear, $semAlt1, $semAlt2]);
                        $myCoursesList = $stmtCourses->fetchAll(PDO::FETCH_ASSOC);
                        $typeFilter = 'semester';
                    } else {
                        $filterSem = '1';
                        $stmtFailed = $pdo->prepare("
                            SELECT DISTINCT c.course_code, c.course_name, e.grade, e.total_score, cs.semester as fail_sem
                            FROM enrollments e
                            JOIN class_sections cs ON e.section_id = cs.section_id
                            JOIN courses c ON cs.course_id = c.course_id
                            WHERE e.student_id = ? 
                            AND (e.grade IN ('F', 'E', 'D', 'D+') OR (e.total_score > 0 AND e.total_score < 40))
                        ");
                        $stmtFailed->execute([$studentId]);
                        $myCoursesList = $stmtFailed->fetchAll(PDO::FETCH_ASSOC);
                        $typeFilter = 'resit';
                        $stmtAnyFails = $pdo->prepare("SELECT DISTINCT cs.semester FROM enrollments e JOIN class_sections cs ON e.section_id = cs.section_id WHERE e.student_id = ? AND (e.grade IN ('F', 'E', 'D', 'D+') OR (e.total_score > 0 AND e.total_score < 40))");
                        $stmtAnyFails->execute([$studentId]);
                        $allFailsSems = $stmtAnyFails->fetchAll(PDO::FETCH_COLUMN);
                    }

                    if (!empty($myCoursesList)) {
                        $courseCodes = array_column($myCoursesList, 'course_code');
                        $placeholders = implode(',', array_fill(0, count($courseCodes), '?'));
                        $dayOrder = "FIELD(day_of_week,'Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday')";
                        $sqlSlots = "SELECT rt.*, c.course_name 
                                     FROM resit_timetable rt 
                                     LEFT JOIN courses c ON (REPLACE(rt.course_id, ' ', '') COLLATE utf8mb4_general_ci) = (REPLACE(c.course_code, ' ', '') COLLATE utf8mb4_general_ci) 
                                     WHERE (rt.type COLLATE utf8mb4_general_ci) = ? 
                                     AND (rt.exam_date >= CURDATE() OR rt.exam_date IS NULL OR rt.type = 'semester')
                                     AND (REPLACE(rt.course_id, ' ', '') COLLATE utf8mb4_general_ci) IN ($placeholders)
                                     " . ($isSemester
                                         ? "GROUP BY rt.id ORDER BY $dayOrder, start_time ASC"
                                         : "GROUP BY rt.id ORDER BY exam_date ASC, start_time ASC");
                        
                        $stmtSlots = $pdo->prepare($sqlSlots);
                        $stmtSlots->execute(array_merge([$typeFilter], $courseCodes));
                        $mySlots = $stmtSlots->fetchAll(PDO::FETCH_ASSOC);

                        if ($mySlots) {
                            if ($isSemester) {
                                $timeSlots = [];
                                $grid = [];
                                foreach ($mySlots as $slot) {
                                    $tKey = date('H:i', strtotime($slot['start_time'])) . '–' . date('H:i', strtotime($slot['end_time']));
                                    $day  = $slot['day_of_week'] ?: 'TBA';
                                    if (!in_array($tKey, $timeSlots)) $timeSlots[] = $tKey;
                                    if (!isset($grid[$day])) $grid[$day] = [];
                                    if (!isset($grid[$day][$tKey])) $grid[$day][$tKey] = [];
                                    $grid[$day][$tKey][] = [
                                        'code'  => $slot['course_id'],
                                        'name'  => $slot['course_name'] ?: '',
                                        'venue' => $slot['venue'] ?: ''
                                    ];
                                }
                                if (!in_array('12:00–13:00', $timeSlots)) $timeSlots[] = '12:00–13:00';
                                usort($timeSlots, function($a, $b) {
                                    return strcmp(explode('–', $a)[0], explode('–', $b)[0]);
                                });
                                $dayOrder = ['Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday','TBA'];
                                uksort($grid, fn($a,$b) => array_search($a,$dayOrder) - array_search($b,$dayOrder));
                                $nowDay = date('l');
                                $nowTime = date('H:i:s');
                                echo '<div style="overflow-x:auto; -webkit-overflow-scrolling:touch;">';
                                echo '<table style="border-collapse:collapse; width:100%; min-width:500px; font-size:0.92rem;">';
                                echo '<thead><tr>';
                                echo '<th style="padding:10px 16px; font-weight:700; font-size:0.82rem; text-transform:uppercase; color:#1e293b; background:#f8fafc; border:1px solid #e2e8f0; white-space:nowrap;">DAY / TIME</th>';
                                foreach ($timeSlots as $tKey) {
                                    echo '<th style="padding:10px 16px; font-weight:700; font-size:0.82rem; text-transform:uppercase; color:#1e293b; background:#f8fafc; border:1px solid #e2e8f0; white-space:nowrap;">' . htmlspecialchars($tKey) . '</th>';
                                }
                                echo '</tr></thead><tbody>';
                                foreach ($grid as $day => $slots) {
                                    $isToday = ($day === $nowDay);
                                    echo '<tr>';
                                    echo '<td style="padding:10px 16px; font-weight:700; font-size:0.9rem; text-transform:uppercase; background:#eff6ff; border:1px solid #bfdbfe; white-space:nowrap; color:#1d4ed8;' . ($isToday ? ' background:#dbeafe;' : '') . '">' . htmlspecialchars(strtoupper($day)) . ($isToday ? ' <span style="font-size:0.65rem;background:#1d4ed8;color:#fff;padding:2px 6px;border-radius:99px;margin-left:4px;">TODAY</span>' : '') . '</td>';
                                    foreach ($timeSlots as $tKey) {
                                        if ($tKey === '12:00–13:00') {
                                            echo '<td style="padding:10px 14px; border:1px solid #e2e8f0; background:#fff7ed; text-align:center; color:#9a3412; font-weight:700; font-size:0.75rem;">LUNCH BREAK</td>';
                                        } elseif (!empty($slots[$tKey])) {
                                            $cellHtml = '';
                                            foreach ($slots[$tKey] as $entry) {
                                                $cellHtml .= '<div style="font-weight:700;color:#1e293b;">' . htmlspecialchars($entry['code']) . '</div>';
                                                if ($entry['name']) $cellHtml .= '<div style="font-size:0.8rem;color:#64748b;">' . htmlspecialchars($entry['name']) . '</div>';
                                                if ($entry['venue']) $cellHtml .= '<div style="font-size:0.78rem;color:#94a3b8;">📍 ' . htmlspecialchars($entry['venue']) . '</div>';
                                            }
                                            echo '<td style="padding:10px 14px; border:1px solid #e2e8f0; vertical-align:top; min-width:100px; background:#fff;">' . $cellHtml . '</td>';
                                        } else {
                                            echo '<td style="padding:10px 14px; border:1px solid #e2e8f0; background:#f8fafc;"></td>';
                                        }
                                    }
                                    echo '</tr>';
                                }
                                echo '</tbody></table></div>';
                            } else {
                                echo '<div style="overflow-x:auto;-webkit-overflow-scrolling:touch;">';
                                echo '<table style="width:100%;border-collapse:collapse;min-width:500px;">';
                                echo '<thead style="background:#fff7ed;"><tr>';
                                foreach (['Course','Exam Date','Time','Venue'] as $h) {
                                    echo '<th style="padding:12px 18px;color:#92400e;font-weight:700;font-size:0.82rem;text-transform:uppercase;border-bottom:2px solid #fed7aa;">' . $h . '</th>';
                                }
                                echo '</tr></thead><tbody>';
                                foreach ($mySlots as $slot) {
                                    $timeStr = date('H:i', strtotime($slot['start_time'])) . ' – ' . date('H:i', strtotime($slot['end_time']));
                                    $dateStr = $slot['exam_date'] ? date('D, M j, Y', strtotime($slot['exam_date'])) : 'TBA';
                                    echo '<tr style="border-bottom:1px solid #fef3c7;">';
                                    echo '<td style="padding:14px 18px;"><strong>' . htmlspecialchars($slot['course_id']) . '</strong>';
                                    if ($slot['course_name']) echo '<br><small style="color:#64748b;">' . htmlspecialchars($slot['course_name']) . '</small>';
                                    echo '</td>';
                                    echo '<td style="padding:14px 18px;color:#475569;">' . $dateStr . '</td>';
                                    echo '<td style="padding:14px 18px;color:#475569;">' . $timeStr . '</td>';
                                    echo '<td style="padding:14px 18px;color:#475569;">' . htmlspecialchars($slot['venue'] ?: 'TBA') . '</td>';
                                    echo '</tr>';
                                }
                                echo '</tbody></table></div>';
                            }
                        } else {
                            echo '<div style="background: #f8fafc; border: 1px dashed #cbd5e1; border-radius: 12px; padding: 40px; text-align: center; color: #64748b;">';
                            echo '<i class="fas fa-calendar-alt" style="font-size: 2rem; margin-bottom: 15px; display: block; opacity: 0.5;"></i>';
                            echo 'No ' . $ttLabel . ' schedule slots found for your courses.</div>';
                        }
                    } else {
                        if ($isSemester) {
                            echo '<p style="color:#64748b; padding:10px;"><i class="fas fa-info-circle"></i> No enrolled courses found in the current semester.</p>';
                        } else {
                            echo '<p style="color:#16a34a; font-weight:600; padding:10px;"><i class="fas fa-check-circle"></i> You have no failed courses requiring a re-sit.</p>';
                        }
                    }
                } catch (Exception $e) {
                    echo '<p style="color:#dc2626;">Error loading schedule: ' . htmlspecialchars($e->getMessage()) . '</p>';
                }
                ?>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <?php if ($section === 'announcements'): ?>


        <div class="dashboard-content active">
            <div class="section-header">
                <h3 class="section-title">
                    <i class="fas fa-bullhorn"></i>
                    University Announcements
                </h3>
            </div>

            <div class="announcements-list">
                <?php
                try {
                    // Filter announcements: Global OR targeted at student's enrolled courses
                    $stmt = $pdo->prepare("
                        SELECT a.*, u.first_name, u.last_name, 
                               GROUP_CONCAT(c.course_name SEPARATOR ' | ') as course_targets
                        FROM announcements a
                        LEFT JOIN users u ON a.author_id = u.user_id
                        LEFT JOIN announcement_courses ac ON a.announcement_id = ac.announcement_id
                        LEFT JOIN courses c ON ac.course_id = c.course_id
                        WHERE (a.is_published = 1 OR a.is_published IS NULL)
                        AND (a.expires_at > NOW() OR a.expires_at IS NULL)
                        AND (
                            ac.course_id IS NULL 
                            OR ac.course_id IN (
                                SELECT cs.course_id FROM enrollments e 
                                JOIN class_sections cs ON e.section_id = cs.section_id 
                                WHERE e.student_id = ?
                            )
                        )
                        GROUP BY a.announcement_id
                        ORDER BY a.created_at DESC
                    ");
                    $stmt->execute([$studentId]);
                    $allAnnouncements = $stmt->fetchAll(PDO::FETCH_ASSOC);

                    // Mark visible announcements as read
                    if (!empty($allAnnouncements)) {
                        $pdo->beginTransaction();
                        try {
                            $stmtRead = $pdo->prepare("INSERT IGNORE INTO announcement_reads (announcement_id, user_id) VALUES (?, ?)");
                            foreach ($allAnnouncements as $ann) {
                                $stmtRead->execute([$ann['announcement_id'], $userId]);
                            }
                            $pdo->commit();
                        } catch (Exception $e) {
                            $pdo->rollBack();
                        }
                    }

                    if (!empty($allAnnouncements)) {
                        foreach ($allAnnouncements as $ann) {
                            $date = date('M d, Y', strtotime($ann['created_at']));
                            $author = htmlspecialchars(($ann['first_name'] ?? 'System') . ' ' . ($ann['last_name'] ?? ''));
                            $course_targets = $ann['course_targets'] ?? null;
                            $targets = $course_targets ? '<span style="color: #1d4ed8; font-weight: 500;">Target: ' . htmlspecialchars($course_targets) . '</span>' : '<span style="color: #718096;">Global Announcement</span>';
                            
                            echo '<div class="info-card" style="margin-bottom: 25px; border-left: 5px solid #1d4ed8; padding: 20px;">';
                            echo '<div class="card-title" style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px;">';
                            echo '<span style="font-size: 1.2em; font-weight: 700;">' . htmlspecialchars($ann['title']) . '</span>';
                            echo '<span style="font-size: 0.8em; background: #edf2f7; padding: 4px 10px; border-radius: 15px; color: #4a5568;">' . $date . '</span>';
                            echo '</div>';
                            
                            echo '<div style="margin-bottom: 15px; font-size: 0.85em; display: flex; gap: 10px; align-items: center;">';
                            echo '<span style="background: #dbeafe; color: #1e293b; padding: 2px 8px; border-radius: 4px; font-weight: 600;">' . $author . '</span>';
                            echo '<span style="color: #718096;">•</span>';
                            echo $targets;
                            echo '</div>';

                            echo '<div class="card-content" style="color: #2d3748; line-height: 1.7; font-size: 1em;">';
                            echo nl2br(htmlspecialchars($ann['content']));
                            echo '</div>';
                            echo '</div>';
                        }
                    } else {
                        echo '<div class="info-card"><div class="card-content">No announcements found.</div></div>';
                    }
                } catch (PDOException $e) {
                    echo '<div class="alert alert-danger">Database Error: ' . htmlspecialchars($e->getMessage()) . '</div>';
                } catch (Exception $e) {
                    echo '<div class="alert alert-danger">Error: ' . htmlspecialchars($e->getMessage()) . '</div>';
                }
                ?>
            </div>
        </div>

    <?php endif; ?>


    <?php if ($section === 'profile'): ?>

        <div class="dashboard-content active">
            <div class="section-header">
                <h3 class="section-title">
                    <i class="fas fa-user-circle"></i>
                    My Profile Details
                </h3>
            </div>

            <?php
            // Handle Profile Update in Dashboard
            if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_profile_inline'])) {
                try {
                    $stmt = $pdo->prepare("UPDATE users SET first_name = ?, last_name = ?, date_of_birth = ?, phone_number = ?, gender = ? WHERE user_id = ?");
                    $stmt->execute([trim($_POST['first_name']), trim($_POST['last_name']), $_POST['dob'], $_POST['phone'], $_POST['gender'], $userId]);
                    echo '<div class="alert success" style="display:block">Profile updated successfully!</div>';
                } catch (PDOException $e) {
                    echo '<div class="alert error" style="display:block">Error updating profile.</div>';
                }
            }
            ?>

            <div class="profile-section">
                <?php
                try {
                    $stmt = $pdo->prepare("
                        SELECT u.*, s.student_number, s.enrollment_date, s.current_year, p.program_name
                        FROM users u
                        JOIN students s ON u.user_id = s.student_id
                        LEFT JOIN programs p ON s.program_id = p.program_id
                        WHERE u.user_id = ?
                    ");
                    $stmt->execute([$userId]);
                    $profile = $stmt->fetch(PDO::FETCH_ASSOC);

                    if ($profile) {
                        $isEditing = isset($_GET['edit']) && $_GET['edit'] == 1;
                        if (!$isEditing):
                        ?>
                        <div class="profile-grid">
                            <?php
                            $fields = [
                                ['label' => 'Full Name', 'value' => $profile['first_name'] . ' ' . $profile['last_name'], 'icon' => 'fa-user'],
                                ['label' => 'Student Number', 'value' => $profile['student_number'], 'icon' => 'fa-id-card'],
                                ['label' => 'Email Address', 'value' => $profile['email'], 'icon' => 'fa-envelope'],
                                ['label' => 'Academic Program', 'value' => $profile['program_name'] ?? 'Not Assigned', 'icon' => 'fa-graduation-cap'],
                                ['label' => 'Current Faculty', 'value' => $stats['faculty'], 'icon' => 'fa-university'],
                                ['label' => $isCompleted ? 'Academic Status' : 'Current Year', 'value' => $isCompleted ? 'Programme Complete' : 'Level ' . ($profile['current_year']), 'icon' => 'fa-calendar-alt'],
                                ['label' => 'Current Semester', 'value' => ($stats['semester'] == '1' ? 'First' : 'Second') . ' Semester', 'icon' => 'fa-clock'],
                                ['label' => 'Current GPA', 'value' => ($stats['gpa'] > 0 ? number_format($stats['gpa'], 2) : 'No grades yet'), 'icon' => 'fa-chart-line'],
                                ['label' => 'Enrolled Courses', 'value' => $stats['courses'] . ' Courses', 'icon' => 'fa-book'],
                                ['label' => 'Phone Number', 'value' => $profile['phone_number'] ?? 'Not provided', 'icon' => 'fa-phone'],
                                ['label' => 'Date of Birth', 'value' => $profile['date_of_birth'] ?? 'Not provided', 'icon' => 'fa-birthday-cake'],
                                ['label' => 'Gender', 'value' => ucfirst($profile['gender'] ?? 'Not provided'), 'icon' => 'fa-venus-mars']
                            ];

                            foreach ($fields as $field) {
                                echo '<div class="profile-card">';
                                echo '<div class="profile-label"><i class="fas ' . $field['icon'] . '"></i></div>';
                                echo '<div class="profile-value">' . htmlspecialchars($field['value']) . '</div>';
                                echo '</div>';
                            }
                            ?>
                        </div>
                        <div style="margin-top: 30px;">
                            <a href="dashboard.php?section=profile&edit=1" class="btn">
                                <i class="fas fa-user-edit"></i> Edit Profile Information
                            </a>
                        </div>
                        <?php else: ?>
                        <div class="info-card" style="max-width: 600px;">
                            <form method="POST">
                                <div class="form-group" style="margin-bottom: 15px;">
                                    <label>First Name</label>
                                    <input type="text" name="first_name" value="<?php echo htmlspecialchars($profile['first_name']); ?>" class="form-control" required>
                                </div>
                                <div class="form-group" style="margin-bottom: 15px;">
                                    <label>Last Name</label>
                                    <input type="text" name="last_name" value="<?php echo htmlspecialchars($profile['last_name']); ?>" class="form-control" required>
                                </div>
                                <div class="form-group" style="margin-bottom: 15px;">
                                    <label>Date of Birth</label>
                                    <input type="date" name="dob" value="<?php echo htmlspecialchars($profile['date_of_birth']); ?>" class="form-control" required>
                                </div>
                                <div class="form-group" style="margin-bottom: 15px;">
                                    <label>Phone Number</label>
                                    <input type="text" name="phone" value="<?php echo htmlspecialchars($profile['phone_number']); ?>" class="form-control" required>
                                </div>
                                <div class="form-group" style="margin-bottom: 20px;">
                                    <label>Gender</label>
                                    <select name="gender" class="form-control" required>
                                        <option value="male" <?php echo $profile['gender'] == 'male' ? 'selected' : ''; ?>>Male</option>
                                        <option value="female" <?php echo $profile['gender'] == 'female' ? 'selected' : ''; ?>>Female</option>
                                        <option value="other" <?php echo $profile['gender'] == 'other' ? 'selected' : ''; ?>>Other</option>
                                    </select>
                                </div>
                                <div style="display: flex; gap: 10px;">
                                    <button type="submit" name="update_profile_inline" class="btn">Save Changes</button>
                                    <a href="dashboard.php?section=profile" class="btn btn-secondary">Cancel</a>
                                </div>
                            </form>
                        </div>
                        <?php endif;
                    }
                } catch (PDOException $e) {
                    echo '<div class="alert alert-error">Error loading profile information.</div>';
                }
                ?>
            </div>
        </div>

        <?php if (!isset($_GET['edit'])): ?>
        <div style="margin-top: 20px;">
            <div class="info-card" style="max-width: 600px;">
                <div class="card-title"><i class="fas fa-key"></i> Change Password</div>
                <div class="card-content">
                    <?php if (!empty($success_msg)): ?>
                        <div class="alert success" style="display: block;"><?php echo $success_msg; ?></div>
                    <?php endif; ?>
                    <?php if (!empty($error_msg)): ?>
                        <div class="alert error" style="display: block;"><?php echo $error_msg; ?></div>
                    <?php endif; ?>
                    <form method="POST">
                        <div class="form-group" style="margin-bottom: 15px;">
                            <label>Current Password</label>
                            <input type="password" name="current_password" class="form-control" required>
                        </div>
                        <div class="form-group" style="margin-bottom: 15px;">
                            <label>New Password</label>
                            <input type="password" name="new_password" class="form-control" required>
                        </div>
                        <div class="form-group" style="margin-bottom: 15px;">
                            <label>Confirm New Password</label>
                            <input type="password" name="confirm_password" class="form-control" required>
                        </div>
                        <button type="submit" name="change_password" class="btn"><i class="fas fa-save"></i> Update Password</button>
                    </form>
                </div>
            </div>
        </div>
        <?php endif; ?>
    <?php endif; ?>

    <?php if ($section === 'messaging'): ?>
    <?php include 'messaging.php'; ?>
    <?php endif; ?>

    <?php if ($section === 'enrollment'): ?>
        <?php if ($isCompleted): ?>
        <div class="dashboard-content active">
            <div class="alert success" style="display:flex; align-items:center; gap:14px; padding:18px 22px;">
                <i class="fas fa-graduation-cap" style="font-size:1.6rem;"></i>
                <div>
                    <strong style="font-size:1.05rem;">Programme Complete!</strong>
                    <div style="font-size:0.85rem; opacity:0.9;">Course enrollment is closed for completed students. You can view all your past results under My Results.</div>
                </div>
            </div>
            <a href="dashboard.php?section=results" class="btn btn-primary" style="margin-top:15px;"><i class="fas fa-poll"></i> View My Results</a>
        </div>
        <?php else: ?>
        <?php include 'enrollment.php'; ?>
        <?php endif; ?>
    <?php endif; ?>

</div>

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
                    <label>
                        <span class="birthday-toggle-switch">
                            <input type="checkbox" id="birthdayAnonToggle">
                            <span class="birthday-toggle-slider"></span>
                        </span>
                        Send anonymously
                    </label>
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
                <button class="birthday-btn-wish birthday-btn-send" id="birthdaySendBtn" onclick="sendBirthdayWish()">
                    <i class="fas fa-paper-plane"></i> Send Wishes
                </button>
                <button class="birthday-btn-wish birthday-btn-whatsapp" onclick="var bp=birthdayState.birthdays[birthdayState.currentIndex]; if(bp) openShareCard(bp.user_id, bp.first_name);">
                    <i class="fab fa-whatsapp"></i>
                </button>
            </div>
            <button class="birthday-btn-skip" id="birthdaySkipBtn" onclick="nextBirthday()">Close</button>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- Birthday JS -->
<script src="../assets/js/birthday.js"></script>
<script>
var birthdayAlreadySent = <?php echo json_encode($hasAlreadyWishedMap); ?>;
initBirthday(
    <?php echo json_encode($todaysBirthdays); ?>,
    <?php echo $myBirthday ? 'true' : 'false'; ?>,
    <?php echo json_encode($myBirthdayWishes); ?>
);
</script>
<script src="../assets/js/android-app-handoff.js"></script>
<?php include '../templates/footer.php'; ?>
