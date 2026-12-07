<?php
/**
 * Admin Sidebar Template
 */
$user = currentUser();
?>
<div class="sidebar" id="sidebar">
    <div class="sidebar-header">
        <div class="admin-avatar">
            <i class="fas fa-user-shield"></i>
        </div>
        <div class="admin-name"><?php echo htmlspecialchars($user['first_name'] . ' ' . $user['last_name']); ?></div>
        <div class="admin-role">System Administrator</div>
    </div>

    <div class="sidebar-menu">
        <a href="dashboard.php?section=dashboard" class="menu-item <?php echo (!isset($_GET['section']) || $_GET['section'] == 'dashboard') ? 'active' : ''; ?>">
            <i class="fas fa-tachometer-alt"></i>
            <span class="menu-text">Dashboard</span>
        </a>

        <a href="dashboard.php?section=students" class="menu-item <?php echo (isset($_GET['section']) && $_GET['section'] == 'students') ? 'active' : ''; ?>">
            <i class="fas fa-users"></i>
            <span class="menu-text">Manage Students</span>
        </a>

        <a href="dashboard.php?section=staff" class="menu-item <?php echo (isset($_GET['section']) && $_GET['section'] == 'staff') ? 'active' : ''; ?>">
            <i class="fas fa-user-tie"></i>
            <span class="menu-text">Manage Staff</span>
        </a>

        <a href="dashboard.php?section=courses" class="menu-item <?php echo (isset($_GET['section']) && $_GET['section'] == 'courses') ? 'active' : ''; ?>">
            <i class="fas fa-book"></i>
            <span class="menu-text">Manage Courses</span>
        </a>

        <a href="dashboard.php?section=schools" class="menu-item <?php echo (isset($_GET['section']) && $_GET['section'] == 'schools') ? 'active' : ''; ?>">
            <i class="fas fa-university"></i>
            <span class="menu-text">Schools</span>
        </a>


        <a href="dashboard.php?section=announcements" class="menu-item <?php echo (isset($_GET['section']) && $_GET['section'] == 'announcements') ? 'active' : ''; ?>">
            <i class="fas fa-bullhorn"></i>
            <span class="menu-text">Announcements</span>
        </a>

        <a href="dashboard.php?section=apps" class="menu-item <?php echo (isset($_GET['section']) && $_GET['section'] == 'apps') ? 'active' : ''; ?>">
            <i class="fas fa-th"></i>
            <span class="menu-text">Manage Apps</span>
        </a>

        <a href="dashboard.php?section=developer_applications" class="menu-item <?php echo (isset($_GET['section']) && $_GET['section'] == 'developer_applications') ? 'active' : ''; ?>">
            <i class="fas fa-file-invoice"></i>
            <span class="menu-text">Dev Applications</span>
        </a>

        <a href="dashboard.php?section=system" class="menu-item <?php echo (isset($_GET['section']) && $_GET['section'] == 'system') ? 'active' : ''; ?>">
            <i class="fas fa-cogs"></i>
            <span class="menu-text">System Settings</span>
        </a>

        <?php if (!empty($todaysBirthdays)): ?>
        <a href="dashboard.php" class="menu-item birthday-active" onclick="event.preventDefault(); document.querySelector('.birthday-overlay')?.classList.add('active');">
            <i class="fas fa-birthday-cake"></i>
            <span class="menu-text">Birthdays</span>
            <span class="birthday-sidebar-badge"><?php echo count($todaysBirthdays); ?></span>
        </a>
        <?php endif; ?>

        <a href="dashboard.php?section=timetables" class="menu-item <?php echo (isset($_GET['section']) && $_GET['section'] == 'timetables') ? 'active' : ''; ?>">
            <i class="fas fa-calendar-alt"></i>
            <span class="menu-text">Timetables</span>
        </a>

        <a href="dashboard.php?section=profile" class="menu-item <?php echo (isset($_GET['section']) && $_GET['section'] == 'profile') ? 'active' : ''; ?>">
            <i class="fas fa-user-circle"></i>
            <span class="menu-text">Profile & Settings</span>
        </a>

        <div class="mobile-only" style="padding: 20px 25px; margin-top: 20px; border-top: 1px solid #e2e8f0;">
            <a href="../logout.php" class="btn btn-logout" style="width: 100%; text-decoration: none; display: flex; align-items: center; justify-content: center; gap: 10px;">
                <i class="fas fa-sign-out-alt"></i>
                Logout
            </a>
        </div>
    </div>
</div>
