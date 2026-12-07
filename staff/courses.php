<?php
require_once '../includes/db.php';
require_once '../includes/auth.php';

requireLogin();
if (!in_array($_SESSION['role'] ?? '', ['staff', 'professor', 'department_head'], true)) {
    header("Location: ../index.php?error=unauthorized");
    exit();
}

$stmt = $pdo->prepare("SELECT * FROM users WHERE user_id = ?");
$stmt->execute([$_SESSION['user_id']]);
$user = $stmt->fetch();

if (!$user) {
    header("Location: ../index.php");
    exit();
}

$staffId = $user['user_id'];

if ($user['needs_password_reset']) {
    header("Location: dashboard.php?section=profile&force_reset=1");
    exit();
}

$globalSem  = 'First';
$globalYear = '2025/2026';
try {
    $sysRows = $pdo->query("SELECT setting_key, setting_value FROM system_settings")->fetchAll(PDO::FETCH_KEY_PAIR);
    $globalSem  = $sysRows['current_semester'] ?? 'First';
    $globalYear = $sysRows['academic_year'] ?? '2025/2026';
} catch (Exception $e) {}

$filterYear = $_GET['year'] ?? $globalYear;
$filterSem  = $_GET['sem'] ?? $globalSem;
$filterSem  = (strpos(strtolower($filterSem), 'second') !== false || $filterSem == '2') ? '2' : '1';
$filterSemInt = (int)$filterSem;

$yStmt = $pdo->prepare("SELECT DISTINCT academic_year FROM class_sections WHERE faculty_id = ? ORDER BY academic_year DESC");
$yStmt->execute([$staffId]);
$years = $yStmt->fetchAll(PDO::FETCH_COLUMN);
if (!in_array($globalYear, $years)) $years[] = $globalYear;
rsort($years);

$title = 'My Courses - Staff Dashboard';
$css_file = 'staff-dashboard.css';
$extra_css = '<link rel="stylesheet" href="../assets/css/staff-theme.css?v=' . time() . '">';
?>
<?php include '../templates/header.php'; ?>

<div class="sidebar-overlay" id="sidebarOverlay"></div>
<?php include '../templates/sidebar_staff.php'; ?>

