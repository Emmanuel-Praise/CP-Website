<?php
if (!isset($pdo) || !isset($userId)) return;

$enrollSem = normalizeSemester($_GET['sem'] ?? $filterSem);
$studentCurrentYear = (int)($student['current_year'] ?? 1);
// Level selector: student picks which level's courses to view (own level and below)
$maxLevel = $studentCurrentYear * 100;
$viewLevel = (int)($_GET['level'] ?? $maxLevel);
if ($viewLevel < 100 || $viewLevel > $maxLevel) $viewLevel = $maxLevel;

// Recalculate current enrolled units for the selected semester
$currentEnrolledCredits = 0;
try {
    $stmtUnits = $pdo->prepare("
        SELECT COALESCE(SUM(c.credits), 0)
        FROM enrollments e
        JOIN class_sections cs ON e.section_id = cs.section_id
        JOIN courses c ON cs.course_id = c.course_id
        WHERE e.student_id = ?
          AND cs.academic_year = ?
          AND (cs.semester = ? OR (cs.semester = 'First' AND ? = '1') OR (cs.semester = 'Second' AND ? = '2'))
    ");
    $stmtUnits->execute([$userId, $globalYear, $enrollSem, $enrollSem, $enrollSem]);
    $currentEnrolledCredits = (int)$stmtUnits->fetchColumn();
} catch (Exception $e) {
    $currentEnrolledCredits = 0;
}

// Registration photograph (attached to and printed on the registration form)
$studentPhotoUrl = '';
try {
    $stmtPhoto = $pdo->prepare("SELECT profile_image_url FROM users WHERE user_id = ?");
    $stmtPhoto->execute([$userId]);
    $studentPhotoUrl = (string)$stmtPhoto->fetchColumn();
    if (!$studentPhotoUrl) {
        $stmtEx = $pdo->prepare("SELECT profile_photo_url FROM user_extended_info WHERE user_id = ?");
        $stmtEx->execute([$userId]);
        $studentPhotoUrl = (string)$stmtEx->fetchColumn();
    }
} catch (Exception $e) {
    $studentPhotoUrl = '';
}
?>

<div class="dashboard-content active">

    <?php if (isset($success_msg)): ?>
        <div class="alert success" style="display:flex; align-items:center; justify-content:space-between; gap:14px; flex-wrap:wrap;">
            <span><?= htmlspecialchars($success_msg) ?></span>
            <a href="download_enrollment.php?year=<?= urlencode($globalYear) ?>&sem=<?= urlencode($enrollSem) ?>"
               style="background:#1d4ed8; color:white; padding:8px 16px; border-radius:9px; text-decoration:none; font-weight:700; font-size:0.85rem; display:inline-flex; align-items:center; gap:8px; box-shadow:0 2px 8px rgba(29,78,216,0.3); white-space:nowrap;">
                <i class="fas fa-download"></i> Download Enrollment Slip
            </a>
        </div>
    <?php endif; ?>
    <?php if (isset($error_msg)): ?>
        <div class="alert error"><?= htmlspecialchars($error_msg) ?></div>
    <?php endif; ?>

    <div class="section-header" style="flex-wrap: wrap; gap: 12px;">
        <div style="display: flex; align-items: center; gap: 12px;">
            <a href="dashboard?section=courses" class="btn btn-sm btn-ghost">
                <i class="fas fa-arrow-left"></i> Back
            </a>
            <div style="background: white; padding: 6px 15px; border-radius: 20px; box-shadow: 0 2px 5px rgba(0,0,0,0.05); display: flex; align-items: center; gap: 8px; border: 1px solid #e2e8f0;">
                <i class="fas fa-gem" style="color: #1d4ed8; font-size: 0.85rem;"></i>
                <span style="font-weight: 700; color: #1e293b; font-size: 0.85rem;">
                    Current: <span id="headerTotalUnits"><?= $currentEnrolledCredits ?></span> / 36 Units
                </span>
            </div>
        </div>
        <div style="display:flex; gap:8px; align-items:center;">
            <div style="display:flex; background:white; border:1px solid #e2e8f0; border-radius:12px; padding:4px; gap:4px;">
                <?php for ($i = $studentCurrentYear; $i >= 1; $i--):
                    $l = $i * 100;
                    $active = ($viewLevel == $l); ?>
                    <a href="dashboard?section=enrollment&sem=<?= urlencode($enrollSem) ?>&level=<?= $l ?>"
                       style="padding:7px 18px; border-radius:9px; text-decoration:none; font-weight:700; font-size:0.85rem;
                              <?= $active ? 'background:#1d4ed8;color:white;box-shadow:0 2px 8px rgba(29,78,216,0.3);' : 'background:#f8fafc;color:#64748b;' ?>">
                        Level <?= $i ?>
                    </a>
                <?php endfor; ?>
            </div>
            <form method="GET" class="filter-form" style="display:flex; gap:10px;">
                <input type="hidden" name="section" value="enrollment">
                <input type="hidden" name="level" value="<?= $viewLevel ?>">
                <select name="sem" class="form-control" onchange="this.form.submit()" style="padding: 8px 15px; border-radius: 10px; border: 1px solid #cbd5e0; font-weight: 600; color: #4a5568;">
                    <option value="1" <?= $enrollSem == '1' ? 'selected' : '' ?>>First Semester</option>
                    <option value="2" <?= $enrollSem == '2' ? 'selected' : '' ?>>Second Semester</option>
                </select>
            </form>
            <div class="search-box">
                <input type="text" id="enrollmentSearch" placeholder="Search courses..." style="padding: 8px 12px; border: 1px solid #e2e8f0; border-radius: 8px; width: 200px;">
            </div>
        </div>
    </div>

    <!-- Registration Photograph -->
    <div style="background: white; border: 1px solid #e2e8f0; border-radius: 16px; padding: 20px 24px; margin-bottom: 22px; display: flex; align-items: center; gap: 24px; flex-wrap: wrap; box-shadow: 0 1px 3px rgba(0,0,0,0.05);">
        <div style="flex: 1; min-width: 260px;">
            <div style="display: flex; align-items: center; gap: 12px; margin-bottom: 8px;">
                <div style="width: 42px; height: 42px; background: rgba(29,78,216,0.1); color: #1d4ed8; border-radius: 12px; display: flex; align-items: center; justify-content: center; font-size: 1.15rem;">
                    <i class="fas fa-camera"></i>
                </div>
                <div>
                    <div style="font-weight: 800; color: #1e293b; font-size: 1rem;">Registration Photograph</div>
                    <div style="font-size: 0.8rem; color: #64748b;">Take or upload a passport-style photo. It will be attached to your registration form before you print it.</div>
                </div>
            </div>
            <div style="display: flex; gap: 10px; align-items: center; flex-wrap: wrap; margin-top: 6px;">
                <button type="button" id="openCameraBtn" class="btn btn-sm" style="border-radius: 10px; font-weight: 700;">
                    <i class="fas fa-video"></i> Take Photo (Camera)
                </button>
                <button type="button" id="uploadPhotoBtn" class="btn btn-sm btn-ghost" style="border-radius: 10px; font-weight: 700;">
                    <i class="fas fa-file-image"></i> Upload Photo
                </button>
                <input type="file" id="photoFileInput" accept="image/*" style="display:none;">
                <span id="photoStatus" style="font-size: 0.8rem; font-weight: 600;"></span>
            </div>

            <div id="cameraPanel" style="display:none; margin-top: 16px; background: #0f172a; border-radius: 14px; padding: 14px; text-align: center;">
                <video id="regCameraVideo" autoplay playsinline style="width: 100%; max-width: 420px; max-height: 280px; border-radius: 10px; background: #000;"></video>
                <div style="margin-top: 12px; display: flex; gap: 10px; justify-content: center;">
                    <button type="button" id="captureBtn" class="btn btn-sm" style="border-radius: 10px; font-weight: 700; background:#10b981;">
                        <i class="fas fa-camera"></i> Capture
                    </button>
                    <button type="button" id="cancelCameraBtn" class="btn btn-sm btn-ghost" style="border-radius: 10px; color:#fff; background:#334155;">
                        <i class="fas fa-times"></i> Cancel
                    </button>
                </div>
            </div>
        </div>

        <div style="width: 120px; height: 140px; border: 2px dashed <?= $studentPhotoUrl ? '#10b981' : '#cbd5e0' ?>; border-radius: 14px; display: flex; align-items: center; justify-content: center; overflow: hidden; background: #f8fafc; flex-shrink: 0; position: relative;">
            <?php if ($studentPhotoUrl): ?>
                <img id="regPhotoPreview" src="../<?= htmlspecialchars($studentPhotoUrl) ?>" alt="Student photograph" style="width: 100%; height: 100%; object-fit: cover;">
            <?php else: ?>
                <img id="regPhotoPreview" src="" alt="" style="width: 100%; height: 100%; object-fit: cover; display:none;">
                <div id="regPhotoPlaceholder" style="text-align:center; color:#94a3b8; font-size:0.75rem; padding:10px;">
                    <i class="fas fa-user" style="font-size: 2rem; display:block; margin-bottom:6px;"></i>
                    No photo yet
                </div>
            <?php endif; ?>
            <?php if ($studentPhotoUrl): ?>
                <span id="photoSavedBadge" style="position:absolute; bottom:6px; left:50%; transform:translateX(-50%); background:#10b981; color:#fff; font-size:0.62rem; font-weight:800; padding:2px 8px; border-radius:10px; white-space:nowrap;">
                    <i class="fas fa-check"></i> Saved
                </span>
            <?php else: ?>
                <span id="photoSavedBadge" style="display:none; position:absolute; bottom:6px; left:50%; transform:translateX(-50%); background:#10b981; color:#fff; font-size:0.62rem; font-weight:800; padding:2px 8px; border-radius:10px; white-space:nowrap;">
                    <i class="fas fa-check"></i> Saved
                </span>
            <?php endif; ?>
        </div>
    </div>

    <div class="premium-notice" style="background: rgba(29, 78, 216, 0.05); border-left: 4px solid #1d4ed8; padding: 15px 20px; border-radius: 0 12px 12px 0; margin-bottom: 25px; display: flex; align-items: center; gap: 15px;">
        <i class="fas fa-info-circle" style="color: #1d4ed8; font-size: 1.2rem;"></i>
        <div style="font-size: 0.9rem; color: #4b5563;">
            Showing <strong>Level <?= (int)($viewLevel / 100) ?></strong> courses for your programme in the selected semester.
            Use the level buttons above to view other levels available to you.
        </div>
    </div>

    <form method="POST" id="enrollmentForm">
        <input type="hidden" name="enroll_sem" value="<?= htmlspecialchars($enrollSem) ?>">
        <!-- Guarantees the POST handler fires even if the submit button is excluded from the payload -->
        <input type="hidden" name="enroll_courses" value="1">
        
        <div class="cards-grid">
            <?php
            $available = [];
            
            try {
                // Debug: Check if student has a program assigned
                if (empty($student['program_id'])) {
                    echo '<!-- WARNING: Student has no program_id assigned! -->';
                }
                
                // Show courses from student's program that match:
                // 1. Linked to student's program (via course_programs table)
                // 2. Level <= student's level
                // 3. Selected semester
                // 4. Not currently enrolled (with active enrollment)
                // 5. Active status
                
                $stmtAvail = $pdo->prepare("
                    SELECT DISTINCT c.course_id, c.course_code,
                           COALESCE(NULLIF(cp.course_name,''), c.course_name) AS course_name,
                           cp.course_type,
                           c.description, c.credits, c.course_level, c.semester, c.status
                    FROM courses c
                    INNER JOIN course_programs cp ON c.course_id = cp.course_id
                    WHERE cp.program_id = ?
                      AND c.course_level = ?
                      AND (c.semester = ? OR (c.semester = 'First' AND ? = '1') OR (c.semester = 'Second' AND ? = '2'))
                      AND c.status = 'active'
                      AND c.course_id NOT IN (
                          SELECT DISTINCT cs.course_id
                          FROM enrollments e
                          JOIN class_sections cs ON e.section_id = cs.section_id
                          WHERE e.student_id = ?
                            AND cs.academic_year = ?
                            AND e.enrollment_status IN ('enrolled', 'pending', 'completed')
                      )
                    ORDER BY c.course_code ASC
                ");
                $stmtAvail->execute([
                    $student['program_id'] ?? '',
                    $viewLevel,
                    $enrollSem, $enrollSem, $enrollSem,
                    $userId,
                    $globalYear
                ]);
                $available = $stmtAvail->fetchAll();
                
                // Debug output
                echo '<!-- Program ID: ' . htmlspecialchars($student['program_id'] ?? 'NONE') . ' -->';
                echo '<!-- Max Level: ' . $maxLevel . ' -->';
                echo '<!-- Semester: ' . htmlspecialchars($enrollSem) . ' -->';
                echo '<!-- Courses found: ' . count($available) . ' -->';
                
            } catch (PDOException $e) {
                $available = [];
                echo '<!-- Enrollment query error: ' . htmlspecialchars($e->getMessage()) . ' -->';
            }

            if ($available): ?>
                <div style="grid-column: 1 / -1; background: #f0fdf4; border: 1px solid #86efac; padding: 10px 15px; border-radius: 8px; margin-bottom: 15px; font-size: 0.85rem; color: #166534;">
                    <i class="fas fa-check-circle" style="color: #16a34a;"></i>
                    Found <strong><?= count($available) ?></strong> available Level <?= (int)($viewLevel / 100) ?> course(s) for your programme
                </div>
                <?php
                foreach ($available as $c): ?>
                    <label class="enrollment-card" data-search="<?= strtolower(htmlspecialchars($c['course_code'] . ' ' . $c['course_name'])) ?>" style="cursor: pointer; display: block; position: relative; padding: 0; overflow: hidden; border: 2px solid transparent; transition: all 0.2s; background:white;border-radius:var(--radius);">
                        <input type="checkbox" name="course_ids[]" value="<?= $c['course_id'] ?>" data-credits="<?= (int)$c['credits'] ?>" style="position: absolute; top: 15px; right: 15px; width: 22px; height: 22px; cursor: pointer; z-index: 2;">
                        <div style="padding: 20px;">
                            <div style="display:flex; align-items:center; gap:8px; margin-bottom:5px;">
                                <div style="color: #1d4ed8; font-weight: 800; font-size: 0.8rem; text-transform: uppercase; letter-spacing: 0.5px;">
                                    <?= htmlspecialchars($c['course_code']) ?>
                                </div>
                                <?php $ctype = strtolower((string)($c['course_type'] ?? 'core')); ?>
                                <span style="font-size:0.63rem; font-weight:800; padding:2px 8px; border-radius:10px; <?= $ctype==='core' ? 'background:#eff6ff;color:#1d4ed8;' : ($ctype==='common' ? 'background:#f0fdf4;color:#16a34a;' : 'background:#faf5ff;color:#7c3aed;') ?>">
                                    <?= ucfirst($ctype) ?>
                                </span>
                            </div>
                            <div style="font-weight: 700; color: #1e293b; margin-bottom: 10px; line-height: 1.3;">
                                <?= htmlspecialchars($c['course_name']) ?>
                            </div>
                            <div style="display: flex; align-items: center; gap: 15px; font-size: 0.85rem; color: #64748b;">
                                <span><i class="fas fa-gem" style="margin-right:4px;"></i> <?= (int)$c['credits'] ?> Credits</span>
                                <span><i class="fas fa-layer-group" style="margin-right:4px;"></i> Level <?= (int)$c['course_level'] ?></span>
                            </div>
                        </div>
                    </label>
                <?php endforeach; ?>

                <div style="grid-column: 1 / -1; margin-top: 20px; display: flex; flex-direction: column; gap: 15px; background: white; padding: 20px 25px; border-radius: 16px; box-shadow: 0 4px 6px -1px rgba(0,0,0,0.05); border: 1px solid #f1f5f9;">
                    <div style="display: flex; justify-content: space-between; align-items: center;">
                        <div style="display: flex; flex-direction: column; gap: 5px;">
                            <div style="font-weight: 700; color: #1d4ed8; display: flex; align-items: center; gap: 8px;">
                                <i class="fas fa-list-check"></i>
                                Selected: <span id="selectionCount">0</span> Courses
                            </div>
                            <div id="unitCounter" style="font-weight: 600; font-size: 0.9rem; color: #475569;">
                                Total Units: <span id="totalUnits"><?= $currentEnrolledCredits ?></span> / 36 Max
                            </div>
                        </div>
                        <div style="display:flex;gap:8px;">
                            <a href="dashboard?section=courses" class="btn btn-ghost btn-sm">Cancel</a>
                            <button type="submit" name="enroll_courses" id="enrollBtn" class="btn btn-sm" style="border-radius: 12px; font-weight: 700; box-shadow: 0 4px 15px rgba(29, 78, 216, 0.3); opacity: 0.6; pointer-events: none;" disabled>
                                <i class="fas fa-check-circle"></i> Confirm Enrollment
                            </button>
                        </div>
                    </div>
                    <div id="unitWarning" style="display: none; background: #fff1f2; color: #e11d48; padding: 10px 15px; border-radius: 8px; font-size: 0.85rem; font-weight: 600; border: 1px solid #fecaca; align-items: center; gap: 8px;">
                        <i class="fas fa-circle-exclamation"></i>
                        You have exceeded the maximum limit of 36 units.
                    </div>
                </div>

            <?php else: ?>
                <div style="grid-column: 1 / -1; text-align: center; padding: 60px; background: white; border-radius: 16px; border: 1px dashed #cbd5e0;">
                    <i class="fas fa-check-double" style="font-size: 48px; color: #1d4ed8; margin-bottom: 20px; opacity: 0.2;"></i>
                    <p style="color: #718096; font-size: 1.1rem; font-weight: 500; margin-bottom: 10px;">No available courses found.</p>
                    <p style="color: #94a3b8; font-size: 0.9rem;">All matching courses for this semester and level may already be enrolled.</p>
                </div>
            <?php endif; ?>
        </div>
    </form>

    <!-- Enrolled Courses Management -->
    <div style="margin-top: 40px; border-top: 1px solid #e2e8f0; padding-top: 30px;">
        <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 20px; gap: 12px; flex-wrap: wrap;">
            <h3 style="font-size: 1.1rem; color: #1e293b; font-weight: 600; display: flex; align-items: center; gap: 10px;">
                <i class="fa-solid fa-list-check" style="color: #1d4ed8;"></i>
                Manage Enrolled Courses
            </h3>
            <div style="display:flex; gap:10px; align-items:center;">
                <?php if ($currentEnrolledCredits > 0): ?>
                <a href="download_enrollment.php?year=<?= urlencode($globalYear) ?>&sem=<?= urlencode($enrollSem) ?>"
                   title="Download your enrollment slip as PDF"
                   style="background:#f0fdf4; color:#166534; border:1px solid #86efac; padding:7px 14px; border-radius:9px; text-decoration:none; font-weight:700; font-size:0.8rem; display:inline-flex; align-items:center; gap:7px; white-space:nowrap;">
                    <i class="fas fa-file-pdf"></i> Enrollment Slip (PDF)
                </a>
                <?php endif; ?>
                <div class="search-box">
                    <input type="text" id="managedSearch" placeholder="Filter..." style="padding: 6px 12px; border: 1px solid #e2e8f0; border-radius: 8px; width: 180px; font-size: 0.85rem;">
                </div>
            </div>
        </div>

        <div style="display: flex; flex-direction: column; gap: 12px;">
            <?php
            try {
                $stmtE = $pdo->prepare("
                    SELECT e.enrollment_id, e.enrollment_status, e.total_score, e.grade, c.course_code,
                           COALESCE(NULLIF(cp.course_name,''), c.course_name) AS course_name, c.credits, c.course_level
                    FROM enrollments e
                    JOIN class_sections cs ON e.section_id = cs.section_id
                    JOIN courses c ON cs.course_id = c.course_id
                    LEFT JOIN course_programs cp ON cp.course_id = c.course_id AND cp.program_id = ?
                    WHERE e.student_id = ?
                      AND cs.academic_year = ?
                      AND (cs.semester = ? OR (cs.semester = 'First' AND ? = '1') OR (cs.semester = 'Second' AND ? = '2'))
                    ORDER BY c.course_level ASC, c.course_code ASC
                ");
                $stmtE->execute([$student['program_id'] ?? '', $userId, $globalYear, $enrollSem, $enrollSem, $enrollSem]);
                $currentEnrollments = $stmtE->fetchAll();

                if (empty($currentEnrollments)): ?>
                    <div style="background: #f8fafc; border: 1px dashed #cbd5e1; padding: 20px; border-radius: 12px; text-align: center; color: #64748b; font-size: 0.9rem;">
                        You are not enrolled in any courses yet for this semester.
                    </div>
                <?php else:
                    foreach ($currentEnrollments as $en):
                        // If status is 'completed' but has no actual scores, show as pending
                        $hasActualScores = !empty($en['total_score']) && (float)$en['total_score'] > 0;
                        $hasGrade = !empty($en['grade']);
                        $effectiveStatus = $en['enrollment_status'];
                        if ($effectiveStatus === 'completed' && !$hasActualScores && !$hasGrade) {
                            $effectiveStatus = 'pending';
                        }
                        $statusColor = match($effectiveStatus) {
                            'completed' => '#10b981',
                            'dropped' => '#ef4444',
                            'pending' => '#f59e0b',
                            default => '#6366f1'
                        };
                        // Allow deletion for 'enrolled' and 'pending' status only
                        $canDelete = in_array($en['enrollment_status'], ['enrolled', 'pending']);
                    ?>
                        <div class="managed-course-row" data-search="<?= strtolower(htmlspecialchars($en['course_code'] . ' ' . $en['course_name'])) ?>" style="background: white; border: 1px solid #e2e8f0; padding: 15px 20px; border-radius: 12px; display: flex; align-items: center; justify-content: space-between; box-shadow: 0 1px 3px rgba(0,0,0,0.05); transition: all 0.2s;">
                            <div style="flex: 1;">
                                <div style="display: flex; align-items: center; gap: 10px; margin-bottom: 4px;">
                                    <div style="font-weight: 700; color: #1d4ed8; font-size: 0.8rem;"><?= htmlspecialchars($en['course_code']) ?></div>
                                    <span style="font-size: 0.7rem; background: <?= $statusColor ?>; color: white; padding: 2px 8px; border-radius: 10px; text-transform: uppercase; font-weight: 600;">
                                        <?= htmlspecialchars($effectiveStatus) ?>
                                    </span>
                                </div>
                                <div style="font-weight: 600; color: #1e293b; font-size: 0.95rem;"><?= htmlspecialchars($en['course_name']) ?></div>
                                <div style="font-size: 0.75rem; color: #94a3b8; margin-top: 2px;">Level <?= (int)$en['course_level'] ?></div>
                            </div>
                            <div style="display: flex; align-items: center; gap: 20px;">
                                <span style="font-size: 0.85rem; color: #64748b; background: #f1f5f9; padding: 4px 10px; border-radius: 6px; font-weight: 600;"><?= (int)$en['credits'] ?> Credits</span>
                                <?php if ($canDelete): ?>
                                <form method="POST" onsubmit="return confirm('Remove this enrollment? The course will reappear in available courses.');" style="margin: 0;">
                                    <input type="hidden" name="enrollment_id" value="<?= htmlspecialchars($en['enrollment_id']) ?>">
                                    <button type="submit" name="delete_enrollment" style="background: #fee2e2; color: #ef4444; border: none; width: 32px; height: 32px; border-radius: 8px; cursor: pointer; display: flex; align-items: center; justify-content: center; transition: all 0.2s;" title="Remove enrollment">
                                        <i class="fa-solid fa-trash-can" style="font-size: 0.9rem;"></i>
                                    </button>
                                </form>
                                <?php else: ?>
                                <div style="width: 32px; height: 32px; display: flex; align-items: center; justify-content: center; color: #94a3b8;" title="Cannot remove <?= $en['enrollment_status'] ?> enrollment">
                                    <i class="fas fa-lock" style="font-size: 0.9rem;"></i>
                                </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach;
                endif;
            } catch (Exception $e) {
                echo '<div class="alert error">Error loading enrollments: ' . htmlspecialchars($e->getMessage()) . '</div>';
            }
            ?>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const checkboxes = document.querySelectorAll('input[name="course_ids[]"]');
    const selectionCountSpan = document.getElementById('selectionCount');
    const totalUnitsSpan = document.getElementById('totalUnits');
    const enrollBtn = document.getElementById('enrollBtn');
    const unitWarning = document.getElementById('unitWarning');

    const baseCredits = <?= $currentEnrolledCredits ?>;
    const maxCredits = 36;

    function updateCount() {
        const headerUnitsSpan = document.getElementById('headerTotalUnits');
        const checkedBoxes = document.querySelectorAll('input[name="course_ids[]"]:checked');
        const selectionCount = checkedBoxes.length;

        let selectedCredits = 0;
        checkedBoxes.forEach(cb => {
            selectedCredits += parseInt(cb.getAttribute('data-credits')) || 0;
        });

        const totalCredits = baseCredits + selectedCredits;

        selectionCountSpan.textContent = selectionCount;
        totalUnitsSpan.textContent = totalCredits;
        if (headerUnitsSpan) headerUnitsSpan.textContent = totalCredits;

        if (totalCredits > maxCredits) {
            totalUnitsSpan.parentElement.style.color = '#e11d48';
            if (headerUnitsSpan) headerUnitsSpan.parentElement.style.color = '#e11d48';
            unitWarning.style.display = 'flex';
            enrollBtn.style.opacity = '0.6';
            enrollBtn.style.pointerEvents = 'none';
            enrollBtn.disabled = true;
        } else {
            totalUnitsSpan.parentElement.style.color = '#475569';
            if (headerUnitsSpan) headerUnitsSpan.parentElement.style.color = '#1e293b';
            unitWarning.style.display = 'none';

            if (selectionCount > 0) {
                enrollBtn.style.opacity = '1';
                enrollBtn.style.pointerEvents = 'auto';
                enrollBtn.disabled = false;
            } else {
                enrollBtn.style.opacity = '0.6';
                enrollBtn.style.pointerEvents = 'none';
                enrollBtn.disabled = true;
            }
        }
    }

    // Add visual feedback when selecting courses
    checkboxes.forEach(cb => {
        cb.addEventListener('change', function() {
            const card = this.closest('.enrollment-card');
            if (this.checked) {
                card.style.borderColor = '#1d4ed8';
                card.style.backgroundColor = '#eff6ff';
            } else {
                card.style.borderColor = 'transparent';
                card.style.backgroundColor = 'white';
            }
            updateCount();
        });
    });
    updateCount();

    // Search functionality for available courses
    const enrollmentSearch = document.getElementById('enrollmentSearch');
    if (enrollmentSearch) {
        enrollmentSearch.addEventListener('input', function(e) {
            const term = e.target.value.toLowerCase();
            document.querySelectorAll('.enrollment-card').forEach(card => {
                const searchData = card.getAttribute('data-search');
                card.style.display = searchData.includes(term) ? 'block' : 'none';
            });
        });
    }

    // Search functionality for enrolled courses
    const managedSearch = document.getElementById('managedSearch');
    if (managedSearch) {
        managedSearch.addEventListener('input', function(e) {
            const term = e.target.value.toLowerCase();
            document.querySelectorAll('.managed-course-row').forEach(row => {
                const searchData = row.getAttribute('data-search');
                row.style.display = searchData.includes(term) ? 'flex' : 'none';
            });
        });
    }

    // Form submission validation
    const enrollmentForm = document.getElementById('enrollmentForm');
    if (enrollmentForm) {
        enrollmentForm.addEventListener('submit', function(e) {
            const checkedCount = document.querySelectorAll('input[name="course_ids[]"]:checked').length;
            if (checkedCount === 0) {
                e.preventDefault();
                alert('Please select at least one course to enroll.');
                return false;
            }
            
            // Show loading state
            // NOTE: never set disabled=true here — a disabled submit button is excluded
            // from the form payload (its name/value would be lost, breaking the handler).
            if (enrollBtn) {
                enrollBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Processing...';
                enrollBtn.style.pointerEvents = 'none';
            }
        });
    }
});
</script>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const openCameraBtn   = document.getElementById('openCameraBtn');
    const uploadPhotoBtn  = document.getElementById('uploadPhotoBtn');
    const photoFileInput  = document.getElementById('photoFileInput');
    const cameraPanel     = document.getElementById('cameraPanel');
    const video           = document.getElementById('regCameraVideo');
    const captureBtn      = document.getElementById('captureBtn');
    const cancelCameraBtn = document.getElementById('cancelCameraBtn');
    const photoPreview    = document.getElementById('regPhotoPreview');
    const photoPlaceholder= document.getElementById('regPhotoPlaceholder');
    const photoStatus     = document.getElementById('photoStatus');
    const photoSavedBadge = document.getElementById('photoSavedBadge');

    let cameraStream = null;
    let capturedDataUrl = '';

    function stopCamera() {
        if (cameraStream) {
            cameraStream.getTracks().forEach(t => t.stop());
            cameraStream = null;
        }
        if (video) video.srcObject = null;
    }

    function setStatus(msg, color) {
        if (photoStatus) {
            photoStatus.textContent = msg;
            photoStatus.style.color = color || '#166534';
        }
    }

    function showPreview(dataUrl) {
        if (photoPreview) {
            photoPreview.src = dataUrl;
            photoPreview.style.display = 'block';
        }
        if (photoPlaceholder) photoPlaceholder.style.display = 'none';
    }

    async function startCamera() {
        if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
            setStatus('Camera not supported on this device. Use the Upload option instead.', '#e11d48');
            return;
        }
        try {
            cameraStream = await navigator.mediaDevices.getUserMedia({
                video: { facingMode: 'user', width: { ideal: 640 }, height: { ideal: 480 } },
                audio: false
            });
            video.srcObject = cameraStream;
            cameraPanel.style.display = 'block';
            setStatus('Position your face clearly, then press Capture.', '#1e40af');
        } catch (err) {
            setStatus('Unable to access camera: ' + (err && err.message ? err.message : 'permission denied. Use Upload instead.'), '#e11d48');
        }
    }

    if (openCameraBtn) {
        openCameraBtn.addEventListener('click', startCamera);
    }
    if (cancelCameraBtn) {
        cancelCameraBtn.addEventListener('click', function() {
            stopCamera();
            cameraPanel.style.display = 'none';
            setStatus('');
        });
    }
    if (captureBtn) {
        captureBtn.addEventListener('click', function() {
            if (!video || !video.videoWidth) {
                setStatus('Camera is not ready yet.', '#e11d48');
                return;
            }
            const canvas = document.createElement('canvas');
            canvas.width = video.videoWidth;
            canvas.height = video.videoHeight;
            const ctx = canvas.getContext('2d');
            ctx.drawImage(video, 0, 0, canvas.width, canvas.height);
            capturedDataUrl = canvas.toDataURL('image/jpeg', 0.85);
            showPreview(capturedDataUrl);
            stopCamera();
            cameraPanel.style.display = 'none';
            setStatus('Photo captured. Click Save Photo to attach it to your form.', '#b45309');
            autoUploadPhoto();
        });
    }

    function savePhotoDataUrl(dataUrl) {
        setStatus('Saving photo...', '#1e40af');
        fetch('save_photo.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: 'image=' + encodeURIComponent(dataUrl)
        })
        .then(async r => {
            let res = null;
            try { res = await r.json(); } catch (e) { res = null; }
            if (!res) throw new Error('bad_response_' + r.status);
            return res;
        })
        .then(res => {
            if (res.ok) {
                setStatus('Photo saved! It will appear on your printed registration form.', '#166534');
                if (photoSavedBadge) photoSavedBadge.style.display = 'block';
                if (photoPreview) photoPreview.src = dataUrl;
                capturedDataUrl = '';
                // Clear the file input so the same file can be re-chosen if needed
                if (photoFileInput) photoFileInput.value = '';
            } else {
                setStatus(res.message || 'Failed to save photo.', '#e11d48');
            }
        })
        .catch(() => setStatus('Network error while saving photo. Please sign in again and retry (max 8 MB).', '#e11d48'));
    }

    function autoUploadPhoto() {
        if (!capturedDataUrl) {
            alert('Please take or choose a photo first.');
            return;
        }
        savePhotoDataUrl(capturedDataUrl);
    }

    if (uploadPhotoBtn) {
        uploadPhotoBtn.addEventListener('click', function() {
            photoFileInput && photoFileInput.click();
        });
    }
    if (photoFileInput) {
        photoFileInput.addEventListener('change', function() {
            const file = this.files && this.files[0];
            if (!file) return;
            if (!file.type.match(/^image\//)) {
                setStatus('Please choose an image file.', '#e11d48');
                return;
            }
            const reader = new FileReader();
            reader.onload = function(e) {
                capturedDataUrl = e.target.result;
                showPreview(capturedDataUrl);
                setStatus('Photo selected. Saving...', '#1e40af');
                savePhotoDataUrl(capturedDataUrl);
            };
            reader.onerror = function() {
                setStatus('Could not read the selected file.', '#e11d48');
            };
            reader.readAsDataURL(file);
        });
    }
});
</script>
