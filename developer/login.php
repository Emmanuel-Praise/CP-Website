<?php
require_once '../includes/db.php';
require_once '../includes/auth.php';

$error = '';
$redirect = $_GET['redirect'] ?? $_POST['redirect'] ?? 'dashboard.php';

if (isLoggedIn()) {
    $stmtUser = $pdo->prepare("SELECT is_developer FROM users WHERE user_id = ?");
    $stmtUser->execute([$_SESSION['user_id']]);
    if ($stmtUser->fetchColumn()) {
        header("Location: dashboard.php");
        exit();
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['login'])) {
    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';

    try {
        $stmt = $pdo->prepare("SELECT * FROM users WHERE email = ? AND is_active = 1");
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if ($user && password_verify($password, $user['password_hash'])) {
            if ($user['is_developer']) {
                $_SESSION['user_id'] = $user['user_id'];
                $_SESSION['username'] = $user['username'];
                $_SESSION['email'] = $user['email'];
                $_SESSION['role'] = $user['role'];
                $_SESSION['first_name'] = $user['first_name'];
                $_SESSION['last_name'] = $user['last_name'];

                header("Location: " . $redirect);
                exit();
            } else {
                $error = "This account does not have developer privileges.";
            }
        } else {
            $error = "Invalid email or password, or account not yet activated.";
        }
    } catch (PDOException $e) {
        $error = "An error occurred. Please try again later.";
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Developer Login - CATUC Apps</title>
    <link rel="icon" type="image/webp" href="../assets/images/CATUC_LOGO.webp">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="../assets/css/index.css?v=<?= time() ?>">
    <style>
        body { background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); display: flex; align-items: center; justify-content: center; min-height: 100vh; margin: 0; }
        .login-card { background: white; width: 100%; max-width: 400px; padding: 40px; border-radius: 20px; box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.1), 0 10px 10px -5px rgba(0, 0, 0, 0.04); }
        .login-header { text-align: center; margin-bottom: 30px; }
        .login-header i { font-size: 3rem; color: #805ad5; margin-bottom: 15px; }
        .login-header h1 { font-size: 1.5rem; color: #2d3748; margin-bottom: 5px; }
        .login-header p { color: #718096; font-size: 0.9rem; }
        .form-group { margin-bottom: 20px; }
        .form-group label { display: block; margin-bottom: 8px; font-weight: 600; color: #4a5568; font-size: 0.9rem; }
        .form-control { width: 100%; padding: 12px; border: 1px solid #e2e8f0; border-radius: 10px; font-family: inherit; font-size: 1rem; }
        .btn-login { width: 100%; padding: 12px; background: linear-gradient(135deg, #805ad5 0%, #6b46c1 100%); color: white; border: none; border-radius: 10px; font-weight: 600; cursor: pointer; transition: all 0.2s; display: flex; align-items: center; justify-content: center; gap: 8px; }
        .btn-login:hover { transform: translateY(-1px); box-shadow: 0 4px 6px rgba(0,0,0,0.1); }
        .alert { padding: 12px; border-radius: 8px; margin-bottom: 20px; font-size: 0.9rem; text-align: center; }
        .alert-error { background: #fff5f5; border: 1px solid #fed7d7; color: #c53030; }
        .back-link { display: block; text-align: center; margin-top: 20px; color: #805ad5; text-decoration: none; font-size: 0.85rem; font-weight: 600; }
        .back-link:hover { text-decoration: underline; }
    </style>
</head>
<body>
    <div class="login-card">
        <div class="login-header">
            <i class="fas fa-terminal"></i>
            <h1>Developer Console</h1>
            <p>Access your application dashboard</p>
        </div>

        <?php if ($error): ?>
            <div class="alert alert-error"><?= $error ?></div>
        <?php endif; ?>

        <form method="POST">
            <input type="hidden" name="login" value="1">
            <input type="hidden" name="redirect" value="<?= htmlspecialchars($redirect) ?>">
            
            <div class="form-group">
                <label><i class="fas fa-envelope"></i> Email Address</label>
                <input type="email" name="email" class="form-control" placeholder="developer@example.com" required autofocus>
            </div>

            <div class="form-group">
                <label><i class="fas fa-lock"></i> Password</label>
                <input type="password" name="password" class="form-control" placeholder="••••••••" required>
            </div>

            <button type="submit" class="btn-login">
                <i class="fas fa-sign-in-alt"></i> Sign In
            </button>
        </form>

        <a href="../apps.php" class="back-link">
            <i class="fas fa-arrow-left"></i> Back to App Store
        </a>
        <p style="text-align:center; margin-top:15px; font-size:0.85rem; color:#718096;">
            Need a developer account? <a href="../apply_developer.php" style="color:#2d3748; font-weight:600; text-decoration:none;">Apply here</a>
        </p>
    </div>
</body>
</html>
