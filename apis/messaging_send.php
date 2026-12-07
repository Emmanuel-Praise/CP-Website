<?php
// backend/apis/messaging_send.php
declare(strict_types=1);

require __DIR__ . '/config.php';
require_once __DIR__ . '/security_middleware.php';
require __DIR__ . '/utils.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('Method not allowed', 405);
}

// Check for JSON body vs Multipart
$isMultipart = strpos($_SERVER['CONTENT_TYPE'] ?? '', 'multipart/form-data') !== false;

if ($isMultipart) {
    $conversationId = trim((string)($_POST['conversation_id'] ?? ''));
    $senderId = trim((string)($_POST['sender_id'] ?? ''));
    $senderName = trim((string)($_POST['sender_name'] ?? ''));
    $content = trim((string)($_POST['content'] ?? ''));
    $type = trim((string)($_POST['type'] ?? 'text'));
} else {
    $body = request_json_body();
    $conversationId = trim((string)($body['conversation_id'] ?? ''));
    $senderId = trim((string)($body['sender_id'] ?? ''));
    $senderName = trim((string)($body['sender_name'] ?? ''));
    $content = trim((string)($body['content'] ?? ''));
    $type = trim((string)($body['type'] ?? 'text'));
}
$senderId = messaging_require_user($senderId);
$senderName = trim((string)($_SESSION['first_name'] ?? $_SESSION['name'] ?? $senderName));
if ($conversationId === '') {
    json_error('conversation_id is required', 422);
}
messaging_require_conversation_access($pdo, $conversationId, $senderId);

$mediaUrl = '';
$fileName = '';
$fileSize = '';

// Handle File Upload
if (isset($_FILES['file']) && $_FILES['file']['error'] === UPLOAD_ERR_OK) {
    // Determine type for Cloudinary based on content
    $ext = strtolower(pathinfo($_FILES['file']['name'], PATHINFO_EXTENSION));
    $resourceType = 'auto'; 
    
    $videoExtensions = ['mp4', 'mov', 'avi', 'wmv', 'flv', 'mkv'];
    $imageExtensions = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'heic'];
    
    if (in_array($ext, $videoExtensions)) {
        $resourceType = 'video';
    } elseif (in_array($ext, $imageExtensions)) {
        $resourceType = 'image';
    } else {
        $resourceType = 'raw';
    }

    $uploadedUrl = upload_to_cloudinary($_FILES['file']['tmp_name'], $resourceType);
    
    if ($uploadedUrl) {
        $mediaUrl = $uploadedUrl;
        $fileName = $_FILES['file']['name'];
        $fileSize = (string)$_FILES['file']['size'];
    }
} else if ($isMultipart) {
    // Fallback if multipart but no file (e.g. metadata only)
    $mediaUrl = trim((string)($_POST['media_url'] ?? $_POST['file_url'] ?? ''));
    $fileName = trim((string)($_POST['file_name'] ?? ''));
    $fileSize = trim((string)($_POST['file_size'] ?? ''));
} else {
    // JSON Fallback
    $mediaUrl = trim((string)($body['media_url'] ?? $body['file_url'] ?? ''));
    $fileName = trim((string)($body['file_name'] ?? ''));
    $fileSize = trim((string)($body['file_size'] ?? ''));
}

if ($conversationId === '' || $senderId === '') {
    json_error('conversation_id and sender_id are required', 422);
}

try {
    // Check if conversation exists
    $checkStmt = $pdo->prepare("SELECT id, title, type FROM chat_conversations WHERE id = ?");
    $checkStmt->execute([$conversationId]);
    $existingConv = $checkStmt->fetch();
    
    $title = 'Untitled';
    $chatType = 'private';
    
    // If this is a course chat (id starts with 'course_')
    if (strpos($conversationId, 'course_') === 0) {
        $courseId = substr($conversationId, 7); // Remove 'course_' prefix
        try {
            $courseStmt = $pdo->prepare("SELECT course_name, course_code FROM courses WHERE course_id = ?");
            $courseStmt->execute([$courseId]);
            $course = $courseStmt->fetch(PDO::FETCH_ASSOC);
            if ($course && !empty($course['course_name'])) {
                $title = $course['course_name'];
                $chatType = 'course';
            } elseif ($course && !empty($course['course_code'])) {
                $title = $course['course_code'];
                $chatType = 'course';
            } else {
                $title = 'Course ' . $courseId;
                $chatType = 'course';
            }
        } catch (Exception $e) {
            $title = 'Course ' . $courseId;
            $chatType = 'course';
        }
    }
    
    if (!$existingConv) {
        // Create new conversation
        $pdo->prepare("INSERT IGNORE INTO chat_conversations (id, title, type, created_at) VALUES (?, ?, ?, NOW())")
            ->execute([$conversationId, $title, $chatType]);
    } else {
        // Update title and type if it's Untitled or incorrect for course chats
        if (($existingConv['title'] === 'Untitled' || empty($existingConv['title']) || $existingConv['type'] !== $chatType) && $chatType === 'course') {
            $pdo->prepare("UPDATE chat_conversations SET title = ?, type = ? WHERE id = ?")
                ->execute([$title, $chatType, $conversationId]);
        }
    }

    // Insert message with media metadata
    $messageId = 'msg_' . uniqid();
    $insertStmt = $pdo->prepare("
        INSERT INTO chat_messages (id, conversation_id, sender_id, sender_name, content, sent_at, type, status, media_url, file_name, file_size)
        VALUES (?, ?, ?, ?, ?, NOW(), ?, 'sent', ?, ?, ?)
    ");
    $insertStmt->execute([
        $messageId, 
        $conversationId, 
        $senderId, 
        $senderName, 
        $content, 
        $type, 
        $mediaUrl !== '' ? $mediaUrl : null,
        $fileName !== '' ? $fileName : null,
        $fileSize !== '' ? $fileSize : null
    ]);

    json_success([
        'message_id' => $messageId,
        'sender_id' => $senderId,
        'sender_name' => $senderName,
        'content' => $content,
        'type' => $type,
        'media_url' => $mediaUrl,
        'file_name' => $fileName,
        'file_size' => $fileSize,
        'timestamp' => date('Y-m-d H:i:s'),
        'status' => 'sent',
        'success' => true,
    ]);

} catch (Throwable $e) {
    json_error("Unable to send message. Please try again.", 500);
}
