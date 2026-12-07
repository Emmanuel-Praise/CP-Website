<?php
/**
 * Logout Handler
 */
require_once 'includes/auth.php';
require_once 'includes/db.php';

catucForgetRememberToken($pdo);

// Clear session
session_unset();
session_destroy();
setcookie(session_name(), '', [
    'expires' => time() - 3600, 'path' => '/', 'secure' => $catucSecureCookie,
    'httponly' => true, 'samesite' => 'Lax'
]);

// Redirect to landing page
header("Location: index.php");
exit();
?>
