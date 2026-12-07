<?php
// backend/apis/utils.php
declare(strict_types=1);

function json_success(array $data = []): void {
    echo json_encode(['ok' => true, 'data' => $data]);
    exit;
}

function json_error(string $message, int $status = 400): void {
    http_response_code($status);
    echo json_encode(['ok' => false, 'message' => $message]);
    exit;
}

function request_json_body(bool $allowEmpty = true): array {
    global $_SECURITY_RAW_BODY, $_SECURITY_PARSED_BODY;
    if (isset($_SECURITY_RAW_BODY) && is_array($_SECURITY_PARSED_BODY)) {
        return $_SECURITY_PARSED_BODY;
    }
    $raw = file_get_contents('php://input');
    if ($raw) {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            return $decoded;
        }
    }
    if (!empty($_POST)) {
        return $_POST;
    }
    error_log("request_json_body: no json body, no post data. method=" . ($_SERVER['REQUEST_METHOD'] ?? 'unknown') . " ct=" . ($_SERVER['CONTENT_TYPE'] ?? 'none'));
    return [];
}

function require_student_id(): string {
    $studentId = trim((string)($_GET['student_id'] ?? ''));
    if ($studentId === '') {
        json_error('student_id is required', 422);
    }
    return $studentId;
}

function db_table_exists(PDO $pdo, string $table): bool {
    try {
        $pdo->query("SELECT 1 FROM `$table` LIMIT 0");
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

function db_column_exists(PDO $pdo, string $table, string $column): bool {
    try {
        // Use a simple query that doesn't rely on information_schema permissions
        $pdo->query("SELECT `$column` FROM `$table` LIMIT 0");
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

function normalize_semester(string $semester): string {
    $sem = strtolower(trim($semester));
    if ($sem === '2' || str_contains($sem, 'second') || $sem === 'spring') {
        return '2';
    }
    return '1';
}

/** Resolve the API identity from the logged-in PHP session, never from request data alone. */
function messaging_require_user(string $requestedUserId = ''): string {
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    $sessionUserId = trim((string)($_SESSION['user_id'] ?? ''));
    if ($sessionUserId === '') {
        json_error('Please sign in to use messaging.', 401);
    }
    if ($requestedUserId !== '' && !hash_equals($sessionUserId, trim($requestedUserId))) {
        json_error('You cannot act as another user.', 403);
    }
    return $sessionUserId;
}

function messaging_current_semester_clause(string $sectionAlias, string $semester): string {
    if (!in_array($sectionAlias, ['cs', 'cs1', 'cs2'], true)) {
        throw new InvalidArgumentException('Unsupported class section alias.');
    }
    return normalize_semester($semester) === '2'
        ? "(TRIM($sectionAlias.semester) = '2' OR LOWER(TRIM($sectionAlias.semester)) LIKE '%second%' OR LOWER(TRIM($sectionAlias.semester)) LIKE '%spring%')"
        : "(TRIM($sectionAlias.semester) = '1' OR LOWER(TRIM($sectionAlias.semester)) LIKE '%first%' OR LOWER(TRIM($sectionAlias.semester)) LIKE '%fall%')";
}

/** Ensure a course chat exists and synchronize only this term's active class members into it. */
function messaging_sync_course_chat(PDO $pdo, string $courseId, string $courseTitle): void {
    $conversationId = 'course_' . $courseId;
    $settings = current_academic_settings($pdo);
    $semesterClause = messaging_current_semester_clause('cs', (string)$settings['semester']);
    $pdo->prepare("INSERT IGNORE INTO chat_conversations (id, title, type, created_at) VALUES (?, ?, 'course', NOW())")
        ->execute([$conversationId, $courseTitle]);

    // Remove former students and lecturers so this chat reflects only the current class.
    $removeStale = $pdo->prepare("DELETE gm FROM chat_group_members gm
        WHERE gm.conversation_id = ?
          AND NOT EXISTS (
              SELECT 1 FROM enrollments e
              JOIN class_sections cs1 ON cs1.section_id = e.section_id
              WHERE e.student_id = gm.user_id AND cs1.course_id = ?
                AND TRIM(cs1.academic_year) = ? AND " . messaging_current_semester_clause('cs1', (string)$settings['semester']) . "
                AND e.enrollment_status IN ('enrolled', 'active')
          )
          AND NOT EXISTS (
              SELECT 1 FROM class_sections cs2
              WHERE cs2.course_id = ? AND cs2.faculty_id = gm.user_id
                AND TRIM(cs2.academic_year) = ? AND " . messaging_current_semester_clause('cs2', (string)$settings['semester']) . "
          )");
    $removeStale->execute([$conversationId, $courseId, (string)$settings['year'], $courseId, (string)$settings['year']]);

    $stmt = $pdo->prepare("INSERT IGNORE INTO chat_group_members (id, conversation_id, user_id, role, joined_at)
        SELECT CONCAT('gm_course_', SUBSTRING(SHA2(CONCAT(cs.course_id, '|', e.student_id), 256), 1, 32)),
               ?, e.student_id, 'member', NOW()
        FROM enrollments e
        JOIN class_sections cs ON cs.section_id = e.section_id
        WHERE cs.course_id = ? AND TRIM(cs.academic_year) = ? AND $semesterClause
          AND e.enrollment_status IN ('enrolled', 'active')");
    $stmt->execute([$conversationId, $courseId, (string)$settings['year']]);
}

/** Verify chat access and lazily synchronize a student's course membership. */
function messaging_require_conversation_access(PDO $pdo, string $conversationId, string $userId): void {
    if (strncmp($conversationId, 'course_', 7) === 0) {
        $courseId = substr($conversationId, 7);
        $settings = current_academic_settings($pdo);
        $semesterClause = messaging_current_semester_clause('cs', (string)$settings['semester']);
        $stmt = $pdo->prepare("SELECT c.course_name, c.course_code, cs.faculty_id FROM courses c
            JOIN class_sections cs ON cs.course_id = c.course_id
            LEFT JOIN enrollments e ON e.section_id = cs.section_id AND e.student_id = ?
              AND e.enrollment_status IN ('enrolled', 'active')
            WHERE c.course_id = ? AND TRIM(cs.academic_year) = ? AND $semesterClause
              AND (e.student_id IS NOT NULL OR cs.faculty_id = ?) LIMIT 1");
        $stmt->execute([$userId, $courseId, (string)$settings['year'], $userId]);
        $course = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$course) {
            json_error('You must be registered in this course to view its class chat.', 403);
        }
        messaging_sync_course_chat($pdo, $courseId, (string)($course['course_name'] ?: $course['course_code'] ?: 'Course chat'));
    }
    $stmt = $pdo->prepare('SELECT 1 FROM chat_group_members WHERE conversation_id = ? AND user_id = ? LIMIT 1');
    $stmt->execute([$conversationId, $userId]);
    if (!$stmt->fetchColumn()) {
        json_error('You are not a member of this conversation.', 403);
    }
}

function current_academic_settings(PDO $pdo): array {
    $semester = '1';
    $year = (string) date('Y');

    // 1. Try system_settings
    if (db_table_exists($pdo, 'system_settings')) {
        try {
            $pdo->exec("SET SESSION collation_connection = utf8mb4_unicode_ci");
            $stmt = $pdo->query("SELECT setting_key, setting_value FROM system_settings");
            $rows = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
            if (!empty($rows)) {
                return [
                    'semester' => normalize_semester((string)($rows['current_semester'] ?? $semester)),
                    'year' => (string)($rows['academic_year'] ?? $year)
                ];
            }
        } catch (Throwable $e) {}
    }

    // 2. Fallback: Get most recent/common academic year and semester from class_sections
    if (db_table_exists($pdo, 'class_sections')) {
        try {
            $stmt = $pdo->query("SELECT academic_year, semester FROM class_sections 
                                 WHERE is_active = 1 
                                 ORDER BY academic_year DESC, semester DESC LIMIT 1");
            $row = $stmt->fetch();
            if ($row) {
                return [
                    'semester' => normalize_semester((string)$row['semester']),
                    'year' => (string)$row['academic_year']
                ];
            }
        } catch (Throwable $e) {}
    }

    return ['semester' => $semester, 'year' => $year];
}

/**
 * Fetch AI configuration (API key and model) with optional plan-specific override
 */
function fetch_ai_config(PDO $pdo, string $ai_type, int $plan_id = 1): array {
    // Check if plan_id column exists in the table
    $stmt = $pdo->query("SHOW COLUMNS FROM ai_api_keys LIKE 'plan_id'");
    $has_plan_id = $stmt->fetch();
    
    if ($has_plan_id) {
        // 1. Try plan-specific key
        $stmt = $pdo->prepare("SELECT api_key, model_name FROM ai_api_keys 
                               WHERE ai_type = ? AND is_active = 1 AND plan_id = ? 
                               LIMIT 1");
        $stmt->execute([$ai_type, $plan_id]);
        $row = $stmt->fetch();
        
        if ($row) return $row;
        
        // 2. Try generic active key for this type
        $stmt = $pdo->prepare("SELECT api_key, model_name FROM ai_api_keys 
                               WHERE ai_type = ? AND is_active = 1 AND plan_id IS NULL 
                               ORDER BY RAND() LIMIT 1");
        $stmt->execute([$ai_type]);
        $row = $stmt->fetch();
        
        if ($row) return $row;
    } else {
        // Fallback: no plan_id column, just get any active key for this type
        $stmt = $pdo->prepare("SELECT api_key, model_name FROM ai_api_keys 
                               WHERE ai_type = ? AND is_active = 1 
                               ORDER BY RAND() LIMIT 1");
        $stmt->execute([$ai_type]);
        $row = $stmt->fetch();
        
        if ($row) return $row;
    }
    
    return ['api_key' => null, 'model_name' => null];
}

function default_ai_plan(PDO $pdo): array {
    try {
        if (db_table_exists($pdo, 'ai_plans')) {
            $stmt = $pdo->query("
                SELECT id, name, price, daily_limit
                FROM ai_plans
                WHERE is_active = 1
                ORDER BY CASE WHEN LOWER(name) = 'free' THEN 0 ELSE 1 END, sort_order ASC, id ASC
                LIMIT 1
            ");
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                return $row;
            }
        }
    } catch (Throwable $e) {
        // Fall through to hardcoded backup.
    }

    return ['id' => 1, 'name' => 'Free', 'price' => 0, 'daily_limit' => 5];
}

function ai_default_models(): array {
    return [
        'brainstorm' => 'openai/gpt-4o-mini',
        'learn' => 'openai/gpt-4o-mini',
        'read' => 'openai/gpt-4o-mini',
        'notes' => 'openai/gpt-4o-mini',
        'code' => 'openai/gpt-4o-mini',
        'voice' => 'openai/gpt-4o-mini',
    ];
}

function ai_fallback_models(string $aiType = 'brainstorm'): array {
    $common = [
        'openai/gpt-4o-mini',
        'anthropic/claude-3-haiku',
        'openai/gpt-oss-20b:free',
        'stepfun/step-3.5-flash:free',
        'google/gemma-3-12b-it:free',
        'meta-llama/llama-3.3-70b-instruct:free',
    ];

    return match ($aiType) {
        'code' => [
            'openai/gpt-4o-mini',
            'deepseek/deepseek-coder-33b-instruct',
            'anthropic/claude-3-haiku',
            'openai/gpt-oss-20b:free',
            'google/gemma-3-12b-it:free',
            'meta-llama/llama-3.3-70b-instruct:free',
        ],
        'voice' => [
            'openai/gpt-4o-mini',
            'anthropic/claude-3-haiku',
            'openai/gpt-oss-20b:free',
            'stepfun/step-3.5-flash:free',
        ],
        default => $common,
    };
}

function normalize_ai_model_name(?string $modelName, string $aiType = 'brainstorm'): string {
    $value = trim((string)$modelName);
    $defaults = ai_default_models();
    $fallback = $defaults[$aiType] ?? $defaults['brainstorm'];

    if ($value === '') {
        return $fallback;
    }

    $deprecated = [
        'meta-llama/llama-3.1-8b-instruct:free',
        'mistralai/mistral-7b-instruct:free',
        'google/gemma-2-9b-it:free',
    ];

    if (in_array($value, $deprecated, true)) {
        return $fallback;
    }

    return $value;
}

function ai_candidate_models(string $aiType, ?string $preferredModel = null): array {
    $normalizedPreferred = normalize_ai_model_name($preferredModel, $aiType);
    $models = array_merge([$normalizedPreferred], ai_fallback_models($aiType));
    return array_values(array_unique(array_filter($models, static fn($value) => trim((string)$value) !== '')));
}

/**
 * Call OpenRouter with a fallback mechanism
 */
function call_openrouter_with_fallback(PDO $pdo, string $ai_type, array $payload, bool $stream = false): array {
    $primary_config = fetch_ai_config($pdo, $ai_type);
    if (!$primary_config['api_key']) {
        return ['ok' => false, 'message' => 'No active API keys available'];
    }

    $model = normalize_ai_model_name((string)($payload['model'] ?? $primary_config['model_name'] ?? ''), $ai_type);
    $api_key = $primary_config['api_key'];
    $fallbacks = ai_candidate_models($ai_type, $model);

    $attempt = 0;
    $max_attempts = min(count($fallbacks), 3);
    $current_model = $fallbacks[0] ?? $model;

    while ($attempt < $max_attempts) {
        $ch = curl_init('https://openrouter.ai/api/v1/chat/completions');
        
        $current_payload = $payload;
        $current_payload['model'] = $current_model;
        
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, !$stream);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($current_payload));
        curl_setopt($ch, CURLOPT_TIMEOUT, 120); // 2 minute timeout
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        
        // If it's a second attempt, try relaxing SSL (common on Hostinger)
        if ($attempt > 0) {
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
        }
        
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $api_key,
            'HTTP-Referer: https://catuc.cloud',
            'X-Title: CATUC Student Portal',
        ]);

        if ($stream) {
            $response = curl_exec($ch);
            $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_error($ch);
            curl_close($ch);
            return ['ok' => $http_code === 200, 'http_code' => $http_code, 'error' => $error];
        }

        $response = curl_exec($ch);
        $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curl_err = curl_error($ch);
        curl_close($ch);

        if ($http_code === 200) {
            return [
                'ok' => true, 
                'response' => $response, 
                'model' => $current_model,
                'v' => '1.0.1-debug'
            ];
        }

        if ($http_code === 429 || $http_code >= 500 || $http_code === 0) {
            $attempt++;
            if ($attempt < $max_attempts) {
                // Try a fallback model
                foreach ($fallbacks as $fb) {
                    if ($fb !== $current_model) {
                        $current_model = $fb;
                        break;
                    }
                }
                continue;
            }
        }

        $msg = "AI Provider Error ($http_code)";
        if ($http_code === 0) {
            $msg .= ": " . $curl_err;
        }
        return ['ok' => false, 'message' => $msg, 'response' => $response];
    }

    return ['ok' => false, 'message' => 'Maximum retry attempts reached'];
}

/**
 * Uploads a file (image or video) to Cloudinary.
 * Returns the secure URL of the uploaded resource.
 */
function upload_to_cloudinary(string $filePath, string $resourceType = 'auto', ?string $publicId = null): ?string {
    if (!file_exists($filePath)) {
        error_log("upload_to_cloudinary: file does not exist: $filePath");
        return null;
    }

    $timestamp = time();
    $cloudName = CLOUDINARY_CLOUD_NAME;
    $apiKey    = CLOUDINARY_API_KEY;
    $apiSecret = CLOUDINARY_API_SECRET;

    // Generate Signature
    // Parameters must be in alphabetical order for signing
    $params = [
        'timestamp' => $timestamp,
    ];
    if ($publicId) {
        $params['public_id'] = $publicId;
    }
    ksort($params);
    $signStr = "";
    foreach ($params as $k => $v) {
        $signStr .= "$k=$v&";
    }
    $signStr = rtrim($signStr, '&') . $apiSecret;
    $signature = sha1($signStr);

    $url = "https://api.cloudinary.com/v1_1/{$cloudName}/{$resourceType}/upload";

    $ch = curl_init($url);
    $postFields = [
        'file'      => new CURLFile($filePath),
        'timestamp' => $timestamp,
        'api_key'   => $apiKey,
        'signature' => $signature,
    ];
    if ($publicId) {
        $postFields['public_id'] = $publicId;
    }

    curl_setopt($ch, CURLOPT_POSTFIELDS, $postFields);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    curl_setopt($ch, CURLOPT_VERBOSE, true);
    
    $response = curl_exec($ch);
    $info = curl_getinfo($ch);
    curl_close($ch);

    error_log("Cloudinary upload response code: " . $info['http_code']);
    error_log("Cloudinary upload response: " . $response);

    if ($info['http_code'] === 200) {
        $data = json_decode($response, true);
        return $data['secure_url'] ?? $data['url'] ?? null;
    }

    return null;
}

function generate_cloudinary_params(string $resourceType = 'video'): array {
    $timestamp = time();
    $params = [
        'timestamp' => $timestamp,
    ];
    ksort($params);
    $signStr = "";
    foreach($params as $k => $v) { $signStr .= "{$k}={$v}&"; }
    $signStr = rtrim($signStr, "&");
    $signStr .= CLOUDINARY_API_SECRET;
    
    return [
        'cloud_name' => CLOUDINARY_CLOUD_NAME,
        'api_key'    => CLOUDINARY_API_KEY,
        'timestamp'  => $timestamp,
        'signature'  => sha1($signStr),
    ];
}

function normalized_user_role(?string $role): string {
    $value = strtolower(trim((string)$role));
    if ($value === '') {
        return 'student';
    }

    $teacherRoles = [
        'teacher',
        'staff',
        'lecturer',
        'professor',
        'dean',
        'department_head',
        'hod',
    ];

    if (in_array($value, $teacherRoles, true)) {
        return 'teacher';
    }

    return $value;
}

function is_teacher_role_name(?string $role): bool {
    return normalized_user_role($role) === 'teacher';
}

function build_identity_payload(array $subject, ?string $viewerRole = null, ?string $viewerUserId = null): array {
    $subjectUserId = trim((string)($subject['user_id'] ?? $subject['id'] ?? ''));
    $firstName = trim((string)($subject['first_name'] ?? ''));
    $lastName = trim((string)($subject['last_name'] ?? ''));
    $fullName = trim($firstName . ' ' . $lastName);
    $nickname = trim((string)($subject['nickname'] ?? ''));
    $profilePic = trim((string)($subject['profile_photo_url'] ?? $subject['profile_pic'] ?? ''));
    $role = normalized_user_role((string)($subject['role'] ?? 'student'));
    $viewerRoleNormalized = normalized_user_role($viewerRole ?? 'student');

    $displayName = $fullName !== '' ? $fullName : 'Campus User';

    if ($viewerUserId !== null && $viewerUserId !== '' && $viewerUserId === $subjectUserId) {
        $displayName = $nickname !== '' ? $nickname : $displayName;
    } elseif ($viewerRoleNormalized === 'teacher') {
        $displayName = $fullName !== '' ? $fullName : ($nickname !== '' ? $nickname : 'Campus User');
    } elseif (is_teacher_role_name($role)) {
        $displayName = $nickname !== '' ? $nickname : ($fullName !== '' ? $fullName : 'Campus User');
    } else {
        $displayName = $nickname !== '' ? $nickname : ($fullName !== '' ? $fullName : 'Campus User');
    }

    // Product rule: non-admin users should see admin identity as "dev".
    if ($role === 'admin' && $viewerRoleNormalized !== 'admin') {
        $displayName = 'dev';
    }

    return [
        'display_name' => $displayName,
        'full_name' => $fullName !== '' ? $fullName : 'Campus User',
        'nickname' => $nickname,
        'profile_pic' => $profilePic,
        'role' => $role,
        'is_teacher_role' => is_teacher_role_name($role),
    ];
}

function find_primary_admin_identity(PDO $pdo): ?array {
    try {
        $stmt = $pdo->query("
            SELECT user_id, first_name, last_name
            FROM users
            WHERE is_active = 1
              AND LOWER(role) = 'admin'
            ORDER BY user_id ASC
            LIMIT 1
        ");
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        return [
            'user_id' => trim((string)($row['user_id'] ?? '')),
            'first_name' => trim((string)($row['first_name'] ?? '')),
            'last_name' => trim((string)($row['last_name'] ?? '')),
        ];
    } catch (Throwable $e) {
        return null;
    }
}

function ensure_user_admin_welcome_conversation(PDO $pdo, string $userId): void {
    $userId = trim($userId);
    if ($userId === '') {
        return;
    }

    try {
        $admin = find_primary_admin_identity($pdo);
        if (!$admin || trim((string)($admin['user_id'] ?? '')) === '') {
            return;
        }
        $adminId = (string)$admin['user_id'];

        if ($adminId === $userId) {
            return;
        }

        $pdo->beginTransaction();
        try {
            $checkStmt = $pdo->prepare("
                SELECT cc.id
                FROM chat_conversations cc
                JOIN chat_group_members cgm1 ON cc.id = cgm1.conversation_id
                JOIN chat_group_members cgm2 ON cc.id = cgm2.conversation_id
                WHERE cc.type = 'private'
                  AND cgm1.user_id = ?
                  AND cgm2.user_id = ?
                LIMIT 1
            ");
            $checkStmt->execute([$userId, $adminId]);
            $existing = $checkStmt->fetch(PDO::FETCH_ASSOC);

            $conversationId = trim((string)($existing['id'] ?? ''));
            if ($conversationId === '') {
                $conversationId = 'priv_' . uniqid() . '_' . bin2hex(random_bytes(4));

                $pdo->prepare("
                    INSERT INTO chat_conversations (id, type, title, created_at)
                    VALUES (?, 'private', ?, NOW())
                ")->execute([$conversationId, 'dev']);

                $pdo->prepare("
                    INSERT INTO chat_group_members (id, conversation_id, user_id, role, joined_at)
                    VALUES (?, ?, ?, 'member', NOW())
                ")->execute(['gm_' . uniqid() . '_u', $conversationId, $userId]);

                $pdo->prepare("
                    INSERT INTO chat_group_members (id, conversation_id, user_id, role, joined_at)
                    VALUES (?, ?, ?, 'member', NOW())
                ")->execute(['gm_' . uniqid() . '_a', $conversationId, $adminId]);
            }

            $welcomeText = 'Welcome! You can text me for complaints, appreciation, or any support you need.';
            $welcomeExistsStmt = $pdo->prepare("
                SELECT id
                FROM chat_messages
                WHERE conversation_id = ?
                  AND sender_id = ?
                  AND content = ?
                LIMIT 1
            ");
            $welcomeExistsStmt->execute([$conversationId, $adminId, $welcomeText]);
            $welcomeExists = $welcomeExistsStmt->fetch(PDO::FETCH_ASSOC);

            if (!$welcomeExists) {
                $pdo->prepare("
                    INSERT INTO chat_messages (id, conversation_id, sender_id, sender_name, content, sent_at, type, status)
                    VALUES (?, ?, ?, ?, ?, NOW(), 'text', 'sent')
                ")->execute([
                    'msg_' . uniqid(),
                    $conversationId,
                    $adminId,
                    'dev',
                    $welcomeText,
                ]);
            }

            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
        }
    } catch (Throwable $e) {
        // Keep messaging endpoint resilient even if welcome bootstrap fails.
    }
}

// Backward-compatible wrapper for older calls.
function ensure_student_admin_welcome_conversation(PDO $pdo, string $studentUserId): void {
    ensure_user_admin_welcome_conversation($pdo, $studentUserId);
}

/**
 * Validate password strength according to security requirements
 * Returns array with 'valid' boolean and 'message' string
 */
function validate_password_strength(string $password): array {
    if (strlen($password) < 8) {
        return [
            'valid' => false,
            'message' => 'Password must be at least 8 characters long'
        ];
    }
    
    if (!preg_match('/[A-Z]/', $password)) {
        return [
            'valid' => false,
            'message' => 'Password must contain at least one uppercase letter'
        ];
    }
    
    if (!preg_match('/[a-z]/', $password)) {
        return [
            'valid' => false,
            'message' => 'Password must contain at least one lowercase letter'
        ];
    }
    
    if (!preg_match('/[0-9]/', $password)) {
        return [
            'valid' => false,
            'message' => 'Password must contain at least one number'
        ];
    }
    
    if (!preg_match('/[@$!%*?&]/', $password)) {
        return [
            'valid' => false,
            'message' => 'Password must contain at least one special character (@$!%*?&)'
        ];
    }
    
    return [
        'valid' => true,
        'message' => 'Password meets security requirements'
    ];
}

function fetch_user_identity(PDO $pdo, string $subjectUserId, ?string $viewerRole = null, ?string $viewerUserId = null): array {
    try {
        $stmt = $pdo->prepare("
            SELECT
                u.user_id,
                u.first_name,
                u.last_name,
                u.role,
                COALESCE(x.nickname, '') AS nickname,
                COALESCE(x.profile_photo_url, '') AS profile_photo_url,
                COALESCE(x.virtual_id, '') AS virtual_id
            FROM users u
            LEFT JOIN user_extended_info x ON BINARY x.user_id = BINARY u.user_id
            WHERE BINARY u.user_id = ?
            LIMIT 1
        ");
        $stmt->execute([$subjectUserId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return [
                'user_id' => $subjectUserId,
                'display_name' => 'Campus User',
                'full_name' => 'Campus User',
                'nickname' => '',
                'profile_pic' => '',
                'role' => 'student',
                'is_teacher_role' => false,
                'virtual_number' => '',
                'virtual_id' => '',
            ];
        }

        $identity = build_identity_payload($row, $viewerRole, $viewerUserId);
        $identity['user_id'] = $row['user_id'];
        $identity['virtual_number'] = (string)($row['virtual_id'] ?? '');
        $identity['virtual_id'] = (string)($row['virtual_id'] ?? '');
        $identity['first_name'] = trim((string)($row['first_name'] ?? ''));
        $identity['last_name'] = trim((string)($row['last_name'] ?? ''));
        return $identity;
    } catch (Throwable $e) {
        return [
            'user_id' => $subjectUserId,
            'display_name' => 'Campus User',
            'full_name' => 'Campus User',
            'nickname' => '',
            'profile_pic' => '',
            'role' => 'student',
            'is_teacher_role' => false,
            'virtual_number' => '',
            'virtual_id' => '',
            'first_name' => '',
            'last_name' => '',
        ];
    }
}
