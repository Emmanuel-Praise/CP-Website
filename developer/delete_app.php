<?php
require_once '../includes/db.php';
require_once '../includes/auth.php';

requireLogin();

header('Content-Type: application/json');

// Check if user is a developer
$stmtUser = $pdo->prepare("SELECT is_developer FROM users WHERE user_id = ?");
$stmtUser->execute([$_SESSION['user_id']]);
$isDeveloper = (bool)$stmtUser->fetchColumn();

if (!$isDeveloper) {
    echo json_encode(['success' => false, 'message' => 'Unauthorized access.']);
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $appId = $_POST['app_id'] ?? '';
    $user = currentUser();
    $developerId = $user['id'];

    if (empty($appId)) {
        echo json_encode(['success' => false, 'message' => 'Application ID is missing.']);
        exit();
    }

    try {
        $pdo->beginTransaction();

        // 1. Verify ownership and get file paths
        $stmt = $pdo->prepare("SELECT icon_path, apk_path, ipa_path FROM apps WHERE app_id = ? AND developer_id = ?");
        $stmt->execute([$appId, $developerId]);
        $app = $stmt->fetch();

        if (!$app) {
            echo json_encode(['success' => false, 'message' => 'Application not found or access denied.']);
            exit();
        }

        // 2. Get screenshot paths
        $stmtScreenshots = $pdo->prepare("SELECT file_path FROM app_screenshots WHERE app_id = ?");
        $stmtScreenshots->execute([$appId]);
        $screenshots = $stmtScreenshots->fetchAll();

        // 3. Delete physical files
        $filesToDelete = [];
        if (!empty($app['icon_path'])) $filesToDelete[] = '../' . $app['icon_path'];
        if (!empty($app['apk_path'])) $filesToDelete[] = '../' . $app['apk_path'];
        if (!empty($app['ipa_path'])) $filesToDelete[] = '../' . $app['ipa_path'];

        foreach ($screenshots as $scr) {
            if (!empty($scr['file_path'])) $filesToDelete[] = '../' . $scr['file_path'];
        }

        foreach ($filesToDelete as $file) {
            if (file_exists($file) && is_file($file)) {
                unlink($file);
            }
        }

        // 4. Delete database records
        $pdo->prepare("DELETE FROM app_screenshots WHERE app_id = ?")->execute([$appId]);
        $pdo->prepare("DELETE FROM apps WHERE app_id = ? AND developer_id = ?")->execute([$appId, $developerId]);

        $pdo->commit();
        echo json_encode(['success' => true, 'message' => 'Application and all associated files deleted successfully.']);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        echo json_encode(['success' => false, 'message' => 'Error: ' . $e->getMessage()]);
    }
} else {
    echo json_encode(['success' => false, 'message' => 'Invalid request method.']);
}
