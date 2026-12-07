<?php
// backend/apis/messaging_messages.php
declare(strict_types=1);

require __DIR__ . '/config.php';
require_once __DIR__ . '/security_middleware.php';
require __DIR__ . '/utils.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'GET' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('Method not allowed', 405);
}

$conversationId = $_GET['conversation_id'] ?? ($_POST['conversation_id'] ?? '');
$currentUserId = $_GET['user_id'] ?? ($_POST['user_id'] ?? '');
$currentUserId = messaging_require_user((string)$currentUserId);
$viewerRole = (string)($_SESSION['role'] ?? ($_GET['role'] ?? ($_POST['role'] ?? 'student')));
$limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 50;
$before = $_GET['before'] ?? null;

if ($conversationId === '') {
    json_error('conversation_id is required', 422);
}

try {
    messaging_require_conversation_access($pdo, (string)$conversationId, $currentUserId);
    // Check if this is a course conversation to prepare context if needed
    $isCourse = (strpos((string)$conversationId, 'course_') === 0);
    $courseContext = null;
    
    if ($isCourse) {
        $courseId = str_replace('course_', '', (string)$conversationId);
        $courseStmt = $pdo->prepare("SELECT course_name, course_code FROM courses WHERE course_id = ?");
        $courseStmt->execute([$courseId]);
        $courseContext = $courseStmt->fetch(PDO::FETCH_ASSOC);
    }
    
    // Fetch real messages from database with high-performance JOIN
    $afterId = $_GET['after_id'] ?? ($_POST['after_id'] ?? null);
    
    $sql = "
        SELECT 
            cm.id,
            cm.conversation_id,
            cm.sender_id,
            cm.content,
            cm.type,
            cm.status,
            cm.media_url,
            cm.file_name,
            cm.file_size,
            cm.sent_at as timestamp,
            u.first_name,
            u.last_name,
            u.role,
            COALESCE(ex.nickname, '') AS nickname,
            COALESCE(ex.profile_photo_url, '') AS profile_photo_url
        FROM chat_messages cm
        LEFT JOIN users u ON cm.sender_id COLLATE utf8mb4_unicode_ci = u.user_id COLLATE utf8mb4_unicode_ci
        LEFT JOIN user_extended_info ex ON u.user_id COLLATE utf8mb4_unicode_ci = ex.user_id COLLATE utf8mb4_unicode_ci
        WHERE cm.conversation_id = ?
    ";
        
    $params = [$conversationId];
    
    if ($afterId) {
        $sql .= " AND cm.sent_at > (SELECT sent_at FROM chat_messages WHERE id = ?)";
        $params[] = $afterId;
    }

    if ($before) {
        $sql .= " AND cm.sent_at < (SELECT sent_at FROM chat_messages WHERE id = ?)";
        $params[] = $before;
    }
    $sql .= " ORDER BY cm.sent_at DESC LIMIT ?";
    
    $stmt = $pdo->prepare($sql);
    // Bind parameters one by one
    $index = 1;
    $stmt->bindValue($index++, $conversationId);
    
    if ($afterId) {
        $stmt->bindValue($index++, $afterId);
    }
    if ($before) {
        $stmt->bindValue($index++, $before);
    }
    
    $stmt->bindValue($index++, $limit, PDO::PARAM_INT);
    
    $stmt->execute();
    $dbMessages = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    $messages = [];
    foreach ($dbMessages as $msg) {
        $isMe = ($currentUserId !== '' && $msg['sender_id'] === $currentUserId);
        $identity = build_identity_payload($msg, $viewerRole, $currentUserId);
        
        $messages[] = [
            'id' => $msg['id'],
            'sender_id' => $msg['sender_id'],
            'sender_name' => $identity['full_name'],
            'sender_display_name' => $identity['display_name'],
            'sender_full_name' => $identity['full_name'],
            'sender_nickname' => $identity['nickname'],
            'sender_profile_pic' => $identity['profile_pic'],
            'sender_role' => $identity['role'],
            'sender_is_teacher_role' => $identity['is_teacher_role'],
            'content' => $msg['content'] ?? '',
            'timestamp' => $msg['timestamp'],
            'type' => $msg['type'] ?? 'text',
            'status' => $msg['status'] ?? 'sent',
            'is_me' => $isMe,
            'media_url' => $msg['media_url'] ?? null,
            'file_name' => $msg['file_name'] ?? null,
            'file_size' => $msg['file_size'] ?? null,
        ];
    }
    
    // Reverse to get chronological order
    $messages = array_reverse($messages);

    // For course chats, add a welcome message if it's the start of the chat
    if ($isCourse && empty($before) && empty($afterId)) {
        $courseName = $courseContext ? ($courseContext['course_name'] ?: $courseContext['course_code']) : 'this course';
        $welcomeMsg = [
            'id' => 'msg_welcome_' . $conversationId,
            'sender_id' => 'system',
            'sender_name' => 'System',
            'sender_display_name' => 'System',
            'sender_full_name' => 'System',
            'sender_nickname' => '',
            'sender_profile_pic' => '',
            'sender_role' => 'system',
            'sender_is_teacher_role' => false,
            'content' => 'Welcome to ' . $courseName . '! Feel free to ask any questions about the course material.',
            'timestamp' => date('Y-m-d H:i:s', strtotime('2000-01-01')), // Old date so it stays at top
            'type' => 'text',
            'status' => 'read',
            'is_me' => false,
        ];
        array_unshift($messages, $welcomeMsg);
    }

    json_success([
        'messages' => $messages,
        'count' => count($messages),
    ]);

} catch (Throwable $e) {
    error_log(date('[Y-m-d H:i:s] ') . 'Error in messaging_messages.php: ' . $e->getMessage());
    json_error("Unable to load messages. Please try again.", 500);
}
