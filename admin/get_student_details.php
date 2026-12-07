<?php
require_once '../includes/db.php';
session_start();

// Basic session and role security
if (!isset($_SESSION['user_id']) || !isset($_SESSION['role']) || !in_array($_SESSION['role'], ['admin', 'ea', 'dean', 'department_head'])) {
    http_response_code(403);
    echo "Unauthorized access.";
    exit();
}

$student_id = $_GET['student_id'] ?? '';

if (empty($student_id)) {
    echo "<p class='error'>No student selected.</p>";
    exit();
}

try {
    // 1. Fetch Student Info
    $stmt = $pdo->prepare("SELECT u.*, s.*, p.program_name, d.department_name 
                           FROM users u 
                           JOIN students s ON u.user_id = s.student_id 
                           LEFT JOIN programs p ON s.program_id = p.program_id
                           LEFT JOIN departments d ON p.department_id = d.department_id
                           WHERE u.user_id = ?");
    $stmt->execute([$student_id]);
    $student = $stmt->fetch();

    if (!$student) {
        echo "<p class='error'>Student not found.</p>";
        exit();
    }

    // 3b. GPA Calculation (Exclude empty scores)
    $stmtGPA = $pdo->prepare("SELECT e.grade_points, c.credits, e.total_score, e.ca_score, e.exam_score, e.attendance_score
                              FROM enrollments e
                              JOIN class_sections cs ON e.section_id = cs.section_id
                              JOIN courses c ON cs.course_id = c.course_id
                              WHERE e.student_id = ? AND e.enrollment_status = 'completed'
                                AND (e.total_score IS NOT NULL OR e.ca_score IS NOT NULL OR e.exam_score IS NOT NULL OR e.attendance_score IS NOT NULL)
                                " . (($student['current_year'] ?? 1) >= 2 ? "AND e.total_score > 0 " : "") . "
                              ");
    $stmtGPA->execute([$student_id]);
    $grades = $stmtGPA->fetchAll(PDO::FETCH_ASSOC);

    $totalWeightedPoints = 0;
    $totalCreditsAttempted = 0;
    foreach ($grades as $g) {
        $totalWeightedPoints += ((float)$g['grade_points'] * (int)$g['credits']);
        $totalCreditsAttempted += (int)$g['credits'];
    }

    $gpa = ($totalCreditsAttempted > 0) ? round($totalWeightedPoints / $totalCreditsAttempted, 2) : 0.00;

    // 2. Fetch Unique Sessions for the student
    $stmtSessions = $pdo->prepare("SELECT DISTINCT cs.academic_year, cs.semester 
                                   FROM enrollments e 
                                   JOIN class_sections cs ON e.section_id = cs.section_id 
                                   WHERE e.student_id = ? 
                                   ORDER BY cs.academic_year DESC, cs.semester ASC");
    $stmtSessions->execute([$student_id]);
    $sessions = $stmtSessions->fetchAll();

    $filter_session = $_GET['filter_session'] ?? 'all';
    
    // 4. Fetch Results (filtered by session if provided)
    $sql = "SELECT c.course_code, c.course_name, e.ca_score, e.exam_score, e.total_score, e.grade, 
                   cs.academic_year, cs.semester, e.enrollment_status
            FROM enrollments e
            JOIN class_sections cs ON e.section_id = cs.section_id
            JOIN courses c ON cs.course_id = c.course_id
            WHERE e.student_id = ?
              AND (e.total_score IS NOT NULL OR e.exam_score IS NOT NULL OR e.ca_score IS NOT NULL OR e.attendance_score IS NOT NULL)
              " . (($student['current_year'] ?? 1) >= 2 ? "AND e.total_score > 0 " : "") . "
            ";
            
    $params = [$student_id];
    if ($filter_session !== 'all') {
        list($year, $semester) = explode('|', $filter_session);
        $sql .= " AND cs.academic_year = ? AND cs.semester = ?";
        $params[] = $year;
        $params[] = $semester;
    }
    
    $sql .= " ORDER BY cs.academic_year DESC, cs.semester ASC, c.course_code ASC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $results = $stmt->fetchAll();

    // 4. Render HTML
    ?>
    <div class="student-details-header" style="margin-bottom: 20px; border-bottom: 2px solid #edf2f7; padding-bottom: 15px;">
        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 20px;">
            <div>
                <p><strong>Name:</strong> <?php echo htmlspecialchars($student['first_name'] . ' ' . $student['last_name']); ?></p>
                <p><strong>Matricule:</strong> <?php echo htmlspecialchars($student['student_number']); ?></p>
                <p><strong>Email:</strong> <?php echo htmlspecialchars($student['email']); ?></p>
            </div>
            <div>
                <p><strong>Program:</strong> <?php echo htmlspecialchars($student['program_name'] ?? 'N/A'); ?></p>
                <p><strong>Level:</strong> Level <?php echo htmlspecialchars($student['current_year'] ?? 1); ?></p>
                <p><strong>Department:</strong> <?php echo htmlspecialchars($student['department_name'] ?? 'N/A'); ?></p>
                <p><strong>Academic Status:</strong> <span class="badge"><?php echo htmlspecialchars($student['academic_status'] ?? 'Active'); ?></span></p>
            </div>
        </div>
        <div style="margin-top: 15px; display: flex; align-items: center; justify-content: space-between; background: #f7fafc; padding: 10px; border-radius: 6px;">
            <div style="display: flex; gap: 30px;">
                <div><strong>GPA:</strong> <span style="font-size: 1.2rem; color: var(--primary); font-weight: 700;"><?php echo number_format($gpa, 2); ?></span></div>
                <div><strong>Credits Earned:</strong> <span style="font-size: 1.2rem; color: var(--primary); font-weight: 700;"><?php echo $totalCreditsAttempted; ?></span></div>
            </div>
            <div class="result-filter" style="display: flex; align-items: center; gap: 10px;">
                <label style="font-size: 0.85rem; font-weight: 600; color: #4a5568;">Filter Session:</label>
                <select id="modal-session-filter" data-student-id="<?php echo $student_id; ?>" style="padding: 6px 12px; border-radius: 6px; border: 1px solid #cbd5e0; font-size: 0.85rem; outline: none;">
                    <option value="all">Overall Transcripts</option>
                    <?php foreach ($sessions as $session): 
                        $val = $session['academic_year'] . '|' . $session['semester'];
                        $selected = ($filter_session === $val) ? 'selected' : '';
                    ?>
                        <option value="<?php echo $val; ?>" <?php echo $selected; ?>>
                            <?php echo htmlspecialchars($session['academic_year'] . ' - Semester ' . $session['semester']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>
    </div>

    <div class="academic-records">
        <h4 style="margin-bottom: 10px; display: flex; align-items: center; gap: 8px;">
            <i class="fas fa-graduation-cap"></i> 
            <?php echo ($filter_session === 'all') ? 'Full Academic Transcripts' : 'Results for Selected Session'; ?>
        </h4>
        <?php if ($results): ?>
            <div style="max-height: 400px; overflow-y: auto;">
                <table class="data-table" style="font-size: 0.9rem;">
                    <thead>
                        <tr style="position: sticky; top: 0; background: #fff; z-index: 1;">
                            <th>Session</th>
                            <th>Code</th>
                            <th>Course Name</th>
                            <th>CA</th>
                            <th>Exam</th>
                            <th>Total</th>
                            <th>Grade</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php 
                        $currentSession = "";
                        foreach ($results as $res): 
                            if ($filter_session === 'all' && $currentSession != $res['academic_year'] . " - " . $res['semester']) {
                                $currentSession = $res['academic_year'] . " - " . $res['semester'];
                                echo "<tr style='background: #edf2f7;'><td colspan='7' style='font-weight: 700; color: #2d3748;'>$currentSession</td></tr>";
                            }
                        ?>
                            <tr>
                                <td><?php echo htmlspecialchars($res['academic_year']); ?></td>
                                <td><strong><?php echo htmlspecialchars($res['course_code']); ?></strong></td>
                                <td><?php echo htmlspecialchars($res['course_name']); ?></td>
                                <td><?php echo $res['ca_score'] !== null ? $res['ca_score'] : '-'; ?></td>
                                <td><?php echo $res['exam_score'] !== null ? $res['exam_score'] : '-'; ?></td>
                                <td><strong><?php echo $res['total_score'] !== null ? $res['total_score'] : '-'; ?></strong></td>
                                <td>
                                    <span style="font-weight: 700; color: <?php echo ($res['grade'] == 'F') ? '#e53e3e' : '#2f855a'; ?>">
                                        <?php echo $res['grade'] ?? '-'; ?>
                                    </span>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php else: ?>
            <p style="text-align: center; color: #718096; padding: 20px;">No academic records found for this student.</p>
        <?php endif; ?>
    </div>
    <?php
} catch (Exception $e) {
    echo "<p class='error'>Error fetching data: " . htmlspecialchars($e->getMessage()) . "</p>";
}
