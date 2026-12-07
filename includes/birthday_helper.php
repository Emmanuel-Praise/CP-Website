<?php
/**
 * Birthday Notification Helper Functions
 * Shared across all dashboards
 */

/**
 * Get all users who have a birthday today (excluding a specific user)
 */
function getTodaysBirthdays($pdo, $excludeUserId = null) {
    try {
        $sql = "
            SELECT user_id, first_name, last_name, role, profile_image_url,
                   DATE_FORMAT(date_of_birth, '%Y') as birth_year
            FROM users 
            WHERE MONTH(date_of_birth) = MONTH(CURDATE()) 
              AND DAY(date_of_birth) = DAY(CURDATE())
              AND date_of_birth IS NOT NULL
              AND is_active = 1
        ";
        $params = [];
        if ($excludeUserId) {
            $sql .= " AND user_id != ?";
            $params[] = $excludeUserId;
        }
        $sql .= " ORDER BY first_name ASC";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        return [];
    }
}

/**
 * Check if a specific user has a birthday today
 */
function isBirthdayToday($pdo, $userId) {
    try {
        $stmt = $pdo->prepare("SELECT MONTH(date_of_birth) = MONTH(CURDATE()) AND DAY(date_of_birth) = DAY(CURDATE()) FROM users WHERE user_id = ? AND date_of_birth IS NOT NULL");
        $stmt->execute([$userId]);
        return (bool)$stmt->fetchColumn();
    } catch (Exception $e) {
        return false;
    }
}

/**
 * Get wish count for a birthday person today
 */
function getBirthdayWishCount($pdo, $birthdayUserId) {
    try {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM birthday_wishes WHERE birthday_user_id = ? AND DATE(created_at) = CURDATE()");
        $stmt->execute([$birthdayUserId]);
        return (int)$stmt->fetchColumn();
    } catch (Exception $e) {
        return 0;
    }
}

/**
 * Get all wishes for a birthday person today
 */
function getBirthdayWishes($pdo, $birthdayUserId) {
    try {
        $stmt = $pdo->prepare("
            SELECT w.*, 
                   COALESCE(w.sender_name, 'Anonymous') as display_name,
                   u.profile_image_url as sender_image
            FROM birthday_wishes w
            LEFT JOIN users u ON w.sender_user_id = u.user_id
            WHERE w.birthday_user_id = ? AND DATE(w.created_at) = CURDATE()
            ORDER BY w.created_at DESC
        ");
        $stmt->execute([$birthdayUserId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        return [];
    }
}

/**
 * Check if a sender already wished this birthday person today
 */
function hasAlreadyWished($pdo, $senderId, $birthdayUserId) {
    try {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM birthday_wishes WHERE sender_user_id = ? AND birthday_user_id = ? AND DATE(created_at) = CURDATE()");
        $stmt->execute([$senderId, $birthdayUserId]);
        return (int)$stmt->fetchColumn() > 0;
    } catch (Exception $e) {
        return false;
    }
}

/**
 * Send a birthday wish
 */
function sendBirthdayWish($pdo, $birthdayUserId, $senderId, $senderName, $message, $isAnonymous = false) {
    try {
        $wishId = bin2hex(random_bytes(16));
        $stmt = $pdo->prepare("
            INSERT INTO birthday_wishes (wish_id, birthday_user_id, sender_user_id, sender_name, message, is_anonymous)
            VALUES (?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $wishId,
            $birthdayUserId,
            $isAnonymous ? null : $senderId,
            $isAnonymous ? 'Anonymous' : $senderName,
            trim($message),
            $isAnonymous ? 1 : 0
        ]);
        return ['success' => true, 'wish_id' => $wishId];
    } catch (Exception $e) {
        return ['success' => false, 'error' => $e->getMessage()];
    }
}

/**
 * Get full name for display
 */
function getFullName($pdo, $userId) {
    try {
        $stmt = $pdo->prepare("SELECT first_name, last_name FROM users WHERE user_id = ?");
        $stmt->execute([$userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? trim($row['first_name'] . ' ' . $row['last_name']) : 'User';
    } catch (Exception $e) {
        return 'User';
    }
}
