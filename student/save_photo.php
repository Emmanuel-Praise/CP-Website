<?php
/**
 * Save Student Registration Photograph
 * Accepts a base64 image (webcam capture / input capture) or a file upload,
 * stores it under uploads/student_photos/ and records it in
 * users.profile_image_url + user_extended_info.profile_photo_url.
 * This photo is then printed on the official course registration form.
 */
require_once '../includes/db.php';
require_once '../includes/auth.php';

header('Content-Type: application/json');

// Return JSON (not an HTML redirect) so fetch().json() never breaks.
if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'student') {
    http_response_code(401);
    echo json_encode(['ok' => false, 'message' => 'Session expired. Please sign in again as a student, then retry.']);
    exit;
}

$user = currentUser();
$userId = $user['id'];

$raw = null;

// 1. Base64 data-URL payload (from canvas.toDataURL / camera capture)
if (isset($_POST['image']) && is_string($_POST['image'])) {
    $data = $_POST['image'];
    if (strpos($data, 'base64,') !== false) {
        $data = substr($data, strpos($data, 'base64,') + 7);
    }
    $raw = base64_decode(trim($data));
}

// 2. Standard file upload fallback
if ($raw === null && isset($_FILES['photo']) && $_FILES['photo']['error'] === UPLOAD_ERR_OK) {
    $raw = file_get_contents($_FILES['photo']['tmp_name']);
}

if ($raw === null || $raw === '' || strlen($raw) > 8 * 1024 * 1024) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'message' => 'No valid photo received (max 8 MB).']);
    exit;
}

// Validate it is a real image
$tmp = tempnam(sys_get_temp_dir(), 'photo_');
file_put_contents($tmp, $raw);
$info = @getimagesize($tmp);

$exts = [
    IMAGETYPE_JPEG => 'jpg',
    IMAGETYPE_PNG  => 'png',
    IMAGETYPE_GIF  => 'gif',
    IMAGETYPE_WEBP => 'webp',
];

if ($info === false || !isset($exts[$info[2]])) {
    @unlink($tmp);
    http_response_code(400);
    echo json_encode(['ok' => false, 'message' => 'The uploaded file is not a valid image.']);
    exit;
}

$ext = $exts[$info[2]];

// ----- Crop the photo to a centred SQUARE (crop-to-fill) so it fits the
//      frames on the enrollment slip / registration form with NO white
//      borders around it. Fall back to the raw image if GD is unavailable.
if (function_exists('imagecreatetruecolor') && function_exists('getimagesize')) {
    $src = null;
    switch ($info[2]) {
        case IMAGETYPE_JPEG: $src = @imagecreatefromjpeg($tmp); break;
        case IMAGETYPE_PNG:  $src = @imagecreatefrompng($tmp);  break;
        case IMAGETYPE_GIF:  $src = @imagecreatefromgif($tmp);  break;
        case IMAGETYPE_WEBP:
            if (function_exists('imagecreatefromwebp')) { $src = @imagecreatefromwebp($tmp); }
            break;
    }
    if ($src) {
        $sw = imagesx($src);
        $sh = imagesy($src);
        $side = min($sw, $sh);
        $cropX = (int)(($sw - $side) / 2);
        $cropY = (int)(($sh - $side) / 2);
        $sq = imagecreatetruecolor($side, $side);
        imagecopyresampled($sq, $src, 0, 0, $cropX, $cropY, $side, $side, $side, $side);
        imagedestroy($src);

        $canvas = imagecreatetruecolor($side, $side);
        $white = imagecolorallocate($canvas, 255, 255, 255);
        imagefill($canvas, 0, 0, $white);
        imagecopy($canvas, $sq, 0, 0, 0, 0, $side, $side);
        imagedestroy($sq);

        ob_start();
        $ok = imagejpeg($canvas, null, 90);
        $jpeg = ob_get_clean();
        imagedestroy($canvas);
        if ($ok && $jpeg !== '') {
            $raw = $jpeg;
            $ext = 'jpg';
        }
    }
}

$dir = dirname(__FILE__) . '/../uploads/student_photos/';
if (!is_dir($dir)) {
    @mkdir($dir, 0777, true);
}

$reldir = 'uploads/student_photos/';
$fileName = 'photo_' . preg_replace('/[^A-Za-z0-9_-]/', '', $userId) . '.' . $ext;
$filePath = $dir . $fileName;

if (!@file_put_contents($filePath, $raw)) {
    @unlink($tmp);
    http_response_code(500);
    echo json_encode(['ok' => false, 'message' => 'Could not save the photo on the server.']);
    exit;
}
@unlink($tmp);

$url = $reldir . $fileName;

try {
    $pdo->beginTransaction();

    $stmt = $pdo->prepare("UPDATE users SET profile_image_url = ? WHERE user_id = ?");
    $stmt->execute([$url, $userId]);

    $check = $pdo->prepare("SELECT id FROM user_extended_info WHERE user_id = ?");
    $check->execute([$userId]);
    if ($check->fetch()) {
        $stmt2 = $pdo->prepare("UPDATE user_extended_info SET profile_photo_url = ?, updated_at = CURRENT_TIMESTAMP WHERE user_id = ?");
        $stmt2->execute([$url, $userId]);
    } else {
        $stmt2 = $pdo->prepare("INSERT INTO user_extended_info (user_id, nickname, profile_photo_url) VALUES (?, '', ?)");
        $stmt2->execute([$userId, $url]);
    }

    $pdo->commit();

    echo json_encode([
        'ok'      => true,
        'message' => 'Registration photo saved successfully.',
        'url'     => $url,
    ]);
} catch (Exception $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    http_response_code(500);
    echo json_encode(['ok' => false, 'message' => 'Database error: ' . $e->getMessage()]);
}