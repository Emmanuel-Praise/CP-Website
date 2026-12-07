<?php
require_once 'includes/db.php';

$appId = $_GET['id'] ?? null;
$type = $_GET['type'] ?? 'apk'; // 'apk' or 'ipa'

if (!$appId) {
    header("Location: apps.php");
    exit();
}

// Fetch the app to get the file path
$stmt = $pdo->prepare("SELECT * FROM apps WHERE app_id = ?");
$stmt->execute([$appId]);
$app = $stmt->fetch();

if (!$app) {
    header("Location: apps.php");
    exit();
}

// Increment downloads_count
$pdo->prepare("UPDATE apps SET downloads_count = downloads_count + 1 WHERE app_id = ?")->execute([$appId]);

// Redirect to the file
if ($type === 'external') {
    if ($app['download_url']) {
        header("Location: " . $app['download_url']);
    } else {
        header("Location: app_details?id=" . $appId . "&error=no_url");
    }
    exit();
}

$filePath = ($type === 'ipa') ? $app['ipa_path'] : $app['apk_path'];

if ($filePath && file_exists($filePath)) {
    header("Location: " . $filePath);
} else {
    // If direct file path doesn't work, try with ../ if it's stored that way
    if ($filePath && file_exists('../' . $filePath)) {
         header("Location: " . $filePath);
    } else {
        // Fallback to app details or download url
        if ($app['download_url']) {
            header("Location: " . $app['download_url']);
        } else {
            header("Location: app_details?id=" . $appId . "&error=file_not_found");
        }
    }
}
exit();
?>
