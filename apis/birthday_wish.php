<?php
/**
 * Birthday Wishes API Endpoint
 * Handles sending and retrieving birthday wishes via AJAX
 */
require_once '../includes/db.php';
require_once '../includes/auth.php';
require_once '../includes/birthday_helper.php';

header('Content-Type: application/json');

if (!isLoggedIn()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}

$user = currentUser();
$userId = $user['id'];
$senderName = trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? ''));

$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true);
    if (!$input) {
        $input = $_POST;
    }

    $birthdayUserId = $input['birthday_user_id'] ?? '';
    $message = trim($input['message'] ?? '');
    $isAnonymous = (int)($input['is_anonymous'] ?? 0);

    if (empty($birthdayUserId)) {
        echo json_encode(['success' => false, 'error' => 'Missing birthday user ID']);
        exit;
    }

    if ($birthdayUserId === $userId) {
        echo json_encode(['success' => false, 'error' => 'You cannot wish yourself happy birthday!']);
        exit;
    }

    if (empty($message)) {
        echo json_encode(['success' => false, 'error' => 'Please write a message']);
        exit;
    }

    if (strlen($message) > 500) {
        echo json_encode(['success' => false, 'error' => 'Message too long (max 500 characters)']);
        exit;
    }

    // Check if birthday user exists and has birthday today
    if (!isBirthdayToday($pdo, $birthdayUserId)) {
        echo json_encode(['success' => false, 'error' => 'This person does not have a birthday today']);
        exit;
    }

    // Check if already wished
    if (hasAlreadyWished($pdo, $userId, $birthdayUserId)) {
        echo json_encode(['success' => false, 'error' => 'You have already wished this person today!']);
        exit;
    }

    $result = sendBirthdayWish($pdo, $birthdayUserId, $userId, $senderName, $message, $isAnonymous);
    echo json_encode($result);

} elseif ($method === 'GET') {
    $action = $_GET['action'] ?? 'today_birthdays';

    if ($action === 'today_birthdays') {
        $birthdays = getTodaysBirthdays($pdo, $userId);
        // Add wish counts
        foreach ($birthdays as &$bp) {
            $bp['wish_count'] = getBirthdayWishCount($pdo, $bp['user_id']);
            $bp['user_has_birthday'] = false;
        }
        // Check if current user has birthday
        $isMyBday = isBirthdayToday($pdo, $userId);
        $myWishes = [];
        if ($isMyBday) {
            $myWishes = getBirthdayWishes($pdo, $userId);
        }
        echo json_encode([
            'success' => true,
            'birthdays' => $birthdays,
            'is_my_birthday' => $isMyBday,
            'my_wishes' => $myWishes,
            'my_wish_count' => $isMyBday ? count($myWishes) : 0
        ]);

    } elseif ($action === 'wishes') {
        $birthdayUserId = $_GET['birthday_user_id'] ?? $userId;
        // Only allow viewing own wishes or if it's the birthday person
        if ($birthdayUserId !== $userId && !isBirthdayToday($pdo, $birthdayUserId)) {
            echo json_encode(['success' => false, 'error' => 'No birthday today']);
            exit;
        }
        $wishes = getBirthdayWishes($pdo, $birthdayUserId);
        echo json_encode(['success' => true, 'wishes' => $wishes, 'count' => count($wishes)]);

    } else {
        echo json_encode(['success' => false, 'error' => 'Invalid action']);
    }
} else {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
}
