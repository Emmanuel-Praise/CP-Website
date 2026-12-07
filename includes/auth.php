<?php
/**
 * Authentication and Authorization Helpers
 */

// Keep an active session for 30 days; a separate rotating token restores it
// after the browser closes or PHP removes the session file.
ini_set('session.gc_maxlifetime', 2592000);
$catucSecureCookie = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
    || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
session_set_cookie_params([
    'lifetime' => 2592000,
    'path' => '/',
    'secure' => $catucSecureCookie,
    'httponly' => true,
    'samesite' => 'Lax'
]);

session_start();

function catucRememberCookie(bool $secure, int $expires, string $value): void {
    setcookie('catuc_remember', $value, [
        'expires' => $expires, 'path' => '/', 'secure' => $secure,
        'httponly' => true, 'samesite' => 'Lax'
    ]);
}

function catucEnsureRememberTable(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS `user_remember_tokens` (
        `selector` CHAR(32) NOT NULL,
        `validator_hash` CHAR(64) NOT NULL,
        `user_id` VARCHAR(36) NOT NULL,
        `expires_at` DATETIME NOT NULL,
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`selector`), KEY `idx_remember_user` (`user_id`), KEY `idx_remember_expiry` (`expires_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
}

function catucIssueRememberToken(PDO $pdo, string $userId): void {
    catucEnsureRememberTable($pdo);
    $selector = bin2hex(random_bytes(16));
    $validator = bin2hex(random_bytes(32));
    $expires = time() + 31536000;
    $stmt = $pdo->prepare('INSERT INTO user_remember_tokens (selector, validator_hash, user_id, expires_at) VALUES (?, ?, ?, ?)');
    $stmt->execute([$selector, hash('sha256', $validator), $userId, date('Y-m-d H:i:s', $expires)]);
    catucRememberCookie($GLOBALS['catucSecureCookie'], $expires, $selector . ':' . $validator);
}

function catucForgetRememberToken(PDO $pdo): void {
    $cookie = (string)($_COOKIE['catuc_remember'] ?? '');
    if (preg_match('/^([a-f0-9]{32}):[a-f0-9]{64}$/', $cookie, $match)) {
        try { catucEnsureRememberTable($pdo); $pdo->prepare('DELETE FROM user_remember_tokens WHERE selector = ?')->execute([$match[1]]); } catch (Throwable $e) {}
    }
    catucRememberCookie($GLOBALS['catucSecureCookie'], time() - 3600, '');
}

function catucRestoreRememberedUser(): void {
    if (isset($_SESSION['user_id']) || empty($_COOKIE['catuc_remember'])) return;
    $cookie = (string)$_COOKIE['catuc_remember'];
    if (!preg_match('/^([a-f0-9]{32}):([a-f0-9]{64})$/', $cookie, $match)) return;
    try {
        require_once __DIR__ . '/db.php';
        catucEnsureRememberTable($pdo);
        $stmt = $pdo->prepare('SELECT validator_hash, user_id FROM user_remember_tokens WHERE selector = ? AND expires_at > NOW()');
        $stmt->execute([$match[1]]);
        $token = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$token || !hash_equals($token['validator_hash'], hash('sha256', $match[2]))) {
            catucForgetRememberToken($pdo);
            return;
        }
        $stmt = $pdo->prepare('SELECT user_id, username, email, role, first_name, last_name FROM users WHERE user_id = ? AND is_active = 1');
        $stmt->execute([$token['user_id']]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$user) { catucForgetRememberToken($pdo); return; }
        session_regenerate_id(true);
        foreach ($user as $key => $value) $_SESSION[$key] = $value;
        $validator = bin2hex(random_bytes(32));
        $expires = time() + 31536000;
        $pdo->prepare('UPDATE user_remember_tokens SET validator_hash = ?, expires_at = ? WHERE selector = ?')
            ->execute([hash('sha256', $validator), date('Y-m-d H:i:s', $expires), $match[1]]);
        catucRememberCookie($GLOBALS['catucSecureCookie'], $expires, $match[1] . ':' . $validator);
    } catch (Throwable $e) {
        // A temporary database outage should not prevent the login page loading.
    }
}

catucRestoreRememberedUser();

/**
 * Check if a user is logged in
 * @return bool
 */
function isLoggedIn() {
    return isset($_SESSION['user_id']);
}

/**
 * Require a user to be logged in
 * Redirects to index.php if not
 */
function requireLogin() {
    if (!isLoggedIn()) {
        header("Location: ../index.php");
        exit();
    }
}

/**
 * Require a specific role
 * @param string $role
 */
function requireRole($role) {
    requireLogin();
    if ($_SESSION['role'] !== $role) {
        header("Location: ../index.php?error=unauthorized");
        exit();
    }
}

/**
 * Log out the current user
 */
function logout() {
    session_unset();
    session_destroy();
    header("Location: ../index.php");
    exit();
}

/**
 * Helper to get user info from session
 */
function currentUser() {
    return [
        'id' => $_SESSION['user_id'] ?? null,
        'username' => $_SESSION['username'] ?? null,
        'email' => $_SESSION['email'] ?? null,
        'role' => $_SESSION['role'] ?? null,
        'first_name' => $_SESSION['first_name'] ?? null,
        'last_name' => $_SESSION['last_name'] ?? null
    ];
}
