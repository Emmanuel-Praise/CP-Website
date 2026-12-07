<?php
/**
 * Staff Sidebar Template
 */
$user = currentUser();
?>
<div class="sidebar" id="sidebar">
    <div class="sidebar-header">
        <div class="staff-avatar">
            <i class="fas fa-user-tie"></i>
        </div>
        <div class="staff-name"><?php echo htmlspecialchars($user['first_name'] . ' ' . $user['last_name']); ?></div>
        <div class="staff-role">Academic Staff</div>
    </div>

    <div class="sidebar-menu">
        <div class="sidebar-nav-group">Overview</div>
        <a href="dashboard.php" class="menu-item <?php echo (!isset($_GET['section']) || $_GET['section'] == 'dashboard' || $_GET['section'] == 'dashboard.php') ? 'active' : ''; ?>">
            <i class="fas fa-tachometer-alt"></i>
            <span class="menu-text">Dashboard</span>
        </a>

        <div class="sidebar-nav-group">Teaching</div>
        <a href="courses.php" class="menu-item <?php echo (basename($_SERVER['PHP_SELF']) == 'courses.php' || basename($_SERVER['PHP_SELF']) == 'course_attendance.php') ? 'active' : ''; ?>">
            <i class="fas fa-book"></i>
            <span class="menu-text">My Courses</span>
        </a>

        <a href="dashboard.php?section=results" class="menu-item <?php echo (isset($_GET['section']) && $_GET['section'] == 'results') ? 'active' : ''; ?>">
            <i class="fas fa-edit"></i>
            <span class="menu-text">Manage Results</span>
        </a>

        <div class="sidebar-nav-group">Engage</div>
        <a href="dashboard.php?section=announcements" class="menu-item <?php echo (isset($_GET['section']) && $_GET['section'] == 'announcements') ? 'active' : ''; ?>">
            <i class="fas fa-bullhorn"></i>
            <span class="menu-text">Announcements</span>
        </a>

        <a href="dashboard.php?section=timetable" class="menu-item <?php echo (isset($_GET['section']) && $_GET['section'] == 'timetable') ? 'active' : ''; ?>">
            <i class="fas fa-calendar-alt"></i>
            <span class="menu-text">Timetable</span>
        </a>

        <?php if (!empty($todaysBirthdays)): ?>
        <a href="dashboard.php" class="menu-item birthday-active" onclick="event.preventDefault(); document.querySelector('.birthday-overlay')?.classList.add('active');">
            <i class="fas fa-birthday-cake"></i>
            <span class="menu-text">Birthdays</span>
            <span class="birthday-sidebar-badge"><?php echo count($todaysBirthdays); ?></span>
        </a>
        <?php endif; ?>

        <div class="sidebar-nav-group">Account</div>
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
