<?php
require_once 'includes/db.php';
require_once 'includes/auth.php';
require_once 'includes/rate_limit.php';

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!catucRateLimit('login', 10, 900)) {
        $_SESSION['error'] = 'Too many sign-in attempts. Please wait 15 minutes and try again.';
        header("Location: index.php#login");
        exit;
    }
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';

    if (!$username || !$password) {
        $_SESSION['error'] = 'Please enter your ID and password.';
    } else {
        try {
            $stmt = $pdo->prepare("
                SELECT u.* FROM users u
                LEFT JOIN staff s ON u.user_id = s.staff_id
                LEFT JOIN faculty f ON u.user_id = f.faculty_id
                LEFT JOIN students st ON u.user_id = st.student_id
                WHERE u.username = ? OR s.staff_number = ? OR f.faculty_number = ? OR st.student_number = ?
                LIMIT 1
            ");
            $stmt->execute([$username, $username, $username, $username]);
            $user = $stmt->fetch();

            if (!$user) {
                $_SESSION['error'] = 'Invalid ID or password.';
            } elseif (!password_verify($password, $user['password_hash'])) {
                $_SESSION['error'] = 'Invalid ID or password.';
            } elseif (!$user['is_active']) {
                // Inactive students = not yet registered / first-time setup
                if ($user['role'] === 'student') {
                    $_SESSION['error'] = 'Your account has not been activated yet. Please complete registration below.';
                } else {
                    $_SESSION['error'] = 'Your account has been deactivated. Contact administration.';
                }
            } else {
                session_regenerate_id(true);
                $_SESSION['user_id']    = $user['user_id'];
                $_SESSION['username']   = $user['username'];
                $_SESSION['email']      = $user['email'];
                $_SESSION['role']       = $user['role'];
                $_SESSION['first_name'] = $user['first_name'];
                $_SESSION['last_name']  = $user['last_name'];
                unset($_SESSION['teacher_app_prompt']);
                if (in_array($user['role'], ['staff', 'professor', 'department_head'], true)) {
                    $_SESSION['teacher_app_prompt'] = true;
                }
                catucForgetRememberToken($pdo);
                catucIssueRememberToken($pdo, (string)$user['user_id']);
                catucClearRateLimit('login');

                $pdo->prepare("UPDATE users SET last_login = NOW() WHERE user_id = ?")->execute([$user['user_id']]);

                // Trigger the push-notification opt-in popup on first dashboard load
                $_SESSION['push_prompt'] = 1;

                $dashboards = [
                    'staff'   => 'staff/dashboard.php',
                    'professor' => 'staff/dashboard.php',
                    'department_head' => 'staff/dashboard.php',
                    'student' => 'student/dashboard.php',
                    'admin'   => 'admin/dashboard.php',
                    'ea'      => 'ea/dashboard.php',
                    'dean'    => 'dean/dashboard.php',
                    'developer' => 'developer/dashboard.php',
                ];
                header("Location: " . ($dashboards[$user['role']] ?? 'student/dashboard.php'));
                exit;
            }
        } catch (Exception $e) {
            $_SESSION['error'] = 'Login failed. Please try again.';
        }
    }
}

header("Location: index.php#login");
exit;
