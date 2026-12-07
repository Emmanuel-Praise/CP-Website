<?php
// Security utilities: malicious input detection + ban helpers (PDO version)

/**
 * Check if input contains malicious code patterns (SQL injection, XSS, script injection, etc.)
 * Returns false if clean, or a string describing the threat if malicious.
 */
function detect_malicious_input($value) {
    if (!is_string($value) || strlen($value) < 3) return false;
    $v = strtolower(trim($value));

    $patterns = [
        // SQL injection
        '/(\b(union\s+(all\s+)?select|select\s+.*\s+from|insert\s+into|update\s+\w+\s+set|delete\s+from|drop\s+(table|database)|alter\s+table|create\s+table|truncate\s+table)\b)/i' => 'SQL injection attempt',
        '/(;\s*(drop|delete|update|insert|alter|create|truncate)\b)/i' => 'SQL injection (chained statement)',
        '/(\b(or|and)\b\s+[\d\'\"]+\s*=\s*[\d\'\"]+)/i' => 'SQL injection (boolean logic)',
        '/(\'|\"|;)\s*--/i' => 'SQL comment injection',
        '/(\bexec\s*\(|execute\s+)/i' => 'SQL exec injection',

        // XSS / Script injection
        '/<\s*script\b[^>]*>/i' => 'Script tag injection',
        '/(javascript|vbscript)\s*:/i' => 'JavaScript/VBScript URI injection',
        '/on(load|error|click|mouseover|focus|blur|submit|change|input)\s*=/i' => 'Event handler injection',
        '/<\s*(iframe|object|embed|applet|form|meta|link|base|svg)\b/i' => 'Dangerous HTML tag injection',
        '/document\s*\.\s*(cookie|write|location)/i' => 'DOM manipulation attempt',
        '/(eval|alert|confirm|prompt)\s*\(/i' => 'JavaScript function injection',

        // Path traversal / command injection
        '/(\.\.\/(\.\.)?|\.\.\\\\)/i' => 'Path traversal attempt',
        '/(;\s*|\||\$\(|`)\s*(cat|ls|rm|wget|curl|bash|sh|python|perl|php|nc|ncat)\b/i' => 'Command injection attempt',

        // PHP code injection
        '/<\?php/i' => 'PHP code injection',
        '/(system|passthru|shell_exec|popen|proc_open)\s*\(/i' => 'PHP shell function injection',
    ];

    foreach ($patterns as $regex => $threat) {
        if (preg_match($regex, $value)) {
            return $threat;
        }
    }
    return false;
}

/**
 * Ban a user using PDO. Returns true on success.
 */
function ban_user_pdo(PDO $pdo, string $user_id, string $reason, string $banned_by = 'system'): bool {
    try {
        // Ensure table exists
        $pdo->exec("CREATE TABLE IF NOT EXISTS banned_users (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id VARCHAR(36) NOT NULL,
            reason TEXT,
            banned_by VARCHAR(100) DEFAULT 'system',
            banned_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            is_active TINYINT(1) DEFAULT 1,
            unbanned_at TIMESTAMP NULL DEFAULT NULL,
            unbanned_by VARCHAR(100) DEFAULT NULL,
            INDEX idx_user_active (user_id, is_active)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $stmt = $pdo->prepare("INSERT INTO banned_users (user_id, reason, banned_by) VALUES (:uid, :reason, :by)");
        return $stmt->execute(['uid' => $user_id, 'reason' => $reason, 'by' => $banned_by]);
    } catch (Throwable $e) {
        error_log("ban_user_pdo error: " . $e->getMessage());
        return false;
    }
}

/**
 * Check if user is currently banned using PDO. Returns ban record or null.
 */
function get_active_ban_pdo(PDO $pdo, string $user_id): ?array {
    try {
        // Check if table exists first
        $tableCheck = $pdo->prepare(
            "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'banned_users'"
        );
        $tableCheck->execute();
        if ((int)$tableCheck->fetchColumn() === 0) {
            return null;
        }

        $stmt = $pdo->prepare(
            "SELECT id, reason, banned_by, banned_at FROM banned_users WHERE user_id = :uid AND is_active = 1 ORDER BY banned_at DESC LIMIT 1"
        );
        $stmt->execute(['uid' => $user_id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    } catch (Throwable $e) {
        error_log("get_active_ban_pdo error: " . $e->getMessage());
        return null;
    }
}

// Keep old function names as aliases for backward compatibility
function ban_user($conn_or_pdo, string $user_id, string $reason, string $banned_by = 'system'): bool {
    if ($conn_or_pdo instanceof PDO) {
        return ban_user_pdo($conn_or_pdo, $user_id, $reason, $banned_by);
    }
    // Legacy mysqli fallback
    try {
        $stmt = $conn_or_pdo->prepare("INSERT INTO banned_users (user_id, reason, banned_by) VALUES (?, ?, ?)");
        $stmt->bind_param("sss", $user_id, $reason, $banned_by);
        return $stmt->execute();
    } catch (Throwable $e) {
        return false;
    }
}

function get_active_ban($conn_or_pdo, string $user_id): ?array {
    if ($conn_or_pdo instanceof PDO) {
        return get_active_ban_pdo($conn_or_pdo, $user_id);
    }
    // Legacy mysqli fallback
    try {
        $stmt = $conn_or_pdo->prepare("SELECT id, reason, banned_by, banned_at FROM banned_users WHERE user_id = ? AND is_active = 1 ORDER BY banned_at DESC LIMIT 1");
        $stmt->bind_param("s", $user_id);
        $stmt->execute();
        $result = $stmt->get_result();
        return $result->num_rows > 0 ? $result->fetch_assoc() : null;
    } catch (Throwable $e) {
        return null;
    }
}
