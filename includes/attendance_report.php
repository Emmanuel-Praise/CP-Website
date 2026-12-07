<?php
/**
 * Shared attendance reporting helpers.
 *
 * Used by the weekly e-mail cron, the admin preview/test screen and the
 * Examinations Authority Excel download. All dates are handled in the
 * portal timezone (Africa/Lagos).
 */
declare(strict_types=1);

require_once __DIR__ . '/xlsx_writer.php';

function catucAttendanceTimezone(): DateTimeZone
{
    return new DateTimeZone('Africa/Lagos');
}

function catucAttendanceEnsureSchema(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }

    try {
        $type = $pdo->query("
            SELECT DATA_TYPE FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = 'system_settings'
              AND COLUMN_NAME = 'setting_value'
        ")->fetchColumn();
        if ($type && !in_array(strtolower((string)$type), ['text', 'mediumtext', 'longtext'], true)) {
            $pdo->exec("ALTER TABLE `system_settings` MODIFY `setting_value` TEXT NULL");
        }
    } catch (Throwable $e) {
        // Non-fatal: single-recipient addresses still fit in VARCHAR(100).
    }

    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `attendance_report_log` (
                `log_id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `week_start` DATE NOT NULL,
                `week_end` DATE NOT NULL,
                `recipients` TEXT NULL,
                `sections_count` INT NOT NULL DEFAULT 0,
                `students_count` INT NOT NULL DEFAULT 0,
                `sessions_count` INT NOT NULL DEFAULT 0,
                `status` ENUM('sent','failed','no_data','skipped') NOT NULL,
                `is_test` TINYINT(1) NOT NULL DEFAULT 0,
                `is_manual` TINYINT(1) NOT NULL DEFAULT 0,
                `error_message` TEXT NULL,
                `sent_at` DATETIME NULL,
                `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`log_id`),
                KEY `idx_attendance_report_week` (`week_start`),
                KEY `idx_attendance_report_status` (`status`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
        ");
    } catch (Throwable $e) {
        // The cron will report a clear error if the log table cannot be created.
    }

    try {
        $hasManual = $pdo->query("
            SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = 'attendance_report_log'
              AND COLUMN_NAME = 'is_manual'
        ")->fetchColumn();
        if (!$hasManual) {
            $pdo->exec("ALTER TABLE `attendance_report_log` ADD COLUMN `is_manual` TINYINT(1) NOT NULL DEFAULT 0 AFTER `is_test`");
        }
    } catch (Throwable $e) {
        // Existing installations are upgraded on the next successful run.
    }

    $done = true;
}

function catucAttendanceSettings(PDO $pdo): array
{
    $settings = [
        'enabled' => false,
        'recipients_raw' => '',
        'day' => 'Friday',
        'time' => '17:00',
    ];

    try {
        $rows = $pdo->query("
            SELECT setting_key, setting_value FROM system_settings
            WHERE setting_key IN (
                'attendance_report_enabled',
                'attendance_report_recipients',
                'attendance_report_day',
                'attendance_report_time'
            )
        ")->fetchAll(PDO::FETCH_KEY_PAIR);

        $settings['enabled'] = (string)($rows['attendance_report_enabled'] ?? '0') === '1';
        $settings['recipients_raw'] = (string)($rows['attendance_report_recipients'] ?? '');
        if (!empty($rows['attendance_report_day'])) {
            $settings['day'] = (string)$rows['attendance_report_day'];
        }
        if (!empty($rows['attendance_report_time'])) {
            $settings['time'] = substr((string)$rows['attendance_report_time'], 0, 5);
        }
    } catch (Throwable $e) {
        // Keep defaults.
    }

    return $settings;
}

function catucAttendanceRecipients(PDO $pdo): array
{
    $settings = catucAttendanceSettings($pdo);
    $parts = preg_split('/[\s,;]+/', $settings['recipients_raw']) ?: [];
    $out = [];
    foreach ($parts as $email) {
        $email = trim($email);
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $out[strtolower($email)] = $email;
        }
    }
    return array_values($out);
}

function catucAttendanceSemesterValues(?string $semester): array
{
    if ($semester === null || trim($semester) === '') {
        return [];
    }
    $s = strtolower(trim($semester));
    if ($s === '1' || $s === 'first' || str_starts_with($s, 'first')) {
        return ['1', 'First'];
    }
    if ($s === '2' || $s === 'second' || str_starts_with($s, 'second')) {
        return ['2', 'Second'];
    }
    if ($s === 'fall') {
        return ['fall', 'First', '1'];
    }
    if ($s === 'spring') {
        return ['spring', 'Second', '2'];
    }
    return [$semester];
}

function catucAttendanceSemesterLabel(?string $semester): string
{
    $values = catucAttendanceSemesterValues($semester);
    if (!$values) {
        return 'N/A';
    }
    $s = strtolower((string)$values[0]);
    if (in_array($s, ['1', 'first', 'fall'], true)) {
        return 'First Semester';
    }
    if (in_array($s, ['2', 'second', 'spring'], true)) {
        return 'Second Semester';
    }
    return ucfirst((string)$values[0]);
}

function catucAttendanceWeekBounds(?string $reference = null): array
{
    $tz = catucAttendanceTimezone();
    $ref = $reference !== null && $reference !== ''
        ? new DateTimeImmutable($reference, $tz)
        : new DateTimeImmutable('now', $tz);
    $ref = $ref->setTime(0, 0, 0);
    $dow = (int)$ref->format('N');

    if ($dow >= 6) {
        $friday = $ref->modify('-' . ($dow - 5) . ' days');
        $monday = $friday->modify('-4 days');
    } else {
        $monday = $ref->modify('-' . ($dow - 1) . ' days');
        $friday = $monday->modify('+4 days');
    }

    return [
        'start' => $monday->format('Y-m-d'),
        'end' => $friday->format('Y-m-d'),
        'start_label' => $monday->format('D j M Y'),
        'end_label' => $friday->format('D j M Y'),
        'label' => $monday->format('D j M Y') . ' - ' . $friday->format('D j M Y'),
    ];
}

/**
 * Current academic year and semester from the portal settings.
 */
function catucAttendanceCurrentScope(PDO $pdo): array
{
    $year = null;
    $semester = null;

    try {
        $rows = $pdo->query("
            SELECT setting_key, setting_value FROM system_settings
            WHERE setting_key IN ('academic_year', 'current_semester')
        ")->fetchAll(PDO::FETCH_KEY_PAIR);
        $year = !empty($rows['academic_year']) ? trim((string)$rows['academic_year']) : null;
        $semester = !empty($rows['current_semester']) ? trim((string)$rows['current_semester']) : null;
    } catch (Throwable $e) {
        // Fall back to all years/semesters.
    }

    return [
        'academic_year' => $year,
        'semester' => $semester,
        'label' => ($year !== null ? $year : 'All academic years')
            . ' - ' . ($semester !== null ? catucAttendanceSemesterLabel($semester) : 'All semesters'),
    ];
}

/**
 * Fetch the attendance report.
 *
 * Options:
 *   start, end             Restrict attendance dates (YYYY-MM-DD). When given,
 *                          only sections with attendance in that range appear
 *                          unless include_empty/include_all is true.
 *   include_empty          Include sections that have no attendance rows.
 *   include_all            Include every active section matching the filters,
 *                          even when it has no attendance at all.
 *   course_id              Restrict to one course.
 *   academic_year          Restrict to one academic year.
 *   semester               Restrict to one semester ('1'/'2'/'First'/'Second').
 *   faculty_id             Restrict to a faculty.
 */
function catucAttendanceFetchReport(PDO $pdo, array $opts = []): array
{
    $start = !empty($opts['start']) ? (string)$opts['start'] : null;
    $end = !empty($opts['end']) ? (string)$opts['end'] : null;
    $includeEmpty = !empty($opts['include_empty']);
    $includeAll = !empty($opts['include_all']);
    $courseId = !empty($opts['course_id']) ? (string)$opts['course_id'] : null;
    $academicYear = !empty($opts['academic_year']) ? (string)$opts['academic_year'] : null;
    $semester = !empty($opts['semester']) ? (string)$opts['semester'] : null;
    $facultyId = !empty($opts['faculty_id']) ? (string)$opts['faculty_id'] : null;

    $semesterValues = catucAttendanceSemesterValues($semester);

    $where = [];
    $params = [];
    if ($courseId !== null) {
        $where[] = 'c.course_id = ?';
        $params[] = $courseId;
    }
    if ($academicYear !== null) {
        $where[] = 'cs.academic_year = ?';
        $params[] = $academicYear;
    }
    if ($semesterValues) {
        $where[] = 'cs.semester IN (' . implode(',', array_fill(0, count($semesterValues), '?')) . ')';
        foreach ($semesterValues as $value) {
            $params[] = $value;
        }
    }
    if ($facultyId !== null) {
        $where[] = 'd.faculty_id = ?';
        $params[] = $facultyId;
    }

    $sectionIds = [];
    if ($start !== null && $end !== null && !$includeEmpty && !$includeAll) {
        $sql = "
            SELECT DISTINCT cs.section_id
            FROM attendance a
            JOIN enrollments e ON e.enrollment_id = a.enrollment_id
            JOIN class_sections cs ON cs.section_id = e.section_id
            JOIN courses c ON c.course_id = cs.course_id
            LEFT JOIN departments d ON d.department_id = c.department_id
            WHERE a.class_date BETWEEN ? AND ?
        ";
        $queryParams = array_merge([$start, $end], $params);
        if ($where) {
            $sql .= ' AND ' . implode(' AND ', $where);
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute($queryParams);
        $sectionIds = $stmt->fetchAll(PDO::FETCH_COLUMN);
    } else {
        $sql = "
            SELECT cs.section_id
            FROM class_sections cs
            JOIN courses c ON c.course_id = cs.course_id
            LEFT JOIN departments d ON d.department_id = c.department_id
            WHERE 1 = 1
        ";
        if ($where) {
            $sql .= ' AND ' . implode(' AND ', $where);
        }
        if ($courseId === null) {
            $sql .= ' AND cs.is_active = 1';
        }
        $sql .= ' ORDER BY c.course_level ASC, c.course_code ASC, cs.section_code ASC';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $sectionIds = $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    $sectionIds = array_values(array_unique(array_filter($sectionIds)));
    $report = [
        'sections' => [],
        'columns' => [],
        'totals' => [
            'sections' => 0,
            'students' => 0,
            'sessions' => 0,
            'present' => 0,
            'absent' => 0,
            'recorded' => 0,
            'attended' => 0,
            'percent' => null,
        ],
        'range_start' => $start,
        'range_end' => $end,
        'generated_at' => (new DateTimeImmutable('now', catucAttendanceTimezone()))->format('Y-m-d H:i:s'),
    ];

    if (!$sectionIds) {
        return $report;
    }

    $in = implode(',', array_fill(0, count($sectionIds), '?'));

    $metaStmt = $pdo->prepare("
        SELECT cs.section_id, cs.section_code, cs.academic_year, cs.semester,
               cs.room_number, cs.schedule, cs.start_date, cs.end_date,
               c.course_id, c.course_code, c.course_name, c.credits, c.course_level,
               u.first_name AS lecturer_first, u.last_name AS lecturer_last, u.email AS lecturer_email,
               f.faculty_name
        FROM class_sections cs
        JOIN courses c ON c.course_id = cs.course_id
        LEFT JOIN users u ON u.user_id = cs.faculty_id
        LEFT JOIN departments d ON d.department_id = c.department_id
        LEFT JOIN faculties f ON f.faculty_id = d.faculty_id
        WHERE cs.section_id IN ($in)
        ORDER BY c.course_level ASC, c.course_code ASC, cs.section_code ASC
    ");
    $metaStmt->execute($sectionIds);
    $sectionRows = $metaStmt->fetchAll();

    $sections = [];
    foreach ($sectionRows as $row) {
        $lecturer = trim((string)($row['lecturer_first'] ?? '') . ' ' . (string)($row['lecturer_last'] ?? ''));
        $sections[$row['section_id']] = [
            'section_id' => $row['section_id'],
            'section_code' => $row['section_code'],
            'course_id' => $row['course_id'],
            'course_code' => $row['course_code'],
            'course_name' => $row['course_name'],
            'credits' => (int)($row['credits'] ?? 0),
            'course_level' => (int)($row['course_level'] ?? 0),
            'level' => (int)($row['course_level'] ?? 0) > 0 ? 'Level ' . (int)$row['course_level'] : 'All Levels',
            'academic_year' => (string)($row['academic_year'] ?? ''),
            'semester' => (string)($row['semester'] ?? ''),
            'semester_label' => catucAttendanceSemesterLabel((string)($row['semester'] ?? '')),
            'faculty_name' => (string)($row['faculty_name'] ?? ''),
            'room_number' => (string)($row['room_number'] ?? ''),
            'schedule' => (string)($row['schedule'] ?? ''),
            'lecturer' => $lecturer !== '' ? $lecturer : 'Not assigned',
            'lecturer_email' => (string)($row['lecturer_email'] ?? ''),
            'sessions' => [],
            'session_totals' => [],
            'students' => [],
            'enrolled' => 0,
            'totals' => [
                'present' => 0,
                'absent' => 0,
                'recorded' => 0,
                'attended' => 0,
                'percent' => null,
            ],
        ];
    }

    $studentStmt = $pdo->prepare("
        SELECT e.section_id, e.enrollment_id, e.enrollment_date, e.enrollment_status,
               s.student_id, s.student_number, s.current_year,
               u.first_name, u.last_name,
               p.program_code, p.program_name
        FROM enrollments e
        JOIN students s ON s.student_id = e.student_id
        JOIN users u ON u.user_id = e.student_id
        LEFT JOIN programs p ON p.program_id = s.program_id
        WHERE e.section_id IN ($in)
          AND e.enrollment_status IN ('enrolled', 'pending', 'completed')
        ORDER BY e.section_id ASC, p.program_name ASC, u.last_name ASC, u.first_name ASC, s.student_number ASC
    ");
    $studentStmt->execute($sectionIds);
    $studentRows = $studentStmt->fetchAll();

    $attSql = "
        SELECT e.section_id, e.enrollment_id, a.class_date, a.session_number, a.status
        FROM attendance a
        JOIN enrollments e ON e.enrollment_id = a.enrollment_id
        WHERE e.section_id IN ($in)
    ";
    $attParams = $sectionIds;
    if ($start !== null && $end !== null) {
        $attSql .= ' AND a.class_date BETWEEN ? AND ?';
        $attParams[] = $start;
        $attParams[] = $end;
    }
    $attSql .= ' ORDER BY a.class_date ASC, a.session_number ASC';
    $attStmt = $pdo->prepare($attSql);
    $attStmt->execute($attParams);
    $attRows = $attStmt->fetchAll();

    $attendanceMap = [];
    $rangeStart = null;
    $rangeEnd = null;
    foreach ($attRows as $row) {
        $sid = $row['section_id'];
        if (!isset($sections[$sid])) {
            continue;
        }
        $date = (string)$row['class_date'];
        $sessionNo = (int)$row['session_number'];
        $key = $date . '#' . $sessionNo;
        if (!isset($sections[$sid]['sessions'][$key])) {
            $dt = new DateTimeImmutable($date, catucAttendanceTimezone());
            $sections[$sid]['sessions'][$key] = [
                'key' => $key,
                'date' => $date,
                'session' => $sessionNo,
                'label' => $dt->format('d M'),
            ];
        }
        $attendanceMap[$sid][$row['enrollment_id']][$key] = strtolower((string)$row['status']);
        if ($rangeStart === null || $date < $rangeStart) {
            $rangeStart = $date;
        }
        if ($rangeEnd === null || $date > $rangeEnd) {
            $rangeEnd = $date;
        }
    }

    foreach ($studentRows as $row) {
        $sid = $row['section_id'];
        if (!isset($sections[$sid])) {
            continue;
        }
        $statuses = $attendanceMap[$sid][$row['enrollment_id']] ?? [];
        $counts = ['present' => 0, 'absent' => 0];
        foreach ($statuses as $status) {
            if ($status === 'present' || $status === 'absent') {
                $counts[$status]++;
            }
        }
        $recorded = $counts['present'] + $counts['absent'];
        $attended = $counts['present'];
        $sections[$sid]['students'][] = [
            'enrollment_id' => $row['enrollment_id'],
            'student_number' => (string)$row['student_number'],
            'first_name' => (string)$row['first_name'],
            'last_name' => (string)$row['last_name'],
            'name' => trim((string)$row['first_name'] . ' ' . (string)$row['last_name']),
            'program_code' => (string)($row['program_code'] ?? ''),
            'program_name' => (string)($row['program_name'] ?? ''),
            'level' => (int)($row['current_year'] ?? 0),
            'statuses' => $statuses,
            'counts' => $counts,
            'recorded' => $recorded,
            'attended' => $attended,
            'percent' => $recorded > 0 ? round($attended / $recorded * 100, 1) : null,
        ];
        $sections[$sid]['totals']['present'] += $counts['present'];
        $sections[$sid]['totals']['absent'] += $counts['absent'];
    }

    foreach ($sections as $sid => &$section) {
        $sessions = array_values($section['sessions']);
        usort($sessions, static function (array $a, array $b): int {
            $ak = $a['date'] . '#' . str_pad((string)$a['session'], 3, '0', STR_PAD_LEFT);
            $bk = $b['date'] . '#' . str_pad((string)$b['session'], 3, '0', STR_PAD_LEFT);
            return $ak <=> $bk;
        });
        $section['sessions'] = $sessions;
        $section['enrolled'] = count($section['students']);

        $sessionTotals = [];
        foreach ($sessions as $session) {
            $sessionTotals[$session['key']] = [
                'present' => 0,
                'absent' => 0,
                'recorded' => 0,
                'attended' => 0,
            ];
        }
        foreach ($section['students'] as $student) {
            foreach ($sessions as $session) {
                $status = $student['statuses'][$session['key']] ?? '';
                if ($status === 'present' || $status === 'absent') {
                    $sessionTotals[$session['key']][$status]++;
                    $sessionTotals[$session['key']]['recorded']++;
                    if ($status === 'present') {
                        $sessionTotals[$session['key']]['attended']++;
                    }
                }
            }
        }
        $section['session_totals'] = $sessionTotals;
        $section['totals']['recorded'] = $section['totals']['present'] + $section['totals']['absent'];
        $section['totals']['attended'] = $section['totals']['present'];
        $section['totals']['percent'] = $section['totals']['recorded'] > 0
            ? round($section['totals']['attended'] / $section['totals']['recorded'] * 100, 1)
            : null;

        $report['totals']['students'] += $section['enrolled'];
        $report['totals']['sessions'] += count($section['sessions']);
        $report['totals']['present'] += $section['totals']['present'];
        $report['totals']['absent'] += $section['totals']['absent'];
    }
    unset($section);

    $report['sections'] = array_values($sections);
    $report['totals']['sections'] = count($report['sections']);
    $report['totals']['recorded'] = $report['totals']['present'] + $report['totals']['absent'];
    $report['totals']['attended'] = $report['totals']['present'];
    $report['totals']['percent'] = $report['totals']['recorded'] > 0
        ? round($report['totals']['attended'] / $report['totals']['recorded'] * 100, 1)
        : null;

    $columnsByKey = [];
    foreach ($report['sections'] as $section) {
        foreach ($section['sessions'] as $session) {
            $columnsByKey[$session['key']] = $session;
        }
    }
    uasort($columnsByKey, static function (array $a, array $b): int {
        $ak = $a['date'] . '#' . str_pad((string)$a['session'], 3, '0', STR_PAD_LEFT);
        $bk = $b['date'] . '#' . str_pad((string)$b['session'], 3, '0', STR_PAD_LEFT);
        return $ak <=> $bk;
    });

    $dateCounts = [];
    foreach ($columnsByKey as $column) {
        $dateCounts[$column['date']] = ($dateCounts[$column['date']] ?? 0) + 1;
    }
    $columns = [];
    foreach ($columnsByKey as $column) {
        $label = date('d M', strtotime($column['date']));
        if (($dateCounts[$column['date']] ?? 0) > 1) {
            $label .= "\nS" . $column['session'];
        }
        $column['label'] = $label;
        $columns[] = $column;
    }
    $report['columns'] = $columns;

    if ($start === null) {
        $report['range_start'] = $rangeStart;
    }
    if ($end === null) {
        $report['range_end'] = $rangeEnd;
    }

    return $report;
}

function catucAttendanceBuildWorkbook(array $report, array $meta = []): CatucXlsxWriter
{
    $title = (string)($meta['title'] ?? 'ATTENDANCE REPORT');
    $weekLabel = (string)($meta['week_label'] ?? '');
    if ($weekLabel === '' && !empty($report['range_start']) && !empty($report['range_end'])) {
        $weekLabel = date('D j M Y', strtotime((string)$report['range_start'])) . ' - ' . date('D j M Y', strtotime((string)$report['range_end']));
    }
    $generated = (string)($report['generated_at'] ?? date('Y-m-d H:i:s'));
    $includeEmptyDetails = !empty($meta['include_empty_details']);

    $w = new CatucXlsxWriter();

    $titleStyle = ['bold' => true, 'size' => 16, 'color' => 'FFFFFFFF', 'fill' => 'FF0B3A66', 'align' => 'center', 'valign' => 'center'];
    $subTitleStyle = ['bold' => true, 'size' => 11, 'color' => 'FF0B3A66', 'align' => 'center', 'valign' => 'center'];
    $reportTitleStyle = ['bold' => true, 'size' => 13, 'color' => 'FF0E7490', 'align' => 'center', 'valign' => 'center'];
    $smallCenter = ['size' => 9, 'color' => 'FF475569', 'align' => 'center'];
    $headerStyle = ['bold' => true, 'size' => 9, 'color' => 'FFFFFFFF', 'fill' => 'FF0E7490', 'align' => 'center', 'valign' => 'center', 'wrap' => true, 'border' => true];
    $cellStyle = ['size' => 9, 'valign' => 'center', 'border' => true];
    $centerStyle = $cellStyle + ['align' => 'center'];
    $rightStyle = $cellStyle + ['align' => 'right'];
    $totalStyle = ['bold' => true, 'size' => 9, 'fill' => 'FFE2E8F0', 'valign' => 'center', 'border' => true];
    $totalCenter = $totalStyle + ['align' => 'center'];
    $totalRight = $totalStyle + ['align' => 'right'];
    $noteStyle = ['italic' => true, 'size' => 8, 'color' => 'FF64748B'];
    $blankMarkStyle = ['fill' => 'FFF8FAFC', 'border' => true, 'align' => 'center', 'valign' => 'center'];
    $markBase = ['bold' => true, 'name' => 'Segoe UI Symbol', 'size' => 11, 'align' => 'center', 'valign' => 'center', 'border' => true];
    $statusStyles = [
        'present' => $markBase + ['fill' => 'FFDCFCE7', 'color' => 'FF166534'],
        'absent' => $markBase + ['fill' => 'FFFEE2E2', 'color' => 'FF991B1B'],
    ];
    $statusCodes = ['present' => html_entity_decode('&#10003;', ENT_QUOTES, 'UTF-8'), 'absent' => 'X'];
    $programStyle = ['bold' => true, 'size' => 9, 'color' => 'FF0B3A66', 'fill' => 'FFE0F2FE', 'valign' => 'center', 'border' => true];

    // ── Summary sheet ───────────────────────────────────────────────────
    $sheet = $w->addSheet('Summary');
    $summaryCols = 12;
    $lastCol = CatucXlsxWriter::colLetter($summaryCols);

    $w->merge($sheet, 'A1:' . $lastCol . '1');
    $w->setRow($sheet, 1, [['value' => 'CATHOLIC UNIVERSITY OF CAMEROON (CATUC), BAMENDA', 'style' => $titleStyle]]);
    $w->setRowHeight($sheet, 1, 28);
    $w->merge($sheet, 'A2:' . $lastCol . '2');
    $w->setRow($sheet, 2, [['value' => 'OFFICE OF THE REGISTRAR - EXAMINATIONS AUTHORITY', 'style' => $subTitleStyle]]);
    $w->merge($sheet, 'A3:' . $lastCol . '3');
    $w->setRow($sheet, 3, [['value' => $title, 'style' => $reportTitleStyle]]);
    $w->setRowHeight($sheet, 3, 22);

    $scope = (string)($meta['scope'] ?? 'All faculties');
    $w->merge($sheet, 'A4:' . $lastCol . '4');
    $w->setRow($sheet, 4, [['value' => 'Period: ' . ($weekLabel !== '' ? $weekLabel : 'All recorded sessions'), 'style' => $smallCenter]]);
    $w->merge($sheet, 'A5:' . $lastCol . '5');
    $w->setRow($sheet, 5, [['value' => 'Scope: ' . $scope . '   |   As of: ' . $generated . ' (Africa/Lagos)', 'style' => $smallCenter]]);
    $w->setRowHeight($sheet, 5, 18);

    $headers = [
        '#', 'Course Code', 'Course Name', 'Section', 'Lecturer', 'Faculty', 'Level',
        'Enrolled', 'Sessions', 'Present', 'Absent', 'Attendance %',
    ];
    $w->setRow($sheet, 7, array_map(static fn($h) => ['value' => $h, 'style' => $headerStyle], $headers));
    $w->setRowHeight($sheet, 7, 32);

    $row = 8;
    $serial = 1;
    foreach ($report['sections'] as $section) {
        $hasRecords = (int)$section['totals']['recorded'] > 0;
        $w->setRow($sheet, $row, [
            ['value' => $serial++, 'style' => $centerStyle],
            ['value' => $section['course_code'], 'style' => $cellStyle],
            ['value' => $section['course_name'], 'style' => $cellStyle],
            ['value' => $section['section_code'], 'style' => $cellStyle],
            ['value' => $section['lecturer'], 'style' => $cellStyle],
            ['value' => $section['faculty_name'], 'style' => $cellStyle],
            ['value' => $section['level'], 'style' => $centerStyle],
            ['value' => $section['enrolled'], 'style' => $centerStyle],
            ['value' => count($section['sessions']), 'style' => $centerStyle],
            ['value' => $section['totals']['present'], 'style' => $centerStyle],
            ['value' => $section['totals']['absent'], 'style' => $centerStyle],
            [
                'value' => $hasRecords ? $section['totals']['percent'] : '',
                'style' => $hasRecords ? $centerStyle + ['numFmt' => '0.0"%"'] : $blankMarkStyle,
            ],
        ]);
        $row++;
    }

    if (!$report['sections']) {
        $w->merge($sheet, 'A8:' . $lastCol . '8');
        $w->setRow($sheet, 8, [['value' => 'No course sections were found for this scope.', 'style' => $centerStyle]]);
        $row = 9;
    }

    $totals = $report['totals'];
    $w->setRow($sheet, $row, [
        ['value' => 'TOTAL', 'style' => $totalStyle],
        ['value' => '', 'style' => $totalStyle],
        ['value' => '', 'style' => $totalStyle],
        ['value' => '', 'style' => $totalStyle],
        ['value' => '', 'style' => $totalStyle],
        ['value' => '', 'style' => $totalStyle],
        ['value' => '', 'style' => $totalStyle],
        ['value' => $totals['students'], 'style' => $totalCenter],
        ['value' => $totals['sessions'], 'style' => $totalCenter],
        ['value' => $totals['present'], 'style' => $totalCenter],
        ['value' => $totals['absent'], 'style' => $totalCenter],
        [
            'value' => (int)$totals['recorded'] > 0 ? $totals['percent'] : '',
            'style' => (int)$totals['recorded'] > 0 ? $totalRight + ['numFmt' => '0.0"%"'] : $totalCenter,
        ],
    ]);

    $noteRow = $row + 2;
    $w->merge($sheet, 'A' . $noteRow . ':' . $lastCol . $noteRow);
    $w->setRow($sheet, $noteRow, [['value' => $includeEmptyDetails
        ? 'Attendance % = Present / (Present + Absent) x 100. Course worksheets include registered students; a blank session mark means attendance has not been recorded.'
        : 'Attendance % = Present / (Present + Absent) x 100. Only sections with attendance have their own worksheet; sections with no attendance are left unfilled.', 'style' => $noteStyle]]);

    $w->setColWidths($sheet, [
        1 => 5, 2 => 13, 3 => 40, 4 => 24, 5 => 26, 6 => 26, 7 => 9,
        8 => 10, 9 => 9, 10 => 9, 11 => 9, 12 => 13,
    ]);
    $w->freezePanes($sheet, 7, 0);
    if ($report['sections']) {
        $w->autoFilter($sheet, 'A7:' . $lastCol . ($row - 1));
    }
    $w->landscape($sheet);

    // ── One attendance worksheet per course section with records ────────
    $sheetNameCounts = [];
    foreach ($report['sections'] as $section) {
        if (!$section['sessions'] && !$includeEmptyDetails) {
            continue;
        }
        $baseName = trim((string)$section['course_name']) !== '' ? trim((string)$section['course_name']) : (string)$section['course_code'];
        $nameKey = strtolower($baseName);
        $sheetNameCounts[$nameKey] = ($sheetNameCounts[$nameKey] ?? 0) + 1;
    }

    foreach ($report['sections'] as $section) {
        if (!$section['sessions'] && !$includeEmptyDetails) {
            continue;
        }

        $dateCounts = [];
        foreach ($section['sessions'] as $session) {
            $dateCounts[$session['date']] = ($dateCounts[$session['date']] ?? 0) + 1;
        }
        $dateSeen = [];
        $sectionColumns = [];
        foreach ($section['sessions'] as $session) {
            $label = date('d M', strtotime((string)$session['date']));
            if ($dateCounts[$session['date']] > 1) {
                $dateSeen[$session['date']] = ($dateSeen[$session['date']] ?? 0) + 1;
                $label .= "\nS" . $dateSeen[$session['date']];
            }
            $session['label'] = $label;
            $sectionColumns[] = $session;
        }

        $courseName = trim((string)$section['course_name']) !== '' ? trim((string)$section['course_name']) : (string)$section['course_code'];
        $sheetName = $courseName;
        if (($sheetNameCounts[strtolower($courseName)] ?? 0) > 1) {
            $suffix = ' - ' . (string)$section['section_code'];
            $limit = max(1, 31 - strlen($suffix));
            $truncated = function_exists('mb_substr')
                ? mb_substr($courseName, 0, $limit, 'UTF-8')
                : substr($courseName, 0, $limit);
            $sheetName = $truncated . $suffix;
        }

        $detail = $w->addSheet($sheetName);
        $baseCols = 5;
        $scoreCol = $baseCols + count($sectionColumns) + 1;
        $detailLastCol = CatucXlsxWriter::colLetter($scoreCol);

        $w->merge($detail, 'A1:' . $detailLastCol . '1');
        $w->setRow($detail, 1, [['value' => 'CATHOLIC UNIVERSITY OF CAMEROON (CATUC), BAMENDA', 'style' => $titleStyle]]);
        $w->setRowHeight($detail, 1, 28);
        $w->merge($detail, 'A2:' . $detailLastCol . '2');
        $w->setRow($detail, 2, [['value' => 'OFFICE OF THE REGISTRAR - EXAMINATIONS AUTHORITY', 'style' => $subTitleStyle]]);
        $w->merge($detail, 'A3:' . $detailLastCol . '3');
        $w->setRow($detail, 3, [['value' => $title, 'style' => $reportTitleStyle]]);
        $w->setRowHeight($detail, 3, 22);
        $w->merge($detail, 'A4:' . $detailLastCol . '4');
        $detailPeriod = $sectionColumns
            ? 'Period: ' . ($weekLabel !== '' ? $weekLabel : 'All recorded sessions')
            : 'No attendance sessions have been recorded for this course section.';
        $w->setRow($detail, 4, [['value' => $detailPeriod, 'style' => $smallCenter]]);
        $w->merge($detail, 'A5:' . $detailLastCol . '5');
        $w->setRow($detail, 5, [[
            'value' => 'Course: ' . $section['course_code'] . ' - ' . $courseName,
            'style' => $subTitleStyle,
        ]]);
        $w->setRowHeight($detail, 5, 20);
        $w->merge($detail, 'A6:' . $detailLastCol . '6');
        $w->setRow($detail, 6, [[
            'value' => 'Section: ' . $section['section_code']
                . '   |   Lecturer: ' . $section['lecturer']
                . '   |   Level: ' . $section['level']
                . '   |   Enrolled: ' . (int)$section['enrolled']
                . '   |   Sessions: ' . count($sectionColumns),
            'style' => $smallCenter,
        ]]);
        $w->merge($detail, 'A7:' . $detailLastCol . '7');
        $w->setRow($detail, 7, [[
            'value' => 'Academic Year: ' . $section['academic_year']
                . '   |   Semester: ' . $section['semester']
                . '   |   Faculty: ' . $section['faculty_name']
                . '   |   As of: ' . $generated . ' (Africa/Lagos)',
            'style' => $smallCenter,
        ]]);
        $w->setRowHeight($detail, 7, 18);

        $detailHeaders = ['#', 'Matricule', 'Student Name', 'Program', 'Level'];
        foreach ($sectionColumns as $column) {
            $detailHeaders[] = $column['label'];
        }
        $detailHeaders[] = 'Attendance /10';
        $w->setRow($detail, 8, array_map(static fn($h) => ['value' => $h, 'style' => $headerStyle], $detailHeaders));
        $w->setRowHeight($detail, 8, 34);

        $r = 9;
        if (!$section['students']) {
            $w->merge($detail, 'A' . $r . ':' . $detailLastCol . $r);
            $w->setRow($detail, $r, [['value' => 'No enrolled students were found for this section.', 'style' => $centerStyle]]);
            $r += 2;
        } else {
            $groups = [];
            foreach ($section['students'] as $student) {
                $programName = trim((string)($student['program_name'] ?? ''));
                if ($programName === '') {
                    $programName = trim((string)($student['program_code'] ?? ''));
                }
                if ($programName === '') {
                    $programName = 'Not specified';
                }
                $groups[$programName][] = $student;
            }
            uksort($groups, static function (string $a, string $b): int {
                return strcasecmp($a, $b);
            });
            foreach ($groups as &$programStudents) {
                usort($programStudents, static function (array $a, array $b): int {
                    return strcasecmp((string)$a['name'], (string)$b['name']);
                });
            }
            unset($programStudents);

            $serial = 1;
            foreach ($groups as $programName => $programStudents) {
                $w->merge($detail, 'A' . $r . ':' . $detailLastCol . $r);
                $w->setRow($detail, $r, [[
                    'value' => 'PROGRAM: ' . strtoupper((string)$programName),
                    'style' => $programStyle,
                ]]);
                $w->setRowHeight($detail, $r, 18);
                $r++;

                foreach ($programStudents as $student) {
                    $cells = [
                        ['value' => $serial++, 'style' => $centerStyle],
                        ['value' => $student['student_number'], 'style' => $cellStyle],
                        ['value' => $student['name'], 'style' => $cellStyle],
                        ['value' => $student['program_code'] !== '' ? $student['program_code'] : $student['program_name'], 'style' => $cellStyle],
                        ['value' => $student['level'] > 0 ? $student['level'] : '', 'style' => $centerStyle],
                    ];
                    foreach ($sectionColumns as $column) {
                        $status = $student['statuses'][$column['key']] ?? '';
                        $cells[] = [
                            'value' => $statusCodes[$status] ?? '',
                            'style' => $statusStyles[$status] ?? $blankMarkStyle,
                        ];
                    }
                    $hasRecords = (int)$student['recorded'] > 0;
                    $cells[] = [
                        'value' => $hasRecords ? round((float)$student['percent'] / 10, 1) : '',
                        'style' => $hasRecords ? $centerStyle + ['numFmt' => '0.0'] : $blankMarkStyle,
                    ];
                    $w->setRow($detail, $r, $cells);
                    $r++;
                }
            }

            $totalCells = [
                ['value' => 'TOTAL', 'style' => $totalStyle],
                ['value' => '', 'style' => $totalStyle],
                ['value' => '', 'style' => $totalStyle],
                ['value' => '', 'style' => $totalStyle],
                ['value' => '', 'style' => $totalStyle],
            ];
            foreach ($sectionColumns as $column) {
                $attended = 0;
                $recorded = 0;
                foreach ($section['students'] as $student) {
                    $status = $student['statuses'][$column['key']] ?? '';
                    if ($status === 'present') {
                        $attended++;
                        $recorded++;
                    } elseif ($status === 'absent') {
                        $recorded++;
                    }
                }
                $totalCells[] = [
                    'value' => $recorded > 0 ? $attended . '/' . $recorded : '',
                    'style' => $totalCenter,
                ];
            }
            $sectionRecorded = (int)$section['totals']['recorded'];
            $totalCells[] = [
                'value' => $sectionRecorded > 0 ? round((float)$section['totals']['percent'] / 10, 1) : '',
                'style' => $sectionRecorded > 0 ? $totalRight + ['numFmt' => '0.0'] : $totalCenter,
            ];
            $w->setRow($detail, $r, $totalCells);
            $r++;
        }

        $noteRow = $r + 1;
        $w->merge($detail, 'A' . $noteRow . ':' . $detailLastCol . $noteRow);
        $w->setRow($detail, $noteRow, [['value' => 'Students are grouped by program. ✓ = present, X = absent. Attendance /10 = (present / recorded) x 10.', 'style' => $noteStyle]]);

        $widths = [1 => 4, 2 => 14, 3 => 32, 4 => 11, 5 => 7];
        for ($i = 0; $i < count($sectionColumns); $i++) {
            $widths[$baseCols + $i + 1] = 10;
        }
        $widths[$scoreCol] = 13;
        $w->setColWidths($detail, $widths);
        $w->freezePanes($detail, 8, 5);
        $w->landscape($detail);
    }

    return $w;
}

function catucAttendanceFilename(array $report, string $prefix = 'CATUC_Attendance_Report'): string
{
    $start = (string)($report['range_start'] ?? date('Y-m-d'));
    $end = (string)($report['range_end'] ?? $start);
    $safe = preg_replace('/[^A-Za-z0-9_-]+/', '_', $prefix) ?: 'CATUC_Attendance';
    return $safe . '_' . $start . '_to_' . $end . '.xlsx';
}

function catucAttendanceEmailContent(array $report, array $meta = [], bool $isTest = false): array
{
    $weekLabel = (string)($meta['week_label'] ?? '');
    if ($weekLabel === '' && !empty($report['range_start']) && !empty($report['range_end'])) {
        $weekLabel = date('D j M Y', strtotime((string)$report['range_start'])) . ' - ' . date('D j M Y', strtotime((string)$report['range_end']));
    }
    $totals = $report['totals'];
    $hasAttendance = (int)($totals['recorded'] ?? 0) > 0;
    $scoreLabel = $totals['percent'] !== null ? number_format((float)$totals['percent'], 1) . '%' : '—';
    $subject = ($isTest ? '[TEST] ' : '') . 'CATUC Attendance Report';
    if ($weekLabel !== '') {
        $subject .= ' - ' . $weekLabel;
    }

    $esc = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $rows = '';
    $noAttendanceSections = 0;
    foreach ($report['sections'] as $section) {
        if (!$section['sessions']) {
            $noAttendanceSections++;
            continue;
        }
        $sectionScore = $section['totals']['recorded'] > 0
            ? number_format((float)$section['totals']['percent'], 1) . '%'
            : '—';
        $rows .= '<tr>'
            . '<td style="padding:6px 8px;border:1px solid #dbe3ea;">' . $esc($section['course_code']) . '</td>'
            . '<td style="padding:6px 8px;border:1px solid #dbe3ea;">' . $esc($section['course_name']) . '</td>'
            . '<td style="padding:6px 8px;border:1px solid #dbe3ea;">' . $esc($section['section_code']) . '</td>'
            . '<td style="padding:6px 8px;border:1px solid #dbe3ea;">' . $esc($section['lecturer']) . '</td>'
            . '<td style="padding:6px 8px;border:1px solid #dbe3ea;text-align:center;">' . count($section['sessions']) . '</td>'
            . '<td style="padding:6px 8px;border:1px solid #dbe3ea;text-align:center;">' . (int)$section['enrolled'] . '</td>'
            . '<td style="padding:6px 8px;border:1px solid #dbe3ea;text-align:center;">' . $sectionScore . '</td>'
            . '</tr>';
    }
    if ($rows === '') {
        $rows = '<tr><td colspan="7" style="padding:14px;border:1px solid #dbe3ea;text-align:center;color:#64748b;">No attendance has been recorded yet.</td></tr>';
    }

    $html = '<!doctype html><html><body style="margin:0;padding:0;background:#f1f5f9;font-family:Arial,Helvetica,sans-serif;color:#0f172a;">'
        . '<div style="max-width:820px;margin:0 auto;padding:24px 12px;">'
        . '<div style="background:#0b3a66;color:#ffffff;padding:22px 24px;border-radius:8px 8px 0 0;">'
        . '<div style="font-size:13px;letter-spacing:.4px;opacity:.9;">CATHOLIC UNIVERSITY OF CAMEROON (CATUC), BAMENDA</div>'
        . '<div style="font-size:20px;font-weight:700;margin-top:4px;">Attendance Report</div>'
        . '<div style="font-size:13px;margin-top:6px;">' . $esc($weekLabel !== '' ? $weekLabel : 'All recorded sessions') . '</div>'
        . '</div>'
        . '<div style="background:#ffffff;padding:22px 24px;border:1px solid #dbe3ea;border-top:0;border-radius:0 0 8px 8px;">'
        . ($isTest ? '<div style="background:#fff7ed;border:1px solid #fed7aa;color:#9a3412;padding:10px 12px;border-radius:6px;margin-bottom:16px;font-size:13px;"><strong>Test email.</strong> The configured weekly schedule is unchanged.</div>' : '')
        . '<p style="margin:0 0 14px;font-size:14px;">'
        . ($hasAttendance
            ? 'Attached is the current attendance workbook. The Summary sheet lists every course from L100 to L300 with attendance percentages. Each course section with attendance has its own worksheet, named after the course, showing the recorded dates, students grouped by program and an attendance score out of 10.'
            : 'No attendance has been recorded yet. The attached workbook Summary still lists every course from L100 to L300 with blank percentages.')
        . '</p>'
        . '<table style="border-collapse:collapse;width:100%;font-size:13px;margin:0 0 16px;">'
        . '<tr>'
        . '<td style="padding:8px 10px;background:#f8fafc;border:1px solid #dbe3ea;"><strong>Sections</strong><br>' . (int)$totals['sections'] . '</td>'
        . '<td style="padding:8px 10px;background:#f8fafc;border:1px solid #dbe3ea;"><strong>Enrollments</strong><br>' . (int)$totals['students'] . '</td>'
        . '<td style="padding:8px 10px;background:#f8fafc;border:1px solid #dbe3ea;"><strong>Sessions</strong><br>' . (int)$totals['sessions'] . '</td>'
        . '<td style="padding:8px 10px;background:#f8fafc;border:1px solid #dbe3ea;"><strong>Attendance %</strong><br>' . $scoreLabel . '</td>'
        . '</tr></table>'
        . '<table style="border-collapse:collapse;width:100%;font-size:12px;">'
        . '<thead><tr style="background:#0e7490;color:#ffffff;">'
        . '<th style="padding:7px 8px;border:1px solid #0e7490;text-align:left;">Code</th>'
        . '<th style="padding:7px 8px;border:1px solid #0e7490;text-align:left;">Course</th>'
        . '<th style="padding:7px 8px;border:1px solid #0e7490;text-align:left;">Section</th>'
        . '<th style="padding:7px 8px;border:1px solid #0e7490;text-align:left;">Lecturer</th>'
        . '<th style="padding:7px 8px;border:1px solid #0e7490;">Sessions</th>'
        . '<th style="padding:7px 8px;border:1px solid #0e7490;">Enrolled</th>'
        . '<th style="padding:7px 8px;border:1px solid #0e7490;">Attendance %</th>'
        . '</tr></thead><tbody>' . $rows . '</tbody></table>'
        . ($noAttendanceSections > 0
            ? '<p style="font-size:12px;color:#475569;margin:10px 0 0;">' . (int)$noAttendanceSections . ' course section(s) with no attendance are listed in the Summary sheet without an attendance worksheet.</p>'
            : '')
        . '<p style="font-size:11px;color:#64748b;margin:16px 0 0;">As of ' . $esc((string)($report['generated_at'] ?? date('Y-m-d H:i:s'))) . ' (Africa/Lagos). This is an automated message from the CATUC Portal.</p>'
        . '</div></div></body></html>';

    $text = "CATUC Attendance Report\n"
        . ($weekLabel !== '' ? "Period: $weekLabel\n" : '')
        . "Sections: {$totals['sections']}\n"
        . "Enrollments: {$totals['students']}\n"
        . "Sessions: {$totals['sessions']}\n"
        . "Attendance: {$scoreLabel}\n\n"
        . ($hasAttendance
            ? "The Excel workbook is attached. The Summary sheet lists every course with attendance percentages. Each course section with attendance has its own worksheet with a score out of 10 and students grouped by program.\n"
            : "No attendance has been recorded yet. The attached Summary lists all courses with blank percentages.\n")
        . ($noAttendanceSections > 0 ? "{$noAttendanceSections} course section(s) with no attendance are listed in the Summary without an attendance worksheet.\n" : '')
        . ($isTest ? "\nThis is a test email.\n" : '');

    return ['subject' => $subject, 'html' => $html, 'text' => $text];
}

function catucAttendanceLog(PDO $pdo, array $data): void
{
    try {
        $stmt = $pdo->prepare("
            INSERT INTO attendance_report_log
                (week_start, week_end, recipients, sections_count, students_count, sessions_count, status, is_test, is_manual, error_message, sent_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $data['week_start'],
            $data['week_end'],
            $data['recipients'] ?? '',
            (int)($data['sections_count'] ?? 0),
            (int)($data['students_count'] ?? 0),
            (int)($data['sessions_count'] ?? 0),
            $data['status'],
            !empty($data['is_test']) ? 1 : 0,
            !empty($data['is_manual']) ? 1 : 0,
            $data['error_message'] ?? null,
            !empty($data['sent_at']) ? $data['sent_at'] : null,
        ]);
    } catch (Throwable $e) {
        // Logging must never prevent the e-mail from being sent.
    }
}

function catucAttendanceWasSent(PDO $pdo, string $weekStart): ?array
{
    try {
        $stmt = $pdo->prepare("
            SELECT * FROM attendance_report_log
            WHERE week_start = ? AND is_test = 0 AND is_manual = 0 AND status IN ('sent', 'no_data')
            ORDER BY log_id DESC LIMIT 1
        ");
        $stmt->execute([$weekStart]);
        $row = $stmt->fetch();
        return $row ?: null;
    } catch (Throwable $e) {
        return null;
    }
}

function catucAttendanceLastLogs(PDO $pdo, int $limit = 8): array
{
    try {
        $limit = max(1, min(50, $limit));
        return $pdo->query("SELECT * FROM attendance_report_log ORDER BY log_id DESC LIMIT $limit")->fetchAll();
    } catch (Throwable $e) {
        return [];
    }
}
