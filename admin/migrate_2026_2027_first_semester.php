<?php
/**
 * One-off migration: 2026/2027 First Semester teacher <-> course mapping.
 *
 * Source of truth: Tue-Sat timetable supplied by management + 2_Master_Course_List.txt.
 * Safe to re-run (idempotent): looks up courses by code, resolves lecturers by
 * fuzzy name match, updates courses.semester/faculty_id, and upserts one
 * class_sections row per course for academic_year='2026/2027', semester='1'.
 *
 * Run:  php admin/migrate_2026_2027_first_semester.php
 *  or as logged-in admin via browser (admin role required).
 */
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/auth.php';

$isCli = (php_sapi_name() === 'cli');
if (!$isCli) {
    requireLogin();
    if (($_SESSION['role'] ?? '') !== 'admin') { http_response_code(403); exit('Admin only.'); }
    header('Content-Type: text/plain; charset=utf-8');
}

$YEAR = '2026/2027';
$SEM  = '1'; // First semester

// ---- Timetable mapping: [course_code, lecturer search, level, notes] ----
// Resolved ambiguities:
//  - Thu "CSC 2104 Database Design & Management" is a timetable typo for CSC 2103
//    (Master: ML=CSC 2104, DB Design=CSC 2103). Taught by Mr. Adzefe.
//  - Fri "CNS 2102 Switching Routing..." is a typo for CNS 3102 (Master).
//  - CSC 2105 / ICT 2105 share one project, both mapped to Dr. Uwazie.
//  - ECE 3102 has no Master entry; created under ICT family if missing.
$MAP = [
    ['CSC 2105', 'Uwazie', 200], ['ICT 2105', 'Uwazie', 200],
    ['MAT 1106', 'Tanda', 100], ['ICT 3102', 'Nkouaha', 300],
    ['CNS 2104', 'Bruno', 200], ['CSC 2104', 'Foko', 200], // Machine Learning (Tue)
    ['CSC 3105', 'Bruno', 300], ['SWE 2101', 'JohnPaul', 200],
    ['CSC 3103', 'Foko', 300], ['PHI 1011', 'Emmanuel', 100],
    ['ENG 1012', 'Ngie', 100], ['MAT 1105', 'Theodore', 100],
    ['CNS 2101', 'Adzefe', 200], ['CNS 1101', 'Nyanga', 100],
    ['ICT 3104', 'Uwazie', 300], ['CSC 1101', 'Tanda', 100],
    ['ICT 2104', 'Adzefe', 200], ['CNS 1102', 'Tanda', 100],
    ['ICT 2103', 'JohnPaul', 200], ['CNS 3105', 'Adzefe', 300],
    ['SWE 3101', 'Ngwa Jude', 300], ['ECE 3102', 'Nyanga', 300],
    ['ICT 3106', 'Bruno', 300], ['FRE 1013', 'Lana', 100],
    ['ICT 2101', 'Adzefe', 200], ['ICT 1101', 'Ngwa Jude', 100],
    ['CNS 3103', 'Uwazie', 300], ['SWE 2102', 'Foko', 200],
    ['CSC 3102', 'Nyanga', 300], ['CNS 3107', 'Ngwa Jude', 300],
    ['CSC 2103', 'Adzefe', 200], // Thu DB Design (written as CSC 2104 on timetable)
    ['ICT 1103', 'Ndimoh', 100], ['ICT 2106', 'Nyanga', 200],
    ['CSC 3101', 'Paul Itor', 300], ['ICT 1102', 'Ndimoh', 100],
    ['SWE 2103', 'Ngwa Jude', 200], ['ICT 3105', 'JohnPaul', 300],
    ['CSC 2101', 'Bruno', 200], ['ICT 3103', 'Ndimoh', 300],
    ['CSC 2102', 'Tanda', 200], ['CNS 2102', 'Tamon', 200], // Data Communication
    ['CNS 3102', 'Nkouaha', 300], // Switching/Routing (written as CNS 2102 on timetable)
    ['CSC 1103', 'Aguokolo', 100], ['MAT 1101', 'Aguokolo', 100],
    ['CSC 1102', 'JohnPaul', 100], ['ICT 2102', 'Foko', 200],
    ['SWE 3103', 'Nyanga', 300], ['ICT 3101', 'Shillier', 300],
    ['ICT 2108', 'Foko', 200], ['ICT 3107', null, 300], // lecturer TBD
    ['CNS 3104', 'JohnPaul', 300], ['CNS 2103', 'Bruno', 200],
    ['SWE 3102', null, 300], // lecturer TBD
];

