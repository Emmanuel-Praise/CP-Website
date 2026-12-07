<?php
/**
 * Cron: birthday pushes — celebrant gets "Happy Birthday", everyone else
 * gets the day's birthday list. Run daily ~06:00.
 * Usage: php cron/push_birthdays.php [--dry-run]
 */
declare(strict_types=1);

$dryRun = in_array('--dry-run', $argv ?? [], true);
$limit = 400;
foreach ($argv ?? [] as $a) { if (str_starts_with($a, '--limit=')) $limit = max(1, (int)substr($a, 8)); }

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/web_push.php';
require_once __DIR__ . '/../includes/birthday_helper.php';

if (php_sapi_name() !== 'cli') {
    if (($_GET['key'] ?? '') !== PUSH_CRON_KEY) { http_response_code(403); echo 'forbidden'; exit; }
    if (isset($_GET['dry'])) $dryRun = true;
    header('Content-Type: application/json; charset=utf-8');
}

$out = ['celebrants' => 0, 'self_recipients' => 0, 'others' => 0, 'notified' => 0, 'failed' => 0, 'pruned' => 0, 'dry' => $dryRun];
try {
    WebPush::ensureTables($pdo);
    try { $pdo->exec("DELETE FROM notifications_log WHERE status = 'claimed' AND created_at < (NOW() - INTERVAL 30 MINUTE)"); } catch (Throwable $e) {}
    $dateStr = date('Y-m-d');
    $celebrants = getTodaysBirthdays($pdo, null);
    $out['celebrants'] = count($celebrants);
    if (empty($celebrants)) { $out['ok'] = true; $out['note'] = 'no birthdays today'; echo json_encode($out); exit; }

    // Use account subscriptions as a snapshot so birthday runs can be repeated
    // during the day without marking a non-subscriber as already notified.
    $subscriptionIds = $pdo->query("SELECT user_id FROM push_subscriptions UNION SELECT user_id FROM app_push_tokens ORDER BY user_id")
        ->fetchAll(PDO::FETCH_COLUMN);
    $hasSubscription = array_fill_keys($subscriptionIds, true);

    // 1. Personal push per celebrant
    foreach ($celebrants as $c) {
        if (!isset($hasSubscription[$c['user_id']])) continue;
        $out['self_recipients']++;
        $title = 'Happy Birthday, ' . ($c['first_name'] ?? 'you') . '! 🎂';
        $body = 'Wishing you a wonderful year ahead — from everyone at CATUC.';
        $ref = 'bday:' . $c['user_id'] . ':' . $dateStr;
        if ($dryRun) continue;
        // Older versions claimed this delivery even when the celebrant had no
        // subscription. Clear only that no-subscription marker so a later opt-in
        // on the same birthday can receive the personal alert.
        $pdo->prepare("DELETE FROM notifications_log
            WHERE kind = 'birthday_self' AND ref_key = ? AND user_id = ?
              AND status = 'sent' AND COALESCE(response_code, 0) = 0")
            ->execute([$ref, $c['user_id']]);
        [$s, $f, $p] = WebPush::pushToUsers($pdo, [$c['user_id']], $title, $body, 'dashboard.php', 'birthday_self', $ref, PUSH_TTL_BIRTHDAY);
        $out['notified'] += $s; $out['failed'] += $f; $out['pruned'] += $p;
    }

    // 2. One summary push to everyone else with a subscription
    $names = array_map(function ($c) { return trim(($c['first_name'] ?? '') . ' ' . ($c['last_name'] ?? '')); }, $celebrants);
    $shown = array_slice($names, 0, 5);
    $extra = count($names) - count($shown);
    $title = '🎂 ' . (count($names) === 1 ? "It's a birthday today!" : count($names) . " birthdays today!");
    $body = implode(', ', $shown) . ($extra > 0 ? " +$extra more" : '') . ' — tap to send a wish.';
    $ref = 'bday:all:' . $dateStr;

    $celebIds = array_column($celebrants, 'user_id');
    $others = array_values(array_diff($subscriptionIds, $celebIds));
    if (count($others) > $limit) $others = array_slice($others, 0, $limit);
    $out['others'] = count($others);

    if ($dryRun) {
        // Dry run reports potential accounts and never sends a push.
    } else {
        [$s, $f, $p] = WebPush::pushToUsers($pdo, $others, $title, $body, 'dashboard.php', 'birthday_all', $ref, PUSH_TTL_BIRTHDAY);
        $out['notified'] += $s; $out['failed'] += $f; $out['pruned'] += $p;
    }
    $out['ok'] = true;
} catch (Throwable $e) {
    $out['ok'] = false;
    $out['error'] = $e->getMessage();
}
echo json_encode($out);
