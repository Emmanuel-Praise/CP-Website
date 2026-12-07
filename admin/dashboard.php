<?php
require_once '../includes/db.php';
require_once '../includes/auth.php';
require_once '../includes/attendance_report.php';
require_once '../includes/smtp_mailer.php';

// Require admin role
requireRole('admin');

$user = currentUser();
$adminId = $user['id']; // Set here so it's always available regardless of DB errors
$section = $_GET['section'] ?? 'dashboard.php';
$title = 'Admin Dashboard - University Management System';
$css_file = 'admin-dashboard.css';
$schools_css = '../assets/css/admin-schools.css';

// Handle App Actions
if (isset($_GET['approve_app'])) {
    $id = $_GET['approve_app'];
    try {
        $pdo->prepare("UPDATE apps SET approval_status = 'approved' WHERE app_id = ?")->execute([$id]);
        header("Location: dashboard.php?section=apps&app_approved=1");
        exit();
    } catch (PDOException $e) {
        $msg = '<div class="alert error" style="display:block">Error approving app: ' . $e->getMessage() . '</div>';
    }
}
if (isset($_POST['reject_app'])) {
    $id = $_POST['app_id'];
    $remarks = trim($_POST['admin_remarks']);
    try {
        $pdo->prepare("UPDATE apps SET approval_status = 'rejected', admin_remarks = ? WHERE app_id = ?")->execute([$remarks, $id]);
        header("Location: dashboard.php?section=apps&app_rejected=1");
        exit();
    } catch (PDOException $e) {
        $msg = '<div class="alert error" style="display:block">Error rejecting app: ' . $e->getMessage() . '</div>';
    }
}
if (isset($_GET['app_approved'])) $msg = '<div class="alert success" style="display:block">Application approved successfully!</div>';
if (isset($_GET['app_rejected'])) $msg = '<div class="alert success" style="display:block">Application rejected.</div>';

// Load global academic settings
$globalSem  = 'First';
$globalYear = '2025/2026';
try {
    $sysRows = $pdo->query("SELECT setting_key, setting_value FROM system_settings")->fetchAll(PDO::FETCH_KEY_PAIR);
    $globalSem  = $sysRows['current_semester'] ?? 'First';
    $globalYear = $sysRows['academic_year']    ?? '2025/2026';
    // Normalize global sem for consistency
    $globalSemNormalized = (strpos(strtolower($globalSem), 'second') !== false || $globalSem == '2') ? '2' : '1';
} catch (Exception $e) { /* ignore */ }

// Initialize Filter variables
$filterYear = $_GET['year'] ?? $globalYear;
$filterSem  = $_GET['sem']  ?? $globalSem;
// Normalize semester to integer string '1' or '2'
$filterSem  = (strpos(strtolower($filterSem), 'second') !== false || $filterSem == '2') ? '2' : '1';
$filterSemInt = (int)$filterSem;

// Fetch unique years for filters
$years = $pdo->query("SELECT DISTINCT academic_year FROM class_sections ORDER BY academic_year DESC")->fetchAll(PDO::FETCH_COLUMN);
if (!empty($globalYear) && !in_array($globalYear, $years)) {
    array_unshift($years, $globalYear);
}

// Fetch stats for dashboard
$stats = [
    'students' => 0,
    'staff' => 0,
    'courses' => 0,
    'results' => 0
];

try {
    // Current Year Stats
    $stats['students'] = $pdo->query("SELECT COUNT(*) FROM students")->fetchColumn();
    $stats['staff'] = $pdo->query("SELECT COUNT(*) FROM staff")->fetchColumn();
    
    // Session-dependent Stats
    $stmtC = $pdo->prepare("SELECT COUNT(DISTINCT course_id) FROM class_sections WHERE academic_year = ? AND semester = ?");
    $stmtC->execute([$filterYear, $filterSem]);
    $stats['courses'] = $stmtC->fetchColumn();

    $stmtR = $pdo->prepare("SELECT COUNT(*) FROM enrollments e JOIN class_sections cs ON e.section_id = cs.section_id WHERE cs.academic_year = ? AND cs.semester = ?");
    $stmtR->execute([$filterYear, $filterSem]);
    $stats['results'] = $stmtR->fetchColumn();
    
    // Fetch Departments and Programs for modals
    $all_departments = $pdo->query("SELECT * FROM departments WHERE is_active = 1 ORDER BY department_name")->fetchAll();
    $all_programs = $pdo->query("SELECT * FROM programs WHERE is_active = 1 ORDER BY program_name")->fetchAll();
    $all_faculties = $pdo->query("SELECT * FROM faculties ORDER BY faculty_name")->fetchAll();
} catch (PDOException $e) {
    // Fail silently for stats
}

// Handle Student Actions
$msg = '';
if (!empty($_SESSION['admin_flash'])) {
    $msg = $_SESSION['admin_flash'];
    unset($_SESSION['admin_flash']);
}

// 1. Add Student
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_student'])) {
    $first_name = $_POST['first_name'] ?? '';
    $last_name = $_POST['last_name'] ?? '';
    $email = $_POST['email'] ?? '';
    $matricule = $_POST['matricule'] ?? '';
    $program_id = $_POST['program_id'] ?? null;
    $level = $_POST['level'] ?? 1;
    
    try {
        $user_id = bin2hex(random_bytes(16));
        $username = strtolower(str_replace(' ', '.', $first_name . '.' . $last_name)) . rand(100, 999);
        
        $stmt = $pdo->prepare("INSERT INTO users (user_id, username, email, password_hash, role, first_name, last_name, is_active) VALUES (?, ?, ?, ?, 'student', ?, ?, 0)");
        $stmt->execute([$user_id, $username, $email, 'PENDING_REGISTRATION', $first_name, $last_name]);
        
        $stmt = $pdo->prepare("INSERT INTO students (student_id, student_number, program_id, current_year, enrollment_date) VALUES (?, ?, ?, ?, CURRENT_DATE)");
        $stmt->execute([$user_id, $matricule, $program_id, $level]);
        
        $msg = '<div class="alert success" style="display:block">Student added successfully!</div>';
    } catch (PDOException $e) {
        $msg = '<div class="alert error" style="display:block">Error: ' . $e->getMessage() . '</div>';
    }
}

// 2. Edit Student
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['edit_student'])) {
    $user_id = $_POST['user_id'] ?? '';
    $first_name = $_POST['first_name'] ?? '';
    $last_name = $_POST['last_name'] ?? '';
    $email = $_POST['email'] ?? '';
    $matricule = $_POST['matricule'] ?? '';
    $program_id = $_POST['program_id'] ?? null;
    $level = $_POST['level'] ?? 1;

    try {
        $pdo->prepare("UPDATE users SET first_name = ?, last_name = ?, email = ? WHERE user_id = ?")
            ->execute([$first_name, $last_name, $email, $user_id]);
        
        $pdo->prepare("UPDATE students SET student_number = ?, program_id = ?, current_year = ? WHERE student_id = ?")
            ->execute([$matricule, $program_id, $level, $user_id]);

        $msg = '<div class="alert success" style="display:block">Student updated successfully!</div>';
    } catch (PDOException $e) {
        $msg = '<div class="alert error" style="display:block">Error: ' . $e->getMessage() . '</div>';
    }
}

// 2.1 Reset Student Password (forces re-registration)
if (isset($_GET['reset_password_student'])) {
    $id = $_GET['reset_password_student'];
    try {
        $pdo->prepare("UPDATE users SET password_hash = 'PENDING_REGISTRATION', is_active = 0 WHERE user_id = ? AND role = 'student'")->execute([$id]);
        header("Location: dashboard.php?section=students&reset_success=1");
        exit();
    } catch (PDOException $e) {
        $msg = '<div class="alert error" style="display:block">Error resetting password: ' . $e->getMessage() . '</div>';
    }
}
if (isset($_GET['reset_success'])) $msg = '<div class="alert success" style="display:block">Student reset! They must register again.</div>';

// 3. Delete a student
if (isset($_GET['delete_student']) || isset($_POST['delete_student'])) {
    $user_id = $_GET['delete_student'] ?? $_POST['user_id'];
    try {
        $pdo->beginTransaction();
        
        // Delete student's read history for announcements
        $pdo->prepare("DELETE FROM announcement_reads WHERE user_id = ?")->execute([$user_id]);
        
        // Delete attendance related to this student's enrollments
        $pdo->prepare("DELETE a FROM attendance a JOIN enrollments e ON a.enrollment_id = e.enrollment_id WHERE e.student_id = ?")->execute([$user_id]);
        
        // Delete student (cascades to enrollments)
        $pdo->prepare("DELETE FROM students WHERE student_id = ?")->execute([$user_id]);
        
        // Delete user
        $pdo->prepare("DELETE FROM users WHERE user_id = ? AND role = 'student'")->execute([$user_id]);
        
        $pdo->commit();
        $msg = '<div class="alert success" style="display:block">Student deleted successfully.</div>';
    } catch(PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $msg = '<div class="alert error" style="display:block">Error: ' . $e->getMessage() . '</div>';
    }
}


// Bulk Delete Students
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['bulk_delete_students'])) {
    $student_ids = $_POST['student_ids'] ?? [];
    if (!empty($student_ids)) {
        try {
            $pdo->beginTransaction();
            foreach ($student_ids as $id) {
                // Delete read history
                $pdo->prepare("DELETE FROM announcement_reads WHERE user_id = ?")->execute([$id]);
                // Delete attendance
                $pdo->prepare("DELETE a FROM attendance a JOIN enrollments e ON a.enrollment_id = e.enrollment_id WHERE e.student_id = ?")->execute([$id]);
                // Delete user (cascades to students and enrollments)
                $pdo->prepare("DELETE FROM users WHERE user_id = ? AND role = 'student'")->execute([$id]);
            }
            $pdo->commit();
            header("Location: dashboard.php?section=students&bulk_deleted=1");
            exit();
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $msg = '<div class="alert error" style="display:block">Error during bulk delete: ' . $e->getMessage() . '</div>';
        }
    }
}
if (isset($_GET['bulk_deleted'])) $msg = '<div class="alert success" style="display:block">Selected students deleted successfully.</div>';

// Bulk Delete Results
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['bulk_delete_results'])) {
    $result_ids = $_POST['result_ids'] ?? [];
    if (!empty($result_ids)) {
        try {
            $pdo->beginTransaction();
            $placeholders = implode(',', array_fill(0, count($result_ids), '?'));
            $sql = "DELETE FROM enrollments WHERE enrollment_id IN ($placeholders)";
            $stmt = $pdo->prepare($sql);
            $stmt->execute($result_ids);
            $pdo->commit();
            header("Location: dashboard.php?section=results&bulk_deleted_results=1");
            exit();
        } catch (PDOException $e) {
            $pdo->rollBack();
            $msg = '<div class="alert error" style="display:block">Error deleting results: ' . $e->getMessage() . '</div>';
        }
    }
}
if (isset($_GET['bulk_deleted_results'])) $msg = '<div class="alert success" style="display:block">Selected results deleted successfully.</div>';

// 4. Export CSV
if (isset($_GET['export']) && $_GET['export'] === 'students') {
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="students_list.csv"');
    
    $output = fopen('php://output', 'w');
    fputcsv($output, ['Name', 'Email', 'Matricule', 'Level', 'Status']);
    
    $stmt = $pdo->query("SELECT u.first_name, u.last_name, u.email, s.student_number, s.current_year, u.is_active FROM users u JOIN students s ON u.user_id = s.student_id WHERE u.role = 'student'");
    while ($row = $stmt->fetch()) {
        fputcsv($output, [
            $row['first_name'] . ' ' . $row['last_name'],
            $row['email'],
            $row['student_number'],
            $row['current_year'],
            $row['is_active'] ? 'Active' : 'Inactive'
        ]);
    }
    fclose($output);
    exit();
}

// 5. Staff Actions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_staff'])) {
    $first_name = trim($_POST['first_name']);
    $last_name = trim($_POST['last_name']);
    $email = trim($_POST['email']);
    $staff_id_num = trim($_POST['staff_id_num']);
    $position = trim($_POST['position']);
    $ea_faculty_id = $_POST['ea_faculty_id'] ?? null;
    if (empty($ea_faculty_id)) $ea_faculty_id = null;
    $dob = trim($_POST['dob'] ?? '');
    if ($dob === '') $dob = null;
    
    try {
        // Enforce uniqueness for Dean per faculty, HOD globally (until department_id is implemented)
        if ($position === 'Dean') {
            if (empty($ea_faculty_id)) {
                throw new Exception("A Dean must be assigned to a specific Faculty.");
            }
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE role = 'dean' AND faculty_id = ? AND is_active = 1");
            $stmt->execute([$ea_faculty_id]);
            if ($stmt->fetchColumn() > 0) {
                $fname = $pdo->query("SELECT faculty_name FROM faculties WHERE faculty_id = ".$pdo->quote($ea_faculty_id))->fetchColumn();
                throw new Exception("There is already an active Dean for " . ($fname ?: 'this Faculty') . ".");
            }
        } elseif ($position === 'HOD') {
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM staff WHERE position = ?");
            $stmt->execute([$position]);
            if ($stmt->fetchColumn() > 0) {
                throw new Exception("There is already a staff member with the position: " . $position);
            }
        }

        $user_id = bin2hex(random_bytes(16));
        $username = strtolower($first_name . '.' . $last_name) . rand(10, 99);
        $hash = password_hash('password', PASSWORD_DEFAULT); // Default password
        
        $assigned_role = 'staff';
        if ($position === 'E.A') $assigned_role = 'ea';
        if ($position === 'Dean') $assigned_role = 'dean';
        
        $pdo->prepare("INSERT INTO users (user_id, username, email, password_hash, role, first_name, last_name, is_active, needs_password_reset, faculty_id, date_of_birth) VALUES (?, ?, ?, ?, ?, ?, ?, 1, 1, ?, ?)")
            ->execute([$user_id, $username, $email, $hash, $assigned_role, $first_name, $last_name, $ea_faculty_id, $dob]);
            
        // Automatic generation of unique random 5-char staff ID starting with ST
        do {
            $staff_id_num = "ST" . str_pad(random_int(0, 999), 3, "0", STR_PAD_LEFT);
            $stmtCheck = $pdo->prepare("SELECT COUNT(*) FROM staff WHERE staff_number = ?");
            $stmtCheck->execute([$staff_id_num]);
        } while ($stmtCheck->fetchColumn() > 0);
        
        $pdo->prepare("INSERT INTO staff (staff_id, staff_number, position, employment_status, hire_date) VALUES (?, ?, ?, 'full_time', CURRENT_DATE)")
            ->execute([$user_id, $staff_id_num, $position]);
            
        $msg = '<div class="alert success" style="display:block">Staff member added! They will be prompted to set their password on first login.</div>';
    } catch (Exception $e) {
        $msg = '<div class="alert error" style="display:block">Error: ' . $e->getMessage() . '</div>';
    }
}

// 5.0 Edit Staff
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['edit_staff'])) {
    $uid = $_POST['user_id'];
    $first_name = trim($_POST['first_name']);
    $last_name = trim($_POST['last_name']);
    $email = trim($_POST['email']);
    $staff_id_num = trim($_POST['staff_id_num']);
    $position = trim($_POST['position']);
    $ea_faculty_id = $_POST['ea_faculty_id'] ?? null;
    if (empty($ea_faculty_id)) $ea_faculty_id = null;
    $is_active = isset($_POST['is_active']) ? 1 : 0;
    $dob = trim($_POST['dob'] ?? '');
    if ($dob === '') $dob = null;

    try {
        $pdo->beginTransaction();
        
        // Uniqueness check for Dean update
        if ($position === 'Dean' && $is_active) {
            if (empty($ea_faculty_id)) {
                throw new Exception("A Dean must be assigned to a specific Faculty.");
            }
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE role = 'dean' AND faculty_id = ? AND is_active = 1 AND user_id != ?");
            $stmt->execute([$ea_faculty_id, $uid]);
            if ($stmt->fetchColumn() > 0) {
                $fname = $pdo->query("SELECT faculty_name FROM faculties WHERE faculty_id = ".$pdo->quote($ea_faculty_id))->fetchColumn();
                throw new Exception("There is already an active Dean for " . ($fname ?: 'this Faculty') . ".");
            }
        } elseif ($position === 'HOD') {
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM staff WHERE position = ? AND staff_id != ?");
            $stmt->execute([$position, $uid]);
            if ($stmt->fetchColumn() > 0) {
                throw new Exception("There is already a staff member with the position: " . $position);
            }
        }
        
        $assigned_role = 'staff';
        if ($position === 'E.A') $assigned_role = 'ea';
        if ($position === 'Dean') $assigned_role = 'dean';
        
        $pdo->prepare("UPDATE users SET first_name = ?, last_name = ?, email = ?, role = ?, faculty_id = ?, is_active = ?, date_of_birth = ? WHERE user_id = ?")
            ->execute([$first_name, $last_name, $email, $assigned_role, $ea_faculty_id, $is_active, $dob, $uid]);
            
        $pdo->prepare("UPDATE staff SET staff_number = ?, position = ? WHERE staff_id = ?")
            ->execute([$staff_id_num, $position, $uid]);
            
        $pdo->commit();
        $msg = '<div class="alert success" style="display:block">Staff member details updated successfully.</div>';
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $msg = '<div class="alert error" style="display:block">Error: ' . $e->getMessage() . '</div>';
    }
}

// 5.1 Reset Staff Password
if (isset($_GET['reset_password_staff'])) {
    $id = $_GET['reset_password_staff'];
    try {
        $hash = password_hash('password', PASSWORD_DEFAULT);
        $pdo->prepare("UPDATE users SET password_hash = ?, needs_password_reset = 1 WHERE user_id = ? AND role IN ('staff','professor','department_head','dean','ea')")->execute([$hash, $id]);
        header("Location: dashboard.php?section=staff&reset_staff_success=1");
        exit();
    } catch (PDOException $e) {
        $msg = '<div class="alert error" style="display:block">Error resetting password: ' . $e->getMessage() . '</div>';
    }
}
if (isset($_GET['reset_staff_success'])) $msg = '<div class="alert success" style="display:block">Staff password reset to "password".</div>';

// 6. Course Actions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_course'])) {
    $code = trim($_POST['course_code']);
    $name = trim($_POST['course_name']);
    $credits = (int)$_POST['credits'];
    $course_level = (int)$_POST['course_level'];
    $faculty_id = $_POST['faculty_id'] ?? null;
    $program_ids = $_POST['program_ids'] ?? [];
    
    try {
        $pdo->beginTransaction();
        $year = $_POST['academic_year'] ?? $globalYear;
        $semesterStr = $_POST['semester'] ?? $globalSem;
        $semesterInt = ($semesterStr === 'Second') ? 2 : 1;
        
        $faculty_id = isset($_POST['faculty_id']) ? trim($_POST['faculty_id']) : '';
        if ($faculty_id === '') $faculty_id = null;
        
        $course_id = bin2hex(random_bytes(16));
        
        $pdo->prepare("INSERT INTO courses (course_id, course_code, course_name, credits, course_level, faculty_id, academic_year, semester, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'active')")
            ->execute([$course_id, $code, $name, $credits, $course_level, $faculty_id, $year, $semesterInt]);
            
        // Assign to programs
        if (!empty($program_ids)) {
            $stmt = $pdo->prepare("INSERT INTO course_programs (course_id, program_id) VALUES (?, ?)");
            foreach ($program_ids as $pid) {
                $stmt->execute([$course_id, $pid]);
            }
        }
        
        // Auto-create a class section so the course is visible/usable and can have students enrolled
        $section_id = bin2hex(random_bytes(16));
        $sec_code = $code . '-' . $semesterInt . '-' . substr($year, 0, 4);
        $pdo->prepare("INSERT INTO class_sections (section_id, course_id, section_code, faculty_id, academic_year, semester) VALUES (?, ?, ?, NULL, ?, ?)")
            ->execute([$section_id, $course_id, $sec_code, $year, $semesterInt]);


        $pdo->commit();
        $msg = '<div class="alert success" style="display:block">Course added successfully!</div>';
    } catch (Exception $e) {
        $pdo->rollBack();
        $msg = '<div class="alert error" style="display:block">Error: ' . $e->getMessage() . '</div>';
    }
}

// 7. System Settings Actions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_system_settings'])) {
    try {
        $pdo->beginTransaction();
        
        $newSem  = $_POST['sys_semester'] ?? '1';
        $newSem  = (strpos(strtolower($newSem), 'second') !== false || $newSem == '2') ? '2' : '1';
        $newYear = $_POST['sys_year'] ?? '2025/2026';
        
        // Compare academic years for automatic level advancement and lecturer persistence
        $oldYearPrefix = (int)substr($globalYear, 0, 4);
        $newYearPrefix = (int)substr($newYear, 0, 4);
        
        if ($newYearPrefix > $oldYearPrefix) {
            // New year is higher -> Mark Level 3 students as Complete (final level),
            // then promote remaining students, capped at Level 3
            $pdo->query("UPDATE students SET academic_status = 'completed' WHERE current_year = 3 AND academic_status NOT IN ('completed', 'graduated')");
            $pdo->query("UPDATE students SET current_year = LEAST(3, current_year + 1)");

            // Lecturer Persistence: Carry over assignments from old session to new session
            $sectionsToCarry = $pdo->prepare("SELECT course_id, faculty_id, semester FROM class_sections WHERE academic_year = ? AND faculty_id IS NOT NULL");
            $sectionsToCarry->execute([$globalYear]);
            $toCarry = $sectionsToCarry->fetchAll();

            $checkStmt = $pdo->prepare("SELECT section_id FROM class_sections WHERE course_id = ? AND academic_year = ? AND semester = ?");
            $updateStmt = $pdo->prepare("UPDATE class_sections SET faculty_id = ? WHERE section_id = ?");
            $insertStmt = $pdo->prepare("INSERT INTO class_sections (section_id, section_code, course_id, faculty_id, academic_year, semester) VALUES (?, ?, ?, ?, ?, ?)");

            foreach ($toCarry as $row) {
                $checkStmt->execute([$row['course_id'], $newYear, $row['semester']]);
                $existingSectionId = $checkStmt->fetchColumn();

                if ($existingSectionId) {
                    // Update existing section for new year if faculty is not set
                    $updateStmt->execute([$row['faculty_id'], $existingSectionId]);
                } else {
                    // Create new section for new year with carried lecturer
                    $cCode = $pdo->query("SELECT course_code FROM courses WHERE course_id = '{$row['course_id']}'")->fetchColumn();
                    $newSecId = bin2hex(random_bytes(16));
                    $newSecCode = $cCode . '-' . $row['semester'] . '-' . $newYearPrefix;
                    $insertStmt->execute([$newSecId, $newSecCode, $row['course_id'], $row['faculty_id'], $newYear, $row['semester']]);
                }
            }
        } elseif ($newYearPrefix < $oldYearPrefix) {
            // New year is lower -> Decrement levels (min 1)
            $pdo->query("UPDATE students SET current_year = GREATEST(1, current_year - 1)");
        }

        $stmt = $pdo->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
        
        $settings = [
            'current_semester' => $newSem,
            'academic_year'    => $newYear
        ];

        // Handle Timetable URL/File Updates from System Section
        if (isset($_POST['timetable_semester_url'])) {
            $settings['timetable_semester_url'] = trim($_POST['timetable_semester_url']);
        }
        if (isset($_POST['timetable_resit_url'])) {
            $settings['timetable_resit_url'] = trim($_POST['timetable_resit_url']);
        }

        // Handle File Uploads (can be triggered from either section)
        $uploadDir = '../uploads/timetables/';
        if (!is_dir($uploadDir)) mkdir($uploadDir, 0777, true);

        if (isset($_FILES['timetable_semester_file']) && $_FILES['timetable_semester_file']['error'] === UPLOAD_ERR_OK) {
            $ext = pathinfo($_FILES['timetable_semester_file']['name'], PATHINFO_EXTENSION);
            $fileName = 'semester_timetable_' . time() . '.' . $ext;
            if (move_uploaded_file($_FILES['timetable_semester_file']['tmp_name'], $uploadDir . $fileName)) {
                $settings['timetable_semester_url'] = 'uploads/timetables/' . $fileName;
            }
        }
        if (isset($_FILES['timetable_resit_file']) && $_FILES['timetable_resit_file']['error'] === UPLOAD_ERR_OK) {
            $ext = pathinfo($_FILES['timetable_resit_file']['name'], PATHINFO_EXTENSION);
            $fileName = 'resit_timetable_' . time() . '.' . $ext;
            if (move_uploaded_file($_FILES['timetable_resit_file']['tmp_name'], $uploadDir . $fileName)) {
                $settings['timetable_resit_url'] = 'uploads/timetables/' . $fileName;
            }
        }
        
        foreach ($settings as $key => $val) {
            $stmt->execute([$key, $val]);
        }
        
        $pdo->commit();
        
        // Reflect immediately
        $globalYear = $newYear;
        $globalSem  = $newSem;
        
        header("Location: dashboard.php?section=system&settings_updated=1");
        exit();
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $msg = '<div class="alert error" style="display:block">Error updating settings: ' . $e->getMessage() . '</div>';
    }
}
if (isset($_GET['settings_updated'])) $msg = '<div class="alert success" style="display:block">System settings updated successfully.</div>';

