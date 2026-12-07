<?php
/**
 * Attendance e-mail (cumulative Excel attachment).
 *
 * CLI examples:
 *   php cron/send_weekly_attendance.php
 *   php cron/send_weekly_attendance.php --dry-run
 *   php cron/send_weekly_attendance.php --week=2026-10-19 --to=someone@catuc.org --test
 *
 * HTTP example (needs the key from includes/mail_config.php):
 *   cron/send_weekly_attendance.php?key=...&dry_run=1
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/attendance_report.php';
require_once __DIR__ . '/../includes/smtp_mailer.php';

$isCli = PHP_SAPI === 'cli';
if (!$isCli) {
    header('Content-Type: application/json; charset=utf-8');
}

$configFile = __DIR__ . '/../includes/mail_config.php';
if (is_file($configFile)) {
    require_once $configFile;
}

if (!$isCli) {
    $provided = (string)($_GET['key'] ?? '');
    $expected = defined('CATUC_ATTENDANCE_CRON_KEY') ? (string)CATUC_ATTENDANCE_CRON_KEY : '';
    if ($expected === '' || !hash_equals($expected, $provided)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'forbidden']);
        exit;
    }
}

$options = [
    'dry_run' => false,
    'force' => false,
    'test' => false,
    'ignore_time' => false,
    'week' => '',
    'to' => '',
];

if ($isCli) {
    foreach (array_slice($argv ?? [], 1) as $arg) {
        if ($arg === '--dry-run' || $arg === '--dry') $options['dry_run'] = true;
        elseif ($arg === '--force') $options['force'] = true;
        elseif ($arg === '--test') $options['test'] = true;
        elseif ($arg === '--ignore-time') $options['ignore_time'] = true;
        elseif (str_starts_with($arg, '--week=')) $options['week'] = substr($arg, 7);
        elseif (str_starts_with($arg, '--to=')) $options['to'] = substr($arg, 5);
    }
} else {
    $options['dry_run'] = !empty($_GET['dry_run']) || !empty($_GET['dry']);
    $options['force'] = !empty($_GET['force']);
    $options['test'] = !empty($_GET['test']);
    $options['ignore_time'] = !empty($_GET['ignore_time']);
    $options['week'] = (string)($_GET['week'] ?? '');
    $options['to'] = (string)($_GET['to'] ?? '');
}

function catucCronOut(array $data, int $status = 200): void
{
    if (PHP_SAPI !== 'cli') {
        http_response_code($status);
    }
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . (PHP_SAPI === 'cli' ? PHP_EOL : '');
    exit(PHP_SAPI === 'cli' && $status >= 400 ? 1 : 0);
}

function catucCronRecipients(string $value): array
{
    $parts = preg_split('/[\s,;]+/', $value) ?: [];
    $out = [];
    foreach ($parts as $email) {
        $email = trim($email);
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $out[strtolower($email)] = $email;
        }
    }
    return array_values($out);
}

function catucCronLogFailure(PDO $pdo, array $data, int $minutes = 60): void
{
    $message = (string)($data['error_message'] ?? '');
    try {
        $minutes = max(1, $minutes);
        $stmt = $pdo->prepare("
            SELECT COUNT(*) FROM attendance_report_log
            WHERE week_start = ? AND status = 'failed' AND error_message = ?
              AND created_at > (NOW() - INTERVAL $minutes MINUTE)
        ");
        $stmt->execute([$data['week_start'], $message]);
        if ((int)$stmt->fetchColumn() > 0) {
            return;
        }
    } catch (Throwable $e) {
        // If the duplicate check fails, still write the log below.
    }
    catucAttendanceLog($pdo, $data);
}

$lockPath = sys_get_temp_dir() . '/catuc_weekly_attendance.lock';
$lock = @fopen($lockPath, 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    catucCronOut(['ok' => true, 'status' => 'busy', 'message' => 'Another attendance report run is already in progress.'], 200);
}
register_shutdown_function(static function () use ($lock): void {
    if ($lock) {
        @flock($lock, LOCK_UN);
        @fclose($lock);
    }
});

try {
    catucAttendanceEnsureSchema($pdo);
    $settings = catucAttendanceSettings($pdo);
    $tz = catucAttendanceTimezone();
    $now = new DateTimeImmutable('now', $tz);

    $manual = $options['force'] || $options['dry_run'] || $options['test'] || $options['to'] !== '' || $options['ignore_time'];

    if (!$manual && !$settings['enabled']) {
        catucCronOut(['ok' => true, 'status' => 'skipped', 'reason' => 'disabled']);
    }

    if (!$manual) {
        $dayMap = [
            'monday' => 1, 'tuesday' => 2, 'wednesday' => 3, 'thursday' => 4,
            'friday' => 5, 'saturday' => 6, 'sunday' => 7,
        ];
        $schedDay = $dayMap[strtolower(trim($settings['day']))] ?? 5;
        $timeParts = explode(':', $settings['time'] ?: '17:00');
        $schedMinutes = ((int)($timeParts[0] ?? 17)) * 60 + (int)($timeParts[1] ?? 0);
        $nowMinutes = (int)$now->format('G') * 60 + (int)$now->format('i');
        if ((int)$now->format('N') !== $schedDay || $nowMinutes < $schedMinutes) {
            catucCronOut([
                'ok' => true,
                'status' => 'skipped',
                'reason' => 'not_due',
                'schedule' => $settings['day'] . ' ' . $settings['time'],
                'now' => $now->format('Y-m-d H:i'),
            ]);
        }
    }

    $weekReference = $options['week'] !== '' ? $options['week'] : $now->format('Y-m-d');
    $bounds = catucAttendanceWeekBounds($weekReference);
    $weekStart = $bounds['start'];
    $weekEnd = $bounds['end'];

    if (!$manual) {
        $existing = catucAttendanceWasSent($pdo, $weekStart);
        if ($existing) {
            catucCronOut([
                'ok' => true,
                'status' => 'skipped',
                'reason' => 'already_sent',
                'week_start' => $weekStart,
                'existing_status' => $existing['status'],
                'sent_at' => $existing['sent_at'],
            ]);
        }
    }

    $scope = catucAttendanceCurrentScope($pdo);
    $report = catucAttendanceFetchReport($pdo, [
        'include_all' => true,
        'academic_year' => $scope['academic_year'],
        'semester' => $scope['semester'],
    ]);
    $hasAttendance = (int)$report['totals']['recorded'] > 0;

    $meta = [
        'title' => 'ATTENDANCE REPORT',
        'week_label' => $scope['label'],
        'scope' => 'All faculties - all active courses',
    ];

    $tmpFile = sys_get_temp_dir() . '/catuc_attendance_' . $now->format('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.xlsx';
    $fileName = catucAttendanceFilename($report);
    $workbook = catucAttendanceBuildWorkbook($report, $meta);
    $workbook->save($tmpFile);

    $recipients = $options['to'] !== ''
        ? catucCronRecipients($options['to'])
        : catucAttendanceRecipients($pdo);

    if ($options['dry_run']) {
        catucCronOut([
            'ok' => true,
            'status' => 'dry_run',
            'week_start' => $weekStart,
            'week_end' => $weekEnd,
            'sections' => $report['totals']['sections'],
            'students' => $report['totals']['students'],
            'sessions' => $report['totals']['sessions'],
            'attendance_percent' => $report['totals']['percent'],
            'has_attachment' => true,
            'workbook' => $tmpFile,
            'recipients' => $recipients,
            'smtp_configured' => CatucSmtpMailer::config()['configured'],
        ]);
    }

    if (!$recipients) {
        catucCronLogFailure($pdo, [
            'week_start' => $weekStart,
            'week_end' => $weekEnd,
            'recipients' => '',
            'sections_count' => $report['totals']['sections'],
            'students_count' => $report['totals']['students'],
            'sessions_count' => $report['totals']['sessions'],
            'status' => 'failed',
            'is_test' => $options['test'],
            'error_message' => 'No valid recipient e-mail addresses are configured.',
        ]);
        catucCronOut(['ok' => false, 'status' => 'failed', 'error' => 'No valid recipient e-mail addresses are configured.'], 500);
    }

    $smtp = CatucSmtpMailer::config();
    if (empty($smtp['configured'])) {
        catucCronLogFailure($pdo, [
            'week_start' => $weekStart,
            'week_end' => $weekEnd,
            'recipients' => implode(', ', $recipients),
            'sections_count' => $report['totals']['sections'],
            'students_count' => $report['totals']['students'],
            'sessions_count' => $report['totals']['sessions'],
            'status' => 'failed',
            'is_test' => $options['test'],
            'error_message' => 'SMTP password is not configured in includes/mail_config.php.',
        ]);
        catucCronOut(['ok' => false, 'status' => 'failed', 'error' => 'SMTP password is not configured in includes/mail_config.php.'], 500);
    }

    $content = catucAttendanceEmailContent($report, $meta, $options['test']);
    $attachments = [];
    $attachments[] = [
        'path' => $tmpFile,
        'name' => $fileName,
        'mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    ];

    $mailer = CatucSmtpMailer::fromConfig();
    $mailer->send([
        'to' => $recipients,
        'subject' => $content['subject'],
        'html' => $content['html'],
        'text' => $content['text'],
        'attachments' => $attachments,
    ]);

    $status = $hasAttendance ? 'sent' : 'no_data';
    catucAttendanceLog($pdo, [
        'week_start' => $weekStart,
        'week_end' => $weekEnd,
        'recipients' => implode(', ', $recipients),
        'sections_count' => $report['totals']['sections'],
        'students_count' => $report['totals']['students'],
        'sessions_count' => $report['totals']['sessions'],
        'status' => $status,
        'is_test' => $options['test'],
        'sent_at' => $now->format('Y-m-d H:i:s'),
    ]);

    if ($tmpFile !== '') {
        @unlink($tmpFile);
    }

    catucCronOut([
        'ok' => true,
        'status' => $status,
        'test' => $options['test'],
        'week_start' => $weekStart,
        'week_end' => $weekEnd,
        'sections' => $report['totals']['sections'],
        'students' => $report['totals']['students'],
        'sessions' => $report['totals']['sessions'],
        'recipients' => $recipients,
        'attachment' => $fileName,
    ]);
} catch (Throwable $e) {
    if (!empty($tmpFile)) {
        @unlink($tmpFile);
    }
    $message = $e->getMessage();
    try {
        catucAttendanceLog($pdo, [
            'week_start' => $weekStart ?? date('Y-m-d'),
            'week_end' => $weekEnd ?? date('Y-m-d'),
            'recipients' => isset($recipients) ? implode(', ', $recipients) : '',
            'status' => 'failed',
            'is_test' => $options['test'],
            'error_message' => $message,
        ]);
    } catch (Throwable $ignored) {
    }
    catucCronOut(['ok' => false, 'status' => 'failed', 'error' => $message], 500);
}
