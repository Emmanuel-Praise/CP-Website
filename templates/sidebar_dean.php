<?php
/**
 * Dean Sidebar Template
 */
$user = currentUser();
?>
<style>
:root {
    --dean-primary: #667eea;
    --dean-primary-dark: #5a67d8;
    --dean-primary-bg: #eef0fd;
}
</style>
<div class="sidebar" id="sidebar">
    <div class="sidebar-header">
        <div class="staff-avatar">
            <i class="fas fa-user-tie"></i>
        </div>
        <div class="staff-name"><?php echo htmlspecialchars($user['first_name'] . ' ' . $user['last_name']); ?></div>
        <div class="staff-role">Dean of Faculty</div>
    </div>

    <div class="sidebar-menu">
        <a href="dashboard.php?section=dashboard" class="menu-item <?php echo (!isset($_GET['section']) || $_GET['section'] == 'dashboard') ? 'active' : ''; ?>">
            <i class="fas fa-tachometer-alt"></i>
            <span class="menu-text">Dashboard</span>
        </a>

        <a href="dashboard.php?section=exam_results" class="menu-item <?php echo (isset($_GET['section']) && $_GET['section'] == 'exam_results') ? 'active' : ''; ?>">
            <i class="fas fa-file-signature"></i>
            <span class="menu-text">Exam Results</span>
        </a>

        <a href="dashboard.php?section=enrollments" class="menu-item <?php echo (isset($_GET['section']) && $_GET['section'] == 'enrollments') ? 'active' : ''; ?>">
            <i class="fas fa-user-edit"></i>
            <span class="menu-text">Enrollment Manager</span>
        </a>

        <a href="dashboard.php?section=student_courses" class="menu-item <?php echo (isset($_GET['section']) && $_GET['section'] == 'student_courses') ? 'active' : ''; ?>">
            <i class="fas fa-users"></i>
            <span class="menu-text">Student-Course View</span>
        </a>

        <a href="dashboard.php?section=manage_courses" class="menu-item <?php echo (isset($_GET['section']) && $_GET['section'] == 'manage_courses') ? 'active' : ''; ?>">
            <i class="fas fa-book-open"></i>
            <span class="menu-text">Manage Courses</span>
        </a>

        <a href="dashboard.php?section=assign_lecturer" class="menu-item <?php echo (isset($_GET['section']) && $_GET['section'] == 'assign_lecturer') ? 'active' : ''; ?>">
            <i class="fas fa-chalkboard-teacher"></i>
            <span class="menu-text">Assign Lecturer</span>
        </a>

        <a href="dashboard.php?section=announcements" class="menu-item <?php echo (isset($_GET['section']) && $_GET['section'] == 'announcements') ? 'active' : ''; ?>">
            <i class="fas fa-bullhorn"></i>
            <span class="menu-text">Announcements</span>
        </a>

        <?php if (!empty($todaysBirthdays)): ?>
        <a href="dashboard.php" class="menu-item birthday-active" onclick="event.preventDefault(); document.querySelector('.birthday-overlay')?.classList.add('active');">
            <i class="fas fa-birthday-cake"></i>
            <span class="menu-text">Birthdays</span>
            <span class="birthday-sidebar-badge"><?php echo count($todaysBirthdays); ?></span>
        </a>
        <?php endif; ?>

        <a href="dashboard.php?section=profile" class="menu-item <?php echo (isset($_GET['section']) && $_GET['section'] == 'profile') ? 'active' : ''; ?>">
            <i class="fas fa-user-circle"></i>
            <span class="menu-text">My Profile</span>
        </a>

        <div class="mobile-only" style="padding: 20px 25px; margin-top: 20px; border-top: 1px solid #e2e8f0;">
            <a href="../logout.php" class="btn btn-logout" style="width: 100%; text-decoration: none; display: flex; align-items: center; justify-content: center; gap: 10px;">
                <i class="fas fa-sign-out-alt"></i>
                Logout
            </a>
        </div>
    </div>
</div>