// 8. Weekly attendance e-mail settings and test send
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_attendance_report'])) {
    try {
        catucAttendanceEnsureSchema($pdo);

        $enabled = !empty($_POST['attendance_report_enabled']) ? '1' : '0';
        $rawRecipients = trim((string)($_POST['attendance_report_recipients'] ?? ''));
        $validRecipients = [];
        foreach (preg_split('/[\s,;]+/', $rawRecipients) ?: [] as $email) {
            $email = trim($email);
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $validRecipients[strtolower($email)] = $email;
            }
        }

        $day = (string)($_POST['attendance_report_day'] ?? 'Friday');
        $allowedDays = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
        if (!in_array($day, $allowedDays, true)) {
            $day = 'Friday';
        }

        $time = (string)($_POST['attendance_report_time'] ?? '17:00');
        if (!preg_match('/^\d{1,2}:\d{2}$/', $time)) {
            $time = '17:00';
        }
        [$hour, $minute] = array_map('intval', explode(':', $time));
        $time = sprintf('%02d:%02d', max(0, min(23, $hour)), max(0, min(59, $minute)));

        $stmt = $pdo->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
        $settings = [
            'attendance_report_enabled' => $enabled,
            'attendance_report_recipients' => implode(', ', array_values($validRecipients)),
            'attendance_report_day' => $day,
            'attendance_report_time' => $time,
        ];
        foreach ($settings as $key => $value) {
            $stmt->execute([$key, $value]);
        }

        $_SESSION['admin_flash'] = '<div class="alert success" style="display:block">Weekly attendance e-mail settings saved.'
            . ($enabled === '1' && !$validRecipients ? ' Add at least one valid recipient address before the automatic send can work.' : '')
            . '</div>';
    } catch (Throwable $e) {
        $_SESSION['admin_flash'] = '<div class="alert error" style="display:block">Error saving weekly attendance settings: ' . htmlspecialchars($e->getMessage()) . '</div>';
    }
    header("Location: dashboard.php?section=system");
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['send_attendance_report_test']) || isset($_POST['send_attendance_report_now']))) {
    $tmpFile = '';
    $sendNow = isset($_POST['send_attendance_report_now']);
    $isTest = !$sendNow;
    try {
        catucAttendanceEnsureSchema($pdo);

        $rawRecipients = trim((string)($_POST['attendance_report_recipients'] ?? ''));
        $recipients = [];
        foreach (preg_split('/[\s,;]+/', $rawRecipients) ?: [] as $email) {
            $email = trim($email);
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $recipients[strtolower($email)] = $email;
            }
        }
        $recipients = array_values($recipients);
        if (!$recipients && $sendNow) {
            throw new RuntimeException('Enter at least one valid recipient e-mail address in the box above.');
        }
        if (!$recipients) {
            $recipients = catucAttendanceRecipients($pdo);
        }
        if (!$recipients) {
            throw new RuntimeException('Enter at least one valid recipient e-mail address.');
        }

        if ($sendNow) {
            $stmt = $pdo->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
            $stmt->execute(['attendance_report_recipients', implode(', ', $recipients)]);
        }

        $scope = catucAttendanceCurrentScope($pdo);
        $report = catucAttendanceFetchReport($pdo, [
            'include_all' => true,
            'academic_year' => $scope['academic_year'],
            'semester' => $scope['semester'],
        ]);
        $meta = [
            'title' => 'ATTENDANCE REPORT',
            'week_label' => $scope['label'],
            'scope' => $sendNow ? 'Manual send - all faculties' : 'Test preview - all faculties',
        ];
        $hasAttendance = (int)$report['totals']['recorded'] > 0;
        $fileName = catucAttendanceFilename($report);
        $tmpFile = sys_get_temp_dir() . '/catuc_attendance_test_' . bin2hex(random_bytes(4)) . '.xlsx';
        catucAttendanceBuildWorkbook($report, $meta)->save($tmpFile);
        $attachments = [[
            'path' => $tmpFile,
            'name' => $fileName,
            'mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]];

        $content = catucAttendanceEmailContent($report, $meta, $isTest);
        CatucSmtpMailer::fromConfig()->send([
            'to' => $recipients,
            'subject' => $content['subject'],
            'html' => $content['html'],
            'text' => $content['text'],
            'attachments' => $attachments,
        ]);

        $bounds = catucAttendanceWeekBounds();
        catucAttendanceLog($pdo, [
            'week_start' => $bounds['start'],
            'week_end' => $bounds['end'],
            'recipients' => implode(', ', $recipients),
            'sections_count' => $report['totals']['sections'],
            'students_count' => $report['totals']['students'],
            'sessions_count' => $report['totals']['sessions'],
            'status' => $hasAttendance ? 'sent' : 'no_data',
            'is_test' => $isTest ? 1 : 0,
            'is_manual' => $sendNow ? 1 : 0,
            'sent_at' => date('Y-m-d H:i:s'),
        ]);

        $_SESSION['admin_flash'] = '<div class="alert success" style="display:block">'
            . ($sendNow ? 'Attendance e-mail sent to ' : 'Test e-mail sent to ')
            . htmlspecialchars(implode(', ', $recipients)) . '.'
            . (!$hasAttendance ? ' No attendance has been recorded yet; the Summary sheet lists every course with blank percentages.' : '')
            . '</div>';
    } catch (Throwable $e) {
        $_SESSION['admin_flash'] = '<div class="alert error" style="display:block">' . ($sendNow ? 'Attendance e-mail failed: ' : 'Test e-mail failed: ') . htmlspecialchars($e->getMessage()) . '</div>';
    }
    if ($tmpFile !== '') {
        @unlink($tmpFile);
    }
    header("Location: dashboard.php?section=system");
    exit();
}

// --- End Admin Actions ---

// Fetch data for views

// Edit Course Action
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['edit_course'])) {
    $cid = $_POST['course_id'];
    $code = trim($_POST['course_code']);
    $name = trim($_POST['course_name']);
    $credits = (int)$_POST['credits'];
    $course_level = (int)$_POST['course_level'];
    
    $lecturer_id = isset($_POST['lecturer_id']) ? trim($_POST['lecturer_id']) : '';
    if ($lecturer_id === '') $lecturer_id = null;
    
    $year = $_POST['academic_year'];
    
    $semesterStr = $_POST['semester'];
    $semesterInt = ($semesterStr === 'Second') ? 2 : 1;
    $program_ids = $_POST['program_ids'] ?? [];
    
    try {
        $pdo->beginTransaction();
        
        $pdo->prepare("UPDATE courses SET course_code = ?, course_name = ?, credits = ?, course_level = ?, academic_year = ?, semester = ? WHERE course_id = ?")
            ->execute([$code, $name, $credits, $course_level, $year, $semesterInt, $cid]);
            
        $pdo->prepare("UPDATE class_sections SET faculty_id = ?, academic_year = ?, semester = ? WHERE course_id = ?")
            ->execute([$lecturer_id, $year, $semesterInt, $cid]);
            
        // Update program assignments
        $pdo->prepare("DELETE FROM course_programs WHERE course_id = ?")->execute([$cid]);
        if (!empty($program_ids)) {
            $stmt = $pdo->prepare("INSERT INTO course_programs (course_id, program_id) VALUES (?, ?)");
            foreach ($program_ids as $pid) {
                $stmt->execute([$cid, $pid]);
            }
        }
        
        $pdo->commit();
        $msg = '<div class="alert success" style="display:block">Course updated successfully!</div>';
    } catch (PDOException $e) {
        $pdo->rollBack();
        $msg = '<div class="alert error" style="display:block">Error updating course: ' . $e->getMessage() . '</div>';
    }
}

// Delete Staff
if (isset($_GET['delete_staff'])) {
    try {
        $sid = $_GET['delete_staff'];
        $pdo->beginTransaction();
        
        // Handle announcement ownership - Nullify author before deleting user
        $pdo->prepare("UPDATE announcements SET author_id = NULL WHERE author_id = ?")->execute([$sid]);
        
        // Nullify records in attendance table recorded_by this staff
        $pdo->prepare("UPDATE attendance SET recorded_by = NULL WHERE recorded_by = ?")->execute([$sid]);
        
        // Remove from announcement_reads
        $pdo->prepare("DELETE FROM announcement_reads WHERE user_id = ?")->execute([$sid]);
        
        // Delete user (cascades to staff, class_sections.faculty_id set to NULL)
        $pdo->prepare("DELETE FROM users WHERE user_id = ?")->execute([$sid]);
        
        $pdo->commit();
        header("Location: dashboard.php?section=staff&staff_deleted=1");
        exit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $msg = '<div class="alert error" style="display:block">Error deleting staff: ' . $e->getMessage() . '</div>';
    }
}
if (isset($_GET['staff_deleted'])) $msg = '<div class="alert success" style="display:block">Staff member deleted.</div>';

// Bulk Delete Staff
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['bulk_delete_staff'])) {
    $staff_ids = $_POST['staff_ids'] ?? [];
    if (!empty($staff_ids)) {
        try {
            $pdo->beginTransaction();
            foreach ($staff_ids as $id) {
                // Update announcements
                $pdo->prepare("UPDATE announcements SET author_id = NULL WHERE author_id = ?")->execute([$id]);
                // Update attendance
                $pdo->prepare("UPDATE attendance SET recorded_by = NULL WHERE recorded_by = ?")->execute([$id]);
                // Delete read history
                $pdo->prepare("DELETE FROM announcement_reads WHERE user_id = ?")->execute([$id]);
                // Delete user
                $pdo->prepare("DELETE FROM users WHERE user_id = ?")->execute([$id]);
            }
            $pdo->commit();
            header("Location: dashboard.php?section=staff&bulk_staff_deleted=1");
            exit();
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $msg = '<div class="alert error" style="display:block">Error during bulk delete: ' . $e->getMessage() . '</div>';
        }
    }
}
if (isset($_GET['bulk_staff_deleted'])) $msg = '<div class="alert success" style="display:block">Selected staff members deleted.</div>';

// 9. Developer Application Actions
if (isset($_GET['approve_developer'])) {
    $app_id = $_GET['approve_developer'];
    try {
        $pdo->beginTransaction();
        
        // Get user_id from application
        $stmt = $pdo->prepare("SELECT user_id FROM developer_applications WHERE application_id = ?");
        $stmt->execute([$app_id]);
        $uid = $stmt->fetchColumn();
        
        if ($uid) {
            // Update application status
            $pdo->prepare("UPDATE developer_applications SET status = 'approved' WHERE application_id = ?")->execute([$app_id]);
            // Update user is_developer flag AND activate account
            $pdo->prepare("UPDATE users SET is_developer = 1, is_active = 1 WHERE user_id = ?")->execute([$uid]);
        }
        
        $pdo->commit();
        header("Location: dashboard.php?section=developer_applications&approved=1");
        exit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $msg = '<div class="alert error" style="display:block">Error approving developer: ' . $e->getMessage() . '</div>';
    }
}

if (isset($_GET['reject_developer'])) {
    $app_id = $_GET['reject_developer'];
    try {
        $pdo->prepare("UPDATE developer_applications SET status = 'rejected' WHERE application_id = ?")->execute([$app_id]);
        header("Location: dashboard.php?section=developer_applications&rejected=1");
        exit();
    } catch (PDOException $e) {
        $msg = '<div class="alert error" style="display:block">Error rejecting developer: ' . $e->getMessage() . '</div>';
    }
}

if (isset($_GET['deactivate_developer'])) {
    $app_id = $_GET['deactivate_developer'];
    try {
        $pdo->beginTransaction();
        $uid = $pdo->prepare("SELECT user_id FROM developer_applications WHERE application_id = ?");
        $uid->execute([$app_id]);
        $uid = $uid->fetchColumn();
        if ($uid) {
            $pdo->prepare("UPDATE developer_applications SET status = 'rejected' WHERE application_id = ?")->execute([$app_id]);
            $pdo->prepare("UPDATE users SET is_developer = 0 WHERE user_id = ?")->execute([$uid]);
        }
        $pdo->commit();
        header("Location: dashboard.php?section=developer_applications&deactivated=1");
        exit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $msg = '<div class="alert error" style="display:block">Error deactivating developer: ' . $e->getMessage() . '</div>';
    }
}

if (isset($_GET['delete_developer_app'])) {
    $app_id = $_GET['delete_developer_app'];
    try {
        $pdo->beginTransaction();
        $uid = $pdo->prepare("SELECT user_id FROM developer_applications WHERE application_id = ?");
        $uid->execute([$app_id]);
        $uid = $uid->fetchColumn();
        if ($uid) {
            $pdo->prepare("UPDATE users SET is_developer = 0 WHERE user_id = ?")->execute([$uid]);
        }
        $pdo->prepare("DELETE FROM developer_applications WHERE application_id = ?")->execute([$app_id]);
        $pdo->commit();
        header("Location: dashboard.php?section=developer_applications&deleted=1");
        exit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $msg = '<div class="alert error" style="display:block">Error deleting application: ' . $e->getMessage() . '</div>';
    }
}

if (isset($_GET['approved'])) $msg = '<div class="alert success" style="display:block">Developer application approved!</div>';
if (isset($_GET['rejected'])) $msg = '<div class="alert success" style="display:block">Developer application rejected.</div>';
if (isset($_GET['deactivated'])) $msg = '<div class="alert success" style="display:block">Developer successfully deactivated.</div>';
if (isset($_GET['deleted'])) $msg = '<div class="alert success" style="display:block">Developer application deleted from list.</div>';

if (isset($_GET['bulk_ann_deleted'])) $msg = '<div class="alert success" style="display:block">Selected announcements deleted.</div>';

// Delete Course
if (isset($_GET['delete_course'])) {
    try {
        $cid = $_GET['delete_course'];
        $pdo->beginTransaction();
        
        // Delete attendance records for all enrollments in sections of this course
        $pdo->prepare("DELETE a FROM attendance a 
                       JOIN enrollments e ON a.enrollment_id = e.enrollment_id 
                       JOIN class_sections cs ON e.section_id = cs.section_id 
                       WHERE cs.course_id = ?")->execute([$cid]);
        
        // Delete course (cascades to course_programs, class_sections, enrollments)
        $pdo->prepare("DELETE FROM courses WHERE course_id = ?")->execute([$cid]);
        
        $pdo->commit();
        header("Location: dashboard.php?section=courses&course_deleted=1");
        exit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $msg = '<div class="alert error" style="display:block">Error deleting course: ' . $e->getMessage() . '</div>';
    }
}
if (isset($_GET['course_deleted'])) $msg = '<div class="alert success" style="display:block">Course deleted.</div>';

// Bulk Delete Courses
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['bulk_delete_courses'])) {
    $course_ids = $_POST['course_ids'] ?? [];
    if (!empty($course_ids)) {
        try {
            $pdo->beginTransaction();
            foreach ($course_ids as $id) {
                // Delete attendance records
                $pdo->prepare("DELETE a FROM attendance a 
                               JOIN enrollments e ON a.enrollment_id = e.enrollment_id 
                               JOIN class_sections cs ON e.section_id = cs.section_id 
                               WHERE cs.course_id = ?")->execute([$id]);
                // Delete course
                $pdo->prepare("DELETE FROM courses WHERE course_id = ?")->execute([$id]);
            }
            $pdo->commit();
            header("Location: dashboard.php?section=courses&bulk_courses_deleted=1");
            exit();
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $msg = '<div class="alert error" style="display:block">Error during bulk delete: ' . $e->getMessage() . '</div>';
        }
    }
}
if (isset($_GET['bulk_courses_deleted'])) $msg = '<div class="alert success" style="display:block">Selected courses deleted.</div>';

// Assign Courses to Lecturer
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['assign_course'])) {
    $course_ids = $_POST['assign_course_ids'] ?? [];
    $faculty_id = $_POST['lecturer_id'];
    
    if (empty($course_ids)) {
        $msg = '<div class="alert error" style="display:block">Please select at least one course.</div>';
    } else {
        try {
            $pdo->beginTransaction();
            $stmt_insert = $pdo->prepare("INSERT INTO class_sections (section_id, section_code, course_id, faculty_id, semester, academic_year) VALUES (?, ?, ?, ?, ?, ?)");
            $stmt_get_course = $pdo->prepare("SELECT course_code, semester, academic_year FROM courses WHERE course_id = ?");
            
            $assigned_count = 0;
            foreach ($course_ids as $cid) {
                // Fetch course details for inheritance
                $stmt_get_course->execute([$cid]);
                $c_info = $stmt_get_course->fetch();
                if (!$c_info) continue;

                // Use specific course natural semester if available, normalized
                $semester = !empty($c_info['semester']) ? 
                    ((strpos(strtolower($c_info['semester']), 'second') !== false || $c_info['semester'] == '2') ? '2' : '1') 
                    : $globalSemNormalized;

                $year = !empty($c_info['academic_year']) ? $c_info['academic_year'] : $globalYear;
                $c_code = $c_info['course_code'];

                // Check if a section already exists for this course+lecturer+year+semester
                $stmt_check = $pdo->prepare("SELECT COUNT(*) FROM class_sections 
                                           WHERE course_id=? AND faculty_id=? AND academic_year=? 
                                           AND (semester=? OR (semester='First' AND ?='1') OR (semester='Second' AND ?='2') OR (semester='1' AND ?='First') OR (semester='2' AND ?='Second'))");
                $stmt_check->execute([$cid, $faculty_id, $year, $semester, $semester, $semester, $semester, $semester, $semester, $semester]);
                if ($stmt_check->fetchColumn() == 0) {
                    $section_id   = bin2hex(random_bytes(16));
                    $section_code = $c_code . '-' . strtoupper(substr(bin2hex(random_bytes(2)), 0, 4));
                    $stmt_insert->execute([$section_id, $section_code, $cid, $faculty_id, $semester, $year]);
                    $assigned_count++;
                }
            }
            $pdo->commit();
            $msg = '<div class="alert success" style="display:block">' . $assigned_count . ' course(s) assigned to lecturer successfully!</div>';
        } catch (PDOException $e) {
            $pdo->rollBack();
            $msg = '<div class="alert error" style="display:block">Error assigning course: ' . $e->getMessage() . '</div>';
        }
    }
}

// 7. Announcement Actions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_announcement'])) {
    $title   = trim($_POST['ann_title']);
    $content = trim($_POST['ann_content']);
    $publish = isset($_POST['publish_now']) ? 1 : 0;
    $expires_at = !empty($_POST['expires_at']) ? $_POST['expires_at'] : null;
    try {
        $ann_id = bin2hex(random_bytes(16));
        $pdo->prepare("INSERT INTO announcements (announcement_id, title, content, author_id, is_published, published_at, expires_at) VALUES (?, ?, ?, ?, ?, ?, ?)") 
            ->execute([$ann_id, $title, $content, $adminId, $publish, $publish ? date('Y-m-d H:i:s') : null, $expires_at]);
        $msg = '<div class="alert success" style="display:block">Announcement ' . ($publish ? 'published' : 'saved as draft') . '!</div>';
    } catch (PDOException $e) {
        $msg = '<div class="alert error" style="display:block">Error: ' . $e->getMessage() . '</div>';
    }
}

// 7.1 Edit Announcement
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['edit_announcement'])) {
    $ann_id  = $_POST['announcement_id'];
    $title   = trim($_POST['ann_title']);
    $content = trim($_POST['ann_content']);
    $publish = isset($_POST['publish_now']) ? 1 : 0;
    $expires_at = !empty($_POST['expires_at']) ? $_POST['expires_at'] : null;
    
    try {
        $pdo->prepare("UPDATE announcements SET title = ?, content = ?, is_published = ?, expires_at = ? WHERE announcement_id = ?")
            ->execute([$title, $content, $publish, $expires_at, $ann_id]);
        $msg = '<div class="alert success" style="display:block">Announcement updated successfully!</div>';
    } catch (PDOException $e) {
        $msg = '<div class="alert error" style="display:block">Error updating announcement: ' . $e->getMessage() . '</div>';
    }
}

if (isset($_GET['toggle_ann'])) {
    $ann_id = $_GET['toggle_ann'];
    try {
        $cur = $pdo->prepare("SELECT is_published FROM announcements WHERE announcement_id = ?");
        $cur->execute([$ann_id]);
        $is_pub = $cur->fetchColumn();
        $new_pub = $is_pub ? 0 : 1;
        $pdo->prepare("UPDATE announcements SET is_published = ?, published_at = ? WHERE announcement_id = ?")
            ->execute([$new_pub, $new_pub ? date('Y-m-d H:i:s') : null, $ann_id]);
        header("Location: dashboard.php?section=announcements");
        exit();
    } catch (PDOException $e) {
        $msg = '<div class="alert error" style="display:block">Error toggling announcement.</div>';
    }
}

if (isset($_GET['delete_ann'])) {
    try {
        $pdo->beginTransaction();
        $annId = $_GET['delete_ann'];
        // Delete dependent records
        $pdo->prepare("DELETE FROM announcement_courses WHERE announcement_id = ?")->execute([$annId]);
        $pdo->prepare("DELETE FROM announcement_reads WHERE announcement_id = ?")->execute([$annId]);
        $pdo->prepare("DELETE FROM announcement_roles WHERE announcement_id = ?")->execute([$annId]);
        
        $pdo->prepare("DELETE FROM announcements WHERE announcement_id = ?")->execute([$annId]);
        $pdo->commit();
        header("Location: dashboard.php?section=announcements&ann_deleted=1");
        exit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $msg = '<div class="alert error" style="display:block">Error deleting announcement: ' . $e->getMessage() . '</div>';
    }
}
if (isset($_GET['ann_deleted'])) $msg = '<div class="alert success" style="display:block">Announcement deleted.</div>';

// 8.1 Timetable Management (URL & File Upload)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // 8.1.1 Update via URL
    if (isset($_POST['update_timetables'])) {
        try {
            $semUrl   = trim($_POST['timetable_semester_url'] ?? '');
            $resitUrl = trim($_POST['timetable_resit_url'] ?? '');
            $stmt = $pdo->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
            $stmt->execute(['timetable_semester_url', $semUrl]);
            $stmt->execute(['timetable_resit_url',    $resitUrl]);
            $msg = '<div class="alert success" style="display:block">Timetable URLs updated successfully!</div>';
        } catch (PDOException $e) {
            $msg = '<div class="alert error" style="display:block">Error: ' . $e->getMessage() . '</div>';
        }
    }

}

// Bulk Delete Announcements
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['bulk_delete_announcements'])) {
    $ann_ids = $_POST['announcement_ids'] ?? [];
    if (!empty($ann_ids)) {
        try {
            $pdo->beginTransaction();
            foreach ($ann_ids as $id) {
                // Delete dependent records
                $pdo->prepare("DELETE FROM announcement_courses WHERE announcement_id = ?")->execute([$id]);
                $pdo->prepare("DELETE FROM announcement_reads WHERE announcement_id = ?")->execute([$id]);
                $pdo->prepare("DELETE FROM announcement_roles WHERE announcement_id = ?")->execute([$id]);
                
                $pdo->prepare("DELETE FROM announcements WHERE announcement_id = ?")->execute([$id]);
            }
            $pdo->commit();
            header("Location: dashboard.php?section=announcements&bulk_ann_deleted=1");
            exit();
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $msg = '<div class="alert error" style="display:block">Error during bulk delete: ' . $e->getMessage() . '</div>';
        }
    }
}

// 9. Helper for file size
function formatBytes($bytes, $precision = 2) {
    $units = array('B', 'KB', 'MB', 'GB', 'TB');
    $bytes = max($bytes, 0);
    $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
    $pow = min($pow, count($units) - 1);
    $bytes /= pow(1024, $pow);
    return round($bytes, $precision) . ' ' . $units[$pow];
}

