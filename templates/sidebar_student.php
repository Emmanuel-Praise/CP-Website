<?php
$user = currentUser();
$currentSection = $_GET['section'] ?? 'dashboard';
// $student, $unreadCount, $messagingUnread are available from dashboard scope
$studentYear = isset($student) && !empty($student['current_year']) ? ($isCompleted ? 'Complete' : 'Level ' . $student['current_year']) : '';
$studentProgram = isset($student) && !empty($student['program_name']) ? $student['program_name'] : '';
$isCompleted = isset($student) && in_array(strtolower($student['academic_status'] ?? ''), ['completed', 'graduated']);
?>
<div class="sidebar" id="sidebar">
    <div class="sidebar-header" style="display: flex; align-items: center; gap: 14px; padding: 20px; text-align: left;">
        <button class="sidebar-close" id="sidebarClose" aria-label="Close sidebar" style="position: absolute; top: 12px; right: 12px;">
            <i class="fas fa-times"></i>
        </button>
        <div class="admin-avatar" style="margin: 0; width: 50px; height: 50px; flex-shrink: 0; border: 2px solid var(--primary-gradient-soft);">
            <i class="fas fa-user-graduate"></i>
        </div>
        <div style="flex: 1; min-width: 0;">
            <div class="admin-name" style="font-size: 14px; margin-bottom: 2px;"><?php echo htmlspecialchars($user['first_name'] ?? 'Student'); ?></div>
            <div class="admin-role" style="font-size: 11px;">
                <?php if ($studentProgram): ?>
                    <?php echo htmlspecialchars(abbreviateProgram($studentProgram)); ?> · <?php echo $studentYear; ?>
                <?php else: ?>
                    Student
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="sidebar-menu">
        <div class="menu-section-label">Main</div>

        <a href="dashboard.php" class="menu-item <?php echo ($currentSection === 'dashboard' || $currentSection === 'dashboard.php') ? 'active' : ''; ?>">
            <i class="fas fa-home"></i>
            <span class="menu-text">Home</span>
        </a>

        <div class="menu-section-label">Academic</div>

        <a href="dashboard.php?section=courses" class="menu-item <?php echo in_array($currentSection, ['courses', 'course_detail', 'enrollment']) ? 'active' : ''; ?>">
            <i class="fas fa-book"></i>
            <span class="menu-text">My Courses</span>
        </a>

        <?php if (!$isCompleted): ?>
        <a href="dashboard.php?section=enrollment" class="menu-item <?php echo $currentSection === 'enrollment' ? 'active' : ''; ?>">
            <i class="fas fa-user-plus"></i>
            <span class="menu-text">Enrollment</span>
        </a>
        <?php endif; ?>

        <a href="dashboard.php?section=results" class="menu-item <?php echo $currentSection === 'results' ? 'active' : ''; ?>">
            <i class="fas fa-poll"></i>
            <span class="menu-text">My Results</span>
        </a>

        <a href="dashboard.php?section=timetables" class="menu-item <?php echo $currentSection === 'timetables' ? 'active' : ''; ?>">
            <i class="fas fa-calendar-alt"></i>
            <span class="menu-text">Timetables</span>
        </a>

        <div class="menu-section-label">Communication</div>

        <a href="dashboard.php?section=announcements" class="menu-item <?php echo $currentSection === 'announcements' ? 'active' : ''; ?>">
            <i class="fas fa-bullhorn"></i>
            <span class="menu-text">Announcements</span>
            <?php if (isset($unreadCount) && $unreadCount > 0): ?>
                <span class="menu-badge danger"><?php echo min($unreadCount, 99); ?></span>
            <?php endif; ?>
        </a>

        <a href="dashboard.php?section=messaging" class="menu-item <?php echo $currentSection === 'messaging' ? 'active' : ''; ?>">
            <i class="fas fa-comments"></i>
            <span class="menu-text">Messaging</span>
            <?php if (isset($messagingUnread) && $messagingUnread > 0): ?>
                <span class="menu-badge danger"><?php echo min($messagingUnread, 99); ?></span>
            <?php endif; ?>
        </a>

        <?php if (!empty($todaysBirthdays)): ?>
        <a href="dashboard.php" class="menu-item birthday-active" onclick="event.preventDefault(); document.querySelector('.birthday-overlay')?.classList.add('active');">
            <i class="fas fa-birthday-cake"></i>
            <span class="menu-text">Birthdays</span>
            <span class="birthday-sidebar-badge"><?php echo count($todaysBirthdays); ?></span>
        </a>
        <?php endif; ?>

        <div class="menu-section-label">Account</div>

        <a href="dashboard.php?section=profile" class="menu-item <?php echo $currentSection === 'profile' ? 'active' : ''; ?>">
            <i class="fas fa-user-circle"></i>
            <span class="menu-text">My Profile</span>
        </a>
    </div>

    <div class="sidebar-footer">
        <div class="sidebar-footer-info">
            <i class="fas fa-calendar-alt" style="color: var(--primary);"></i>
            <span><?php echo $studentYear ?: 'Student Portal'; ?></span>
            <span style="margin: 0 4px; color: var(--border);">|</span>
            <i class="fas fa-university" style="color: var(--primary);"></i>
            <span><?php echo $studentProgram ? htmlspecialchars(abbreviateProgram($studentProgram)) : 'CATUC'; ?></span>
        </div>
        <a href="../logout.php" class="logout-btn" title="Sign Out">
            <i class="fas fa-sign-out-alt"></i> Sign Out
        </a>
    </div>
</div>
<div class="sidebar-overlay" id="sidebarOverlay"></div>

<style>
.sidebar-footer-info {
    display: flex;
    align-items: center;
    justify-content: center;
    flex-wrap: wrap;
    gap: 4px;
    padding: 10px 14px 8px;
    font-size: 11px;
    color: var(--text-muted);
    border-bottom: 1px solid var(--border-light);
    margin-bottom: 6px;
    font-weight: 500;
}
@media (max-width: 1024px) {
    .sidebar-header .sidebar-close { display: flex; }
}
</style>
