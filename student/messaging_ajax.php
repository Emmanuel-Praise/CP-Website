<?php
require_once '../includes/db.php';
require_once '../includes/auth.php';
requireRole('student');
$user = currentUser();
$userId = $user['id'];

header('Content-Type: application/json');

$action = $_GET['action'] ?? $_POST['action'] ?? '';

if ($action === 'messages') {
    $convId = $_GET['conv_id'] ?? '';
    if (!$convId) { echo json_encode(['ok' => false, 'message' => 'Missing conv_id']); exit; }

    try {
        $stmt = $pdo->prepare("
            SELECT cm.*, u.first_name, u.last_name
            FROM chat_messages cm
            LEFT JOIN users u ON cm.sender_id COLLATE utf8mb4_general_ci = u.user_id
            WHERE cm.conversation_id = ?
            ORDER BY cm.sent_at ASC
            LIMIT 100
        ");
        $stmt->execute([$convId]);
        $messages = $stmt->fetchAll(PDO::FETCH_ASSOC);

        echo json_encode(['ok' => true, 'messages' => $messages]);
    } catch (Exception $e) {
        echo json_encode(['ok' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

if ($action === 'mark_read') {
    $convId = $_GET['conv_id'] ?? '';
    if (!$convId) { echo json_encode(['ok' => false]); exit; }

    try {
        $pdo->prepare("UPDATE chat_messages SET status = 'read' WHERE conversation_id = ? AND sender_id != ? AND status = 'sent'")
            ->execute([$convId, $userId]);
        echo json_encode(['ok' => true]);
    } catch (Exception $e) {
        echo json_encode(['ok' => false]);
    }
    exit;
}

if ($action === 'send') {
    $convId = $_POST['conv_id'] ?? '';
    $content = trim($_POST['content'] ?? '');

    if (!$convId || !$content) {
        echo json_encode(['ok' => false, 'message' => 'Missing fields']); exit;
    }

    try {
        $msgId = 'msg_' . bin2hex(random_bytes(12));
        $senderName = ($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? '');

        // Verify user is member of this conversation
        $check = $pdo->prepare("SELECT COUNT(*) FROM chat_group_members WHERE conversation_id = ? AND user_id = ?");
        $check->execute([$convId, $userId]);
        if ($check->fetchColumn() == 0) {
            // Auto-add user as member
            $gmId = 'gm_' . bin2hex(random_bytes(12));
            $pdo->prepare("INSERT IGNORE INTO chat_group_members (id, conversation_id, user_id, role) VALUES (?, ?, ?, 'member')")
                ->execute([$gmId, $convId, $userId]);
        }

        $stmt = $pdo->prepare("INSERT INTO chat_messages (id, conversation_id, sender_id, sender_name, content, type, status) VALUES (?, ?, ?, ?, ?, 'text', 'sent')");
        $stmt->execute([$msgId, $convId, $userId, $senderName, $content]);

        echo json_encode(['ok' => true, 'id' => $msgId]);
    } catch (Exception $e) {
        echo json_encode(['ok' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

if ($action === 'conversations') {
    try {
        $convStmt = $pdo->prepare("
            SELECT cc.*,
                (SELECT content FROM chat_messages cm WHERE cm.conversation_id = cc.id ORDER BY cm.sent_at DESC LIMIT 1) as last_message,
                (SELECT sent_at FROM chat_messages cm WHERE cm.conversation_id = cc.id ORDER BY cm.sent_at DESC LIMIT 1) as last_message_time,
                (SELECT COUNT(*) FROM chat_messages cm WHERE cm.conversation_id = cc.id AND cm.sender_id != ? AND cm.status = 'sent') as unread_count
            FROM chat_conversations cc
            JOIN chat_group_members cgm ON cc.id = cgm.conversation_id
            WHERE cgm.user_id = ?
            ORDER BY last_message_time DESC
        ");
        $convStmt->execute([$userId, $userId]);
        $conversations = $convStmt->fetchAll(PDO::FETCH_ASSOC);
        echo json_encode(['ok' => true, 'conversations' => $conversations]);
    } catch (Exception $e) {
        echo json_encode(['ok' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

if ($action === 'search_users') {
    $q = trim($_GET['q'] ?? $_POST['q'] ?? '');
    if (strlen($q) < 2) {
        echo json_encode(['ok' => true, 'users' => []]); exit;
    }
    try {
        $stmt = $pdo->prepare("
            SELECT u.user_id, u.first_name, u.last_name, u.email, s.student_number,
                   COALESCE(u.profile_pic, '') as profile_pic
            FROM users u
            LEFT JOIN students s ON u.user_id = s.student_id
            WHERE u.user_id != ?
              AND (u.first_name LIKE ? OR u.last_name LIKE ? OR CONCAT(u.first_name, ' ', u.last_name) LIKE ?)
            LIMIT 20
        ");
        $like = "%{$q}%";
        $stmt->execute([$userId, $like, $like, $like]);
        $users = $stmt->fetchAll(PDO::FETCH_ASSOC);
        echo json_encode(['ok' => true, 'users' => $users]);
    } catch (Exception $e) {
        echo json_encode(['ok' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

if ($action === 'create_conversation') {
    $targetId = $_POST['target_id'] ?? '';
    if (!$targetId || $targetId === $userId) {
        echo json_encode(['ok' => false, 'message' => 'Invalid target user']); exit;
    }
    try {
        // Check if private conversation already exists between these two users
        $stmt = $pdo->prepare("
            SELECT cc.id FROM chat_conversations cc
            WHERE cc.type = 'private'
            AND (SELECT COUNT(*) FROM chat_group_members WHERE conversation_id = cc.id) = 2
            AND EXISTS (SELECT 1 FROM chat_group_members WHERE conversation_id = cc.id AND user_id = ?)
            AND EXISTS (SELECT 1 FROM chat_group_members WHERE conversation_id = cc.id AND user_id = ?)
            LIMIT 1
        ");
        $stmt->execute([$userId, $targetId]);
        $existing = $stmt->fetchColumn();
        if ($existing) {
            echo json_encode(['ok' => true, 'conversation_id' => $existing, 'created' => false]);
            exit;
        }

        // Create new conversation
        $targetStmt = $pdo->prepare("SELECT first_name, last_name FROM users WHERE user_id = ?");
        $targetStmt->execute([$targetId]);
        $targetData = $targetStmt->fetch(PDO::FETCH_ASSOC);
        $convTitle = ($targetData ? trim($targetData['first_name'] . ' ' . $targetData['last_name']) : 'Chat');
        $convId = 'priv_' . bin2hex(random_bytes(8)) . '_' . bin2hex(random_bytes(4));

        $pdo->prepare("INSERT INTO chat_conversations (id, title, type, creator_id) VALUES (?, ?, 'private', ?)")
            ->execute([$convId, $convTitle, $userId]);

        $gmId1 = 'gm_' . bin2hex(random_bytes(12));
        $gmId2 = 'gm_' . bin2hex(random_bytes(12));
        $pdo->prepare("INSERT INTO chat_group_members (id, conversation_id, user_id, role) VALUES (?, ?, ?, 'member')")
            ->execute([$gmId1, $convId, $userId]);
        $pdo->prepare("INSERT INTO chat_group_members (id, conversation_id, user_id, role) VALUES (?, ?, ?, 'member')")
            ->execute([$gmId2, $convId, $targetId]);

        echo json_encode(['ok' => true, 'conversation_id' => $convId, 'created' => true, 'title' => $convTitle]);
    } catch (Exception $e) {
        echo json_encode(['ok' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

if ($action === 'create_group') {
    $groupName = trim($_POST['group_name'] ?? '');
    $memberIds = $_POST['member_ids'] ?? [];
    if (!$groupName) {
        echo json_encode(['ok' => false, 'message' => 'Group name is required']); exit;
    }
    if (!is_array($memberIds)) $memberIds = [];
    try {
        $convId = 'grp_' . bin2hex(random_bytes(8)) . '_' . bin2hex(random_bytes(4));
        $pdo->prepare("INSERT INTO chat_conversations (id, title, type, creator_id) VALUES (?, ?, 'group', ?)")
            ->execute([$convId, $groupName, $userId]);

        // Add creator as admin
        $gmId = 'gm_' . bin2hex(random_bytes(12));
        $pdo->prepare("INSERT INTO chat_group_members (id, conversation_id, user_id, role) VALUES (?, ?, ?, 'admin')")
            ->execute([$gmId, $convId, $userId]);

        // Add members
        foreach ($memberIds as $mid) {
            if ($mid === $userId) continue;
            $gmId = 'gm_' . bin2hex(random_bytes(12));
            $pdo->prepare("INSERT INTO chat_group_members (id, conversation_id, user_id, role) VALUES (?, ?, ?, 'member')")
                ->execute([$gmId, $convId, $mid]);
        }

        echo json_encode(['ok' => true, 'conversation_id' => $convId, 'title' => $groupName]);
    } catch (Exception $e) {
        echo json_encode(['ok' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

if ($action === 'group_members') {
    $convId = $_GET['conv_id'] ?? $_POST['conv_id'] ?? '';
    if (!$convId) { echo json_encode(['ok' => false, 'message' => 'Missing conv_id']); exit; }
    try {
        $stmt = $pdo->prepare("
            SELECT cgm.user_id, cgm.role as group_role, u.first_name, u.last_name, u.email
            FROM chat_group_members cgm
            JOIN users u ON cgm.user_id = u.user_id
            WHERE cgm.conversation_id = ?
            ORDER BY cgm.role = 'admin' DESC, u.first_name ASC
        ");
        $stmt->execute([$convId]);
        $members = $stmt->fetchAll(PDO::FETCH_ASSOC);
        echo json_encode(['ok' => true, 'members' => $members]);
    } catch (Exception $e) {
        echo json_encode(['ok' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

echo json_encode(['ok' => false, 'message' => 'Unknown action']);