// 9. App Management Actions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_app'])) {
    $name = trim($_POST['app_name']);
    $publisher = trim($_POST['publisher'] ?: 'CATUC IT Solutions');
    $category = trim($_POST['category']);
    $description = trim($_POST['description']);
    $color = $_POST['color_code'] ?? '#667eea';
    $fa_icon = $_POST['fa_icon'] ?? 'fas fa-app-store';
    $dl_url = trim($_POST['download_url']);
    $rating = 0; // Initial rating for new apps starts at 0
    
    try {
        $pdo->beginTransaction();
        
        $icon_path = null;
        if (isset($_FILES['app_icon']) && $_FILES['app_icon']['error'] === UPLOAD_ERR_OK) {
            $upDir = '../uploads/apps/';
            if (!is_dir($upDir)) mkdir($upDir, 0777, true);
            $ext = pathinfo($_FILES['app_icon']['name'], PATHINFO_EXTENSION);
            $icon_path = 'uploads/apps/icon_' . time() . '.' . $ext;
            move_uploaded_file($_FILES['app_icon']['tmp_name'], '../' . $icon_path);
        }
        $apk_path = null;
        $ipa_path = null;
        if (isset($_FILES['app_apk']) && $_FILES['app_apk']['error'] !== UPLOAD_ERR_NO_FILE) {
            if ($_FILES['app_apk']['error'] === UPLOAD_ERR_OK) {
                $ext = pathinfo($_FILES['app_apk']['name'], PATHINFO_EXTENSION);
                if (strtolower($ext) === 'apk') {
                    if (!is_dir('../uploads/apps/apks/')) mkdir('../uploads/apps/apks/', 0777, true);
                    $apk_path = 'uploads/apps/apks/app_' . time() . '.' . $ext;
                    move_uploaded_file($_FILES['app_apk']['tmp_name'], '../' . $apk_path);
                }
            } else {
                throw new Exception("APK Upload Error: " . $_FILES['app_apk']['error'] . ". Check your PHP upload settings.");
            }
        }

        $ipa_path = null;
        if (isset($_FILES['app_ipa']) && $_FILES['app_ipa']['error'] !== UPLOAD_ERR_NO_FILE) {
            if ($_FILES['app_ipa']['error'] === UPLOAD_ERR_OK) {
                $ext = pathinfo($_FILES['app_ipa']['name'], PATHINFO_EXTENSION);
                if (strtolower($ext) === 'ipa') {
                    if (!is_dir('../uploads/apps/ipas/')) mkdir('../uploads/apps/ipas/', 0777, true);
                    $ipa_path = 'uploads/apps/ipas/app_' . time() . '.' . $ext;
                    move_uploaded_file($_FILES['app_ipa']['tmp_name'], '../' . $ipa_path);
                }
            } else {
                throw new Exception("IPA Upload Error: " . $_FILES['app_ipa']['error'] . ". Check your PHP upload settings.");
            }
        }

        $apk_size_formatted = ($apk_path && file_exists('../' . $apk_path)) ? formatBytes(filesize('../' . $apk_path)) : null;
        $ipa_size_formatted = ($ipa_path && file_exists('../' . $ipa_path)) ? formatBytes(filesize('../' . $ipa_path)) : null;
        
        $total_size_bytes = 0;
        if ($apk_path && file_exists('../' . $apk_path)) $total_size_bytes = max($total_size_bytes, filesize('../' . $apk_path));
        if ($ipa_path && file_exists('../' . $ipa_path)) $total_size_bytes = max($total_size_bytes, filesize('../' . $ipa_path));
        $file_size_formatted = $total_size_bytes > 0 ? formatBytes($total_size_bytes) : null;

        $stmt = $pdo->prepare("INSERT INTO apps (name, publisher, category, description, rating, color_code, font_awesome_icon, download_url, icon_path, apk_path, ipa_path, file_size, apk_size, ipa_size) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([$name, $publisher, $category, $description, $rating, $color, $fa_icon, $dl_url, $icon_path, $apk_path, $ipa_path, $file_size_formatted, $apk_size_formatted, $ipa_size_formatted]);
        $app_id = $pdo->lastInsertId();

        // Handle Screenshots
        if (isset($_FILES['screenshots'])) {
            $upDir = '../uploads/apps/';
            foreach ($_FILES['screenshots']['tmp_name'] as $key => $tmpName) {
                if ($_FILES['screenshots']['error'][$key] === UPLOAD_ERR_OK) {
                    $ext = pathinfo($_FILES['screenshots']['name'][$key], PATHINFO_EXTENSION);
                    $scrPath = 'uploads/apps/scr_' . $app_id . '_' . $key . '_' . time() . '.' . $ext;
                    move_uploaded_file($tmpName, '../' . $scrPath);
                    $pdo->prepare("INSERT INTO app_screenshots (app_id, file_path, display_order) VALUES (?, ?, ?)")->execute([$app_id, $scrPath, $key]);
                }
            }
        }

        $pdo->commit();
        $msg = '<div class="alert success" style="display:block">App added successfully!</div>';
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $msg = '<div class="alert error" style="display:block">Error: ' . $e->getMessage() . '</div>';
    }
}

if (isset($_GET['delete_app'])) {
    try {
        $app_id = $_GET['delete_app'];
        $pdo->prepare("DELETE FROM apps WHERE app_id = ?")->execute([$app_id]);
        header("Location: dashboard.php?section=apps&app_deleted=1");
        exit();
    } catch (Exception $e) {
        $msg = '<div class="alert error" style="display:block">Error: ' . $e->getMessage() . '</div>';
    }
}
if (isset($_GET['app_deleted'])) $msg = '<div class="alert success" style="display:block">App deleted successfully.</div>';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_app'])) {
    $app_id = $_POST['app_id'];
    $name = trim($_POST['app_name']);
    $publisher = trim($_POST['publisher']);
    $category = trim($_POST['category']);
    $description = trim($_POST['description']);
    $color = $_POST['color_code'];
    $fa_icon = $_POST['fa_icon'];
    $dl_url = trim($_POST['download_url']);
    $is_published = isset($_POST['is_published']) ? 1 : 0;

    try {
        $pdo->beginTransaction();
        
        // Update basic info
        $stmt = $pdo->prepare("UPDATE apps SET name=?, publisher=?, category=?, description=?, color_code=?, font_awesome_icon=?, download_url=?, is_published=? WHERE app_id=?");
        $stmt->execute([$name, $publisher, $category, $description, $color, $fa_icon, $dl_url, $is_published, $app_id]);

        // Capture current file sizes to update total file_size if files change
        $stmt = $pdo->prepare("SELECT apk_path, ipa_path FROM apps WHERE app_id = ?");
        $stmt->execute([$app_id]);
        $currentFiles = $stmt->fetch();
        $apk_path_final = $currentFiles['apk_path'];
        $ipa_path_final = $currentFiles['ipa_path'];

        // Handle Icon Update
        if (isset($_FILES['app_icon']) && $_FILES['app_icon']['error'] === UPLOAD_ERR_OK) {
            $ext = pathinfo($_FILES['app_icon']['name'], PATHINFO_EXTENSION);
            $icon_path = 'uploads/apps/icon_' . time() . '.' . $ext;
            move_uploaded_file($_FILES['app_icon']['tmp_name'], '../' . $icon_path);
            $pdo->prepare("UPDATE apps SET icon_path=? WHERE app_id=?")->execute([$icon_path, $app_id]);
        }

        // Handle APK Update
        if (isset($_FILES['app_apk']) && $_FILES['app_apk']['error'] !== UPLOAD_ERR_NO_FILE) {
            if ($_FILES['app_apk']['error'] === UPLOAD_ERR_OK) {
                $ext = pathinfo($_FILES['app_apk']['name'], PATHINFO_EXTENSION);
                if (strtolower($ext) === 'apk') {
                    $apk_path = 'uploads/apps/apks/app_' . time() . '.' . $ext;
                    if (!is_dir('../uploads/apps/apks/')) mkdir('../uploads/apps/apks/', 0777, true);
                    move_uploaded_file($_FILES['app_apk']['tmp_name'], '../' . $apk_path);
                    $pdo->prepare("UPDATE apps SET apk_path=? WHERE app_id=?")->execute([$apk_path, $app_id]);
                    $apk_path_final = $apk_path;
                }
            } else {
                throw new Exception("APK Update Error: " . $_FILES['app_apk']['error']);
            }
        }

        // Handle IPA Update
        if (isset($_FILES['app_ipa']) && $_FILES['app_ipa']['error'] !== UPLOAD_ERR_NO_FILE) {
            if ($_FILES['app_ipa']['error'] === UPLOAD_ERR_OK) {
                $ext = pathinfo($_FILES['app_ipa']['name'], PATHINFO_EXTENSION);
                if (strtolower($ext) === 'ipa') {
                    $ipa_path = 'uploads/apps/ipas/app_' . time() . '.' . $ext;
                    if (!is_dir('../uploads/apps/ipas/')) mkdir('../uploads/apps/ipas/', 0777, true);
                    move_uploaded_file($_FILES['app_ipa']['tmp_name'], '../' . $ipa_path);
                    $pdo->prepare("UPDATE apps SET ipa_path=? WHERE app_id=?")->execute([$ipa_path, $app_id]);
                    $ipa_path_final = $ipa_path;
                }
            } else {
                throw new Exception("IPA Update Error: " . $_FILES['app_ipa']['error']);
            }
        }

        // Recalculate file_size after possible file updates
        $apk_size_val = 0;
        $apk_fmt = null;
        if ($apk_path_final && file_exists('../' . $apk_path_final)) {
            $apk_size_val = filesize('../' . $apk_path_final);
            $apk_fmt = formatBytes($apk_size_val);
        }
        
        $ipa_size_val = 0;
        $ipa_fmt = null;
        if ($ipa_path_final && file_exists('../' . $ipa_path_final)) {
            $ipa_size_val = filesize('../' . $ipa_path_final);
            $ipa_fmt = formatBytes($ipa_size_val);
        }
        
        $total_size_bytes = max($apk_size_val, $ipa_size_val);
        $file_size_formatted = $total_size_bytes > 0 ? formatBytes($total_size_bytes) : null;
        
        $pdo->prepare("UPDATE apps SET file_size = ?, apk_size = ?, ipa_size = ? WHERE app_id = ?")->execute([$file_size_formatted, $apk_fmt, $ipa_fmt, $app_id]);

        $pdo->commit();
        $msg = '<div class="alert success" style="display:block">App updated successfully!</div>';
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $msg = '<div class="alert error" style="display:block">Update Error: ' . $e->getMessage() . '</div>';
    }
}
if (isset($_GET['bulk_ann_deleted'])) $msg = '<div class="alert success" style="display:block">Selected announcements deleted.</div>';

// 8.1 Timetable URL Update
// (already handled above)

// 8.2 Add Re-Sit/Semester Slot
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
        $msg = '<div class="alert success" style="display:block">Timetable slot added successfully!</div>';
    } catch (PDOException $e) {
        $msg = '<div class="alert error" style="display:block">Error: ' . $e->getMessage() . '</div>';
    }
}

if (isset($_GET['resit_added'])) $msg = '<div class="alert success" style="display:block">Re-sit slot added.</div>';

// 8.3 Delete Re-Sit Slot
if (isset($_GET['delete_resit'])) {
    try {
        $pdo->prepare("DELETE FROM resit_timetable WHERE id = ?")->execute([(int)$_GET['delete_resit']]);
        header("Location: dashboard.php?section=timetables&resit_deleted=1");
        exit();
    } catch (\Exception $e) {
        $msg = '<div class="alert error" style="display:block">Error: ' . $e->getMessage() . '</div>';
    }
}
if (isset($_GET['resit_deleted'])) $msg = '<div class="alert success" style="display:block">Timetable slot removed.</div>';

// 8.3.1 Clear ALL timetable slots (wipe and re-import)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['clear_all_timetable'])) {
    try {
        $count = $pdo->query("SELECT COUNT(*) FROM resit_timetable")->fetchColumn();
        $pdo->exec("DELETE FROM resit_timetable");
        header("Location: dashboard.php?section=timetables&cleared_timetable=" . $count);
        exit();
    } catch (Exception $e) {
        $msg = '<div class="alert error" style="display:block">Error clearing: ' . $e->getMessage() . '</div>';
    }
}
if (isset($_GET['cleared_timetable'])) $msg = '<div class="alert success" style="display:block">' . (int)$_GET['cleared_timetable'] . ' slot(s) cleared. You can now re-import your CSV.</div>';

// 8.3.2 Deduplicate (keep first, delete rest)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['deduplicate_timetable'])) {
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
        header("Location: dashboard.php?section=timetables&deduped=" . $deleted);
        exit();
    } catch (Exception $e) {
        $msg = '<div class="alert error" style="display:block">Error: ' . $e->getMessage() . '</div>';
    }
}
if (isset($_GET['deduped'])) $msg = '<div class="alert success" style="display:block">Removed ' . (int)$_GET['deduped'] . ' duplicate row(s) successfully!</div>';

// 8.4 Update Re-Sit/Semester Slot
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
        header("Location: dashboard.php?section=timetables&resit_updated=1");
        exit();
    } catch (PDOException $e) {
        $msg = '<div class="alert error" style="display:block">Error: ' . $e->getMessage() . '</div>';
    }
}
if (isset($_GET['resit_updated'])) $msg = '<div class="alert success" style="display:block">Timetable slot updated successfully!</div>';

// 8. Admin Profile Actions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['change_admin_password'])) {
    $current_pw = $_POST['current_password'];
    $new_pw = $_POST['new_password'];
    $confirm_pw = $_POST['confirm_password'];
    
    if ($new_pw !== $confirm_pw) {
        $msg = '<div class="alert error" style="display:block">New passwords do not match.</div>';
    } else {
        try {
            if (empty($adminId)) {
                $msg = '<div class="alert error" style="display:block">Session error. Please log out and log in again.</div>';
            } else {
                $stmt = $pdo->prepare("SELECT password_hash FROM users WHERE user_id = ?");
                $stmt->execute([$adminId]);
                $user_data = $stmt->fetch();

                if (!$user_data || !isset($user_data['password_hash'])) {
                    $msg = '<div class="alert error" style="display:block">Admin account not found. Please contact support.</div>';
                } elseif (password_verify($current_pw, $user_data['password_hash'])) {
                    $new_hash = password_hash($new_pw, PASSWORD_DEFAULT);
                    $pdo->prepare("UPDATE users SET password_hash = ? WHERE user_id = ?")->execute([$new_hash, $adminId]);
                    $msg = '<div class="alert success" style="display:block">Password updated successfully!</div>';
                } else {
                    $msg = '<div class="alert error" style="display:block">Incorrect current password.</div>';
                }
            }
        } catch (PDOException $e) {
            $msg = '<div class="alert error" style="display:block">Error: ' . $e->getMessage() . '</div>';
        }

    }
}

// 8.2.1 Bulk CSV Import for Timetable (Grid Format)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['import_timetable_csv'])) {
    $file = $_FILES['timetable_csv'] ?? null;
    if ($file && $file['error'] === UPLOAD_ERR_OK) {
        try {
            $examType      = ($_POST['csv_exam_type'] ?? 'resit') === 'semester' ? 'semester' : 'resit';
            $weekStartStr  = trim($_POST['exam_week_start'] ?? '');
            $weekStart     = $weekStartStr ? new DateTime($weekStartStr) : null;

            // Day-name => offset from Monday
            $dayOffsets = [
                'monday'=>0,'tuesday'=>1,'wednesday'=>2,'thursday'=>3,
                'friday'=>4,'saturday'=>5,'sunday'=>6
            ];

            $handle = fopen($file['tmp_name'], 'r');
            
            // Auto-detect delimiter (comma vs semicolon vs tab)
            $delim = ',';
            $firstLine = fgets($handle);
            if ($firstLine !== false) {
                if (substr_count($firstLine, ';') > substr_count($firstLine, ',')) $delim = ';';
                if (substr_count($firstLine, "\t") > substr_count($firstLine, $delim)) $delim = "\t";
            }
            rewind($handle);

            // Strip BOM if present
            $bom = fread($handle, 3);
            if ($bom !== "\xEF\xBB\xBF") rewind($handle);

            $checkStmt  = $pdo->prepare("SELECT COUNT(*) FROM resit_timetable WHERE type=? AND course_id=? AND exam_date=? AND start_time=?");
            $insertStmt = $pdo->prepare("INSERT INTO resit_timetable (type, course_id, day_of_week, exam_date, start_time, end_time, venue, academic_year) VALUES (?,?,?,?,?,?,?,?)");
            $importCount = 0;
            $skipCount   = 0;
            $venues      = []; // column index => venue name
            $headerFound = false;

            $lastDayName = '';

            while (($row = fgetcsv($handle, 0, $delim)) !== FALSE) {
                // Trim all cells
                $row = array_map('trim', $row);
                if (empty(array_filter($row))) continue; // skip blank rows

                // Detect the header row (contains "Day" or "Time" in early columns)
                if (!$headerFound) {
                    $c0 = strtolower($row[0] ?? '');
                    $c1 = strtolower($row[1] ?? '');
                    if (strpos($c0, 'day') !== false || strpos($c1, 'time') !== false || strpos($c0, 'time') !== false || strpos($c0, 'date') !== false) {
                        $headerFound = true;
                        // Columns 2+ are venues
                        foreach ($row as $i => $cell) {
                            if ($i >= 2 && !empty($cell)) $venues[$i] = $cell;
                        }
                    }
                    continue; // skip title/header rows
                }

                // Data rows: col0=day, col1=time range, col2+=courses
                if (count($row) < 2) continue;
                $dayName = strtolower($row[0] ?? '');
                $timeStr = $row[1] ?? '';

                // Handle Excel merged cells (empty day name -> use previous day name)
                if (!empty($dayName)) {
                    $lastDayName = $dayName;
                } else {
                    $dayName = $lastDayName;
                }

                if (empty($dayName) || empty($timeStr)) continue;

                // Resolve date from day name
                $examDate = null;
                if ($weekStart && isset($dayOffsets[$dayName])) {
                    $d = clone $weekStart;
                    $d->modify('+' . $dayOffsets[$dayName] . ' days');
                    $examDate = $d->format('Y-m-d');
                }
                if (!$examDate) continue; // can't determine date

                // Parse time range: "8:00 AM - 10:00 AM" or "8:00 AM – 10:00 AM"
                $timeParsed = preg_split('/[\-–—]+/', $timeStr, 2);
                $start24 = $end24 = '';
                if (count($timeParsed) === 2) {
                    $start24 = date('H:i', strtotime(trim($timeParsed[0])));
                    $end24   = date('H:i', strtotime(trim($timeParsed[1])));
                }
                if (!$start24 || $start24 === '00:00') continue;

                // Process each venue column
                foreach ($venues as $colIdx => $venue) {
                    $cellValue = trim($row[$colIdx] ?? '');
                    if (empty($cellValue)) continue;

                    // Extract course code: first word(s) matching a code pattern (e.g. "ICT 2101")
                    $courseCode = '';
                    if (preg_match('/^([A-Z]{2,4}\s*\d{3,4})/i', $cellValue, $m)) {
                        $courseCode = strtoupper(preg_replace('/\s+/', ' ', trim($m[1])));
                    } else {
                        // Fall back: use full cell but truncate to 20 chars
                        $courseCode = substr($cellValue, 0, 20);
                    }
                    if (empty($courseCode)) continue;

                    // Duplicate check
                    $checkStmt->execute([$examType, $courseCode, $examDate, $start24]);
                    if ($checkStmt->fetchColumn() > 0) { $skipCount++; continue; }

                    $properDay = ucfirst($dayName); // Monday, Tuesday, etc.
                    $insertStmt->execute([$examType, $courseCode, $properDay, $examDate, $start24, $end24, $venue, $globalYear]);
                    $importCount++;
                }
            }
            fclose($handle);

            $skipMsg = $skipCount > 0 ? " ($skipCount duplicate(s) skipped)" : '';
            if ($importCount > 0) {
                $msg = '<div class="alert success" style="display:block">Successfully imported <strong>' . $importCount . '</strong> slot(s)!' . $skipMsg . '</div>';
            } else {
                $msg = '<div class="alert error" style="display:block">No slots imported. Check: (1) Week start date is set, (2) CSV has header row with "Day" and "Time" columns, (3) Course cells contain codes like "ICT 2101".' . $skipMsg . '</div>';
            }
        } catch (Exception $e) {
            $msg = '<div class="alert error" style="display:block">Import Error: ' . $e->getMessage() . '</div>';
        }
    } else {
        $msg = '<div class="alert error" style="display:block">Please select a valid CSV file.</div>';
    }
}

// Birthday feature
require_once '../includes/birthday_helper.php';
$adminId = $user['id'] ?? $_SESSION['user_id'];
$todaysBirthdays = getTodaysBirthdays($pdo, $adminId);
$myBirthday = isBirthdayToday($pdo, $adminId);
$myBirthdayWishes = $myBirthday ? getBirthdayWishes($pdo, $adminId) : [];
$myBirthdayWishCount = count($myBirthdayWishes);
$hasAlreadyWishedMap = [];
foreach ($todaysBirthdays as $bp) {
    $hasAlreadyWishedMap[$bp['user_id']] = hasAlreadyWished($pdo, $adminId, $bp['user_id']);
}


include '../templates/header.php';
echo '<link rel="stylesheet" href="' . $schools_css . '">';
echo '<link rel="stylesheet" href="../assets/css/birthday.css?v=' . time() . '">';
echo '<style>
    .student-name-link { 
        cursor: pointer; 
        color: var(--primary); 
        font-weight: 600; 
        transition: color 0.2s;
        text-decoration: none;
    }
    .student-name-link:hover { 
        color: #2b6cb0; 
        text-decoration: underline; 
    }
    #view-student-modal .modal-content {
        max-width: 850px;
        width: 90%;
    }
    #view-student-results-container .data-table tr:hover {
        background-color: #f7fafc;
    }
    /* Make sidebar scrollable */
    .sidebar {
        overflow-y: auto;
        max-height: 100vh;
        scrollbar-width: thin;
        scrollbar-color: rgba(255,255,255,0.2) transparent;
    }
    .sidebar::-webkit-scrollbar {
        width: 6px;
    }
    .sidebar::-webkit-scrollbar-thumb {
        background: rgba(255,255,255,0.2);
        border-radius: 3px;
    }
    /* Ensure timetable section is scrollable if table is large */
    .table-container {
        overflow-x: auto;
        -webkit-overflow-scrolling: touch;
    }
</style>';
include '../templates/sidebar_admin.php';
?>

