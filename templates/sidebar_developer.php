<?php
/**
 * Developer Sidebar Template
 */
$user = currentUser();
?>
<div class="sidebar" id="sidebar">
    <div class="sidebar-header">
        <div class="admin-avatar">
            <i class="fas fa-code"></i>
        </div>
        <div class="admin-name"><?php echo htmlspecialchars($user['first_name'] . ' ' . $user['last_name']); ?></div>
        <div class="admin-role">Developer</div>
    </div>

    <div class="sidebar-menu">
        <a href="dashboard.php" class="menu-item <?php echo (basename($_SERVER['PHP_SELF']) == 'dashboard.php') ? 'active' : ''; ?>">
            <i class="fas fa-tachometer-alt"></i>
            <span class="menu-text">Dashboard</span>
        </a>

        <a href="publish_app.php" class="menu-item <?php echo (basename($_SERVER['PHP_SELF']) == 'publish_app.php') ? 'active' : ''; ?>">
            <i class="fas fa-plus-circle"></i>
            <span class="menu-text">Publish New App</span>
        </a>

        <a href="../apps.php" class="menu-item">
            <i class="fas fa-store"></i>
            <span class="menu-text">View App Store</span>
        </a>

        <?php if (!empty($todaysBirthdays)): ?>
        <a href="dashboard.php" class="menu-item birthday-active" onclick="event.preventDefault(); document.querySelector('.birthday-overlay')?.classList.add('active');">
            <i class="fas fa-birthday-cake"></i>
            <span class="menu-text">Birthdays</span>
            <span class="birthday-sidebar-badge"><?php echo count($todaysBirthdays); ?></span>
        </a>
        <?php endif; ?>

        <div class="mobile-only" style="padding: 20px 25px; margin-top: 20px; border-top: 1px solid #e2e8f0;">
            <a href="../logout.php" class="btn btn-logout" style="width: 100%; text-decoration: none; display: flex; align-items: center; justify-content: center; gap: 10px;">
                <i class="fas fa-sign-out-alt"></i>
                Logout
            </a>
        </div>
    </div>
</div>
