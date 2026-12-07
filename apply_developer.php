<?php
require_once 'includes/db.php';
require_once 'includes/auth.php';

$message = '';
$isLoggedIn = isLoggedIn();
$existingApp = null;
$isDeveloper = false;

if ($isLoggedIn) {
    $user = currentUser();
    $userId = $user['id'];

    try {
        // Check if user already has an application
        $stmt = $pdo->prepare("SELECT * FROM developer_applications WHERE user_id = ? ORDER BY applied_at DESC LIMIT 1");
        $stmt->execute([$userId]);
        $existingApp = $stmt->fetch();

        $stmtUser = $pdo->prepare("SELECT is_developer FROM users WHERE user_id = ?");
        $stmtUser->execute([$userId]);
        $isDeveloper = (bool)$stmtUser->fetchColumn();

        if ($isDeveloper) {
            header("Location: developer/dashboard.php");
            exit();
        }
    } catch (PDOException $e) {
        // If table or column is missing, we treat them as non-developer/no-app for now
        // but we'll show a warning later in the UI if we're debugging
        $existingApp = null;
        $isDeveloper = false;
        $dbError = "Database needs update: " . $e->getMessage();
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['apply'])) {
    $reason = trim($_POST['reason'] ?? '');
    
    // Log for live debugging
    $logFile = 'apply_debug.log';
    $logData = "[" . date('Y-m-d H:i:s') . "] Submission Attempt:\n";
    $logData .= "Is Logged In: " . ($isLoggedIn ? 'Yes' : 'No') . "\n";
    $logData .= "POST Data: " . print_r($_POST, true) . "\n";
    file_put_contents($logFile, $logData, FILE_APPEND);
    
    if (!$isLoggedIn) {
        // Handle guest registration + application
        $firstName = trim($_POST['first_name'] ?? '');
        $lastName = trim($_POST['last_name'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $password = $_POST['password'] ?? '';
        
        if (empty($firstName) || empty($lastName) || empty($email) || empty($password) || empty($reason)) {
            $message = '<div class="alert error">All fields are required.</div>';
        } else {
            try {
                // Check if email exists
                $stmtCheck = $pdo->prepare("SELECT COUNT(*) FROM users WHERE email = ?");
                $stmtCheck->execute([$email]);
                if ($stmtCheck->fetchColumn() > 0) {
                    $message = '<div class="alert info">
                        <i class="fas fa-info-circle"></i> <strong>Email already exists.</strong><br>
                        It looks like you already have an account. Please <a href="developer/login?email='.urlencode($email).'&redirect=../apply_developer" style="font-weight:bold; text-decoration:underline;">log in first</a>, and then you can submit your developer application with one click!
                    </div>';
                    file_put_contents($logFile, "[" . date('Y-m-d H:i:s') . "] CONFLICT: Email $email already exists.\n", FILE_APPEND);
                    // We don't throw an exception here so we can show the custom info alert instead of the error box
                } else {
                    // Create user
                    $userId = bin2hex(random_bytes(16));
                    $passHash = password_hash($password, PASSWORD_DEFAULT);
                    
                    $sql = "INSERT INTO users (user_id, username, email, password_hash, first_name, last_name, role, is_active, is_developer) 
                            VALUES (?, ?, ?, ?, ?, ?, 'developer', 0, 1)";
                    $stmtUser = $pdo->prepare($sql);
                    
                    if (!$stmtUser->execute([$userId, $email, $email, $passHash, $firstName, $lastName])) {
                        $err = $stmtUser->errorInfo();
                        $errorMsg = "User creation failed: " . ($err[2] ?? 'Unknown database error');
                        file_put_contents($logFile, "[" . date('Y-m-d H:i:s') . "] ERROR: $errorMsg\n", FILE_APPEND);
                        throw new Exception($errorMsg);
                    }
                    
                    // Create application
                    $stmtApp = $pdo->prepare("INSERT INTO developer_applications (user_id, reason, status) VALUES (?, ?, 'pending')");
                    if (!$stmtApp->execute([$userId, $reason])) {
                        $err = $stmtApp->errorInfo();
                        $errorMsg = "Application insertion failed: " . ($err[2] ?? 'Unknown database error');
                        file_put_contents($logFile, "[" . date('Y-m-d H:i:s') . "] ERROR: $errorMsg\n", FILE_APPEND);
                        throw new Exception($errorMsg);
                    }
                    
                    $message = '<div class="alert success">Account created and application submitted! An admin will review your request. You can log in once approved.</div>';
                    $existingApp = ['status' => 'pending'];
                    
                    file_put_contents($logFile, "[" . date('Y-m-d H:i:s') . "] SUCCESS: Guest registration and application stored.\n", FILE_APPEND);
                }
            } catch (Exception $e) {
                $message = '<div class="alert error">Error: ' . $e->getMessage() . '</div>';
                file_put_contents($logFile, "[" . date('Y-m-d H:i:s') . "] EXCEPTION: " . $e->getMessage() . "\n", FILE_APPEND);
            }
        }
    } else {
        // Handle logged-in user application
        if (empty($reason)) {
            $message = '<div class="alert error">Please provide a reason for becoming a developer.</div>';
        } else {
            try {
                if ($existingApp && $existingApp['status'] === 'pending') {
                    $message = '<div class="alert info">You already have a pending application.</div>';
                } else {
                    $stmt = $pdo->prepare("INSERT INTO developer_applications (user_id, reason, status) VALUES (?, ?, 'pending')");
                    if (!$stmt->execute([$userId, $reason])) {
                        $err = $stmt->errorInfo();
                        $errorMsg = "Failed to insert application: " . ($err[2] ?? 'Unknown database error');
                        file_put_contents($logFile, "[" . date('Y-m-d H:i:s') . "] ERROR: $errorMsg\n", FILE_APPEND);
                        throw new Exception($errorMsg);
                    }
                    $message = '<div class="alert success">Application submitted successfully!</div>';
                    
                    // Refresh
                    $stmt = $pdo->prepare("SELECT * FROM developer_applications WHERE user_id = ? ORDER BY applied_at DESC LIMIT 1");
                    $stmt->execute([$userId]);
                    $existingApp = $stmt->fetch();
                    
                    file_put_contents($logFile, "[" . date('Y-m-d H:i:s') . "] SUCCESS: Logged-in application stored.\n", FILE_APPEND);
                }
            } catch (Exception $e) {
                $message = '<div class="alert error">Error: ' . $e->getMessage() . '</div>';
                file_put_contents($logFile, "[" . date('Y-m-d H:i:s') . "] EXCEPTION: " . $e->getMessage() . "\n", FILE_APPEND);
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Become a Developer - CATUC Apps</title>
    <link rel="icon" type="image/webp" href="assets/images/CATUC_LOGO.webp">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="assets/css/index.css?v=<?= time() ?>">
    <link rel="stylesheet" href="assets/css/apps.css?v=<?= time() ?>">
    <style>
        .apply-container { max-width: 600px; margin: 50px auto; background: white; padding: 40px; border-radius: 20px; box-shadow: 0 10px 25px rgba(0,0,0,0.05); }
        .apply-header { text-align: center; margin-bottom: 30px; }
        .apply-header i { font-size: 3rem; color: #667eea; margin-bottom: 15px; }
        .form-group { margin-bottom: 20px; }
        .form-group label { display: block; margin-bottom: 8px; font-weight: 600; color: #4a5568; }
        .form-group input, .form-group textarea { width: 100%; padding: 12px; border: 1px solid #e2e8f0; border-radius: 10px; font-family: inherit; }
        .form-group textarea { min-height: 120px; }
        .status-card { padding: 20px; border-radius: 12px; margin-top: 20px; text-align: center; }
        .status-pending { background: #fffaf0; border: 1px solid #feebc8; color: #c05621; }
        .status-rejected { background: #fff5f5; border: 1px solid #fed7d7; color: #c53030; }
        .grid-2 { display: grid; grid-template-columns: 1fr 1fr; gap: 15px; }
    </style>
</head>
<body style="background: #f8fafc;">
    <div class="container">
        <header>
            <div class="logo">
                <a href="apps.php" style="text-decoration:none; display:flex; align-items:center; color:inherit;">
                    <img src="assets/images/CATUC_LOGO.webp" alt="CATUC Logo" class="logo-img" style="height: 50px;">
                    <div style="margin-left:15px;">
                        <div class="logo-text">CATUC Apps</div>
                        <div class="logo-subtext">Developer Portal</div>
                    </div>
                </a>
            </div>
            <nav>
                <a href="apps.php" class="nav-btn" style="background:#718096;">
                    <i class="fas fa-arrow-left"></i> Back to Store
                </a>
            </nav>
        </header>

        <main>
            <div class="apply-container">
                <div class="apply-header">
                    <i class="fas fa-laptop-code"></i>
                    <h1>Apply to be a Developer</h1>
                    <p style="color: #718096;">Join our community and publish your apps for students.</p>
                </div>

                <?= $message ?>
                
                <?php if (isset($dbError)): ?>
                    <div class="alert warning">
                        <i class="fas fa-exclamation-triangle"></i> <strong>Note:</strong> <?= htmlspecialchars($dbError) ?><br>
                        Please ensure the database migration script has been run on the live server.
                    </div>
                <?php endif; ?>

                <?php if ($existingApp && $existingApp['status'] === 'pending'): ?>
                    <div class="status-card status-pending">
                        <i class="fas fa-clock" style="font-size: 2rem; margin-bottom: 10px;"></i>
                        <h3>Application Pending</h3>
                        <p>Your application is being reviewed. If you just created an account, you'll be able to log in once approved.</p>
                    </div>
                <?php else: ?>
                    <form method="POST" action="">
                        <?php if (!$isLoggedIn): ?>
                            <div class="grid-2">
                                <div class="form-group">
                                    <label>First Name</label>
                                    <input type="text" name="first_name" required>
                                </div>
                                <div class="form-group">
                                    <label>Last Name</label>
                                    <input type="text" name="last_name" required>
                                </div>
                            </div>
                            <div class="form-group">
                                <label>Email Address</label>
                                <input type="email" name="email" required>
                            </div>
                            <div class="form-group">
                                <label>Password</label>
                                <input type="password" name="password" required>
                            </div>
                        <?php endif; ?>
                        
                        <div class="form-group">
                            <label>Why do you want to become a developer?</label>
                            <textarea name="reason" placeholder="Describe your experience and what you plan to build..." required></textarea>
                        </div>
                        <button type="submit" name="apply" class="btn" style="width:100%;">Submit Application</button>
                    </form>
                    
                    <?php if (!$isLoggedIn): ?>
                        <p style="text-align:center; margin-top:20px; font-size:0.9rem; color:#718096;">
                            Already have an account? <a href="developer/login?redirect=../apply_developer" style="color:#667eea; font-weight:600;">Log in here</a>
                        </p>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </main>
    </div>
</body>
</html>
