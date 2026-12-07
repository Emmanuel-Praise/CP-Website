<?php
/** Small file-backed rate limiter for single-server PHP deployments. */

function catucRateLimit(string $bucket, int $limit, int $windowSeconds): bool
{
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    // Do not trust X-Forwarded-For here: clients can forge it unless a trusted
    // proxy is configured explicitly by the hosting environment.
    $key = hash('sha256', $bucket . "\0" . $ip);
    $file = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
        . DIRECTORY_SEPARATOR . 'catuc-rate-' . $key . '.json';
    $handle = @fopen($file, 'c+');
    if ($handle === false) {
        // Fail closed for authentication throttling if storage is unavailable.
        return false;
    }

    try {
        if (!flock($handle, LOCK_EX)) return false;
        $raw = stream_get_contents($handle);
        $now = time();
        $events = json_decode($raw ?: '[]', true);
        if (!is_array($events)) $events = [];
        $events = array_values(array_filter($events, static function ($time) use ($now, $windowSeconds) {
            return is_int($time) && $time > ($now - $windowSeconds);
        }));
        $allowed = count($events) < $limit;
        if ($allowed) $events[] = $now;

        rewind($handle);
        ftruncate($handle, 0);
        fwrite($handle, json_encode($events));
        fflush($handle);
        flock($handle, LOCK_UN);
        return $allowed;
    } finally {
        fclose($handle);
    }
}

function catucClearRateLimit(string $bucket): void
{
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    $key = hash('sha256', $bucket . "\0" . $ip);
    $file = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
        . DIRECTORY_SEPARATOR . 'catuc-rate-' . $key . '.json';
    if (is_file($file)) @unlink($file);
}
