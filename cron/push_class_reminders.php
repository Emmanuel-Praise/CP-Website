<?php
/**
 * Cron: class reminders — "starts in 1 hour" + "ongoing now".
 * Run every 10 minutes (cPanel cron). CLI or ?key=CRON_KEY over HTTP.
 * Usage: php cron/push_class_reminders.php [--dry-run]
 */
declare(strict_types=1);

$dryRun = in_array('--dry-run', $argv ?? [], true);
$limit = 150;
foreach ($argv ?? [] as $a) { if (str_starts_with($a, '--limit=')) $limit = max(1, (int)substr($a, 8)); }

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/web_push.php';

function push_scan_cursor(PDO $pdo, string $key): array
{
    $stmt = $pdo->prepare('SELECT last_scanned_at, last_id FROM push_scan_state WHERE state_key = ?');
    $stmt->execute([$key]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row) return [(string)$row['last_scanned_at'], (string)$row['last_id']];

    // Start with a short overlap so first deployment doesn't notify every
    // historical note and assignment in the database.
    $seed = (string)$pdo->query('SELECT DATE_SUB(NOW(), INTERVAL 20 MINUTE)')->fetchColumn();
    $insert = $pdo->prepare("INSERT IGNORE INTO push_scan_state (state_key, last_scanned_at, last_id) VALUES (?, ?, '')");
    $insert->execute([$key, $seed]);
    return [$seed, ''];
}

function push_scan_advance(PDO $pdo, string $key, string $createdAt, string $itemId): void
{
    $stmt = $pdo->prepare('UPDATE push_scan_state SET last_scanned_at = ?, last_id = ? WHERE state_key = ?');
    $stmt->execute([$createdAt, $itemId, $key]);
}

if (php_sapi_name() !== 'cli') {
    if (($_GET['key'] ?? '') !== PUSH_CRON_KEY) { http_response_code(403); echo 'forbidden'; exit; }
    if (isset($_GET['dry'])) $dryRun = true;
    header('Content-Type: application/json; charset=utf-8');
}

$out = ['reminders' => 0, 'live' => 0, 'announcements' => 0, 'attendance_notifications' => 0,
    'course_materials' => 0, 'assignments' => 0, 'failed' => 0, 'pruned' => 0, 'dry' => $dryRun];
