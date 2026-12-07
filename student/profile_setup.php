<?php
require_once '../includes/db.php';
require_once '../includes/auth.php';

// Require student role
requireRole('student');

$user = currentUser();
$userId = $user['id'];
$error = '';
$success = '';

// Handle Profile Update
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_profile'])) {
    $dob = $_POST['dob'] ?? '';
    $phone = $_POST['phone'] ?? '';
    $gender = $_POST['gender'] ?? '';
    
    try {
        $stmt = $pdo->prepare("UPDATE users SET date_of_birth = ?, phone_number = ?, gender = ? WHERE user_id = ?");
        $stmt->execute([$dob, $phone, $gender, $userId]);
        
        $success = "Profile updated successfully! Redirecting to dashboard...";
        header("Refresh: 2; url=dashboard.php");
    } catch (PDOException $e) {
        $error = "Error updating profile: " . $e->getMessage();
    }
}

$title = 'Complete Your Profile - University Management System';
$css_file = 'student-dashboard.css';
include '../templates/header.php';
?>

<div class="main-content" style="margin-left: 0; width: 100%; display: flex; justify-content: center; align-items: center; min-height: 100vh; background: #f7fafc;">
    <div class="info-card" style="max-width: 500px; width: 100%; padding: 40px; box-shadow: 0 10px 25px rgba(0,0,0,0.05);">
        <div style="text-align: center; margin-bottom: 30px;">
            <div style="width: 80px; height: 80px; background: var(--primary-color); color: white; border-radius: 50%; display: flex; align-items: center; justify-content: center; margin: 0 auto 20px; font-size: 2rem;">
                <i class="fas fa-user-edit"></i>
            </div>
            <h2 style="font-size: 1.5rem; color: #2d3748;">Complete Your Profile</h2>
            <p style="color: #718096; margin-top: 10px;">Please provide the following details to access your dashboard.</p>
        </div>

        <?php if ($error): ?>
            <div class="alert error" style="display: block; margin-bottom: 20px;"><?php echo $error; ?></div>
        <?php endif; ?>

        <?php if ($success): ?>
            <div class="alert success" style="display: block; margin-bottom: 20px;"><?php echo $success; ?></div>
        <?php endif; ?>

        <form method="POST">
            <div class="form-group" style="margin-bottom: 20px;">
                <label style="display: block; margin-bottom: 8px; font-weight: 500; color: #4a5568;">Date of Birth</label>
                <input type="date" name="dob" class="form-control" required style="width: 100%;">
            </div>

            <div class="form-group" style="margin-bottom: 20px;">
                <label style="display: block; margin-bottom: 8px; font-weight: 500; color: #4a5568;">Phone Number</label>
                <input type="tel" name="phone" class="form-control" placeholder="+237 ..." required style="width: 100%;">
            </div>

            <div class="form-group" style="margin-bottom: 30px;">
                <label style="display: block; margin-bottom: 8px; font-weight: 500; color: #4a5568;">Gender</label>
                <select name="gender" class="form-control" required style="width: 100%;">
                    <option value="">Select Gender</option>
                    <option value="male">Male</option>
                    <option value="female">Female</option>
                    <option value="other">Other</option>
                </select>
            </div>

            <button type="submit" name="update_profile" class="btn" style="width: 100%; padding: 12px; font-size: 1rem; cursor: pointer;">
                Finish Setup & Go to Dashboard
                <i class="fas fa-arrow-right" style="margin-left: 10px;"></i>
            </button>
        </form>
    </div>
</div>

<?php include '../templates/footer.php'; ?>