// Verified staff usernames (live DB, Oct 2026). null = no staff account exists;
// section is left UNASSIGNED so a student never appears as lecturer.
$LECTURER_BY_KEY = [
    'Uwazie'    => 'mruwazieemmanuel_lect',
    'Tanda'     => 'mrtandalewis_lect',
    'Nkouaha'   => 'nkouahaval2685',
    'Bruno'     => 'mrbrunoagowanji_lect',
    'Foko'      => 'mrfokotismael_lect',
    'JohnPaul'  => 'mrjohnpaulhampo_lect',
    'Emmanuel'  => null, // Fr. Emmanuel: no matching staff account
    'Ngie'      => 'florenceng8190',
    'Theodore'  => null, // Mr. Theodore: no staff account (NOT Aguokolo)
    'Adzefe'    => 'mradzefeabdulraman_lect',
    'Nyanga'    => 'mrnyangafabrice_lect',
    'Ngwa Jude' => 'mrngwajudeahangwa_lect',
    'Ndimoh'    => 'mrndimohmagnus_lect',
    'Paul Itor' => 'mrpaulitor_lect',
    'Aguokolo'  => 'mraguokolotheodore_lect',
    'Tamon'     => 'mrtamonelvis_lect',
    'Lana'      => null, // Mme. Lana: no staff account
    'Shillier'  => null, // Prof. Shillier Peter: no staff account
];

function normCode($c) { return strtoupper(preg_replace('/\s+/', '', trim($c))); }