try {
    WebPush::ensureTables($pdo);
    // Attendance changes are queued by the staff attendance form and delivered
    // here so there is no additional cron job to configure.
    try {
        $attendanceRows = $pdo->query("SELECT id, user_id, attendance_status, class_date, course_code, course_name
            FROM attendance_push_queue
            WHERE delivery_status IN ('pending', 'failed')
               OR (delivery_status = 'claimed' AND claimed_at < (NOW() - INTERVAL 30 MINUTE))
            ORDER BY id LIMIT " . (int)$limit)->fetchAll(PDO::FETCH_ASSOC);
        $claimAttendance = $pdo->prepare("UPDATE attendance_push_queue SET delivery_status = 'claimed', claimed_at = NOW()
            WHERE id = ? AND (delivery_status IN ('pending', 'failed') OR (delivery_status = 'claimed' AND claimed_at < (NOW() - INTERVAL 30 MINUTE)))");
        $finishAttendance = $pdo->prepare("UPDATE attendance_push_queue SET delivery_status = ? WHERE id = ? AND delivery_status = 'claimed'");
        foreach ($attendanceRows as $attendanceRow) {
            if ($dryRun) { $out['attendance_notifications']++; continue; }
            $claimAttendance->execute([$attendanceRow['id']]);
            if ($claimAttendance->rowCount() !== 1) continue;
            $course = trim((string)$attendanceRow['course_code'] . ($attendanceRow['course_name'] ? ' · ' . $attendanceRow['course_name'] : ''));
            $status = strtoupper((string)$attendanceRow['attendance_status']);
            $body = 'You were marked ' . $status . ' for ' . $course . ' on ' . date('j M Y', strtotime($attendanceRow['class_date'])) . '.';
            [$sent, $failed, $pruned] = WebPush::pushToUsers(
                $pdo, [(string)$attendanceRow['user_id']], 'Attendance updated', $body,
                'dashboard.php', 'attendance', 'attendance:' . $attendanceRow['id'], 86400, 'normal'
            );
            $finishAttendance->execute([$sent > 0 ? 'sent' : ($failed > 0 ? 'failed' : 'sent'), $attendanceRow['id']]);
            $out['attendance_notifications'] += $sent;
            $out['failed'] += $failed;
            $out['pruned'] += $pruned;
        }
    } catch (Throwable $attendanceError) {
        $out['attendance_error'] = $attendanceError->getMessage();
    }
    // Requeue stale claims (a previous run died mid-batch) so users aren't skipped.
    try { $pdo->exec("DELETE FROM notifications_log WHERE status = 'claimed' AND created_at < (NOW() - INTERVAL 30 MINUTE)"); } catch (Throwable $e) {}

    // Notify newly uploaded lecture notes/course materials.
    try {
        [$scanAt, $scanId] = push_scan_cursor($pdo, 'course_materials');
        $scanEnd = (string)$pdo->query('SELECT NOW()')->fetchColumn();
        $materials = $pdo->prepare("SELECT cm.material_id, cm.course_id, cm.title, cm.description, cm.upload_date,
                c.course_code, c.course_name
            FROM course_materials cm
            JOIN courses c ON c.course_id = cm.course_id
            WHERE (cm.upload_date > ? OR (cm.upload_date = ? AND cm.material_id > ?))
              AND cm.upload_date <= ?
            ORDER BY cm.upload_date, cm.material_id LIMIT " . (int)$limit);
        $materials->execute([$scanAt, $scanAt, $scanId, $scanEnd]);
        $materialRows = $materials->fetchAll(PDO::FETCH_ASSOC);
        foreach ($materialRows as $material) {
            if ($dryRun) {
                $out['course_materials']++;
                continue;
            }
            $recipientStmt = $pdo->prepare("SELECT DISTINCT e.student_id
                FROM enrollments e JOIN class_sections cs ON cs.section_id = e.section_id
                WHERE cs.course_id = ? AND e.enrollment_status IN ('enrolled', 'pending')");
            $recipientStmt->execute([(string)$material['course_id']]);
            $users = $recipientStmt->fetchAll(PDO::FETCH_COLUMN);
            $title = 'New course material: ' . mb_substr(trim((string)$material['title']), 0, 130);
            $body = trim((string)$material['course_code'] . ' · ' . (string)$material['course_name']);
            [$sent, $failed, $pruned] = WebPush::pushToUsers(
                $pdo, $users, $title, $body,
                'student/dashboard.php?section=notes', 'course_material',
                'material:' . (string)$material['material_id'], 86400, 'normal'
            );
            $out['course_materials'] += $sent;
            $out['failed'] += $failed;
            $out['pruned'] += $pruned;
            if ($failed > 0) break;
            push_scan_advance($pdo, 'course_materials', (string)$material['upload_date'], (string)$material['material_id']);
        }
        if (!$dryRun && count($materialRows) < $limit && empty($materialRows)) {
            push_scan_advance($pdo, 'course_materials', $scanEnd, '');
        }
    } catch (Throwable $materialError) {
        $out['course_material_error'] = $materialError->getMessage();
    }

    // Notify students enrolled in a section when a new assignment is added.
    try {
        [$scanAt, $scanId] = push_scan_cursor($pdo, 'assignments');
        $scanEnd = (string)$pdo->query('SELECT NOW()')->fetchColumn();
        $assignments = $pdo->prepare("SELECT a.assignment_id, a.section_id, a.assignment_name, a.due_date, a.created_at,
                c.course_code, c.course_name
            FROM assignments a
            JOIN class_sections cs ON cs.section_id = a.section_id
            JOIN courses c ON c.course_id = cs.course_id
            WHERE (a.created_at > ? OR (a.created_at = ? AND a.assignment_id > ?))
              AND a.created_at <= ?
            ORDER BY a.created_at, a.assignment_id LIMIT " . (int)$limit);
        $assignments->execute([$scanAt, $scanAt, $scanId, $scanEnd]);
        $assignmentRows = $assignments->fetchAll(PDO::FETCH_ASSOC);
        foreach ($assignmentRows as $assignment) {
            if ($dryRun) {
                $out['assignments']++;
                continue;
            }
            $recipientStmt = $pdo->prepare("SELECT DISTINCT student_id FROM enrollments
                WHERE section_id = ? AND enrollment_status IN ('enrolled', 'pending')");
            $recipientStmt->execute([(string)$assignment['section_id']]);
            $users = $recipientStmt->fetchAll(PDO::FETCH_COLUMN);
            $title = 'New assignment: ' . mb_substr(trim((string)$assignment['assignment_name']), 0, 140);
            $body = trim((string)$assignment['course_code'] . ' · ' . (string)$assignment['course_name']);
            if (!empty($assignment['due_date'])) {
                $body .= ' · Due ' . date('j M Y', strtotime((string)$assignment['due_date']));
            }
            [$sent, $failed, $pruned] = WebPush::pushToUsers(
                $pdo, $users, $title, $body,
                'student/dashboard.php?section=assignments', 'assignment',
                'assignment:' . (string)$assignment['assignment_id'], 86400, 'normal'
            );
            $out['assignments'] += $sent;
            $out['failed'] += $failed;
            $out['pruned'] += $pruned;
            if ($failed > 0) break;
            push_scan_advance($pdo, 'assignments', (string)$assignment['created_at'], (string)$assignment['assignment_id']);
        }
        if (!$dryRun && count($assignmentRows) < $limit && empty($assignmentRows)) {
            push_scan_advance($pdo, 'assignments', $scanEnd, '');
        }
    } catch (Throwable $assignmentError) {
        $out['assignment_error'] = $assignmentError->getMessage();
    }
    $sys = $pdo->query("SELECT setting_key, setting_value FROM system_settings")->fetchAll(PDO::FETCH_KEY_PAIR);
    $year = $sys['academic_year'] ?? date('Y') . '/' . (date('Y') + 1);

    $today = new DateTime('today');
    $dayName = $today->format('l'); // Monday...
    $dateStr = $today->format('Y-m-d');
    $now = new DateTime('now');

    $stmt = $pdo->prepare("SELECT id, course_id, day_of_week, start_time, end_time, venue
        FROM resit_timetable
        WHERE type = 'semester' AND day_of_week = ? AND academic_year = ?
        ORDER BY start_time");
    $stmt->execute([$dayName, $year]);
    $slots = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($slots as $slot) {
        $start = DateTime::createFromFormat('Y-m-d H:i:s', $dateStr . ' ' . $slot['start_time']);
        $end = DateTime::createFromFormat('Y-m-d H:i:s', $dateStr . ' ' . $slot['end_time']);
        if (!$start || !$end) continue;
        $minsToStart = ($start->getTimestamp() - $now->getTimestamp()) / 60;

        $mode = null;
        if ($minsToStart >= 45 && $minsToStart <= 75) $mode = '1h';
        elseif ($now >= $start && $now <= $end) $mode = 'live';
        if ($mode === null) continue;

        $norm = strtoupper(str_replace(' ', '', (string)$slot['course_id']));
        // Sections of this course in the current academic year
        $sec = $pdo->prepare("SELECT cs.section_id, cs.faculty_id, c.course_code, c.course_name
            FROM class_sections cs
            JOIN courses c ON c.course_id = cs.course_id
            WHERE cs.academic_year = ? AND cs.is_active = 1
              AND REPLACE(UPPER(c.course_code), ' ', '') = ?");
        $sec->execute([$year, $norm]);
        $sections = $sec->fetchAll(PDO::FETCH_ASSOC);
        if (empty($sections)) continue;

        $sectionIds = array_column($sections, 'section_id');
        $teachers = array_unique(array_filter(array_column($sections, 'faculty_id')));
        $courseLabel = $sections[0]['course_code'] ?? $slot['course_id'];
        $courseName = $sections[0]['course_name'] ?? '';
        $venue = $slot['venue'] ?: 'TBA';
        $timeStr = date('g:i A', strtotime($slot['start_time']));

        $in = implode(',', array_fill(0, count($sectionIds), '?'));
        $stu = $pdo->prepare("SELECT DISTINCT student_id FROM enrollments
            WHERE section_id IN ($in) AND enrollment_status IN ('enrolled','pending')");
        $stu->execute($sectionIds);
        $students = $stu->fetchAll(PDO::FETCH_COLUMN);

        $users = array_values(array_unique(array_merge($students, $teachers)));
        if (empty($users)) continue;
        if (count($users) > $limit) $users = array_slice($users, 0, $limit);

        if ($mode === '1h') {
            $kind = 'class_1h';
            $ref = 'slot:' . $slot['id'] . ':' . $dateStr;
            $title = $courseLabel . ' starts in 1 hour';
            $body = trim(($courseName ? $courseName . ' • ' : '') . $timeStr . ' • Hall: ' . $venue);
            $ttl = PUSH_TTL_REMINDER; $urg = 'normal';
        } else {
            $kind = 'class_live';
            $ref = 'slot:' . $slot['id'] . ':' . $dateStr;
            $title = $courseLabel . ' is ongoing now';
            $body = trim(($courseName ? $courseName . ' • ' : '') . 'Ends ' . date('g:i A', strtotime($slot['end_time'])) . ' • Hall: ' . $venue);
            $ttl = 1800; $urg = 'high';
        }
        $url = 'dashboard.php?section=timetables';

        if ($dryRun) {
            $out[$mode === '1h' ? 'reminders' : 'live']++;
            $out['slots'][] = ['slot' => $slot['id'], 'course' => $courseLabel, 'mode' => $mode, 'users' => count($users)];
            continue;
        }
        [$s, $f, $p] = WebPush::pushToUsers($pdo, $users, $title, $body, $url, $kind, $ref, $ttl, $urg);
        $out[$mode === '1h' ? 'reminders' : 'live'] += $s;
        $out['failed'] += $f; $out['pruned'] += $p;
    }

    // Send published announcements from admins, teachers, and the system.
    // This scans existing announcements too, so users who subscribe later can
    // receive still-active earlier announcements. Delivery claims prevent repeats.
    try {
        $announcementStmt = $pdo->query("SELECT a.announcement_id, a.title, a.content
            FROM announcements a
            WHERE (a.is_published = 1 OR a.is_published IS NULL)
              AND (a.expires_at IS NULL OR a.expires_at > NOW())
            ORDER BY COALESCE(a.published_at, a.created_at), a.announcement_id");
        $announcementRows = $announcementStmt->fetchAll(PDO::FETCH_ASSOC);
        $announcementBudget = max(1, $limit);
        $courseStmt = $pdo->prepare("SELECT course_id FROM announcement_courses WHERE announcement_id = ?");
        $roleStmt = $pdo->prepare("SELECT role FROM announcement_roles WHERE announcement_id = ?");
        $doneStmt = $pdo->prepare("SELECT user_id FROM notifications_log WHERE kind = 'announcement' AND ref_key = ? AND status IN ('claimed', 'sent')");

        foreach ($announcementRows as $announcement) {
            if ($announcementBudget <= 0) break;
            $annId = (string)$announcement['announcement_id'];
            $ref = 'ann:' . $annId;

            $courseStmt->execute([$annId]);
            $courseIds = $courseStmt->fetchAll(PDO::FETCH_COLUMN);
            $roleStmt->execute([$annId]);
            $roles = $roleStmt->fetchAll(PDO::FETCH_COLUMN);
            $recipientIds = [];

            if (empty($courseIds) && empty($roles)) {
                // No targeting means a general announcement for all subscribers.
                $recipientIds = $pdo->query("SELECT user_id FROM push_subscriptions UNION SELECT user_id FROM app_push_tokens ORDER BY user_id")
                    ->fetchAll(PDO::FETCH_COLUMN);
            } else {
                if (!empty($courseIds)) {
                    $courseMarks = implode(',', array_fill(0, count($courseIds), '?'));
                    $courseRecipients = $pdo->prepare("SELECT DISTINCT e.student_id AS user_id
                        FROM enrollments e
                        JOIN class_sections cs ON cs.section_id = e.section_id
                        LEFT JOIN (SELECT user_id FROM push_subscriptions UNION SELECT user_id FROM app_push_tokens) dest
                          ON dest.user_id = e.student_id
                        WHERE cs.course_id IN ($courseMarks)
                          AND e.enrollment_status IN ('enrolled', 'pending')
                          AND dest.user_id IS NOT NULL");
                    $courseRecipients->execute($courseIds);
                    $recipientIds = array_merge($recipientIds, $courseRecipients->fetchAll(PDO::FETCH_COLUMN));
                }
                if (!empty($roles)) {
                    $roleMarks = implode(',', array_fill(0, count($roles), '?'));
                    $roleRecipients = $pdo->prepare("SELECT DISTINCT u.user_id
                        FROM users u
                        JOIN (SELECT user_id FROM push_subscriptions UNION SELECT user_id FROM app_push_tokens) dest
                          ON dest.user_id = u.user_id
                        WHERE u.role IN ($roleMarks)");
                    $roleRecipients->execute($roles);
                    $recipientIds = array_merge($recipientIds, $roleRecipients->fetchAll(PDO::FETCH_COLUMN));
                }
                $recipientIds = array_values(array_unique($recipientIds));
            }

            if (empty($recipientIds)) continue;
            $doneStmt->execute([$ref]);
            $alreadyClaimed = array_fill_keys($doneStmt->fetchAll(PDO::FETCH_COLUMN), true);
            $pendingIds = array_values(array_filter($recipientIds, function ($id) use ($alreadyClaimed) {
                return !isset($alreadyClaimed[$id]);
            }));
            if (empty($pendingIds)) continue;

            $pendingIds = array_slice($pendingIds, 0, $announcementBudget);
            $announcementBudget -= count($pendingIds);
            if ($dryRun) {
                $out['announcements'] += count($pendingIds);
                continue;
            }

            $plainContent = html_entity_decode(strip_tags((string)$announcement['content']), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $plainContent = trim((string)preg_replace('/\s+/u', ' ', $plainContent));
            $body = mb_substr($plainContent, 0, 180);
            $title = 'Announcement: ' . mb_substr(trim((string)$announcement['title']), 0, 150);
            [$sent, $failed, $pruned] = WebPush::pushToUsers(
                $pdo,
                $pendingIds,
                $title,
                $body,
                'dashboard.php?section=announcements',
                'announcement',
                $ref,
                86400,
                'normal'
            );
            $out['announcements'] += $sent;
            $out['failed'] += $failed;
            $out['pruned'] += $pruned;
        }
    } catch (Throwable $announcementError) {
        // Announcement schema/send issues must not stop timetable reminders.
        $out['announcement_error'] = $announcementError->getMessage();
    }
    $out['ok'] = true;
} catch (Throwable $e) {
    $out['ok'] = false;
    $out['error'] = $e->getMessage();
}
echo json_encode($out);