<div class="main-content" id="mainContent">
    <div class="top-bar">
        <button class="top-bar-toggle" id="sidebarToggle" onclick="toggleSidebarMenu(event)">
            <i class="fas fa-bars"></i>
        </button>
        <div class="page-title">
            <img src="../assets/images/CATUC_LOGO.webp" alt="CATUC Logo" style="height: 30px; margin-right: 10px; vertical-align: middle;">
            <span>My Courses</span>
        </div>
        <div class="user-actions">
            <a href="../logout.php" class="btn btn-logout">
                <i class="fas fa-sign-out-alt"></i> Logout
            </a>
        </div>
    </div>

    <div id="courses-content" class="dashboard-content active">
        <div class="section-header" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:15px; margin-bottom:25px;">
            <div>
                <h3 class="section-title" style="margin:0;">
                    <i class="fas fa-book"></i>
                    My Assigned Courses
                </h3>
                <p style="margin:6px 0 0; color:#718096; font-size:0.9rem;">Select a course to take attendance and manage course materials</p>
            </div>
            <form method="GET" class="results-filter-form" style="display:flex; gap:15px; align-items:center;">
                <div class="filter-group" style="display:flex; align-items:center; gap:5px;">
                    <label style="margin:0; font-weight:600;">Session:</label>
                    <select name="year" onchange="this.form.submit()" style="padding: 5px 10px; border-radius: 6px; border: 1px solid #cbd5e0; background: white; font-size: 0.9rem; color: #4a5568;">
                        <?php foreach ($years as $y): ?>
                            <option value="<?php echo $y; ?>" <?php echo ($filterYear === $y) ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($y); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="filter-group" style="display:flex; align-items:center; gap:5px;">
                    <label style="margin:0; font-weight:600;">Semester:</label>
                    <select name="sem" onchange="this.form.submit()" style="padding: 5px 10px; border-radius: 6px; border: 1px solid #cbd5e0; background: white; font-size: 0.9rem; color: #4a5568;">
                        <option value="1" <?php echo ($filterSem == '1') ? 'selected' : ''; ?>>First Semester</option>
                        <option value="2" <?php echo ($filterSem == '2') ? 'selected' : ''; ?>>Second Semester</option>
                    </select>
                </div>
            </form>
        </div>

        <div class="search-bar">
            <div style="position:relative; flex:1;">
                <i class="fas fa-search" style="position:absolute; left:12px; top:50%; transform:translateY(-50%); color:#38a169; font-size:0.9rem;"></i>
                <input type="text" id="courseSearch" placeholder="Search courses..." oninput="filterCourses()" style="width:100%; padding: 10px 12px 10px 35px; border-radius: 10px; border: 1px solid #e2e8f0; background: white; font-size: 0.9rem; font-weight:600; color:#2d3748; outline:none;">
            </div>
            <div id="courseCount" style="white-space:nowrap; font-weight:600; color:#4a5568;"></div>
        </div>

        <div class="cards-grid" id="coursesGrid">
            <?php
            try {
                $stmt = $pdo->prepare("
                    SELECT c.*, cs.section_id, cs.section_code, cs.academic_year, cs.semester AS section_semester,
                           cs.room_number, cs.schedule, cs.is_active,
                           COALESCE(e_stats.student_count, 0) AS student_count
                    FROM courses c
                    JOIN class_sections cs ON c.course_id = cs.course_id
                    LEFT JOIN (
                        SELECT section_id, COUNT(*) AS student_count
                        FROM enrollments
                        WHERE enrollment_status IN ('enrolled', 'pending', 'completed')
                        GROUP BY section_id
                    ) e_stats ON cs.section_id = e_stats.section_id
                    WHERE cs.faculty_id = ?
                      AND cs.academic_year = ?
                      AND (cs.semester = ? OR cs.semester = ?)
                      AND cs.is_active = 1
                    ORDER BY c.course_code ASC
                ");
                $stmt->execute([$staffId, $filterYear, $filterSemInt, $filterSem]);
                $courses = $stmt->fetchAll();

                if ($courses) {
                    foreach ($courses as $course) {
                        $courseId = $course['course_id'];
                        $sectionId = $course['section_id'];
                        $courseCode = htmlspecialchars($course['course_code']);
                        $courseName = htmlspecialchars($course['course_name']);
                        $studentCount = (int)$course['student_count'];
                        $credits = (int)$course['credits'];
                        $courseLevel = (int)$course['course_level'];
                        $sectionCode = htmlspecialchars($course['section_code'] ?? '');
                        $roomNumber = htmlspecialchars($course['room_number'] ?? '');
                        $schedule = htmlspecialchars($course['schedule'] ?? '');

                        $levelLabel = $courseLevel > 0 ? "Level $courseLevel" : 'All Levels';
                        ?>
                        <div class="info-card staff-course-card" data-search="<?php echo strtolower($courseCode . ' ' . $courseName); ?>">
                            <div class="card-title" style="justify-content:space-between; align-items:center; margin-bottom:10px;">
                                <span style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                                    <i class="fas fa-graduation-cap" style="color:#38a169;"></i>
                                    <?php echo $courseCode; ?>
                                    <span class="status-badge" style="background:#ebf4ff; color:#2b6cb0;"><?php echo $levelLabel; ?></span>
                                </span>
                                <?php if ($sectionCode): ?>
                                    <span class="status-badge" style="background:#f0fff4; color:#276749; border:1px solid #9ae6b4;"><?php echo $sectionCode; ?></span>
                                <?php endif; ?>
                            </div>
                            <div class="card-content">
                                <strong style="font-size:1.02rem; color:#2d3748; display:block; margin-bottom:12px; line-height:1.45;"><?php echo $courseName; ?></strong>
                                <div style="display:flex; gap:16px; flex-wrap:wrap; font-size:0.9rem; color:#4a5568;">
                                    <span><i class="fas fa-star" style="color:#d69e2e; width:14px;"></i> <?php echo $credits; ?> Credits</span>
                                    <?php if ($roomNumber): ?>
                                        <span><i class="fas fa-door-open" style="color:#3182ce; width:14px;"></i> Room <?php echo $roomNumber; ?></span>
                                    <?php endif; ?>
                                </div>
                                <?php if ($schedule): ?>
                                    <div style="margin-top:10px; font-size:0.9rem; color:#718096;">
                                        <i class="fas fa-clock" style="color:#718096; width:14px;"></i> <?php echo $schedule; ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                            <div style="margin-top:16px; padding-top:12px; border-top:1px solid #edf2f7; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px;">
                                <span style="font-size:0.85rem; color:#4a5568; font-weight:600;"><i class="fas fa-user-graduate" style="color:#38a169;"></i> <?php echo $studentCount; ?> Enrolled</span>
                                <span style="display:flex; gap:8px; flex-wrap:wrap;">
                                    <a href="course_attendance.php?course_id=<?php echo $courseId; ?>&section_id=<?php echo $sectionId; ?>" class="btn btn-sm" style="text-decoration:none; display:inline-flex; align-items:center; gap:6px; background:#16a34a; color:#fff; padding:8px 14px; border-radius:8px; font-weight:700; font-size:0.82rem;">
                                        <i class="fas fa-check-square"></i> Attendance
                                    </a>
                                    <a href="dashboard.php?section=notes&course_id=<?php echo $courseId; ?>" class="btn btn-sm btn-ghost" style="text-decoration:none; display:inline-flex; align-items:center; gap:6px; padding:8px 14px; border-radius:8px; font-weight:700; font-size:0.82rem; border:1px solid #e2e8f0; color:#166534; background:#f0fdf4;">
                                        <i class="fas fa-file-pdf"></i> Notes
                                    </a>
                                </span>
                            </div>
                        </div>
                        <?php
                    }
                } else {
                    echo '<div style="text-align:center; background:white; border-radius:10px; box-shadow:0 2px 10px rgba(0,0,0,0.1); padding:60px 20px; width:100%;">';
                    echo '<i class="fas fa-book-open" style="font-size:3rem; color:#a0aec0; margin-bottom:15px; display:block;"></i>';
                    echo '<h3 style="color:#4a5568; margin-bottom:8px;">No Courses Assigned</h3>';
                    echo '<p style="color:#718096;">You have no courses assigned for this semester.</p>';
                    echo '</div>';
                }
            } catch (PDOException $e) {
                echo '<div style="text-align:center; background:white; border-radius:10px; box-shadow:0 2px 10px rgba(0,0,0,0.1); padding:60px 20px; width:100%;">';
                echo '<i class="fas fa-exclamation-triangle" style="font-size:3rem; color:#e53e3e; margin-bottom:15px; display:block;"></i>';
                echo '<h3 style="color:#4a5568; margin-bottom:8px;">Error Loading Courses</h3>';
                echo '<p style="color:#718096;">' . htmlspecialchars($e->getMessage()) . '</p>';
                echo '</div>';
            }
            ?>
        </div>
    </div>
</div>

<script>
function toggleSidebarMenu(e) {
    if (e) { e.stopPropagation(); e.preventDefault(); }
    const sidebar = document.querySelector('.sidebar');
    const mainContent = document.querySelector('.main-content');
    const overlay = document.getElementById('sidebarOverlay');
    if (sidebar) sidebar.classList.toggle('active');
    if (mainContent) mainContent.classList.toggle('sidebar-active');
    if (overlay) overlay.classList.toggle('active');
}

function filterCourses() {
    const query = document.getElementById('courseSearch').value.toLowerCase();
    const cards = document.querySelectorAll('.staff-course-card');
    let visible = 0;
    cards.forEach(card => {
        const searchData = card.getAttribute('data-search');
        if (searchData.includes(query)) {
            card.style.display = '';
            visible++;
        } else {
            card.style.display = 'none';
        }
    });
    document.getElementById('courseCount').textContent = visible + ' course' + (visible !== 1 ? 's' : '') + ' shown';
}

document.addEventListener('DOMContentLoaded', function() {
    const total = document.querySelectorAll('.staff-course-card').length;
    document.getElementById('courseCount').textContent = total + ' course' + (total !== 1 ? 's' : '') + ' shown';
});
</script>

<?php include '../templates/footer.php'; ?>
