<?php
// backend/apis/messaging_conversations.php
declare(strict_types=1);

require __DIR__ . '/config.php';
require_once __DIR__ . '/security_middleware.php';
require __DIR__ . '/utils.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'GET' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('Method not allowed', 405);
}

$userId = $_GET['user_id'] ?? ($_POST['user_id'] ?? '');
$userId = messaging_require_user((string)$userId);
$role = (string)($_SESSION['role'] ?? ($_GET['role'] ?? ($_POST['role'] ?? 'student')));
$typeFilter = $_GET['type'] ?? ($_POST['type'] ?? '');

if ($userId === '') {
    echo json_encode(['error' => 'user_id is required', 'got' => $_GET, 'post' => $_POST]);
    exit;
}

$debug = ['userId' => $userId, 'role' => $role, 'typeFilter' => $typeFilter];

try {
    $conversations = [];
    $normalizedRole = normalized_user_role((string)$role);

    if (($normalizedRole === 'student' || $normalizedRole === 'teacher') && trim((string)$userId) !== '') {
        ensure_user_admin_welcome_conversation($pdo, (string)$userId);
    }

    // We rely on COLLATE in the queries instead of modifying tables at runtime to avoid timeouts.

    // Fetch private and group conversations
    if ($typeFilter === '' || $typeFilter === 'private' || $typeFilter === 'group') {
        $convSql = "
            SELECT 
                cc.id, cc.type, cc.title, cc.profile_pic, cc.is_public, cc.creator_id, cc.description, cc.created_at, cc.updated_at,
                (SELECT content FROM chat_messages cm WHERE cm.conversation_id = cc.id ORDER BY cm.sent_at DESC LIMIT 1) as last_message,
                (SELECT sent_at FROM chat_messages cm WHERE cm.conversation_id = cc.id ORDER BY cm.sent_at DESC LIMIT 1) as last_message_time,
                (SELECT COUNT(*) FROM chat_messages cm WHERE cm.conversation_id = cc.id AND cm.sender_id != ? AND cm.status = 'sent') as unread_count,
                (SELECT COUNT(*) FROM chat_group_members cgm WHERE cgm.conversation_id = cc.id) as member_count
            FROM chat_conversations cc
            JOIN chat_group_members cgm ON cc.id = cgm.conversation_id
            WHERE cgm.user_id = ?
              AND cc.type IN ('private', 'group')
        ";

        $convParams = [$userId, $userId];
        if ($typeFilter === 'private' || $typeFilter === 'group') {
            $convSql .= " AND cc.type = ?";
            $convParams[] = $typeFilter;
        }

        $convStmt = $pdo->prepare($convSql);
        $convStmt->execute($convParams);
        $rows = $convStmt->fetchAll(PDO::FETCH_ASSOC);

        $memberIdsStmt = $pdo->prepare("
            SELECT user_id
            FROM chat_group_members
            WHERE conversation_id = ?
            ORDER BY joined_at ASC
        ");

        foreach ($rows as $row) {
            if ($row['type'] === 'private') {
                $otherUserStmt = $pdo->prepare("
                    SELECT u.user_id, u.first_name, u.last_name, u.role, ex.nickname, ex.virtual_id, ex.profile_photo_url
                    FROM chat_group_members cgm
                    JOIN users u ON cgm.user_id COLLATE utf8mb4_unicode_ci = u.user_id COLLATE utf8mb4_unicode_ci
                    LEFT JOIN user_extended_info ex ON u.user_id COLLATE utf8mb4_unicode_ci = ex.user_id COLLATE utf8mb4_unicode_ci
                    WHERE cgm.conversation_id = ? AND cgm.user_id != ?
                    LIMIT 1
                ");
                $otherUserStmt->execute([$row['id'], $userId]);
                $otherUser = $otherUserStmt->fetch(PDO::FETCH_ASSOC);

                if ($otherUser) {
                    $identity = build_identity_payload($otherUser, $role, $userId);
                    $row['title'] = $identity['display_name'] ?: 'Unknown User';
                    $row['display_name'] = $identity['display_name'];
                    $row['full_name'] = $identity['full_name'];
                    $row['nickname'] = $identity['nickname'];
                    $row['profile_pic'] = $identity['profile_pic'];
                    $row['role'] = $identity['role'];
                    $row['is_teacher_role'] = $identity['is_teacher_role'];
                }
            }

            $memberIds = [];
            try {
                $memberIdsStmt->execute([$row['id']]);
                $memberIds = array_values(array_filter(array_map(
                    static fn($memberRow) => trim((string)($memberRow['user_id'] ?? '')),
                    $memberIdsStmt->fetchAll(PDO::FETCH_ASSOC)
                )));
            } catch (Throwable $e) {
                $memberIds = [];
            }

            $conversations[] = [
                'id' => $row['id'],
                'title' => $row['title'] ?? 'Untitled',
                'display_name' => $row['display_name'] ?? ($row['title'] ?? 'Untitled'),
                'full_name' => $row['full_name'] ?? ($row['title'] ?? 'Untitled'),
                'nickname' => $row['nickname'] ?? '',
                'last_message' => $row['last_message'] ?? '',
                'last_message_time' => $row['last_message_time'] ?? $row['updated_at'] ?? date('Y-m-d H:i:s'),
                'unread_count' => (int)($row['unread_count'] ?? 0),
                'type' => $row['type'],
                'is_online' => false,
                'profile_pic' => $row['profile_pic'] ?? '',
                'role' => normalized_user_role((string)($row['role'] ?? '')),
                'is_teacher_role' => (bool)($row['is_teacher_role'] ?? false),
                'is_public' => (bool)($row['is_public'] ?? false),
                'member_count' => (int)($row['member_count'] ?? 0),
                'member_ids' => $memberIds,
                'creator_id' => $row['creator_id'] ?? null,
                'description' => $row['description'] ?? '',
            ];
        }
    }

    // Fetch course conversations
    if ($typeFilter === '' || $typeFilter === 'course') {
        $courses = [];
        
        // Check if user is a teacher/staff
        if (in_array(strtolower((string)$role), ['staff', 'teacher', 'lecturer', 'professor', 'dean', 'department_head', 'hod'], true)) {
            // Fetch courses taught by teacher for the current academic settings and dedupe by stable course identity.
            try {
                $settings = current_academic_settings($pdo);
                $year = (string)$settings['year'];
                $sem = normalize_semester((string)$settings['semester']);
                $semesterClause = $sem === '2'
                    ? "(TRIM(cs.semester) COLLATE utf8mb4_unicode_ci = '2' COLLATE utf8mb4_unicode_ci
                        OR LOWER(TRIM(cs.semester) COLLATE utf8mb4_unicode_ci) LIKE '%second%'
                        OR LOWER(TRIM(cs.semester) COLLATE utf8mb4_unicode_ci) LIKE '%spring%')"
                    : "(TRIM(cs.semester) COLLATE utf8mb4_unicode_ci = '1' COLLATE utf8mb4_unicode_ci
                        OR LOWER(TRIM(cs.semester) COLLATE utf8mb4_unicode_ci) LIKE '%first%'
                        OR LOWER(TRIM(cs.semester) COLLATE utf8mb4_unicode_ci) LIKE '%fall%')";

                $teacherCoursesStmt = $pdo->prepare("
                    SELECT DISTINCT
                        c.course_id, 
                        c.course_code, 
                        c.course_name,
                        (SELECT content FROM chat_messages cm WHERE cm.conversation_id COLLATE utf8mb4_general_ci = CONCAT('course_', c.course_id) ORDER BY cm.sent_at DESC LIMIT 1) as last_message,
                        (SELECT sent_at FROM chat_messages cm WHERE cm.conversation_id COLLATE utf8mb4_general_ci = CONCAT('course_', c.course_id) ORDER BY cm.sent_at DESC LIMIT 1) as last_message_time,
                        (SELECT COUNT(*) FROM chat_messages cm WHERE cm.conversation_id COLLATE utf8mb4_general_ci = CONCAT('course_', c.course_id) AND cm.sender_id != ? AND cm.status = 'sent') as unread_count,
                        COALESCE(ci.image_url, 'https://images.unsplash.com/photo-1517694712202-14dd9538aa97?w=200&h=200&fit=crop') as profile_pic
                    FROM courses c
                    INNER JOIN class_sections cs ON c.course_id = cs.course_id
                    LEFT JOIN course_images ci ON ci.course_id = c.course_id AND ci.image_type = 'profile'
                    WHERE cs.faculty_id = ?
                      AND cs.is_active = 1
                      AND TRIM(cs.academic_year) = ?
                      AND $semesterClause
                    GROUP BY c.course_id, c.course_code, c.course_name, ci.image_url
                ");
                $teacherCoursesStmt->execute([$userId, $userId, $year]);
                $rows = $teacherCoursesStmt->fetchAll(PDO::FETCH_ASSOC);
                
                // Collapse duplicate course chats by semantic key:
                // normalized course name + semester + academic year.
                $coursesBySemanticKey = [];
                
                foreach ($rows as $row) {
                    $courseId = trim((string)($row['course_id'] ?? ''));
                    $courseCode = trim((string)($row['course_code'] ?? ''));
                    $courseName = trim((string)($row['course_name'] ?? ''));

                    if ($courseId === '' && $courseCode === '' && $courseName === '') {
                        continue;
                    }

                    $normalizedName = strtolower(trim($courseName));
                    if ($normalizedName === '') {
                        $normalizedName = strtolower(trim($courseCode));
                    }
                    if ($normalizedName === '') {
                        $normalizedName = 'course-' . strtolower($courseId);
                    }
                    $courseKey = $normalizedName . '|' . $sem . '|' . $year;

                    $courseTitle = $courseName !== '' ? $courseName : ($courseCode !== '' ? $courseCode : ('Course ' . $courseId));
                    $courseConvId = 'course_' . $courseId;
                        
                    // Ensure conversation exists in chat_conversations table
                    try {
                        $pdo->prepare("INSERT IGNORE INTO chat_conversations (id, title, type, created_at) VALUES (?, ?, 'course', NOW())")
                            ->execute([$courseConvId, $courseTitle]);
                    } catch (Exception $e) {
                        // Ignore if already exists
                    }

                    $candidate = [
                        'id' => $courseConvId,
                        'title' => $courseTitle,
                        'course_code' => $courseCode,
                        'course_name' => $courseName,
                        'semester' => $sem === '2' ? 'Second' : 'First',
                        'academic_year' => $year,
                        'last_message' => $row['last_message'] ?: 'Course chat - Tap to start chatting',
                        'last_message_time' => $row['last_message_time'] ?: date('Y-m-d H:i:s', 0),
                        'unread_count' => (int)($row['unread_count'] ?? 0),
                        'type' => 'course',
                        'is_online' => false,
                        'profile_pic' => $row['profile_pic'] ?? '',
                    ];

                    if (!isset($coursesBySemanticKey[$courseKey])) {
                        $coursesBySemanticKey[$courseKey] = $candidate;
                        continue;
                    }

                    $existing = $coursesBySemanticKey[$courseKey];
                    $existingTs = strtotime((string)($existing['last_message_time'] ?? '')) ?: 0;
                    $candidateTs = strtotime((string)($candidate['last_message_time'] ?? '')) ?: 0;

                    if ($candidateTs > $existingTs) {
                        $coursesBySemanticKey[$courseKey] = $candidate;
                    }
                }

                $courses = array_values($coursesBySemanticKey);
            } catch (PDOException $e) {
                // Teacher courses query failed, log and continue
                error_log('Teacher courses query failed: ' . $e->getMessage());
            }
        } else {
            // Show only class chats for courses the student is taking this term.
            $settings = current_academic_settings($pdo);
            $semesterClause = messaging_current_semester_clause('cs', (string)$settings['semester']);
            $coursesStmt = $pdo->prepare("SELECT DISTINCT c.course_id, c.course_code, c.course_name,
                    (SELECT content FROM chat_messages cm WHERE cm.conversation_id COLLATE utf8mb4_general_ci = CONCAT('course_', c.course_id) ORDER BY cm.sent_at DESC LIMIT 1) AS last_message,
                    (SELECT sent_at FROM chat_messages cm WHERE cm.conversation_id COLLATE utf8mb4_general_ci = CONCAT('course_', c.course_id) ORDER BY cm.sent_at DESC LIMIT 1) AS last_message_time,
                    (SELECT COUNT(*) FROM chat_messages cm WHERE cm.conversation_id COLLATE utf8mb4_general_ci = CONCAT('course_', c.course_id) AND cm.sender_id != ? AND cm.status = 'sent') AS unread_count,
                    COALESCE(ci.image_url, 'https://images.unsplash.com/photo-1517694712202-14dd9538aa97?w=200&h=200&fit=crop') AS profile_pic
                FROM courses c
                JOIN class_sections cs ON cs.course_id = c.course_id
                JOIN enrollments e ON e.section_id = cs.section_id
                LEFT JOIN course_images ci ON ci.course_id = c.course_id AND ci.image_type = 'profile'
                WHERE e.student_id = ? AND e.enrollment_status IN ('enrolled', 'active')
                  AND TRIM(cs.academic_year) = ? AND $semesterClause
                ORDER BY c.course_code, c.course_name");
            $coursesStmt->execute([$userId, $userId, (string)$settings['year']]);
            foreach ($coursesStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $courseId = trim((string)$row['course_id']);
                $courseTitle = (string)($row['course_name'] ?: ($row['course_code'] ?: 'Course ' . $courseId));
                messaging_sync_course_chat($pdo, $courseId, $courseTitle);
                $courses[] = [
                    'id' => 'course_' . $courseId,
                    'title' => $courseTitle,
                    'course_code' => $row['course_code'],
                    'course_name' => $row['course_name'],
                    'last_message' => $row['last_message'] ?: 'Class chat - start a conversation',
                    'last_message_time' => $row['last_message_time'] ?: date('Y-m-d H:i:s', 0),
                    'unread_count' => (int)($row['unread_count'] ?? 0),
                    'type' => 'course',
                    'is_online' => false,
                    'profile_pic' => $row['profile_pic'] ?? '',
                ];
            }
        }
        
        $conversations = array_merge($conversations, $courses);
    }

    // Unify sorting by last_message_time DESC
    usort($conversations, function ($a, $b) {
        return strtotime($b['last_message_time']) <=> strtotime($a['last_message_time']);
    });

    $debug['totalConversations'] = count($conversations);

    echo json_encode([
        'ok' => true,
        'data' => [
            'conversations' => $conversations,
            'count' => count($conversations),
            'debug' => $debug,
        ],
    ]);

} catch (Throwable $e) {
    echo json_encode([
        'ok' => true,
        'data' => [
            'conversations' => [],
            'count' => 0,
            'debug' => $debug,
            'error' => $e->getMessage(),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
        ],
    ]);
}