function findLecturer($pdo, $key) {
    global $LECTURER_BY_KEY;
    if (!$key) return null;
    $username = $LECTURER_BY_KEY[$key] ?? null;
    if (!$username) return null;
    // Only ever return teaching/non-student accounts
    $s = $pdo->prepare("SELECT user_id, username, first_name, last_name, role FROM users
        WHERE username = ? AND role IN ('staff','professor','department_head','dean','admin') LIMIT 1");
    $s->execute([$username]);
    return $s->fetch() ?: null;
}

// True when the linked user is NOT a valid lecturer (e.g. a student that a
// previous fuzzy match assigned). Used to repair bad links with NULL.
function holderIsNotLecturer($pdo, $userId) {
    if (!$userId) return true;
    $s = $pdo->prepare("SELECT role FROM users WHERE user_id = ? LIMIT 1");
    $s->execute([$userId]);
    $role = $s->fetchColumn();
    return !in_array($role, ['staff','professor','department_head','dean','admin'], true);
}

$log = [];
$okSections = 0; $okCourses = 0; $missingLect = []; $missingCourse = [];

try {
    // 1. System session
    $pdo->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('academic_year', ?)
        ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([$YEAR]);
    $pdo->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('current_semester', 'First')
        ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute();
    $log[] = "System session set to $YEAR / First.";

    foreach ($MAP as [$code, $lectSearch, $level]) {
        $nc = normCode($code);
        // Find course by code ignoring spaces/case
        $cs = $pdo->prepare("SELECT course_id, course_code, course_name FROM courses
            WHERE REPLACE(UPPER(course_code), ' ', '') = ? LIMIT 1");
        $cs->execute([$nc]);
        $course = $cs->fetch();

        if (!$course) {
            // Create stub course so sections + course_programs can attach.
            // ECE 3102 and any future code land here; details can be edited in admin.
            $cid = $pdo->query("SELECT UUID()")->fetchColumn();
            $pdo->prepare("INSERT INTO courses (course_id, course_code, course_name, credits, course_level, semester, status)
                VALUES (?, ?, ?, 3, ?, '1', 'active')")
                ->execute([$cid, preg_replace('/(^[A-Z]+)(\d)/', '$1 $2', $nc), $code . ' (timetable import)', $level]);
            $course = ['course_id' => $cid, 'course_code' => $code, 'course_name' => $code];
            $log[] = "CREATED stub course $code.";
        }

        $lect = findLecturer($pdo, $lectSearch);
        if (!$lect) { $missingLect[$code] = $lectSearch ?? '(none on timetable)'; }

        // Repair rule: known teacher overwrites (fixes student-holders from the
        // old fuzzy matcher); unknown timetable teacher => UNASSIGNED (NULL),
        // never keep a holder the timetable does not name.
        $curFac = $pdo->prepare("SELECT faculty_id FROM courses WHERE course_id = ?");
        $curFac->execute([$course['course_id']]);
        $curFacId = $curFac->fetchColumn();
        if ($lect) {
            $newCourseFac = $lect['user_id'];
        } else {
            $newCourseFac = null;
            if ($curFacId) $log[] = "CLEARED holder from course $code (timetable teacher has no account).";
        }

        // Legacy direct link on courses (used by some admin views) + semester/level/status
        $pdo->prepare("UPDATE courses SET semester = '1', course_level = ?, status = 'active',
                faculty_id = ?, academic_year = ?
            WHERE course_id = ?")
            ->execute([$level, $newCourseFac, $YEAR, $course['course_id']]);
        $okCourses++;

        // Canonical teacher mapping: one active section per course for 2026/2027 First
        $sectionCode = $nc . '-1-2026';
        $ex = $pdo->prepare("SELECT section_id, faculty_id FROM class_sections
            WHERE course_id = ? AND academic_year = ? AND semester IN ('1','First') LIMIT 1");
        $ex->execute([$course['course_id'], $YEAR]);
        $row = $ex->fetch();
        if ($row) {
            if ($lect) {
                $newSecFac = $lect['user_id'];
            } else {
                $newSecFac = null;
                if ($row['faculty_id']) $log[] = "CLEARED holder from section $sectionCode (timetable teacher has no account).";
            }
            $pdo->prepare("UPDATE class_sections SET faculty_id = ?,
                section_code = ?, is_active = 1 WHERE section_id = ?")
                ->execute([$newSecFac, $sectionCode, $row['section_id']]);
        } else {
            $sid = $pdo->query("SELECT UUID()")->fetchColumn();
            $pdo->prepare("INSERT INTO class_sections (section_id, section_code, course_id, faculty_id, semester, academic_year, max_capacity, is_active)
                VALUES (?, ?, ?, ?, '1', ?, 50, 1)")
                ->execute([$sid, $sectionCode, $course['course_id'], $lect['user_id'] ?? null, $YEAR]);
        }
        $okSections++;
    }

    $log[] = "Courses touched: $okCourses. Sections upserted for $YEAR/First: $okSections.";
    if ($missingLect) { $log[] = " lecturers NOT resolved (create staff accounts / re-run):"; foreach ($missingLect as $c => $s) $log[] = "  - $c searched as '$s'"; }
    $log[] = "Student->course visibility comes from course_programs (Master list); this script did not delete links.";
    $log[] = "Manually confirm in admin: ICT 3107 + SWE 3102 lecturers; ECE 3102 stub details.";
} catch (Exception $e) {
    http_response_code(500);
    $log[] = "FAILED: " . $e->getMessage();
}

echo implode("\n", $log) . "\n";