<!-- Main Content -->
<div class="main-content" id="mainContent">
    <!-- Top Bar -->
    <div class="top-bar">
        <link rel="stylesheet" href="../assets/css/search.css">
        <div class="page-title">
            <img src="../assets/images/CATUC_LOGO.webp" alt="CATUC Logo" style="height: 30px; margin-right: 10px; vertical-align: middle;">
            <span><?php 
                $titles = [
                    'dashboard.php' => 'Admin dashboard.php',
                    'students' => 'Manage Students',
                    'staff' => 'Manage Staff',
                    'courses' => 'Manage Courses',
                    'schools' => 'Schools & Faculties',
                    'results' => 'System Results',
                    'announcements' => 'Manage Announcements',
                    'apps' => 'App Management',
                    'developer_applications' => 'Developer Applications',
                    'system' => 'System Settings'
                ];
                echo $titles[$section] ?? 'Admin dashboard.php';
            ?></span>
        </div>



        <div class="user-actions">
            <a href="../logout.php" class="btn btn-logout">
                <i class="fas fa-sign-out-alt"></i>
                Logout
            </a>
        </div>
    </div>

    <?php if ($section === 'dashboard.php'): ?>
    <!-- Dashboard Section -->
    <div id="dashboard-section" class="dashboard-content active">
        <div class="welcome-section">
            <div style="display:flex; justify-content:space-between; align-items:flex-start; flex-wrap:wrap; gap:20px;">
                <div>
                    <div class="welcome-title">
                        <i class="fas fa-user-shield"></i>
                        Welcome, <?php echo htmlspecialchars($user['first_name']); ?>!
                    </div>
                    <div class="welcome-subtitle">
                        System Administrator Portal: Manage users, departments, courses, and site-wide announcements.
                    </div>
                </div>
                
                <form method="GET" action="dashboard.php" class="dashboard-filter" style="display:flex; gap:10px; align-items:center; background: rgba(255,255,255,0.1); padding: 10px; border-radius: 12px; backdrop-filter: blur(5px);">
                    <input type="hidden" name="section" value="dashboard.php">
                    <select name="year" onchange="this.form.submit()" style="padding: 8px 12px; border-radius: 8px; border: 1px solid rgba(255,255,255,0.2); background: white; font-size: 0.9rem; font-weight: 600; color: var(--primary);">
                        <?php foreach ($years as $y): ?>
                            <option value="<?= htmlspecialchars($y) ?>" <?= $filterYear === $y ? 'selected' : '' ?>><?= htmlspecialchars($y) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <select name="sem" onchange="this.form.submit()" style="padding: 8px 12px; border-radius: 8px; border: 1px solid rgba(255,255,255,0.2); background: white; font-size: 0.9rem; font-weight: 600; color: var(--primary);">
                        <?php foreach (['First', 'Second'] as $s): ?>
                            <option value="<?= $s ?>" <?= $filterSem === $s ? 'selected' : '' ?>><?= $s ?> Sem</option>
                        <?php endforeach; ?>
                    </select>
                </form>
            </div>

            <div class="quick-stats">
                <div class="stat-card">
                    <div class="stat-value"><?php echo number_format($stats['students']); ?></div>
                    <div class="stat-label">Total Students</div>
                </div>
                <div class="stat-card">
                    <div class="stat-value"><?php echo number_format($stats['staff']); ?></div>
                    <div class="stat-label">Staff Members</div>
                </div>
                <div class="stat-card">
                    <div class="stat-value"><?php echo number_format($stats['courses']); ?></div>
                    <div class="stat-label">Courses</div>
                </div>
                <?php
                $pendingDevs = $pdo->query("SELECT COUNT(*) FROM developer_applications WHERE status = 'pending'")->fetchColumn();
                if ($pendingDevs > 0): ?>
                    <a href="dashboard.php?section=developer_applications" class="stat-card" style="background:#fffaf0; border:1px solid #feebc8; text-decoration:none;">
                        <div class="stat-value" style="color:#c05621;"><?php echo $pendingDevs; ?></div>
                        <div class="stat-label">Pending Dev Apps</div>
                    </a>
                <?php endif; ?>

                <?php
                $pendingApps = $pdo->query("SELECT COUNT(*) FROM apps WHERE approval_status = 'pending'")->fetchColumn();
                if ($pendingApps > 0): ?>
                    <a href="dashboard.php?section=apps" class="stat-card" style="background:#f0fff4; border:1px solid #c6f6d5; text-decoration:none;">
                        <div class="stat-value" style="color:#2f855a;"><?php echo $pendingApps; ?></div>
                        <div class="stat-label">Pending Review Apps</div>
                    </a>
                <?php endif; ?>
            </div>
        </div>

        <div class="cards-grid">
            <a href="dashboard.php?section=students" class="info-card" style="text-decoration: none; color: inherit;">
                <div class="card-title">
                    <i class="fas fa-users"></i>
                    Student Management
                </div>
                <div class="card-content">
                    Register new students, view student records, update information, and manage student accounts.
                </div>
            </a>

            <a href="dashboard.php?section=staff" class="info-card" style="text-decoration: none; color: inherit;">
                <div class="card-title">
                    <i class="fas fa-user-tie"></i>
                    Staff Management
                </div>
                <div class="card-content">
                    Create staff accounts, manage permissions, and monitor staff activity.
                </div>
            </a>

            <a href="dashboard.php?section=courses" class="info-card" style="text-decoration: none; color: inherit;">
                <div class="card-title">
                    <i class="fas fa-book"></i>
                    Course Management
                </div>
                <div class="card-content">
                    Add, edit, or remove courses. Set credits, departments, and course requirements.
                </div>
            </a>

            <a href="dashboard.php?section=system" class="info-card" style="text-decoration: none; color: inherit;">
                <div class="card-title">
                    <i class="fas fa-cog"></i>
                    System Configuration
                </div>
                <div class="card-content">
                    Configure system settings, manage academic sessions, and set grading policies.
                </div>
            </a>

            <a href="dashboard.php?section=apps" class="info-card" style="text-decoration: none; color: inherit;">
                <div class="card-title">
                    <i class="fas fa-th"></i>
                    App Management
                </div>
                <div class="card-content">
                    Upload new apps (APKs/IPAs), manage app details, icons, and screenshots for our App Store.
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
    </div>
    <?php endif; ?>

    <?php if ($section === 'students'): ?>
    <!-- Students Section -->
    <div id="students-section" class="dashboard-content active">
        <?php echo $msg; ?>
        <form action="dashboard.php?section=students" method="POST" id="bulk-delete-students-form">
        <div class="section-header">
            <h3 class="section-title">
                <i class="fas fa-users"></i>
                Student List
            </h3>
            <div style="display: flex; gap: 10px; align-items: center;">
                <div class="bulk-actions" style="display: none;">
                    <button type="submit" name="bulk_delete_students" class="btn btn-danger" onclick="return confirm('Are you sure you want to delete the selected students?')">
                        <i class="fas fa-trash"></i> Bulk Delete (<span class="selected-count">0</span>)
                    </button>
                </div>
                <div class="search-box" style="display: flex; gap: 5px;">
                    <input type="text" placeholder="Search by name or matricule..." class="form-control tab-search">
                </div>
                <button type="button" class="btn" data-modal="add-student-modal">
                    <i class="fas fa-plus"></i>
                    Add New Student
                </button>
            </div>
        </div>

        <div class="table-container">
            <table class="data-table">
                <thead>
                    <tr>
                        <th width="40"><input type="checkbox" class="select-all" data-target="student-checkbox"></th>
                        <th>Name</th>
                        <th>Email</th>
                        <th>Matricule</th>
                        <th>Program</th>
                        <th>Department</th>
                        <th>Level</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php
                    try {
                        $stmt = $pdo->query("SELECT u.*, s.*, p.program_name, d.department_name, p.department_id 
                                             FROM users u 
                                             JOIN students s ON u.user_id = s.student_id 
                                             LEFT JOIN programs p ON s.program_id = p.program_id
                                             LEFT JOIN departments d ON p.department_id = d.department_id
                                             WHERE u.role = 'student' 
                                             ORDER BY u.created_at DESC");
                        $students = $stmt->fetchAll();
                        
                        if ($students) {
                            foreach ($students as $student) {
                                echo '<tr>';
                                echo '<td><input type="checkbox" name="student_ids[]" value="'.$student['user_id'].'" class="student-checkbox select-item"></td>';
                                echo '<td><a href="javascript:void(0)" class="student-name-link" data-id="'.$student['user_id'].'">' . htmlspecialchars($student['first_name'] . ' ' . $student['last_name']) . '</a></td>';
                                echo '<td>' . htmlspecialchars($student['email']) . '</td>';
                                echo '<td>' . htmlspecialchars($student['student_number']) . '</td>';
                                echo '<td>' . htmlspecialchars($student['program_name'] ?? 'Unassigned') . '</td>';
                                echo '<td>' . htmlspecialchars($student['department_name'] ?? 'Unassigned') . '</td>';
                                echo '<td>Level ' . htmlspecialchars($student['current_year']) . '</td>';
                                // Status logic: Active if password is set and not the default 'password'
                                $isRegistered = !empty($student['password_hash']) && !password_verify('password', $student['password_hash']);
                                // Note: Since we use password_hash, we can't compare directly to 'password'. 
                                // But usually, if they are newly added, they might have a flag or specific value.
                                // Let's simplify: if it's not the default 'password' (or if we have a registration flag).
                                // For now, let's assume if it exists and is longer than a few chars (hashed).
                                
                                if ($isRegistered && $student['is_active']) {
                                    echo '<td><span style="color: #38a169; font-weight: 500;">Active</span></td>';
                                } else {
                                    echo '<td><span style="color: #e53e3e; font-weight: 500;">Pending</span></td>';
                                }
                                echo '<td>';
                                echo '<button type="button" class="action-btn edit-btn" data-modal="edit-student-modal" 
                                        data-id="'.$student['user_id'].'" 
                                        data-firstname="'.$student['first_name'].'" 
                                        data-lastname="'.$student['last_name'].'" 
                                        data-email="'.$student['email'].'" 
                                        data-matricule="'.$student['student_number'].'"
                                        data-program="'.$student['program_id'].'"
                                        data-dept="'.$student['department_id'].'"
                                        data-level="'.$student['current_year'].'">
                                        <i class="fas fa-edit"></i></button>';
                                echo '<a href="dashboard.php?section=students&reset_password_student=' . $student['user_id'] . '" class="action-btn" title="Reset Password" onclick="return confirm(\'Are you sure you want to reset this student password? They will need to re-register.\')"><i class="fas fa-key"></i></a>';
                                echo '<a href="dashboard.php?section=students&delete_student=' . $student['user_id'] . '" class="action-btn delete-btn" onclick="return confirm(\'Are you sure you want to delete this student?\')"><i class="fas fa-trash"></i></a>';
                                echo '</td>';
                                echo '</tr>';
                            }
                        } else {
                            echo '<tr><td colspan="7" class="loading"><p>No students found.</p></td></tr>';
                        }
                    } catch (PDOException $e) {
                        echo '<tr><td colspan="9" class="loading"><p>Error loading students.</p></td></tr>';
                    }
                    ?>
                </tbody>
            </table>
        </div>
        </form>
    </div>
    <?php elseif ($section === 'staff'): ?>
    <!-- Staff Section -->
    <div id="staff-section" class="dashboard-content active">
        <?php echo $msg; ?>
        <form action="dashboard.php?section=staff" method="POST" id="bulk-delete-staff-form">
        <div class="section-header">
            <h3 class="section-title"><i class="fas fa-chalkboard-teacher"></i> Manage Staff</h3>
            <div style="display:flex;gap:8px;align-items:center;">
                    <?php 
                        $staffSort = $_GET['sort_staff'] ?? 'created_desc'; 
                    ?>
                    <select id="staffSortSelect" style="padding: 6px 12px; border-radius: 8px; border: 1px solid #cbd5e0; background: white; font-size: 0.9rem; font-weight: 600;">
                        <option value="created_desc" <?= $staffSort === 'created_desc' ? 'selected' : '' ?>>Date Created</option>
                        <option value="name_asc" <?= $staffSort === 'name_asc' ? 'selected' : '' ?>>Alphabetical</option>
                        <option value="with_courses" <?= $staffSort === 'with_courses' ? 'selected' : '' ?>>With assigned courses</option>
                        <option value="without_courses" <?= $staffSort === 'without_courses' ? 'selected' : '' ?>>Without assigned course</option>
                    </select>
                    <script>
                        document.getElementById('staffSortSelect').addEventListener('change', function() {
                            window.location.href = 'dashboard.php?section=staff&sort_staff=' + this.value;
                        });
                    </script>
                <div class="bulk-actions" style="display: none;">
                    <button type="submit" name="bulk_delete_staff" class="btn btn-danger" onclick="return confirm('Are you sure you want to delete the selected staff members?')">
                        <i class="fas fa-trash"></i> Bulk Delete (<span class="selected-count">0</span>)
                    </button>
                </div>
                <div class="search-box">
                    <input type="text" placeholder="Search staff..." class="form-control tab-search">
                </div>
                <button type="button" class="btn" data-modal="add-staff-modal"><i class="fas fa-plus"></i> Add New Staff</button>
            </div>
        </div>
        <div class="table-container">
            <table class="data-table">
                <thead>
                    <tr>
                        <th width="40"><input type="checkbox" class="select-all" data-target="staff-checkbox"></th>
                        <th>Name</th><th>ID</th><th>Position</th><th>Status</th><th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php
                    $orderBy = "s.created_at DESC";
                    if ($staffSort === 'name_asc') {
                        $orderBy = "u.first_name ASC, u.last_name ASC";
                    } elseif ($staffSort === 'with_courses') {
                        $orderBy = "(course_count > 0) DESC, u.first_name ASC";
                    } elseif ($staffSort === 'without_courses') {
                        $orderBy = "(course_count = 0) DESC, u.first_name ASC";
                    }

                    try {
                        $stmt = $pdo->prepare("
                            SELECT u.*, s.staff_number, s.position, s.staff_id, f.faculty_name as assigned_faculty_name,
                                (SELECT GROUP_CONCAT(DISTINCT CONCAT(c.course_code, ' - ', c.course_name) ORDER BY c.course_code ASC SEPARATOR '||') 
                                 FROM class_sections cs 
                                 JOIN courses c ON cs.course_id = c.course_id 
                                 WHERE cs.faculty_id = u.user_id AND cs.academic_year = ?) as assigned_courses,
                                (SELECT COUNT(DISTINCT cs2.course_id) 
                                 FROM class_sections cs2 
                                 WHERE cs2.faculty_id = u.user_id AND cs2.academic_year = ?) as course_count
                            FROM users u 
                            JOIN staff s ON u.user_id = s.staff_id 
                            LEFT JOIN faculties f ON u.faculty_id = f.faculty_id
                            ORDER BY $orderBy
                        ");
                        $stmt->execute([$filterYear, $filterYear]);
                        $staff_members = $stmt->fetchAll();
                        foreach ($staff_members as $s): 
                            $course_list = $s['assigned_courses'] ? explode('||', $s['assigned_courses']) : [];
                    ?>
                        <tr class="expandable-row" style="cursor:pointer;" onclick="this.nextElementSibling.classList.toggle('hidden'); this.classList.toggle('active')">
                            <td onclick="event.stopPropagation();">
                                <input type="checkbox" name="staff_ids[]" value="<?php echo $s['staff_id']; ?>" class="staff-checkbox select-item">
                            </td>
                            <td>
                                <i class="fas fa-chevron-right" style="margin-right:8px; font-size:0.8rem; transition: transform 0.2s;"></i>
                                <?php echo htmlspecialchars($s['first_name'] . ' ' . $s['last_name']); ?>
                            </td>
                            <td><?php echo htmlspecialchars($s['staff_number']); ?></td>
                            <td>
                               <?php echo htmlspecialchars($s['position']); ?>
                               <?php if ($s['position'] === 'E.A' && $s['assigned_faculty_name']): ?>
                                   <br><small style="color:var(--primary); font-weight:600;">(<?php echo htmlspecialchars($s['assigned_faculty_name']); ?>)</small>
                               <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($s['needs_password_reset'] == 0): ?>
                                    <span style="background:#48bb78; color:white; padding:4px 8px; border-radius:12px; font-size:0.8rem; font-weight:600;"><i class="fas fa-check-circle"></i> Active</span>
                                <?php else: ?>
                                    <span style="background:#ed8936; color:white; padding:4px 8px; border-radius:12px; font-size:0.8rem; font-weight:600;"><i class="fas fa-clock"></i> Pending</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <a href="dashboard.php?section=staff&delete_staff=<?php echo $s['staff_id']; ?>" 
                                   class="action-btn delete-btn" 
                                   onclick="event.stopPropagation(); return confirm('Delete this staff member? This cannot be undone.')">
                                    <i class="fas fa-trash"></i>
                                </a>
                                <button type="button" class="action-btn edit-btn" 
                                        onclick='event.stopPropagation(); fillEditStaffModal(<?php echo json_encode($s); ?>)' 
                                        data-modal="edit-staff-modal" title="Edit Staff">
                                    <i class="fas fa-edit"></i>
                                </button>
                                <a href="dashboard.php?section=staff&reset_password_staff=<?php echo $s['staff_id']; ?>" 
                                   class="action-btn" 
                                   title="Reset Password"
                                   onclick="event.stopPropagation(); return confirm('Reset this staff member\'s password to \'password\'? They will be prompted to change it.')">
                                    <i class="fas fa-key"></i>
                                </a>
                            </td>
                        </tr>
                        <tr class="details-row hidden" style="background: #f8fafc;">
                            <td colspan="7" style="padding: 15px 40px !important;">
                                <div style="font-weight: 600; margin-bottom: 8px; color: var(--primary); font-size: 0.85rem;">Assigned Courses:</div>
                                <?php if ($course_list): ?>
                                    <ul style="margin: 0; padding-left: 20px; font-size: 0.9rem;">
                                        <?php foreach ($course_list as $cl): ?>
                                            <li style="margin-bottom: 4px;"><?php echo htmlspecialchars($cl); ?></li>
                                        <?php endforeach; ?>
                                    </ul>
                                <?php else: ?>
                                    <span style="color: #a0aec0; font-size: 0.85rem;">No courses assigned.</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach;
                    } catch (PDOException $e) {
                        echo '<tr><td colspan="6"><div class="alert error" style="display:block;">SQL Error: ' . htmlspecialchars($e->getMessage()) . '</div></td></tr>';
                    }
                    ?>
                </tbody>
            </table>
        </div>
        </form>
    </div>

    <?php elseif ($section === 'courses'): ?>
    <!-- Courses Section -->
    <div id="courses-section" class="dashboard-content active">
        <?php echo $msg; ?>
        <form action="dashboard.php?section=courses" method="POST" id="bulk-delete-courses-form">
        <div class="section-header">
            <h3 class="section-title"><i class="fas fa-book"></i> Courses</h3>
            <div style="display:flex;gap:8px;align-items:center;">
                <form method="GET" action="dashboard.php" style="display:flex; gap:10px; align-items:center; margin-right:10px;">
                    <input type="hidden" name="section" value="courses">
                    <select name="year" onchange="this.form.submit()" style="padding: 6px 12px; border-radius: 8px; border: 1px solid #cbd5e0; background: white; font-size: 0.9rem; font-weight: 600;">
                        <?php foreach ($years as $y): ?>
                            <option value="<?= htmlspecialchars($y) ?>" <?= $filterYear === $y ? 'selected' : '' ?>><?= htmlspecialchars($y) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <select name="sem" onchange="this.form.submit()" style="padding: 6px 12px; border-radius: 8px; border: 1px solid #cbd5e0; background: white; font-size: 0.9rem; font-weight: 600;">
                        <?php foreach (['First', 'Second'] as $s): ?>
                            <option value="<?= $s ?>" <?= $filterSem === $s ? 'selected' : '' ?>><?= $s ?> Sem</option>
                        <?php endforeach; ?>
                    </select>
                </form>
                <div class="bulk-actions" style="display: none;">
                    <button type="submit" name="bulk_delete_courses" class="btn btn-danger" onclick="return confirm('Are you sure you want to delete the selected courses?')">
                        <i class="fas fa-trash"></i> Bulk Delete (<span class="selected-count">0</span>)
                    </button>
                </div>
                <div class="search-box">
                    <input type="text" placeholder="Search courses..." class="form-control tab-search">
                </div>
                <button type="button" class="btn" data-modal="assign-course-modal"><i class="fas fa-link"></i> Assign to Lecturer</button>
                <button type="button" class="btn" data-modal="add-course-modal"><i class="fas fa-plus"></i> Add Course</button>
            </div>
        </div>
        <div class="table-container">
            <table class="data-table">
                <thead>
                    <tr>
                        <th width="40"><input type="checkbox" class="select-all" data-target="course-checkbox"></th>
                        <th>Code</th><th>Name</th><th>Faculty</th><th>Credits</th><th>Level</th><th>Session</th><th>Semester</th><th>Programs</th><th>Assigned Lecturer</th><th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php
                    $stmt = $pdo->prepare("
                        SELECT c.*, f.faculty_name,
                            GROUP_CONCAT(DISTINCT CONCAT(u.first_name,' ',u.last_name) SEPARATOR ', ') as lecturers,
                            GROUP_CONCAT(DISTINCT p.program_name SEPARATOR ', ') as programs
                        FROM courses c
                        LEFT JOIN faculties f ON c.faculty_id = f.faculty_id
                        LEFT JOIN class_sections cs ON c.course_id = cs.course_id AND cs.academic_year = ? 
                            AND (cs.semester = ? OR (cs.semester = 'First' AND ? = '1') OR (cs.semester = 'Second' AND ? = '2') OR (cs.semester = '1' AND ? = 'First') OR (cs.semester = '2' AND ? = 'Second'))
                        LEFT JOIN users u ON cs.faculty_id = u.user_id
                        LEFT JOIN course_programs cp ON c.course_id = cp.course_id
                        LEFT JOIN programs p ON cp.program_id = p.program_id
                        GROUP BY c.course_id
                        ORDER BY c.course_code
                    ");
                    $stmt->execute([$filterYear, $filterSem, $filterSem, $filterSem, $filterSem, $filterSem]);
                    $courses = $stmt->fetchAll();
                    foreach ($courses as $c): ?>
                        <tr>
                            <td><input type="checkbox" name="course_ids[]" value="<?php echo $c['course_id']; ?>" class="course-checkbox select-item"></td>
                            <td><?php echo htmlspecialchars($c['course_code']); ?></td>
                            <td><?php echo htmlspecialchars($c['course_name']); ?></td>
                            <td><?php echo htmlspecialchars($c['faculty_name'] ?? 'N/A'); ?></td>
                            <td><?php echo $c['credits']; ?></td>
                            <td><?php echo $c['course_level'] ?: '-'; ?></td>
                            <td><?php $ay=$c['academic_year']; echo $ay ? htmlspecialchars($ay) : '-'; ?></td>
                            <td><?php echo htmlspecialchars($c['semester']); ?></td>
                            <td><?php echo $c['programs'] ? htmlspecialchars($c['programs']) : '<span style="color:#a0aec0;">None</span>'; ?></td>
                            <td><?php echo $c['lecturers'] ? htmlspecialchars($c['lecturers']) : '<span style="color:#a0aec0;">Unassigned</span>'; ?></td>
                            <td>
                                <div style="display: flex; gap: 5px;">
                                    <button type="button" class="action-btn edit-btn" onclick='fillEditCourseModal(<?php echo json_encode($c); ?>)' data-modal="edit-course-modal" title="Edit Course">
                                        <i class="fas fa-edit"></i>
                                    </button>
                                    <a href="dashboard.php?section=courses&delete_course=<?php echo $c['course_id']; ?>" class="action-btn delete-btn" onclick="return confirm('Delete course and all related sections/enrollments?')" title="Delete Course">
                                        <i class="fas fa-trash"></i>
                                    </a>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        </form>
    </div>

    <?php elseif ($section === 'results'): ?>
    <!-- Results Section -->
    <div id="results-section" class="dashboard-content active">
        <?php echo $msg; ?>
        <form action="dashboard.php?section=results" method="POST" id="bulk-delete-results-form">
        <div class="section-header">
            <h3 class="section-title"><i class="fas fa-chart-bar"></i> System Results</h3>
            <div style="display:flex;gap:15px;align-items:center;">
                <form method="GET" action="dashboard.php" style="display:flex; gap:10px; align-items:center;">
                    <input type="hidden" name="section" value="results">
                    <select name="year" onchange="this.form.submit()" style="padding: 6px 12px; border-radius: 8px; border: 1px solid #cbd5e0; background: white; font-size: 0.9rem; font-weight: 600;">
                        <?php foreach ($years as $y): ?>
                            <option value="<?= htmlspecialchars($y) ?>" <?= $filterYear === $y ? 'selected' : '' ?>><?= htmlspecialchars($y) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <select name="sem" onchange="this.form.submit()" style="padding: 6px 12px; border-radius: 8px; border: 1px solid #cbd5e0; background: white; font-size: 0.9rem; font-weight: 600;">
                        <?php foreach (['First', 'Second'] as $s): ?>
                            <option value="<?= $s ?>" <?= $filterSem === $s ? 'selected' : '' ?>><?= $s ?> Sem</option>
                        <?php endforeach; ?>
                    </select>
                </form>
                <div class="bulk-actions" style="display: none;">
                    <button type="submit" name="bulk_delete_results" class="btn btn-danger" onclick="return confirm('Are you sure you want to delete the selected results?')">
                        <i class="fas fa-trash"></i> Bulk Delete (<span class="selected-count">0</span>)
                    </button>
                </div>
                <div class="search-box">
                    <input type="text" placeholder="Search results..." class="form-control tab-search">
                </div>
            </div>
        </div>
        <div class="table-container">
            <table class="data-table">
                <thead>
                    <tr>
                        <th width="40"><input type="checkbox" class="select-all" data-target="result-checkbox"></th>
                        <th>Student</th><th>Matricule</th><th>Course</th><th>Grade</th><th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php
                    $stmt = $pdo->prepare("
                        SELECT u.first_name, u.last_name, s.student_number, c.course_name, e.grade, e.enrollment_status, e.enrollment_id
                        FROM enrollments e
                        JOIN students s ON e.student_id = s.student_id
                        JOIN users u ON s.student_id = u.user_id
                        JOIN class_sections cs ON e.section_id = cs.section_id
                        JOIN courses c ON cs.course_id = c.course_id
                        WHERE cs.academic_year = ? AND cs.semester = ?
                        ORDER BY e.created_at DESC
                    ");
                    $stmt->execute([$filterYear, $filterSem]);
                    $results = $stmt->fetchAll();
                    foreach ($results as $r): ?>
                        <tr>
                            <td><input type="checkbox" name="result_ids[]" value="<?php echo $r['enrollment_id']; ?>" class="result-checkbox select-item"></td>
                            <td><?php echo htmlspecialchars($r['first_name'] . ' ' . $r['last_name']); ?></td>
                            <td><?php echo htmlspecialchars($r['student_number']); ?></td>
                            <td><?php echo htmlspecialchars($r['course_name']); ?></td>
                            <td><strong><?php echo $r['grade'] ?: 'N/A'; ?></strong></td>
                            <td><?php echo ucfirst($r['enrollment_status']); ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        </form>
    </div>
    <?php elseif ($section === 'announcements'): ?>
    <!-- Announcements Section -->
    <div id="announcements-section" class="dashboard-content active">
        <?php echo $msg; ?>
        <form action="dashboard.php?section=announcements" method="POST" id="bulk-delete-announcements-form">
        <div class="section-header">
            <h3 class="section-title"><i class="fas fa-bullhorn"></i> Announcements</h3>
            <div style="display:flex;gap:8px;align-items:center;">
                <div class="bulk-actions" style="display: none;">
                    <button type="submit" name="bulk_delete_announcements" class="btn btn-danger" onclick="return confirm('Are you sure you want to delete the selected announcements?')">
                        <i class="fas fa-trash"></i> Bulk Delete (<span class="selected-count">0</span>)
                    </button>
                </div>
                <button type="button" class="btn" data-modal="add-announcement-modal"><i class="fas fa-plus"></i> New Announcement</button>
            </div>
        </div>
        <div class="table-container">
            <table class="data-table">
                <thead>
                    <tr>
                        <th width="40"><input type="checkbox" class="select-all" data-target="announcement-checkbox"></th>
                        <th>Title</th><th>Created</th><th>Status</th><th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php
                    $anns = $pdo->query("SELECT * FROM announcements ORDER BY created_at DESC")->fetchAll();
                    foreach ($anns as $ann): ?>
                        <tr>
                            <td><input type="checkbox" name="announcement_ids[]" value="<?php echo $ann['announcement_id']; ?>" class="announcement-checkbox select-item"></td>
                            <td><?php echo htmlspecialchars($ann['title']); ?></td>
                            <td><?php echo date('M d, Y', strtotime($ann['created_at'])); ?></td>
                            <td>
                                <?php if ($ann['is_published']): ?>
                                    <span style="color:#38a169;font-weight:600;">Published</span>
                                <?php else: ?>
                                    <span style="color:#e53e3e;font-weight:600;">Draft</span>
                                <?php endif; ?>
                            </td>
                            <td style="display:flex;gap:6px;">
                                <button type="button" class="action-btn edit-btn" title="Edit Content" 
                                        onclick='fillEditAnnouncementModal(<?php echo json_encode($ann); ?>)'>
                                    <i class="fas fa-edit"></i>
                                </button>
                                <a href="dashboard.php?section=announcements&toggle_ann=<?php echo $ann['announcement_id']; ?>" class="action-btn" style="background:#edf2f7; color:#4a5568;" title="Toggle Publish">
                                    <i class="fas fa-toggle-<?php echo $ann['is_published'] ? 'on' : 'off'; ?>"></i>
                                </a>
                                <a href="dashboard.php?section=announcements&delete_ann=<?php echo $ann['announcement_id']; ?>" class="action-btn delete-btn" onclick="return confirm('Delete this announcement?')" title="Delete">
                                    <i class="fas fa-trash"></i>
                                </a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        </form>
    </div>

    <?php elseif ($section === 'apps'): ?>
    <!-- App Management Section -->
    <div id="apps-section" class="dashboard-content active">
        <?php echo $msg; ?>
        <div class="section-header">
            <h3 class="section-title"><i class="fas fa-th"></i> App Management</h3>
            <div style="display:flex; gap:10px; align-items:center;">
                <button type="button" class="btn" onclick="document.getElementById('add-app-modal').style.display='flex'">
                    <i class="fas fa-plus"></i> Add New App
                </button>
            </div>
        </div>

        <div class="table-container">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Icon</th>
                        <th>Name</th>
                        <th>Category</th>
                        <th>Platforms</th>
                        <th>Rating</th>
                        <th>Downloads</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php
                    $apps = $pdo->query("SELECT * FROM apps ORDER BY created_at DESC")->fetchAll();
                    if ($apps):
                        foreach ($apps as $app): ?>
                            <tr>
                                <td>
                                    <?php if ($app['icon_path']): ?>
                                        <img src="../<?php echo htmlspecialchars($app['icon_path']); ?>" alt="" style="width:32px; height:32px; border-radius:8px; object-fit:cover;">
                                    <?php else: ?>
                                        <div style="width:32px; height:32px; border-radius:8px; background:<?php echo $app['color_code']; ?>; display:flex; align-items:center; justify-content:center; color:white;">
                                            <i class="<?php echo $app['font_awesome_icon']; ?>" style="font-size:0.9rem;"></i>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td><strong><?php echo htmlspecialchars($app['name']); ?></strong></td>
                                <td><?php echo htmlspecialchars($app['category']); ?></td>
                                <td>
                                    <div style="display:flex; gap:8px; font-size:1.1rem;">
                                        <i class="fab fa-android" style="color: <?php echo $app['apk_path'] ? '#3ddc84' : '#cbd5e0'; ?>;" title="Android"></i>
                                        <i class="fab fa-apple" style="color: <?php echo $app['ipa_path'] ? '#000000' : '#cbd5e0'; ?>;" title="iOS"></i>
                                    </div>
                                </td>
                                <td><i class="fas fa-star" style="color:#ecc94b;"></i> <?php echo $app['rating']; ?></td>
                                <td><?php 
                                    $dc = $app['downloads_count'] ?? '0';
                                    echo is_numeric($dc) ? number_format((float)$dc) : htmlspecialchars($dc); 
                                ?></td>
                                <td>
                                    <?php 
                                    $approval = $app['approval_status'] ?? 'pending';
                                    if ($approval === 'approved'): ?>
                                        <span style="color:#38a169; font-weight:600;"><i class="fas fa-check-circle"></i> Approved</span>
                                    <?php elseif ($approval === 'rejected'): ?>
                                        <span style="color:#e53e3e; font-weight:600;"><i class="fas fa-times-circle"></i> Rejected</span>
                                    <?php else: ?>
                                        <span style="color:#ecc94b; font-weight:600;"><i class="fas fa-clock"></i> Pending Review</span>
                                    <?php endif; ?>
                                    
                                    <div style="font-size: 0.75rem; color: #718096; margin-top: 4px;">
                                        <?php if ($app['is_published']): ?>
                                            <i class="fas fa-eye"></i> Developer: Published
                                        <?php else: ?>
                                            <i class="fas fa-eye-slash"></i> Developer: Draft
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td>
                                    <div style="display:flex; gap:5px;">
                                        <?php if (($app['approval_status'] ?? '') === 'pending'): ?>
                                            <a href="dashboard.php?approve_app=<?php echo $app['app_id']; ?>" class="action-btn" style="background:#38a169; color:white;" title="Approve" onclick="return confirm('Approve this application?')">
                                                <i class="fas fa-check"></i>
                                            </a>
                                            <button type="button" class="action-btn" style="background:#e53e3e; color:white;" title="Reject" onclick="openRejectModal('<?php echo $app['app_id']; ?>')">
                                                <i class="fas fa-times"></i>
                                            </button>
                                        <?php endif; ?>
                                        <button type="button" class="action-btn edit-btn" onclick='fillEditAppModal(<?php echo json_encode($app); ?>)' title="Edit App">
                                            <i class="fas fa-edit"></i>
                                        </button>
                                        <a href="dashboard.php?section=apps&delete_app=<?php echo $app['app_id']; ?>" class="action-btn delete-btn" onclick="return confirm('Delete this app?')" title="Delete App">
                                            <i class="fas fa-trash"></i>
                                        </a>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach;
                    else: ?>
                        <tr><td colspan="7" style="text-align:center; padding:40px; color:#718096;">No apps found. Click "Add New App" to create one.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <?php elseif ($section === 'developer_applications'): ?>
    <!-- Developer Applications Section -->
    <div id="developer-apps-section" class="dashboard-content active">
        <?php echo $msg; ?>
        <div class="section-header">
            <h3 class="section-title"><i class="fas fa-file-invoice"></i> Developer Applications</h3>
            <div style="display:flex;gap:15px;align-items:center;">
                <div class="search-box">
                    <input type="text" placeholder="Search developers..." class="form-control tab-search">
                </div>
            </div>
        </div>

        <div class="table-container">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>User</th>
                        <th>Applied At</th>
                        <th>Reason</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php
                    $stmtApps = $pdo->query("SELECT da.*, u.first_name, u.last_name, u.email FROM developer_applications da JOIN users u ON da.user_id = u.user_id ORDER BY applied_at DESC");
                    $devApps = $stmtApps->fetchAll();
                    if ($devApps):
                        foreach ($devApps as $dapp): ?>
                            <tr>
                                <td>
                                    <strong><?php echo htmlspecialchars($dapp['first_name'] . ' ' . $dapp['last_name']); ?></strong><br>
                                    <small><?php echo htmlspecialchars($dapp['email']); ?></small>
                                </td>
                                <td><?php echo date('M d, Y H:i', strtotime($dapp['applied_at'])); ?></td>
                                <td><div style="max-width: 300px; white-space: normal;"><?php echo htmlspecialchars($dapp['reason']); ?></div></td>
                                <td>
                                    <?php if ($dapp['status'] === 'pending'): ?>
                                        <span style="color:#ed8936; font-weight:600;">Pending</span>
                                    <?php elseif ($dapp['status'] === 'approved'): ?>
                                        <span style="color:#38a169; font-weight:600;">Approved</span>
                                    <?php else: ?>
                                        <span style="color:#e53e3e; font-weight:600;">Rejected</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($dapp['status'] === 'pending'): ?>
                                        <div style="display:flex; gap:5px; height: 32px; align-items: center;">
                                            <a href="dashboard.php?approve_developer=<?php echo $dapp['application_id']; ?>" class="action-btn" style="background:#38a169; color:white;" title="Approve" onclick="return confirm('Approve this user as a developer?')">
                                                <i class="fas fa-check"></i>
                                            </a>
                                            <a href="dashboard.php?reject_developer=<?php echo $dapp['application_id']; ?>" class="action-btn" style="background:#e53e3e; color:white;" title="Reject" onclick="return confirm('Reject this developer application?')">
                                                <i class="fas fa-times"></i>
                                            </a>
                                            <a href="dashboard.php?delete_developer_app=<?php echo $dapp['application_id']; ?>" class="action-btn delete-btn" title="Delete" onclick="return confirm('Delete this application entirely?')">
                                                <i class="fas fa-trash"></i>
                                            </a>
                                        </div>
                                    <?php elseif ($dapp['status'] === 'approved'): ?>
                                        <div style="display:flex; gap:5px; height: 32px; align-items: center;">
                                            <a href="dashboard.php?deactivate_developer=<?php echo $dapp['application_id']; ?>" class="action-btn" style="background:#ecc94b; color:white;" title="Deactivate" onclick="return confirm('Deactivate this developer?')">
                                                <i class="fas fa-ban"></i>
                                            </a>
                                            <a href="dashboard.php?delete_developer_app=<?php echo $dapp['application_id']; ?>" class="action-btn delete-btn" title="Delete" onclick="return confirm('Delete this application entirely?')">
                                                <i class="fas fa-trash"></i>
                                            </a>
                                        </div>
                                    <?php else: ?>
                                        <div style="display:flex; gap:5px; height: 32px; align-items: center;">
                                            <a href="dashboard.php?delete_developer_app=<?php echo $dapp['application_id']; ?>" class="action-btn delete-btn" title="Delete" onclick="return confirm('Delete this application entirely?')">
                                                <i class="fas fa-trash"></i>
                                            </a>
                                        </div>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach;
                    else: ?>
                        <tr><td colspan="5" style="text-align:center; padding:40px; color:#718096;">No applications yet.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <?php elseif ($section === 'schools'): ?>
    <!-- Schools & Faculties Section -->
    <div id="schools-section" class="dashboard-content active">
        <?php
        $selected_faculty_id = $_GET['faculty_id'] ?? null;
        $selected_level = $_GET['level'] ?? null;
        $active_tab = $_GET['tab'] ?? 'students';
        $current_session = $globalYear;
        $current_semester = $globalSem;
        ?>

        <div class="section-header">
            <h3 class="section-title">
                <i class="fas fa-university"></i>
                <a href="dashboard.php?section=schools" style="text-decoration:none; color:inherit;">Schools</a>
                <?php if ($selected_faculty_id): 
                    $fname = $pdo->query("SELECT faculty_name FROM faculties WHERE faculty_id = '$selected_faculty_id'")->fetchColumn();
                ?>
                    <i class="fas fa-chevron-right" style="font-size: 0.8rem; margin: 0 10px;"></i>
                    <a href="dashboard.php?section=schools&faculty_id=<?php echo $selected_faculty_id; ?>" style="text-decoration:none; color:inherit;"><?php echo htmlspecialchars($fname); ?></a>
                <?php endif; ?>
                <?php if ($selected_level): ?>
                    <i class="fas fa-chevron-right" style="font-size: 0.8rem; margin: 0 10px;"></i>
                    Level <?php echo $selected_level; ?>
                <?php endif; ?>
            </h3>
        </div>

        <?php if (!$selected_faculty_id): ?>
            <!-- View 1: List of Faculties -->
            <div class="schools-grid">
                <?php foreach ($all_faculties as $f): 
                    $dept_count = $pdo->query("SELECT COUNT(*) FROM departments WHERE faculty_id = '{$f['faculty_id']}'")->fetchColumn();
                    $stu_count = $pdo->query("SELECT COUNT(*) FROM students s JOIN programs p ON s.program_id = p.program_id JOIN departments d ON p.department_id = d.department_id WHERE d.faculty_id = '{$f['faculty_id']}'")->fetchColumn();
                ?>
                    <a href="dashboard.php?section=schools&faculty_id=<?php echo $f['faculty_id']; ?>" class="school-card">
                        <i class="fas fa-graduation-cap"></i>
                        <h4><?php echo htmlspecialchars($f['faculty_name']); ?></h4>
                        <div class="stats">
                            <span><i class="fas fa-building" style="font-size:0.9rem;"></i> <?php echo $dept_count; ?> Depts</span>
                            <span><i class="fas fa-user-graduate" style="font-size:0.9rem;"></i> <?php echo $stu_count; ?> Students</span>
                        </div>
                    </a>
                <?php endforeach; ?>
            </div>

        <?php else: ?>
            <!-- View 2 & 3: Faculty Drill-down -->
            <div class="level-tabs">
                <?php for($i=1; $i<=4; $i++): ?>
                    <a href="dashboard.php?section=schools&faculty_id=<?php echo $selected_faculty_id; ?>&level=<?php echo $i; ?>&tab=<?php echo $active_tab; ?>" 
                       class="level-tab <?php echo ($selected_level == $i) ? 'active' : ''; ?>">
                        Level <?php echo $i; ?>
                    </a>
                <?php endfor; ?>
            </div>

            <?php if ($selected_level): ?>
                <?php
                // Fetch stats for this level
                $level_students_count = $pdo->query("SELECT COUNT(*) FROM students s 
                    JOIN programs p ON s.program_id = p.program_id 
                    JOIN departments d ON p.department_id = d.department_id 
                    WHERE d.faculty_id = '$selected_faculty_id' AND s.current_year = $selected_level")->fetchColumn();

                $level_courses_count = $pdo->query("SELECT COUNT(*) FROM courses 
                    WHERE faculty_id = '$selected_faculty_id' AND course_level = $selected_level")->fetchColumn();
                ?>

                <div class="level-header">
                    <div class="level-stats">
                        <div class="l-stat-item">
                            <div class="l-stat-value"><?php echo $level_students_count; ?></div>
                            <div class="l-stat-label">Students</div>
                        </div>
                        <div class="l-stat-item">
                            <div class="l-stat-value"><?php echo $level_courses_count; ?></div>
                            <div class="l-stat-label">Courses</div>
                        </div>
                    </div>
                </div>

                <div class="sub-tabs">
                    <a href="dashboard.php?section=schools&faculty_id=<?php echo $selected_faculty_id; ?>&level=<?php echo $selected_level; ?>&tab=students" 
                       class="sub-tab <?php echo ($active_tab == 'students') ? 'active' : ''; ?>">Students</a>
                    <a href="dashboard.php?section=schools&faculty_id=<?php echo $selected_faculty_id; ?>&level=<?php echo $selected_level; ?>&tab=courses" 
                       class="sub-tab <?php echo ($active_tab == 'courses') ? 'active' : ''; ?>">Courses</a>
                </div>

                <div class="table-container">
                    <?php if ($active_tab == 'students'): ?>
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th>Name</th>
                                    <th>Matricule</th>
                                    <th>Program</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php
                                $stmt = $pdo->query("SELECT u.first_name, u.last_name, s.student_number, p.program_name, u.is_active 
                                    FROM users u 
                                    JOIN students s ON u.user_id = s.student_id 
                                    LEFT JOIN programs p ON s.program_id = p.program_id 
                                    JOIN departments d ON p.department_id = d.department_id 
                                    WHERE d.faculty_id = '$selected_faculty_id' AND s.current_year = $selected_level
                                    ORDER BY u.last_name, u.first_name");
                                while ($row = $stmt->fetch()): ?>
                                    <tr>
                                        <td><?php echo htmlspecialchars($row['first_name'] . ' ' . $row['last_name']); ?></td>
                                        <td><?php echo htmlspecialchars($row['student_number']); ?></td>
                                        <td><?php echo htmlspecialchars($row['program_name'] ?? 'N/A'); ?></td>
                                        <td><?php echo $row['is_active'] ? '<span style="color:green;">Active</span>' : '<span style="color:red;">Inactive</span>'; ?></td>
                                    </tr>
                                <?php endwhile; if ($level_students_count == 0) echo '<tr><td colspan="4" style="text-align:center;">No students found for this level.</td></tr>'; ?>
                            </tbody>
                        </table>
                    <?php else: ?>
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th>Code</th>
                                    <th>Name</th>
                                    <th>Credits</th>
                                    <th>Semester</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php
                                $stmt = $pdo->query("SELECT course_code, course_name, credits, semester 
                                    FROM courses 
                                    WHERE faculty_id = '$selected_faculty_id' AND course_level = $selected_level
                                    ORDER BY course_code");
                                while ($row = $stmt->fetch()): ?>
                                    <tr>
                                        <td><?php echo htmlspecialchars($row['course_code']); ?></td>
                                        <td><?php echo htmlspecialchars($row['course_name']); ?></td>
                                        <td><?php echo $row['credits']; ?></td>
                                        <td><?php echo htmlspecialchars($row['semester']); ?></td>
                                    </tr>
                                <?php endwhile; if ($level_courses_count == 0) echo '<tr><td colspan="4" style="text-align:center;">No courses found for this level.</td></tr>'; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                </div>

            <?php else: ?>
                <div style="text-align:center; padding: 50px; color: #718096; background: white; border-radius: 12px; border: 1px dashed #cbd5e0;">
                    <i class="fas fa-layer-group" style="font-size: 3rem; margin-bottom: 20px; opacity: 0.5;"></i>
                    <p>Select a level to view students and courses.</p>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
    <?php elseif ($section === 'timetables'): ?>
    <!-- Timetables Management Section -->
    <div id="timetables-section" class="dashboard-content active">
        <div class="section-header">
            <h3 class="section-title"><i class="fas fa-calendar-alt"></i> Timetable Management</h3>
        </div>
        
        <?php echo $msg; ?>

        <div class="cards-grid">
            <!-- Timetable Slots Management Card -->
            <div class="info-card" style="grid-column: 1 / -1;">
                <div class="card-title"><i class="fas fa-list"></i> Detailed Timetable Schedule</div>
                <div class="card-content">
                    <p style="margin-bottom:15px; font-size:0.9rem; color:#666;">Add specific slots for courses. Students will see these in their personalized Semester or Re-Sit views.</p>
                    
                    <!-- New: Global Timetable File Upload Card (Duplicated here for convenience) -->
                    <div style="background: #fff; padding: 20px; border-radius: 12px; border: 2px solid var(--accent); margin-bottom: 25px; box-shadow: 0 4px 6px -1px rgba(0,0,0,0.1);">
                        <h4 style="margin-top:0; margin-bottom:15px; color:var(--accent); display:flex; align-items:center; gap:8px;">
                            <i class="fas fa-file-upload"></i> Upload Full University Timetable (PDF/Image)
                        </h4>
                        <form method="POST" action="dashboard.php?section=system" enctype="multipart/form-data" style="display:grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap:15px; align-items:flex-end;">
                            <input type="hidden" name="sys_semester" value="<?php echo htmlspecialchars($curSem); ?>">
                            <input type="hidden" name="sys_year" value="<?php echo htmlspecialchars($curYear); ?>">
                            
                            <div class="form-group" style="margin:0;">
                                <label style="font-size:0.85rem; font-weight:700;">Semester Timetable File</label>
                                <input type="file" name="timetable_semester_file" class="form-control" accept=".pdf,.jpg,.jpeg,.png">
                                <?php if (!empty($sysSettings['timetable_semester_url'])): ?>
                                    <small style="color:var(--green); font-weight:600;"><i class="fas fa-check"></i> Currently: <?php echo basename($sysSettings['timetable_semester_url']); ?></small>
                                <?php endif; ?>
                            </div>

                            <div class="form-group" style="margin:0;">
                                <label style="font-size:0.85rem; font-weight:700;">Re-Sit Timetable File</label>
                                <input type="file" name="timetable_resit_file" class="form-control" accept=".pdf,.jpg,.jpeg,.png">
                                <?php if (!empty($sysSettings['timetable_resit_url'])): ?>
                                    <small style="color:var(--green); font-weight:600;"><i class="fas fa-check"></i> Currently: <?php echo basename($sysSettings['timetable_resit_url']); ?></small>
                                <?php endif; ?>
                            </div>

                            <div style="display:flex; gap:10px;">
                                <button type="submit" name="update_system_settings" class="btn" style="background:var(--accent); color:white; flex:1;">
                                    <i class="fas fa-cloud-upload-alt"></i> Upload Files
                                </button>
                            </div>
                        </form>
                        <p style="margin-top:10px; font-size:0.8rem; color:#718096;"><i class="fas fa-info-circle"></i> This file will be visible to all students and staff on their dashboards.</p>
                    </div>
                    
                    <!-- Bulk CSV Import Form -->
                    <form method="POST" enctype="multipart/form-data" style="background: #f8fafc; padding: 20px; border-radius: 12px; border: 1px solid #e2e8f0; margin-bottom: 25px;">
                        <input type="hidden" name="import_timetable_csv" value="1">
                        <div style="margin-bottom: 15px;">
                            <label style="font-weight: 700; color: var(--primary); display: block; margin-bottom: 5px;">
                                <i class="fas fa-file-csv"></i> Bulk Import via CSV (Grid Format)
                            </label>
                            <p style="font-size: 0.85rem; color: #64748b; margin-bottom: 8px;">
                                Upload your school timetable CSV. Expected format: <strong>Day | Time | Venue1 | Venue2 | Venue3 ...</strong><br>
                                <em>Example: Tuesday &nbsp;|&nbsp; 8:00 AM – 10:00 AM &nbsp;|&nbsp; ICT 2101 &nbsp;|&nbsp; MAT 3201 &nbsp;|&nbsp; ...</em>
                            </p>
                        </div>
                        <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 15px; margin-bottom: 15px;">
                            <div>
                                <label style="font-size:0.85rem; font-weight:600; display:block; margin-bottom:4px;">CSV File</label>
                                <input type="file" name="timetable_csv" class="form-control" accept=".csv" required>
                            </div>
                            <div>
                                <label style="font-size:0.85rem; font-weight:600; display:block; margin-bottom:4px;">Exam Week Start (Monday's Date)</label>
                                <input type="date" name="exam_week_start" class="form-control" required title="Enter the Monday of the exam week so day names are mapped to real dates">
                            </div>
                            <div>
                                <label style="font-size:0.85rem; font-weight:600; display:block; margin-bottom:4px;">Exam Type</label>
                                <select name="csv_exam_type" class="form-control">
                                    <option value="resit">Re-Sit</option>
                                    <option value="semester">Semester</option>
                                </select>
                            </div>
                            <div style="display:flex; align-items:flex-end;">
                                <button type="submit" name="import_timetable_csv" class="btn btn-secondary" style="background: #6366f1; color: white; width:100%;">
                                    <i class="fas fa-file-import"></i> Start Import
                                </button>
                            </div>
                        </div>
                    </form>

                    <!-- Data Maintenance Actions -->
                    <div style="display:flex; gap:12px; margin-bottom:25px; padding:16px; background:#fff7ed; border:1px solid #fed7aa; border-radius:10px; flex-wrap:wrap;">
                        <span style="font-weight:700; color:#92400e; font-size:0.9rem; width:100%; margin-bottom:4px;"><i class="fas fa-tools"></i> Data Maintenance</span>
                        <form method="POST" style="margin:0;" onsubmit="return confirm('Remove duplicate rows only? Each unique slot will be kept once.')">
                            <button type="submit" name="deduplicate_timetable" value="1" style="background:#f59e0b; color:white; border:none; padding:9px 16px; border-radius:7px; font-weight:700; cursor:pointer; font-size:0.85rem;">
                                <i class="fas fa-copy"></i> Remove Duplicates
                            </button>
                        </form>
                        <form method="POST" style="margin:0;" onsubmit="return confirm('⚠️ This will DELETE ALL timetable slots. You can re-import your CSV after. Continue?')">
                            <button type="submit" name="clear_all_timetable" value="1" style="background:#e53e3e; color:white; border:none; padding:9px 16px; border-radius:7px; font-weight:700; cursor:pointer; font-size:0.85rem;">
                                <i class="fas fa-trash-alt"></i> Clear All Slots
                            </button>
                        </form>
                    </div>

                    <form method="POST" id="add-slot-form" style="display:grid; grid-template-columns: repeat(auto-fit, minmax(130px, 1fr)); gap:15px; margin-bottom: 30px; padding-bottom: 20px; border-bottom: 1px dashed #e2e8f0;">
                        <div class="form-group" style="grid-column: 1 / -1; margin-bottom: 5px;">
                            <label style="font-weight: 700; color: var(--primary);"><i class="fas fa-plus-circle"></i> Add Individual Slot</label>
                            <span id="slot-type-hint" style="margin-left:12px; font-size:0.8rem; color:#6366f1; font-style:italic;">Semester = weekly recurring slot (no specific date needed)</span>
                        </div>
                        <div class="form-group">
                            <label>Type</label>
                            <select name="rs_type" id="rs_type_sel" class="form-control" required onchange="toggleSlotDate(this.value)">
                                <option value="semester">Semester (Weekly)</option>
                                <option value="resit" selected>Re-Sit (Specific Date)</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label>Course CODE</label>
                            <input type="text" name="rs_course_id" class="form-control" placeholder="e.g. CSC211" required>
                        </div>
                        <div class="form-group" id="slot-day-group" style="display:none;">
                            <label>Day <small style="color:#6366f1;">(Weekly)</small></label>
                            <select name="rs_day" id="rs_day" class="form-control">
                                <option value="Monday">Monday</option>
                                <option value="Tuesday">Tuesday</option>
                                <option value="Wednesday">Wednesday</option>
                                <option value="Thursday">Thursday</option>
                                <option value="Friday">Friday</option>
                                <option value="Saturday">Saturday</option>
                                <option value="Sunday">Sunday</option>
                                <option value="TBA">TBA</option>
                            </select>
                        </div>
                        <div class="form-group" id="slot-date-group">
                            <label>Exam Date <small style="color:#9ca3af;">(Re-Sit only)</small></label>
                            <input type="date" name="rs_date" id="rs_date" class="form-control" required>
                        </div>
                        <div class="form-group">
                            <label>Start Time</label>
                            <input type="time" name="rs_start" class="form-control" required>
                        </div>
                        <div class="form-group">
                            <label>End Time</label>
                            <input type="time" name="rs_end" class="form-control" required>
                        </div>
                        <div class="form-group">
                            <label>Venue</label>
                            <input type="text" name="rs_venue" class="form-control" placeholder="e.g. Hall 1">
                        </div>
                        <div style="display:flex; align-items:flex-end;">
                            <button type="submit" name="add_resit_slot" class="btn" style="width:100%;"><i class="fas fa-plus"></i> Add Slot</button>
                        </div>
                    </form>
                    <script>
                    function toggleSlotDate(val) {
                        var dateGrp = document.getElementById('slot-date-group');
                        var dayGrp = document.getElementById('slot-day-group');
                        var dateInp = document.getElementById('rs_date');
                        var hint = document.getElementById('slot-type-hint');
                        
                        if (val === 'semester') {
                            dateGrp.style.display = 'none';
                            dayGrp.style.display = 'block';
                            dateInp.removeAttribute('required');
                            hint.textContent = 'Semester = weekly recurring slot (Every Monday, etc.)';
                        } else {
                            dateGrp.style.display = 'block';
                            dayGrp.style.display = 'none';
                            dateInp.setAttribute('required', 'required');
                            hint.textContent = 'Re-Sit = one-time exam on a specific date (e.g. 2026-06-15)';
                        }
                    }
                    toggleSlotDate(document.getElementById('rs_type_sel').value);
                    // Init on load
                    toggleSlotDate(document.getElementById('rs_type_sel').value);
                    </script>

                    <!-- Weekly Grid Preview -->
                    <div style="margin-top: 20px; margin-bottom: 30px;">
                        <button type="button" class="btn btn-outline btn-sm" onclick="document.getElementById('grid-preview-container').style.display = (document.getElementById('grid-preview-container').style.display === 'none' ? 'block' : 'none')" style="margin-bottom: 15px; background: #f8fafc; border: 1px solid #cbd5e1; color: #475569; padding: 8px 16px; border-radius: 6px; cursor: pointer; font-weight: 600;">
                            <i class="fas fa-th"></i> Toggle Weekly Grid Preview
                        </button>
                        
                        <div id="grid-preview-container" style="display:none; background: #fff; border-radius: 12px; padding: 20px; border: 1px solid #e2e8f0; box-shadow: 0 4px 12px rgba(0,0,0,0.05);">
                            <h4 style="margin-top:0; margin-bottom:15px; color:var(--primary); display:flex; align-items:center; gap:10px;">
                                <i class="fas fa-calendar-alt"></i> Weekly Grid Preview (Semester)
                            </h4>
                            <?php
                            try {
                                $gridSlots = $pdo->query("
                                    SELECT rt.*, c.course_name 
                                    FROM resit_timetable rt 
                                    LEFT JOIN courses c ON (rt.course_id COLLATE utf8mb4_general_ci) = (c.course_code COLLATE utf8mb4_general_ci) 
                                    WHERE rt.type = 'semester'
                                    ORDER BY FIELD(rt.day_of_week,'Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday'), rt.start_time ASC
                                ")->fetchAll();

                                if ($gridSlots) {
                                    $timeSlots = [];
                                    $gridData = []; 
                                    foreach ($gridSlots as $gs) {
                                        $tKey = date('H:i', strtotime($gs['start_time'])) . '–' . date('H:i', strtotime($gs['end_time']));
                                        $day  = $gs['day_of_week'] ?: 'TBA';
                                        if (!in_array($tKey, $timeSlots)) $timeSlots[] = $tKey;
                                        if (!isset($gridData[$day])) $gridData[$day] = [];
                                        if (!isset($gridData[$day][$tKey])) $gridData[$day][$tKey] = [];
                                        $gridData[$day][$tKey][] = ['code' => $gs['course_id'], 'venue' => $gs['venue'] ?: ''];
                                    }
                                    // Inject Lunch Break (12:00 - 13:00)
                                    if (!in_array('12:00–13:00', $timeSlots)) $timeSlots[] = '12:00–13:00';

                                    // Sort time slots by start time
                                    usort($timeSlots, function($a, $b) {
                                        return strcmp(explode('–', $a)[0], explode('–', $b)[0]);
                                    });
                                    
                                    echo '<div style="overflow-x:auto;">';
                                    echo '<table style="width:100%; border-collapse:collapse; font-size:0.85rem; border:1px solid #e2e8f0; min-width:600px;">';
                                    echo '<thead style="background:#f8fafc;"><tr><th style="padding:12px; border:1px solid #e2e8f0; text-align:left; color:#1e293b; font-weight:700;">DAY / TIME</th>';
                                    foreach ($timeSlots as $ts) echo '<th style="padding:12px; border:1px solid #e2e8f0; text-align:left; color:#1e293b; font-weight:700;">' . $ts . '</th>';
                                    echo '</tr></thead><tbody>';
                                    $dayOrder = ['Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday','TBA'];
                                    $currentDay = date('l');
                                    $currentTime = date('H:i');

                                    foreach ($dayOrder as $day) {
                                        if (!isset($gridData[$day]) && $day !== 'TBA') continue;
                                        if ($day === 'TBA' && !isset($gridData['TBA'])) continue;
                                        
                                        $isToday = (strtolower($day) === strtolower($currentDay));
                                        $dayStyle = $isToday ? 'background:#dcfce7; color:#166534; border-left:4px solid #22c55e;' : 'background:#f1f5f9; color:#475569;';
                                        
                                        echo '<tr><td style="padding:12px; border:1px solid #e2e8f0; font-weight:700; ' . $dayStyle . '">' . strtoupper($day) . ($isToday ? ' <small>(TODAY)</small>' : '') . '</td>';
                                        foreach ($timeSlots as $ts) {
                                            if ($ts === '12:00–13:00') {
                                                echo '<td style="padding:10px; border:1px solid #e2e8f0; vertical-align:middle; text-align:center; background:#fff7ed; color:#9a3412; font-weight:700; font-size:0.7rem; letter-spacing:0.05em;">LUNCH BREAK</td>';
                                            } else {
                                                echo '<td style="padding:10px; border:1px solid #e2e8f0; vertical-align:top; background:#fff;">';
                                                if (!empty($gridData[$day][$ts])) {
                                                    foreach ($gridData[$day][$ts] as $cell) {
                                                        $times = explode('–', $ts);
                                                        $isOngoing = ($isToday && $currentTime >= $times[0] && $currentTime <= $times[1]);
                                                        $cellBg = $isOngoing ? '#dcfce7' : '#eef2ff';
                                                        $cellBorder = $isOngoing ? '#22c55e' : '#c7d2fe';
                                                        $cellColor = $isOngoing ? '#166534' : '#3730a3';

                                                        echo '<div style="background:' . $cellBg . '; color:' . $cellColor . '; padding:6px 10px; border-radius:6px; margin-bottom:6px; font-weight:700; border:1px solid ' . $cellBorder . '; position:relative;">';
                                                        echo htmlspecialchars($cell['code']);
                                                        if ($isOngoing) echo ' <span style="font-size:0.65rem; background:#22c55e; color:white; padding:1px 4px; border-radius:3px; margin-left:4px; vertical-align:middle;">ON-GOING</span>';
                                                        echo '<br><small style="font-weight:500; opacity:0.8;">📍 ' . htmlspecialchars($cell['venue']) . '</small></div>';
                                                    }
                                                }
                                                echo '</td>';
                                            }
                                        }
                                        echo '</tr>';
                                    }
                                    echo '</tbody></table></div>';
                                } else {
                                    echo '<div style="padding:20px; text-align:center; color:#94a3b8; border:1px dashed #e2e8f0; border-radius:8px;">';
                                    echo '<i class="fas fa-calendar-times" style="font-size:1.5rem; margin-bottom:8px; opacity:0.5;"></i><br>';
                                    echo 'No semester slots added yet to generate a grid preview.</div>';
                                }
                            } catch (Exception $e) { echo "<p class='text-danger'>Error previewing grid: " . $e->getMessage() . "</p>"; }
                            ?>
                        </div>
                    </div>

                    <div class="table-container">
                        <table class="data-table" style="width:100%;">
                            <thead>
                                <tr>
                                    <th>Type</th>
                                    <th>Course</th>
                                    <th>Day / Exam Date</th>
                                    <th>Time</th>
                                    <th>Venue</th>
                                    <th>Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php
                                try {
                                    $slots = $pdo->query("
                                        SELECT rt.*, c.course_name 
                                        FROM resit_timetable rt 
                                        LEFT JOIN courses c ON (rt.course_id COLLATE utf8mb4_general_ci) = (c.course_code COLLATE utf8mb4_general_ci) 
                                        GROUP BY rt.id
                                        ORDER BY rt.type DESC, rt.exam_date ASC, rt.start_time ASC
                                    ")->fetchAll();
                                    foreach ($slots as $slot): ?>
                                        <tr>
                                            <td>
                                                <span style="padding: 2px 8px; border-radius: 4px; font-size: 0.8rem; font-weight: 600; 
                                                    background: <?php echo ($slot['type'] === 'semester') ? '#e0e7ff' : '#ffedd5'; ?>; 
                                                    color: <?php echo ($slot['type'] === 'semester') ? '#4338ca' : '#9a3412'; ?>;">
                                                    <?php echo ucfirst($slot['type']); ?>
                                                </span>
                                            </td>
                                            <td>
                                                <strong><?php echo htmlspecialchars($slot['course_id']); ?></strong><br>
                                                <small style="color:#666;"><?php echo htmlspecialchars($slot['course_name'] ?: 'N/A'); ?></small>
                                            </td>
                                            <td>
                                                <?php 
                                                if ($slot['type'] === 'semester') {
                                                    // Weekly: show day of week
                                                    echo '<div style="font-weight:600;">' . htmlspecialchars($slot['day_of_week'] ?: 'TBA') . '</div>';
                                                    echo '<small style="color:#6366f1;">Weekly</small>';
                                                } elseif ($slot['exam_date']) {
                                                    echo '<div style="font-weight:600;">' . date('D, M j, Y', strtotime($slot['exam_date'])) . '</div>';
                                                } else {
                                                    echo '<span style="color:#a0aec0;">Not set</span>';
                                                }
                                                ?>
                                            </td>
                                            <td><?php echo date('H:i', strtotime($slot['start_time'])) . ' - ' . date('H:i', strtotime($slot['end_time'])); ?></td>
                                            <td><?php echo htmlspecialchars($slot['venue'] ?: 'TBA'); ?></td>
                                            <td>
                                                <button type="button" style="padding: 5px 10px; background:#4f46e5; color:white; border:none; border-radius:4px; cursor:pointer; margin-right:4px;" onclick='openTimetableEditModal(<?php echo htmlspecialchars(json_encode($slot), ENT_QUOTES); ?>)'>
                                                    <i class="fas fa-edit"></i>
                                                </button>
                                                <a href="dashboard.php?section=timetables&delete_resit=<?php echo $slot['id']; ?>" class="btn btn-logout" style="padding: 5px 10px; background:#e53e3e;" onclick="return confirm('Remove this slot?')">
                                                    <i class="fas fa-trash"></i>
                                                </a>
                                            </td>
                                        </tr>
                                    <?php endforeach; 
                                    if (empty($slots)) echo '<tr><td colspan="6" style="text-align:center;">No specific slots added yet.</td></tr>';
                                } catch (\Exception $e) {
                                    echo '<tr><td colspan="6" style="text-align:center; padding: 20px;">
                                        <div style="color:#e53e3e; margin-bottom:10px;"><i class="fas fa-exclamation-triangle"></i> Database table missing or uninitialized.</div>
<details style="text-align:left;">
<summary class="btn" style="background:#4f46e5; font-size:0.8rem; cursor:pointer; display:inline-block;">Show setup SQL</summary>
<pre style="background:#1a202c; color:#fff; padding:12px; border-radius:6px; font-size:0.75rem; overflow-x:auto;">CREATE TABLE IF NOT EXISTS resit_timetable (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    type          VARCHAR(20)  DEFAULT \'resit\',
    course_id     VARCHAR(64)  NOT NULL,
    exam_date     DATE         DEFAULT NULL,
    start_time    TIME         NOT NULL,
    end_time      TIME         NOT NULL,
    venue         VARCHAR(255) DEFAULT NULL,
    academic_year VARCHAR(20)  NOT NULL,
    created_at    TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_course (course_id),
    INDEX idx_year   (academic_year),
    INDEX idx_type   (type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;</pre>
                                    </td></tr>';
                                }
                                ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <?php elseif ($section === 'profile'): ?>
    <!-- Admin Profile Section -->
    <div id="profile-section" class="dashboard-content active">
        <?php echo $msg; ?>
        <div class="section-header">
            <h3 class="section-title"><i class="fas fa-user-circle"></i> Profile & Settings</h3>
        </div>
        <div class="cards-grid">
            <div class="info-card" style="max-width: 600px;">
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
                        <button type="submit" name="change_admin_password" class="btn"><i class="fas fa-save"></i> Update Password</button>
                    </form>
                </div>
            </div>
            <div class="info-card">
                <div class="card-title"><i class="fas fa-user-shield"></i> Admin Details</div>
                <div class="card-content">
                    <p>Name: <strong><?php echo htmlspecialchars($user['first_name'] . ' ' . $user['last_name']); ?></strong></p>
                    <p>Email: <strong><?php echo htmlspecialchars($user['email']); ?></strong></p>
                    <p>Username: <strong><?php echo htmlspecialchars($user['username']); ?></strong></p>
                    <p>Role: <strong>Administrator</strong></p>
                </div>
            </div>
        </div>
    </div>
    <?php elseif ($section === 'system'): ?>
    <!-- System Settings Section -->
    <div id="system-section" class="dashboard-content active">
        <div class="section-header">
            <h3 class="section-title"><i class="fas fa-cog"></i> System Settings</h3>
        </div>
        <div class="cards-grid">
            <div class="info-card">
                <div class="card-title"><i class="fas fa-database"></i> Database</div>
                <div class="card-content">
                    <?php
                    $student_count = $pdo->query("SELECT COUNT(*) FROM students")->fetchColumn();
                    $staff_count   = $pdo->query("SELECT COUNT(*) FROM staff")->fetchColumn();
                    $course_count  = $pdo->query("SELECT COUNT(*) FROM courses")->fetchColumn();
                    ?>
                    <p>Students: <strong><?php echo $student_count; ?></strong></p>
                    <p>Staff: <strong><?php echo $staff_count; ?></strong></p>
                    <p>Courses: <strong><?php echo $course_count; ?></strong></p>
                </div>
            </div>
            <div class="info-card">
                <div class="card-title"><i class="fas fa-shield-alt"></i> Security</div>
                <div class="card-content">
                    <p>Password hashing: <strong>bcrypt</strong></p>
                    <p>Session management: <strong>Active</strong></p>
                    <p>Role-based access: <strong>Enabled</strong></p>
                </div>
            </div>
            <div class="info-card">
                <div class="card-title"><i class="fas fa-info-circle"></i> System Info</div>
                <div class="card-content">
                    <p>PHP: <strong><?php echo phpversion(); ?></strong></p>
                    <p>Server: <strong><?php echo $_SERVER['SERVER_SOFTWARE'] ?? 'N/A'; ?></strong></p>
                    <p>Date: <strong><?php echo date('Y-m-d'); ?></strong></p>
                </div>
            </div>
            <div class="info-card">
                <div class="card-title"><i class="fas fa-user-shield"></i> Admin Account</div>
                <div class="card-content">
                    <p>Name: <strong><?php echo htmlspecialchars($user['first_name'] . ' ' . $user['last_name']); ?></strong></p>
                    <p>Email: <strong><?php echo htmlspecialchars($user['email']); ?></strong></p>
                    <p>Role: <strong>System Administrator</strong></p>
                </div>
            </div>
            <div class="info-card" style="grid-column: 1 / -1;">
                <div class="card-title"><i class="fas fa-calendar-alt"></i> Academic Calendar &mdash; Active Semester</div>
                <div class="card-content">
                    <?php
                    $sysSettings = [];
                    foreach ($pdo->query("SELECT setting_key, setting_value FROM system_settings") as $row) {
                        $sysSettings[$row['setting_key']] = $row['setting_value'];
                    }
                    $curSem  = $sysSettings['current_semester'] ?? 'First';
                    $curYear = $sysSettings['academic_year']    ?? '2025/2026';
                    echo $msg;
                    ?>
                    <p style="margin-bottom:15px; color:#4a5568;">Controls which semester and year students see as default on their dashboards.</p>
                    <form method="POST" action="dashboard.php?section=system" enctype="multipart/form-data" style="display:flex; gap:20px; flex-wrap:wrap; align-items:flex-end;">
                        <div class="form-group" style="margin:0; flex:1; min-width:180px;">
                            <label style="font-weight:600;">Current Semester</label>
                            <select name="sys_semester" class="form-control">
                                <option value="1" <?php echo ($curSem == '1' || $curSem === 'First')  ? 'selected' : ''; ?>>First Semester</option>
                                <option value="2" <?php echo ($curSem == '2' || $curSem === 'Second') ? 'selected' : ''; ?>>Second Semester</option>
                            </select>
                        </div>
                        <div class="form-group" style="margin:0; flex:1; min-width:180px;">
                            <label style="font-weight:600;">Academic Year</label>
                            <input type="text" name="sys_year" class="form-control" value="<?php echo htmlspecialchars($curYear); ?>" pattern="\d{4}/\d{4}" title="Format must be YYYY/YYYY (e.g. 2025/2026)" placeholder="e.g. 2025/2026" required>
                        </div>
                        
                        <!-- Added Timetable Uploads -->
                        <div style="width: 100%; height: 1px; background: #e2e8f0; margin: 10px 0;"></div>
                        
                        <div class="form-group" style="margin:0; flex:1; min-width:250px;">
                            <label style="font-weight:600;">Semester Timetable (File or URL)</label>
                            <input type="file" name="timetable_semester_file" class="form-control" style="margin-bottom:5px;" accept=".pdf,.jpg,.jpeg,.png">
                            <input type="text" name="timetable_semester_url" class="form-control" value="<?php echo htmlspecialchars($sysSettings['timetable_semester_url'] ?? ''); ?>" placeholder="Or enter URL/path manually">
                        </div>

                        <div class="form-group" style="margin:0; flex:1; min-width:250px;">
                            <label style="font-weight:600;">Re-Sit Timetable (File or URL)</label>
                            <input type="file" name="timetable_resit_file" class="form-control" style="margin-bottom:5px;" accept=".pdf,.jpg,.jpeg,.png">
                            <input type="text" name="timetable_resit_url" class="form-control" value="<?php echo htmlspecialchars($sysSettings['timetable_resit_url'] ?? ''); ?>" placeholder="Or enter URL/path manually">
                        </div>

                        <div style="width: 100%; display: flex; justify-content: flex-end; margin-top: 10px;">
                            <button type="submit" name="update_system_settings" class="btn" style="height:42px;"><i class="fas fa-save"></i> Save System Settings</button>
                        </div>
                    </form>
                    <p style="margin-top:12px; font-size:0.85rem; color:#718096;">Currently active: <strong><?php echo htmlspecialchars($curSem); ?> Semester &mdash; <?php echo htmlspecialchars($curYear); ?></strong></p>
                </div>
            </div>

            <?php
            catucAttendanceEnsureSchema($pdo);
            $attendanceSettings = catucAttendanceSettings($pdo);
            $attendanceRecipients = catucAttendanceRecipients($pdo);
            $attendanceScope = catucAttendanceCurrentScope($pdo);
            $smtpConfig = CatucSmtpMailer::config();
            $attendanceLogs = catucAttendanceLastLogs($pdo, 8);
            ?>
            <div class="info-card" style="grid-column: 1 / -1;" id="weekly-attendance">
                <div class="card-title"><i class="fas fa-envelope-open-text"></i> Attendance E-mail (Excel)</div>
                <div class="card-content">
                    <p style="margin-bottom:14px; color:#4a5568;">
                        Builds the current attendance workbook from <strong>L100 to L300</strong> and e-mails it to the addresses below.
                        Every active course section for <strong><?php echo htmlspecialchars($attendanceScope['label']); ?></strong> is listed in the Summary sheet with attendance percentages.
                        Each course section with attendance gets its own worksheet, named after the course, showing students grouped by program and an attendance score out of 10.
                        Sections with no attendance remain in the Summary with blank percentages.
                    </p>

                    <div style="background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; padding:12px 14px; margin-bottom:16px; font-size:0.85rem;">
                        <strong>SMTP status:</strong>
                        <?php if (!empty($smtpConfig['configured'])): ?>
                            <span style="color:#15803d; font-weight:600;"><i class="fas fa-check-circle"></i> Configured</span>
                            <span style="color:#64748b;">&mdash; <?php echo htmlspecialchars($smtpConfig['host'] . ':' . $smtpConfig['port'] . ' as ' . $smtpConfig['username']); ?></span>
                        <?php else: ?>
                            <span style="color:#b91c1c; font-weight:600;"><i class="fas fa-exclamation-circle"></i> Not configured</span>
                            <span style="color:#64748b;">&mdash; set the Gmail App Password in <code>includes/mail_config.php</code> on the server before sending.</span>
                        <?php endif; ?>
                    </div>

                    <form method="POST" action="dashboard.php?section=system">
                        <div style="display:flex; flex-wrap:wrap; gap:20px; align-items:flex-start;">
                            <div class="form-group" style="margin:0; min-width:220px;">
                                <label style="font-weight:600; display:block; margin-bottom:6px;">Weekly e-mail</label>
                                <label style="display:flex; align-items:center; gap:8px; font-weight:500;">
                                    <input type="checkbox" name="attendance_report_enabled" value="1" <?php echo $attendanceSettings['enabled'] ? 'checked' : ''; ?>>
                                    Send automatically each week
                                </label>
                            </div>
                            <div class="form-group" style="margin:0; min-width:180px;">
                                <label style="font-weight:600; display:block; margin-bottom:6px;">Day</label>
                                <select name="attendance_report_day" class="form-control">
                                    <?php foreach (['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'] as $dayOption): ?>
                                        <option value="<?php echo $dayOption; ?>" <?php echo $attendanceSettings['day'] === $dayOption ? 'selected' : ''; ?>><?php echo $dayOption; ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="form-group" style="margin:0; min-width:150px;">
                                <label style="font-weight:600; display:block; margin-bottom:6px;">Time (Africa/Lagos)</label>
                                <input type="time" name="attendance_report_time" class="form-control" value="<?php echo htmlspecialchars($attendanceSettings['time']); ?>">
                            </div>
                        </div>

                        <div class="form-group" style="margin-top:16px;">
                            <label style="font-weight:600; display:block; margin-bottom:6px;">Recipient e-mail addresses</label>
                            <textarea name="attendance_report_recipients" class="form-control" rows="2" placeholder="eafbms@catuc.org, ea@catuc.org" style="resize:vertical;"><?php echo htmlspecialchars($attendanceSettings['recipients_raw']); ?></textarea>
                            <small style="color:#718096;">Separate multiple addresses with commas, spaces or new lines. The Send buttons use exactly the addresses in this box.</small>
                        </div>

                        <div style="display:flex; flex-wrap:wrap; gap:10px; margin-top:14px;">
                            <button type="submit" name="save_attendance_report" class="btn" style="background:var(--accent); color:white; height:42px;">
                                <i class="fas fa-save"></i> Save Weekly E-mail Settings
                            </button>
                            <a href="download_attendance_report.php" class="btn btn-outline" style="height:42px; display:inline-flex; align-items:center; gap:8px;">
                                <i class="fas fa-file-excel"></i> Download Attendance Excel
                            </a>
                        </div>

                        <div style="margin-top:18px; padding-top:16px; border-top:1px dashed #cbd5e1;">
                            <strong style="display:block; margin-bottom:6px;">Send the Excel</strong>
                            <small style="color:#718096; display:block; margin-bottom:10px;">Send Now saves the recipient list and e-mails the current workbook immediately. It does not block the scheduled send.</small>
                            <div style="display:flex; flex-wrap:wrap; gap:10px; align-items:center;">
                                <button type="submit" name="send_attendance_report_test" class="btn btn-outline" style="height:42px;">
                                    <i class="fas fa-paper-plane"></i> Send Test E-mail
                                </button>
                                <button type="submit" name="send_attendance_report_now" class="btn" style="background:#15803d; color:white; height:42px;" onclick="return confirm('Send the attendance Excel to the recipients listed above now?');">
                                    <i class="fas fa-paper-plane"></i> Send Excel Now
                                </button>
                            </div>
                        </div>
                    </form>

                    <?php if ($attendanceLogs): ?>
                        <div style="margin-top:20px;">
                            <strong style="display:block; margin-bottom:8px;">Recent runs</strong>
                            <div class="table-wrapper">
                                <table class="ea-table" style="width:100%; font-size:0.82rem;">
                                    <thead>
                                        <tr>
                                            <th>Week of</th>
                                            <th>Status</th>
                                            <th>Type</th>
                                            <th>Recipients</th>
                                            <th>Sections</th>
                                            <th>Sent at</th>
                                            <th>Error</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($attendanceLogs as $log): ?>
                                            <tr>
                                                <td><?php echo htmlspecialchars($log['week_start'] . ' - ' . $log['week_end']); ?></td>
                                                <td>
                                                    <?php
                                                    $statusColor = '#475569';
                                                    if ($log['status'] === 'sent') $statusColor = '#15803d';
                                                    elseif ($log['status'] === 'failed') $statusColor = '#b91c1c';
                                                    elseif ($log['status'] === 'no_data') $statusColor = '#b45309';
                                                    ?>
                                                    <span style="color:<?php echo $statusColor; ?>; font-weight:600;"><?php echo htmlspecialchars(ucfirst(str_replace('_', ' ', (string)$log['status']))); ?></span>
                                                </td>
                                                <td><?php echo !empty($log['is_test']) ? 'Test' : (!empty($log['is_manual']) ? 'Manual' : 'Scheduled'); ?></td>
                                                <td><?php echo htmlspecialchars((string)($log['recipients'] ?? '')); ?></td>
                                                <td><?php echo (int)$log['sections_count']; ?></td>
                                                <td><?php echo htmlspecialchars((string)($log['sent_at'] ?? $log['created_at'])); ?></td>
                                                <td><?php echo htmlspecialchars(mb_strimwidth((string)($log['error_message'] ?? ''), 0, 90, '...')); ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>
            </div>


        </div>
    </div>
    <?php endif; ?>
</div>

<!-- Add Student Modal -->
<div id="add-student-modal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <h3 class="modal-title">Add New Student</h3>
            <button class="close-btn">&times;</button>
        </div>
        <form method="POST">
            <div class="form-group">
                <label>First Name</label>
                <input type="text" name="first_name" class="form-control" required>
            </div>
            <div class="form-group">
                <label>Last Name</label>
                <input type="text" name="last_name" class="form-control" required>
            </div>
            <div class="form-group">
                <label>Email Address</label>
                <input type="email" name="email" class="form-control" required>
            </div>
            <div class="form-group">
                <label>Matricule Number</label>
                <input type="text" name="matricule" class="form-control" required>
            </div>
            <div class="form-group">
                <label>Department</label>
                <select name="department_id" class="form-control dept-selector" required>
                    <option value="">-- Select Department --</option>
                    <?php foreach ($all_departments as $dept): ?>
                        <option value="<?php echo $dept['department_id']; ?>"><?php echo htmlspecialchars($dept['department_name']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label>Program</label>
                <select name="program_id" class="form-control program-selector" required>
                    <option value="">-- Select Program --</option>
                    <?php foreach ($all_programs as $prog): ?>
                        <option value="<?php echo $prog['program_id']; ?>" data-dept="<?php echo $prog['department_id']; ?>" style="display:none;"><?php echo htmlspecialchars($prog['program_name']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label>Level</label>
                <select name="level" class="form-control" required>
                    <option value="1">Level 100</option>
                    <option value="2">Level 200</option>
                    <option value="3">Level 300</option>
                    <option value="4">Level 400</option>
                </select>
            </div>
            <button type="submit" name="add_student" class="btn">
                <i class="fas fa-save"></i>
                Save Student Record
            </button>
        </form>
    </div>
</div>

<!-- Edit Student Modal -->
<div id="edit-student-modal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <h3 class="modal-title">Edit Student Record</h3>
            <button class="close-btn">&times;</button>
        </div>
        <form method="POST">
            <input type="hidden" name="user_id" id="edit-user-id">
            <div class="form-group">
                <label>First Name</label>
                <input type="text" name="first_name" id="edit-first-name" class="form-control" required>
            </div>
            <div class="form-group">
                <label>Last Name</label>
                <input type="text" name="last_name" id="edit-last-name" class="form-control" required>
            </div>
            <div class="form-group">
                <label>Email Address</label>
                <input type="email" name="email" id="edit-email" class="form-control" required>
            </div>
            <div class="form-group">
                <label>Matricule Number</label>
                <input type="text" name="matricule" id="edit-matricule" class="form-control" required>
            </div>
            <div class="form-group">
                <label>Department</label>
                <select name="department_id" id="edit-dept" class="form-control dept-selector" required>
                    <option value="">-- Select Department --</option>
                    <?php foreach ($all_departments as $dept): ?>
                        <option value="<?php echo $dept['department_id']; ?>"><?php echo htmlspecialchars($dept['department_name']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label>Program</label>
                <select name="program_id" id="edit-program" class="form-control program-selector" required>
                    <option value="">-- Select Program --</option>
                    <?php foreach ($all_programs as $prog): ?>
                        <option value="<?php echo $prog['program_id']; ?>" data-dept="<?php echo $prog['department_id']; ?>" style="display:none;"><?php echo htmlspecialchars($prog['program_name']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label>Level</label>
                <select name="level" id="edit-level" class="form-control" required>
                    <option value="1">Level 100</option>
                    <option value="2">Level 200</option>
                    <option value="3">Level 300</option>
                    <option value="4">Level 400</option>
                </select>
            </div>
            <button type="submit" name="edit_student" class="btn">
                <i class="fas fa-save"></i>
                Update Student Record
            </button>
        </form>
    </div>
</div>
<!-- Add Staff Modal -->
<div id="add-staff-modal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <h3 class="modal-title">Add New Staff Member</h3>
            <button class="close-btn">&times;</button>
        </div>
        <form method="POST">
            <div class="form-group"><label>First Name</label><input type="text" name="first_name" class="form-control" required></div>
            <div class="form-group"><label>Last Name</label><input type="text" name="last_name" class="form-control" required></div>
            <div class="form-group"><label>Email</label><input type="email" name="email" class="form-control" required></div>
            <div class="form-group"><label>Date of Birth (for birthdays)</label><input type="date" name="dob" class="form-control"></div>
            <div class="form-group"><label>Staff ID Number</label><input type="text" name="staff_id_num" class="form-control" placeholder="Automatically generated (e.g. ST001)" readonly></div>
            <div class="form-group">
                <label>Position</label>
                <select name="position" class="form-control" required>
                    <option value="">-- Select Position --</option>
                    <option value="Lecturer">Lecturer</option>
                    <option value="Dean">Dean</option>
                    <option value="HOD">HOD</option>
                    <option value="E.A">E.A</option>
                </select>
            </div>
            <div class="form-group" id="ea_faculty_group" style="display:none;">
                <label>Assigned School/Faculty</label>
                <select name="ea_faculty_id" class="form-control">
                    <option value="">-- All Schools (General EA) --</option>
                    <?php foreach ($all_faculties as $f): ?>
                        <option value="<?php echo $f['faculty_id']; ?>"><?php echo htmlspecialchars($f['faculty_name']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <p style="font-size:0.85rem;color:#666;margin-bottom:12px;">Staff will be prompted to set their own password on first login.</p>
            <button type="submit" name="add_staff" class="btn"><i class="fas fa-save"></i> Save Staff</button>
        </form>
    </div>
</div>

<!-- Edit Staff Modal -->
<div id="edit-staff-modal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <h3 class="modal-title">Edit Staff Details</h3>
            <button class="close-btn">&times;</button>
        </div>
        <form method="POST">
            <input type="hidden" name="user_id" id="edit-staff-id">
            <div class="form-group"><label>First Name</label><input type="text" name="first_name" id="edit-staff-first-name" class="form-control" required></div>
            <div class="form-group"><label>Last Name</label><input type="text" name="last_name" id="edit-staff-last-name" class="form-control" required></div>
            <div class="form-group"><label>Email</label><input type="email" name="email" id="edit-staff-email" class="form-control" required></div>
            <div class="form-group"><label>Date of Birth (for birthdays)</label><input type="date" name="dob" id="edit-staff-dob" class="form-control"></div>
            <div class="form-group"><label>Staff ID Number</label><input type="text" name="staff_id_num" id="edit-staff-id-num" class="form-control" readonly></div>
            <div class="form-group">
                <label>Position</label>
                <select name="position" id="edit-staff-position" class="form-control" required>
                    <option value="">-- Select Position --</option>
                    <option value="Lecturer">Lecturer</option>
                    <option value="Dean">Dean</option>
                    <option value="HOD">HOD</option>
                    <option value="E.A">E.A</option>
                </select>
            </div>
            <div class="form-group" id="edit-ea-faculty-group" style="display:none;">
                <label>Assigned School/Faculty</label>
                <select name="ea_faculty_id" id="edit-staff-faculty" class="form-control">
                    <option value="">-- All Schools (General EA) --</option>
                    <?php foreach ($all_faculties as $f): ?>
                        <option value="<?php echo $f['faculty_id']; ?>"><?php echo htmlspecialchars($f['faculty_name']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group" style="display:flex; align-items:center; gap:10px;">
                <input type="checkbox" name="is_active" id="edit-staff-active" value="1">
                <label for="edit-staff-active" style="margin:0;">Active Account</label>
            </div>
            <button type="submit" name="edit_staff" class="btn"><i class="fas fa-save"></i> Update Staff</button>
        </form>
    </div>
</div>

<!-- View Student Details Modal -->
<div id="view-student-modal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <h3 class="modal-title"><i class="fas fa-user-graduate"></i> Student Academic Profile</h3>
            <button class="close-btn">&times;</button>
        </div>
        <div id="view-student-results-container" style="padding: 20px;">
            <div style="text-align: center; padding: 40px;">
                <i class="fas fa-spinner fa-spin" style="font-size: 2rem; color: var(--primary);"></i>
                <p style="margin-top: 10px; color: #718096;">Loading student records...</p>
            </div>
        </div>
        <div class="modal-footer" style="padding: 15px 20px; border-top: 1px solid #edf2f7; text-align: right;">
            <button type="button" class="btn btn-secondary close-btn">Close</button>
        </div>
    </div>
</div>

<!-- Add Course Modal -->
<div id="add-course-modal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <h3 class="modal-title">Add New Course</h3>
            <button class="close-btn">&times;</button>
        </div>
        <form method="POST">
            <div class="form-group"><label>Course Code</label><input type="text" name="course_code" class="form-control" placeholder="e.g. CVE 401" required></div>
            <div class="form-group"><label>Course Name</label><input type="text" name="course_name" class="form-control" required></div>
            <div class="form-group">
                <label>Faculty</label>
                <select name="faculty_id" class="form-control" required>
                    <option value="">-- Select Faculty --</option>
                    <?php foreach ($all_faculties as $f): ?>
                        <option value="<?php echo $f['faculty_id']; ?>"><?php echo htmlspecialchars($f['faculty_name']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group"><label>Credits</label><input type="number" name="credits" class="form-control" value="3" min="1" max="6" required></div>
            <div class="form-group">
                <label>Course Level</label>
                <select name="course_level" class="form-control" required>
                    <option value="100">Level 100</option>
                    <option value="200">Level 200</option>
                    <option value="300">Level 300</option>
                    <option value="400">Level 400</option>
                </select>
            </div>
            <div style="display:grid; grid-template-columns: 1fr 1fr; gap:15px; margin-bottom:15px;">
                <div class="form-group">
                    <label>Academic Year</label>
                    <input type="text" name="academic_year" class="form-control" value="<?= htmlspecialchars($globalYear) ?>" pattern="\d{4}/\d{4}" title="Format must be YYYY/YYYY (e.g. 2025/2026)" placeholder="e.g. 2025/2026" required>
                </div>
                <div class="form-group">
                    <label>Semester</label>
                    <select name="semester" class="form-control">
                        <option value="First">First Semester</option>
                        <option value="Second">Second Semester</option>
                    </select>
                </div>
            </div>
            <div class="form-group">
                <label>Assign to Programs (Select multiple)</label>
                </select>
                <small style="color: #718096;">Hold Ctrl (Cmd) to select multiple programs</small>
            </div>
            <button type="submit" name="add_course" class="btn"><i class="fas fa-save"></i> Save Course</button>
        </form>
    </div>
</div>


<!-- Assign Course to Lecturer Modal -->
<div id="assign-course-modal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <h3 class="modal-title"><i class="fas fa-link"></i> Assign Course to Lecturer</h3>
            <button class="close-btn">&times;</button>
        </div>
        <form method="POST">
            <div class="form-group">
                <label>Courses (Select multiple)</label>
                <select name="assign_course_ids[]" class="form-control" multiple style="height: 150px;" required>
                    <?php
                    // Only show courses that are NOT yet assigned to any lecturer (per user request)
                    $unassigned_courses_stmt = $pdo->prepare("
                        SELECT course_id, course_code, course_name 
                        FROM courses 
                        WHERE course_id NOT IN (
                            SELECT DISTINCT course_id 
                            FROM class_sections 
                            WHERE faculty_id IS NOT NULL 
                              AND (semester = ? OR semester = ? OR (semester='1' AND ?='First') OR (semester='2' AND ?='Second') OR (semester='First' AND ?='1') OR (semester='Second' AND ?='2'))
                              AND academic_year = ?
                        )
                        ORDER BY course_code
                    ");
                    $unassigned_courses_stmt->execute([$filterSemInt, $filterSem, $filterSem, $filterSem, $filterSem, $filterSem, $filterYear]);
                    $unassigned_courses = $unassigned_courses_stmt->fetchAll();
                    
                    if (empty($unassigned_courses)) {
                        echo '<option value="" disabled>All courses are currently assigned</option>';
                    } else {
                        foreach ($unassigned_courses as $ac) {
                            echo '<option value="'.$ac['course_id'].'">'.htmlspecialchars($ac['course_code'] . ' - ' . $ac['course_name']).'</option>';
                        }
                    }
                    ?>
                </select>
                <small style="color: #718096;">Hold Ctrl (Cmd) to select multiple courses.</small>
            </div>
            <div class="form-group">
                <label>Assign to Lecturer</label>
                <select name="lecturer_id" class="form-control" required>
                    <option value="">-- Select Lecturer --</option>
                    <?php
                    $lecturers = $pdo->query("SELECT u.user_id, u.first_name, u.last_name, s.staff_number, s.position FROM users u JOIN staff s ON u.user_id = s.staff_id WHERE u.role='staff' ORDER BY u.first_name")->fetchAll();
                    foreach ($lecturers as $lec): ?>
                        <option value="<?php echo $lec['user_id']; ?>">
                            <?php echo htmlspecialchars($lec['first_name'] . ' ' . $lec['last_name'] . ' (' . $lec['staff_number'] . ' - ' . $lec['position'] . ')'); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <button type="submit" name="assign_course" class="btn"><i class="fas fa-check"></i> Assign Course</button>
        </form>
    </div>
</div>

<!-- Add Announcement Modal -->
<div id="add-announcement-modal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <h3 class="modal-title">New Announcement</h3>
            <button class="close-btn">&times;</button>
        </div>
        <form method="POST">
            <div class="form-group"><label>Title</label><input type="text" name="ann_title" class="form-control" required></div>
            <div class="form-group">
                <label>Content</label>
                <textarea name="ann_content" class="form-control" rows="5" required style="resize:vertical;"></textarea>
            </div>
            <div class="form-group" style="display:flex;align-items:center;gap:10px;">
                <input type="checkbox" name="publish_now" id="publish_now" value="1">
                <label for="publish_now" style="margin:0;">Publish immediately</label>
            </div>
            <div class="form-group">
                <label>Expiry Date (Optional)</label>
                <input type="datetime-local" class="form-control" name="expires_at">
            </div>
            <button type="submit" name="add_announcement" class="btn"><i class="fas fa-paper-plane"></i> Save Announcement</button>
        </form>
    </div>
</div>

<!-- Edit Announcement Modal -->
<div id="edit-announcement-modal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <h3 class="modal-title">Edit Announcement</h3>
            <button class="close-btn">&times;</button>
        </div>
        <form method="POST">
            <input type="hidden" name="announcement_id" id="edit-ann-id">
            <div class="form-group"><label>Title</label><input type="text" name="ann_title" id="edit-ann-title" class="form-control" required></div>
            <div class="form-group">
                <label>Content</label>
                <textarea name="ann_content" id="edit-ann-content" class="form-control" rows="8" required style="resize:vertical;"></textarea>
            </div>
            <div class="form-group" style="display:flex;align-items:center;gap:10px;">
                <input type="checkbox" name="publish_now" id="edit-ann-publish" value="1">
                <label for="edit-ann-publish" style="margin:0;">Is Published</label>
            </div>
            <div class="form-group">
                <label>Expiry Date (Optional)</label>
                <input type="datetime-local" class="form-control" name="expires_at" id="edit-ann-expiry">
            </div>
            <button type="submit" name="edit_announcement" class="btn"><i class="fas fa-save"></i> Update Announcement</button>
        </form>
    </div>
</div>

<!-- Edit Course Modal -->
<div id="edit-course-modal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <h3 class="modal-title">Edit Course</h3>
            <button class="close-btn">&times;</button>
        </div>
        <form method="POST">
            <input type="hidden" name="course_id" id="edit-course-id">
            <div class="form-group"><label>Course Code</label><input type="text" name="course_code" id="edit-course-code" class="form-control" required></div>
            <div class="form-group"><label>Course Name</label><input type="text" name="course_name" id="edit-course-name" class="form-control" required></div>
            <div class="form-group">
                <label>Faculty</label>
                <select name="faculty_id" id="edit-course-faculty" class="form-control" required>
                    <option value="">-- Select Faculty --</option>
                    <?php foreach ($all_faculties as $f): ?>
                        <option value="<?php echo $f['faculty_id']; ?>"><?php echo htmlspecialchars($f['faculty_name']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group"><label>Credits</label><input type="number" name="credits" id="edit-course-credits" class="form-control" min="1" max="6" required></div>
            <div class="form-group">
                <label>Course Level</label>
                <select name="course_level" id="edit-course-level" class="form-control" required>
                    <option value="100">Level 100</option>
                    <option value="200">Level 200</option>
                    <option value="300">Level 300</option>
                    <option value="400">Level 400</option>
                </select>
            </div>
            <div class="form-group">
                <label>Assigned Lecturer</label>
                <select name="lecturer_id" id="edit-course-lecturer" class="form-control">
                    <option value="">-- No Lecturer Assigned --</option>
                    <?php
                    $lecturers = $pdo->query("SELECT u.user_id, u.first_name, u.last_name, s.staff_number, s.position FROM users u JOIN staff s ON u.user_id = s.staff_id WHERE u.role='staff' ORDER BY u.first_name")->fetchAll();
                    foreach ($lecturers as $lec): ?>
                        <option value="<?php echo $lec['user_id']; ?>">
                            <?php echo htmlspecialchars($lec['first_name'] . ' ' . $lec['last_name'] . ' (' . $lec['staff_number'] . ' - ' . $lec['position'] . ')'); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div style="display:grid; grid-template-columns: 1fr 1fr; gap:15px; margin-bottom:15px;">
                <div class="form-group">
                    <label>Academic Year</label>
                    <input type="text" name="academic_year" id="edit-course-year" class="form-control" placeholder="e.g. 2025/2026" required>
                </div>
                <div class="form-group">
                    <label>Semester</label>
                    <select name="semester" id="edit-course-semester" class="form-control">
                        <option value="First">First Semester</option>
                        <option value="Second">Second Semester</option>
                    </select>
                </div>
            </div>
            <div class="form-group">
                <label>Assign to Programs (Select multiple)</label>
                <select name="program_ids[]" id="edit-course-programs" class="form-control" multiple style="height: 120px;">
                    <?php
                    foreach ($progs as $p) {
                        echo '<option value="'.$p['program_id'].'">'.htmlspecialchars($p['program_name']).'</option>';
                    }
                    ?>
                </select>
                <small style="color: #718096;">Hold Ctrl (Cmd) to select multiple programs</small>
            </div>
            <button type="submit" name="edit_course" class="btn"><i class="fas fa-save"></i> Update Course</button>
        </form>
    </div>
</div>

<!-- Removed duplicated system settings block -->

<script>
function fillEditCourseModal(course) {
    document.getElementById('edit-course-id').value = course.course_id;
    document.getElementById('edit-course-code').value = course.course_code;
    document.getElementById('edit-course-name').value = course.course_name;
    document.getElementById('edit-course-faculty').value = course.faculty_id;
    document.getElementById('edit-course-credits').value = course.credits;
    document.getElementById('edit-course-year').value = course.academic_year;
    document.getElementById('edit-course-semester').value = course.semester;
    
    if (document.getElementById('edit-course-level')) {
        document.getElementById('edit-course-level').value = course.course_level || 100;
    }
    if (document.getElementById('edit-course-lecturer')) {
        // Handle unassigned or empty lecturer
        document.getElementById('edit-course-lecturer').value = course.lecturers ? course.lecturer_id || '' : '';
    }
    
    // Clear selections
    const select = document.getElementById('edit-course-programs');
    if (select) {
        for (let i = 0; i < select.options.length; i++) {
            select.options[i].selected = false;
        }
        
        // Select programs
        if (course.programs) {
            const progNames = course.programs.split(', ');
            for (let i = 0; i < select.options.length; i++) {
                if (progNames.includes(select.options[i].text)) {
                    select.options[i].selected = true;
                }
            }
        }
    }
}

function fillEditStaffModal(staff) {
    document.getElementById('edit-staff-id').value = staff.user_id;
    document.getElementById('edit-staff-first-name').value = staff.first_name;
    document.getElementById('edit-staff-last-name').value = staff.last_name;
    document.getElementById('edit-staff-email').value = staff.email;
    document.getElementById('edit-staff-id-num').value = staff.staff_number;
    document.getElementById('edit-staff-position').value = staff.position;
    document.getElementById('edit-staff-faculty').value = staff.faculty_id || '';
    document.getElementById('edit-staff-active').checked = staff.is_active == 1;
    const dobEl = document.getElementById('edit-staff-dob');
    if (dobEl) dobEl.value = (staff.date_of_birth && staff.date_of_birth !== '0000-00-00') ? staff.date_of_birth.substring(0, 10) : '';

    // Toggle faculty group based on position
    const editEAGroup = document.getElementById('edit-ea-faculty-group');
    if(staff.position === 'E.A') {
        editEAGroup.style.display = 'block';
    } else {
        editEAGroup.style.display = 'none';
    }
}

function fillEditAnnouncementModal(ann) {
    document.getElementById('edit-ann-id').value = ann.announcement_id;
    document.getElementById('edit-ann-title').value = ann.title;
    document.getElementById('edit-ann-content').value = ann.content;
    document.getElementById('edit-ann-publish').checked = ann.is_published == 1;
    
    if (ann.expires_at) {
        // Format YYYY-MM-DDTHH:MM for datetime-local
        const expiry = ann.expires_at.replace(' ', 'T').substring(0, 16);
        document.getElementById('edit-ann-expiry').value = expiry;
    } else {
        document.getElementById('edit-ann-expiry').value = '';
    }
    
    document.getElementById('edit-announcement-modal').style.display = 'flex';
}

function openRejectModal(appId) {
    document.getElementById('reject-app-id').value = appId;
    document.getElementById('reject-app-modal').style.display = 'flex';
}

function fillEditAppModal(app) {
    document.getElementById('edit-app-id').value = app.app_id;
    document.getElementById('edit-app-name').value = app.name;
    document.getElementById('edit-app-category').value = app.category;
    document.getElementById('edit-app-publisher').value = app.publisher || '';
    document.getElementById('edit-app-description').value = app.description || '';
    document.getElementById('edit-app-color').value = app.color_code || '#667eea';
    document.getElementById('edit-app-fa-icon').value = app.font_awesome_icon || '';
    document.getElementById('edit-app-download-url').value = app.download_url || '';
    document.getElementById('edit-app-rating').value = app.rating || 0;
    document.getElementById('edit-app-published').checked = app.is_published == 1;
    
    document.getElementById('edit-app-modal').style.display = 'flex';
}

document.addEventListener('DOMContentLoaded', function() {
    // EA Faculty field toggle (Add Modal)
    const positionSelect = document.querySelector('select[name="position"]');
    const eaFacultyGroup = document.getElementById('ea_faculty_group');
    if (positionSelect && eaFacultyGroup) {
        positionSelect.addEventListener('change', function() {
            eaFacultyGroup.style.display = (this.value === 'E.A' || this.value === 'Dean') ? 'block' : 'none';
        });
    }

    // EA Faculty field toggle (Edit Modal)
    const editPositionSelect = document.getElementById('edit-staff-position');
    const editEAFacultyGroup = document.getElementById('edit-ea-faculty-group');
    if (editPositionSelect && editEAFacultyGroup) {
        editPositionSelect.addEventListener('change', function() {
            editEAFacultyGroup.style.display = (this.value === 'E.A' || this.value === 'Dean') ? 'block' : 'none';
        });
    }

    // View Student Details Fetching (Event Delegation)
    document.addEventListener('click', function(e) {
        const link = e.target.closest('.student-name-link');
        if (link) {
            const studentId = link.getAttribute('data-id');
            const viewStudentModal = document.getElementById('view-student-modal');
            const resultsContainer = document.getElementById('view-student-results-container');
            
            if (viewStudentModal && resultsContainer) {
                // Show modal and loading state
                viewStudentModal.style.display = 'flex';
                document.body.style.overflow = 'hidden';
                
                resultsContainer.innerHTML = `
                    <div style="text-align: center; padding: 40px;">
                        <i class="fas fa-spinner fa-spin" style="font-size: 2rem; color: var(--primary);"></i>
                        <p style="margin-top: 10px; color: #718096;">Loading student records...</p>
                    </div>
                `;

                // Fetch data
                fetch(`get_student_details?student_id=${studentId}`)
                    .then(response => response.text())
                    .then(html => {
                        resultsContainer.innerHTML = html;
                    })
                    .catch(err => {
                        resultsContainer.innerHTML = `<p class="error">Error loading student data. Please try again.</p>`;
                        console.error('Error:', err);
                    });
            }
        }
    });

    // Handle AJAX filtering inside the modal
    document.addEventListener('change', function(e) {
        if (e.target && e.target.id === 'modal-session-filter') {
            const studentId = e.target.getAttribute('data-student-id');
            const sessionVal = e.target.value;
            const resultsContainer = document.getElementById('view-student-results-container');
            
            if (resultsContainer) {
                resultsContainer.style.opacity = '0.5'; // Visual feedback
                
                fetch(`get_student_details?student_id=${studentId}&filter_session=${encodeURIComponent(sessionVal)}`)
                    .then(response => response.text())
                    .then(html => {
                        resultsContainer.innerHTML = html;
                        resultsContainer.style.opacity = '1';
                    })
                    .catch(err => {
                        resultsContainer.innerHTML = `<p class="error">Error filtering data.</p>`;
                        resultsContainer.style.opacity = '1';
                    });
            }
        }
    });
});
</script>

<!-- Edit Timetable Slot Modal -->
<div id="edit-timetable-modal" style="display:none; position:fixed; top:0; left:0; width:100%; height:100%; background:rgba(0,0,0,0.55); z-index:9999; justify-content:center; align-items:center;">
    <div style="background:#fff; padding:32px; border-radius:16px; width:92%; max-width:480px; position:relative; box-shadow: 0 25px 50px -12px rgba(0,0,0,0.25);">
        <button onclick="closeTimetableModal()" style="position:absolute; top:16px; right:16px; background:none; border:none; font-size:1.3rem; cursor:pointer; color:#64748b; line-height:1;">&times;</button>
        <h2 style="margin:0 0 24px 0; color:#1e293b; font-size:1.2rem;"><i class="fas fa-edit" style="color:#4f46e5; margin-right:8px;"></i> Edit Timetable Slot</h2>
        <form method="POST">
            <input type="hidden" name="update_resit_slot" value="1">
            <input type="hidden" name="slot_id" id="edit-slot-id">
            <div style="display:grid; grid-template-columns:1fr 1fr; gap:14px;">
                <div style="grid-column:span 2;">
                    <label style="font-size:0.85rem; font-weight:700; color:#475569; display:block; margin-bottom:4px;">Type</label>
                    <select name="rs_type" id="edit-rs-type" class="form-control" style="width:100%;">
                        <option value="semester">Semester</option>
                        <option value="resit">Re-Sit</option>
                    </select>
                </div>
                <div style="grid-column:span 2;">
                    <label style="font-size:0.85rem; font-weight:700; color:#475569; display:block; margin-bottom:4px;">Course Code</label>
                    <input type="text" name="rs_course_id" id="edit-rs-course-id" class="form-control" style="width:100%;" required>
                </div>
                <div style="grid-column:span 2;" id="edit-slot-day-group">
                    <label style="font-size:0.85rem; font-weight:700; color:#475569; display:block; margin-bottom:4px;">Day <small style="color:#6366f1;">(Weekly)</small></label>
                    <select name="rs_day" id="edit-rs-day" class="form-control" style="width:100%;">
                        <option value="Monday">Monday</option>
                        <option value="Tuesday">Tuesday</option>
                        <option value="Wednesday">Wednesday</option>
                        <option value="Thursday">Thursday</option>
                        <option value="Friday">Friday</option>
                        <option value="Saturday">Saturday</option>
                        <option value="Sunday">Sunday</option>
                        <option value="TBA">TBA</option>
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
                    <input type="text" name="rs_venue" id="edit-rs-venue" class="form-control" style="width:100%;" placeholder="e.g. Hall 1">
                </div>
            </div>
            <div style="margin-top:24px; display:flex; gap:10px;">
                <button type="submit" style="flex:1; background:#4f46e5; color:white; border:none; padding:12px; border-radius:8px; font-weight:700; cursor:pointer; font-size:0.95rem;">
                    <i class="fas fa-save"></i> Save Changes
                </button>
                <button type="button" onclick="closeTimetableModal()" style="flex:1; background:#f1f5f9; color:#475569; border:none; padding:12px; border-radius:8px; font-weight:700; cursor:pointer; font-size:0.95rem;">
                    Cancel
                </button>
            </div>
        </form>
    </div>
</div>

<script>
function toggleEditSlotDate(val) {
    var dateGrp = document.getElementById('edit-slot-date-group');
    var dayGrp = document.getElementById('edit-slot-day-group');
    var dateInp = document.getElementById('edit-rs-date');
    
    if (val === 'semester') {
        dateGrp.style.display = 'none';
        dayGrp.style.display = 'block';
        dateInp.removeAttribute('required');
    } else {
        dateGrp.style.display = 'block';
        dayGrp.style.display = 'none';
        dateInp.setAttribute('required', 'required');
    }
}

// Ensure toggle works when type is changed manually in modal
document.getElementById('edit-rs-type').addEventListener('change', function() {
    toggleEditSlotDate(this.value);
});

function openTimetableEditModal(slot) {
    const modal = document.getElementById('edit-timetable-modal');
    if (!modal) return;
    document.getElementById('edit-slot-id').value = slot.id;
    document.getElementById('edit-rs-type').value = slot.type;
    document.getElementById('edit-rs-course-id').value = slot.course_id;
    
    // Fill day/date
    if (slot.type === 'semester') {
        document.getElementById('edit-rs-day').value = slot.day_of_week || 'Monday';
        document.getElementById('edit-rs-date').value = '';
    } else {
        document.getElementById('edit-rs-date').value = slot.exam_date || '';
        document.getElementById('edit-rs-day').value = 'Monday';
    }
    
    // Set initial field visibility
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

<!-- Add App Modal -->
<div id="add-app-modal" style="display:none; position:fixed; top:0; left:0; width:100%; height:100%; background:rgba(0,0,0,0.55); z-index:9999; justify-content:center; align-items:center; overflow-y:auto; padding: 20px 0;">
    <div style="background:#fff; padding:32px; border-radius:16px; width:92%; max-width:600px; position:relative; box-shadow: 0 25px 50px -12px rgba(0,0,0,0.25); margin: auto;">
        <button onclick="this.closest('#add-app-modal').style.display='none'" style="position:absolute; top:16px; right:16px; background:none; border:none; font-size:1.3rem; cursor:pointer; color:#64748b; line-height:1;">&times;</button>
        <h2 style="margin:0 0 24px 0; color:#1e293b; font-size:1.2rem;"><i class="fas fa-plus-circle" style="color:#10b981; margin-right:8px;"></i> Add New App</h2>
        <form method="POST" enctype="multipart/form-data">
            <input type="hidden" name="add_app" value="1">
            <div style="display:grid; grid-template-columns:1fr 1fr; gap:16px;">
                <div style="grid-column: span 2;">
                    <label style="font-size:0.85rem; font-weight:700; color:#475569; display:block; margin-bottom:4px;">App Name</label>
                    <input type="text" name="app_name" class="form-control" style="width:100%;" required placeholder="e.g. CATUC Mobile">
                </div>
                <div>
                    <label style="font-size:0.85rem; font-weight:700; color:#475569; display:block; margin-bottom:4px;">Category</label>
                    <input type="text" name="category" class="form-control" style="width:100%;" required placeholder="e.g. Education">
                </div>
                <div>
                    <label style="font-size:0.85rem; font-weight:700; color:#475569; display:block; margin-bottom:4px;">Publisher</label>
                    <input type="text" name="publisher" class="form-control" style="width:100%;" placeholder="CATUC IT Solutions">
                </div>
                <div style="grid-column: span 2;">
                    <label style="font-size:0.85rem; font-weight:700; color:#475569; display:block; margin-bottom:4px;">Description</label>
                    <textarea name="description" class="form-control" style="width:100%; min-height:100px; font-family:inherit;" placeholder="Describe what the app does..."></textarea>
                </div>
                <div>
                    <label style="font-size:0.85rem; font-weight:700; color:#475569; display:block; margin-bottom:4px;">Theme Color</label>
                    <input type="color" name="color_code" class="form-control" style="width:100%; height:42px; padding:4px;" value="#667eea">
                </div>
                <div>
                    <label style="font-size:0.85rem; font-weight:700; color:#475569; display:block; margin-bottom:4px;">FontAwesome Icon</label>
                    <input type="text" name="fa_icon" class="form-control" style="width:100%;" placeholder="fas fa-graduation-cap">
                </div>
                <div style="grid-column: span 2;">
                    <label style="font-size:0.85rem; font-weight:700; color:#475569; display:block; margin-bottom:4px;">Download URL</label>
                    <input type="url" name="download_url" class="form-control" style="width:100%;" placeholder="https://...">
                </div>
                <div>
                    <label style="font-size:0.85rem; font-weight:700; color:#475569; display:block; margin-bottom:4px;">Is Published?</label>
                    <div style="margin-top:8px;">
                        <input type="checkbox" name="is_published" value="1" checked> Yes
                    </div>
                </div>
                <div style="grid-column: span 2; padding: 10px; background: #f8fafc; border-radius: 8px; border: 1px dashed #e2e8f0; margin-top: 10px;">
                    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 16px;">
                        <div>
                            <label style="font-size:0.85rem; font-weight:700; color:#3ddc84; display:block; margin-bottom:4px;"><i class="fab fa-android"></i> Android APK</label>
                            <input type="file" name="app_apk" accept=".apk" class="form-control" style="width:100%;">
                        </div>
                        <div>
                            <label style="font-size:0.85rem; font-weight:700; color:#1a202c; display:block; margin-bottom:4px;"><i class="fab fa-apple"></i> iOS IPA</label>
                            <input type="file" name="app_ipa" accept=".ipa" class="form-control" style="width:100%;">
                        </div>
                    </div>
                </div>
                <div style="grid-column: span 1;">
                    <label style="font-size:0.85rem; font-weight:700; color:#475569; display:block; margin-bottom:4px;">App Icon</label>
                    <input type="file" name="app_icon" accept="image/*" class="form-control" style="width:100%;">
                </div>
                <div style="grid-column: span 1;">
                    <label style="font-size:0.85rem; font-weight:700; color:#475569; display:block; margin-bottom:4px;">Screenshots (Multiple)</label>
                    <input type="file" name="screenshots[]" multiple accept="image/*" class="form-control" style="width:100%;">
                </div>
            </div>
            <div style="margin-top:24px; display:flex; gap:12px;">
                <button type="submit" style="flex:1; background:#10b981; color:white; border:none; padding:12px; border-radius:8px; font-weight:700; cursor:pointer; font-size:0.95rem;">
                    <i class="fas fa-check-circle"></i> Create App
                </button>
                <button type="button" onclick="this.closest('#add-app-modal').style.display='none'" style="flex:1; background:#f1f5f9; color:#475569; border:none; padding:12px; border-radius:8px; font-weight:700; cursor:pointer; font-size:0.95rem;">
                    Cancel
                </button>
            </div>
        </form>
    </div>
</div>

<!-- Edit App Modal -->
<div id="edit-app-modal" style="display:none; position:fixed; top:0; left:0; width:100%; height:100%; background:rgba(0,0,0,0.55); z-index:9999; justify-content:center; align-items:center; overflow-y:auto; padding: 20px 0;">
    <div style="background:#fff; padding:32px; border-radius:16px; width:92%; max-width:600px; position:relative; box-shadow: 0 25px 50px -12px rgba(0,0,0,0.25); margin: auto;">
        <button onclick="this.closest('#edit-app-modal').style.display='none'" style="position:absolute; top:16px; right:16px; background:none; border:none; font-size:1.3rem; cursor:pointer; color:#64748b; line-height:1;">&times;</button>
        <h2 style="margin:0 0 24px 0; color:#1e293b; font-size:1.2rem;"><i class="fas fa-edit" style="color:#4f46e5; margin-right:8px;"></i> Edit App</h2>
        <form method="POST" enctype="multipart/form-data">
            <input type="hidden" name="update_app" value="1">
            <input type="hidden" name="app_id" id="edit-app-id">
            <div style="display:grid; grid-template-columns:1fr 1fr; gap:16px;">
                <div style="grid-column: span 2;">
                    <label style="font-size:0.85rem; font-weight:700; color:#475569; display:block; margin-bottom:4px;">App Name</label>
                    <input type="text" name="app_name" id="edit-app-name" class="form-control" style="width:100%;" required>
                </div>
                <div>
                    <label style="font-size:0.85rem; font-weight:700; color:#475569; display:block; margin-bottom:4px;">Category</label>
                    <input type="text" name="category" id="edit-app-category" class="form-control" style="width:100%;" required>
                </div>
                <div>
                    <label style="font-size:0.85rem; font-weight:700; color:#475569; display:block; margin-bottom:4px;">Publisher</label>
                    <input type="text" name="publisher" id="edit-app-publisher" class="form-control" style="width:100%;">
                </div>
                <div style="grid-column: span 2;">
                    <label style="font-size:0.85rem; font-weight:700; color:#475569; display:block; margin-bottom:4px;">Description</label>
                    <textarea name="description" id="edit-app-description" class="form-control" style="width:100%; min-height:100px; font-family:inherit;"></textarea>
                </div>
                <div>
                    <label style="font-size:0.85rem; font-weight:700; color:#475569; display:block; margin-bottom:4px;">Theme Color</label>
                    <input type="color" name="color_code" id="edit-app-color" class="form-control" style="width:100%; height:42px; padding:4px;">
                </div>
                <div>
                    <label style="font-size:0.85rem; font-weight:700; color:#475569; display:block; margin-bottom:4px;">FontAwesome Icon</label>
                    <input type="text" name="fa_icon" id="edit-app-fa-icon" class="form-control" style="width:100%;">
                </div>
                <div style="grid-column: span 2;">
                    <label style="font-size:0.85rem; font-weight:700; color:#475569; display:block; margin-bottom:4px;">Download URL (External)</label>
                    <input type="url" name="download_url" id="edit-app-download-url" class="form-control" style="width:100%;">
                </div>
                <div>
                    <label style="font-size:0.85rem; font-weight:700; color:#475569; display:block; margin-bottom:4px;">Is Published?</label>
                    <div style="margin-top:8px;">
                        <input type="checkbox" name="is_published" id="edit-app-published" value="1"> Yes
                    </div>
                </div>
                <div style="grid-column: span 2; padding: 10px; background: #f8fafc; border-radius: 8px; border: 1px dashed #e2e8f0; margin-top: 10px;">
                    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 16px;">
                        <div>
                            <label style="font-size:0.85rem; font-weight:700; color:#3ddc84; display:block; margin-bottom:4px;"><i class="fab fa-android"></i> Update APK (Android)</label>
                            <input type="file" name="app_apk" accept=".apk" class="form-control" style="width:100%;">
                        </div>
                        <div>
                            <label style="font-size:0.85rem; font-weight:700; color:#1a202c; display:block; margin-bottom:4px;"><i class="fab fa-apple"></i> Update IPA (iOS)</label>
                            <input type="file" name="app_ipa" accept=".ipa" class="form-control" style="width:100%;">
                        </div>
                    </div>
                </div>
                <div style="grid-column: span 1;">
                    <label style="font-size:0.85rem; font-weight:700; color:#475569; display:block; margin-bottom:4px;">Update Icon</label>
                    <input type="file" name="app_icon" accept="image/*" class="form-control" style="width:100%;">
                </div>
            </div>
            <div style="margin-top:24px; display:flex; gap:12px;">
                <button type="submit" style="flex:1; background:#4f46e5; color:white; border:none; padding:12px; border-radius:8px; font-weight:700; cursor:pointer; font-size:0.95rem;">
                    <i class="fas fa-save"></i> Save Changes
                </button>
                <button type="button" onclick="this.closest('#edit-app-modal').style.display='none'" style="flex:1; background:#f1f5f9; color:#475569; border:none; padding:12px; border-radius:8px; font-weight:700; cursor:pointer; font-size:0.95rem;">
                    Cancel
                </button>
            </div>
        </form>
    </div>
</div>

<!-- Reject App Modal -->
<div id="reject-app-modal" style="display:none; position:fixed; top:0; left:0; width:100%; height:100%; background:rgba(0,0,0,0.55); z-index:9999; justify-content:center; align-items:center;">
    <div style="background:#fff; padding:32px; border-radius:16px; width:92%; max-width:400px; position:relative; box-shadow: 0 25px 50px -12px rgba(0,0,0,0.25);">
        <button onclick="this.closest('#reject-app-modal').style.display='none'" style="position:absolute; top:16px; right:16px; background:none; border:none; font-size:1.3rem; cursor:pointer; color:#64748b; line-height:1;">&times;</button>
        <h2 style="margin:0 0 15px 0; color:#e53e3e; font-size:1.2rem;"><i class="fas fa-times-circle"></i> Reject Application</h2>
        <form method="POST">
            <input type="hidden" name="reject_app" value="1">
            <input type="hidden" name="app_id" id="reject-app-id">
            <div class="form-group">
                <label style="font-size:0.85rem; font-weight:700; color:#475569; display:block; margin-bottom:8px;">Reason for Rejection (Visible to Developer)</label>
                <textarea name="admin_remarks" class="form-control" rows="4" style="width:100%;" required placeholder="Describe why the app was rejected..."></textarea>
            </div>
            <div style="margin-top:20px; display:flex; gap:10px;">
                <button type="submit" style="flex:1; background:#e53e3e; color:white; border:none; padding:12px; border-radius:8px; font-weight:700; cursor:pointer;">Confirm Reject</button>
                <button type="button" onclick="this.closest('#reject-app-modal').style.display='none'" style="flex:1; background:#f1f5f9; color:#475569; border:none; padding:12px; border-radius:8px; font-weight:700; cursor:pointer;">Cancel</button>
            </div>
        </form>
    </div>
</div>

<script>
// Toggle select all
document.addEventListener('DOMContentLoaded', function() {
    const selectAllAnn = document.getElementById('select-all-announcements');
    if (selectAllAnn) {
        selectAllAnn.addEventListener('change', function() {
            document.querySelectorAll('.announcement-checkbox').forEach(cb => cb.checked = this.checked);
        });
    }
});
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

