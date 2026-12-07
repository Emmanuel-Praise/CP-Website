<?php
/**
 * SECURITY MIDDLEWARE - Include at top of every endpoint (after config.php).
 * Scans ALL incoming inputs (GET + POST body) for malicious content.
 * If threat detected AND user_id is known → auto-ban + return banned response.
 * Uses the global $pdo from config.php.
 */

require_once __DIR__ . '/security_utils.php';

/**
 * Scan all inputs and reject malicious requests.
 */
function _security_enforce(): bool {
    global $pdo;

    $inputs_to_scan = [];

    // GET params
    foreach ($_GET as $key => $value) {
        if (is_string($value)) $inputs_to_scan[$key] = $value;
    }

    // POST JSON body - cache so endpoints can still use request_json_body()
    global $_SECURITY_RAW_BODY, $_SECURITY_PARSED_BODY;
    if (!isset($_SECURITY_RAW_BODY)) {
        $_SECURITY_RAW_BODY = file_get_contents('php://input');
        $_SECURITY_PARSED_BODY = json_decode($_SECURITY_RAW_BODY, true);
    }

    if ($_SECURITY_RAW_BODY && is_array($_SECURITY_PARSED_BODY)) {
        _collect_all_strings($_SECURITY_PARSED_BODY, $inputs_to_scan, 'body');
    }

    // Try to find user_id from request
    $user_id = $_GET['user_id'] ?? $_GET['admin_id'] ?? $_GET['staff_id'] ?? $_GET['student_id'] ?? $_GET['teacher_id'] ?? null;
    if (!$user_id && is_array($_SECURITY_PARSED_BODY ?? null)) {
        $user_id = $_SECURITY_PARSED_BODY['user_id'] ?? $_SECURITY_PARSED_BODY['admin_id'] ??
                   $_SECURITY_PARSED_BODY['staff_id'] ?? $_SECURITY_PARSED_BODY['student_id'] ??
                   $_SECURITY_PARSED_BODY['teacher_id'] ?? null;
    }

    // Scan each input for threats
    foreach ($inputs_to_scan as $field => $input) {
        if (!is_string($input) || strlen($input) < 3) continue;

        $threat = detect_malicious_input($input);
        if ($threat !== false) {
            error_log("SECURITY MIDDLEWARE: Threat='$threat' user=$user_id field=$field input=" . substr($input, 0, 120));

            // Identity values came from the request and can be forged.
            // Reject and log the input; never suspend an account based on it.
            header('Content-Type: application/json');
            http_response_code(403);
            echo json_encode([
                'ok' => false,
                'banned' => false,
                'message' => 'The request was rejected by the security filter.',
            ]);
            exit;
        }
    }

    // Also check if user is already banned (every request)
    if ($user_id && !empty($user_id) && isset($pdo)) {
        try {
            $ban = get_active_ban($pdo, $user_id);
            if ($ban) {
                header('Content-Type: application/json');
                http_response_code(403);
                echo json_encode([
                    'ok' => false,
                    'banned' => true,
                    'ban_reason' => $ban['reason'] ?? 'Account suspended',
                    'message' => 'Your account has been suspended.',
                ]);
                exit;
            }
        } catch (Throwable $e) {
            error_log("Security middleware ban-check error: " . $e->getMessage());
        }
    }

    return false;
}

/**
 * Recursively collect all string values with field names.
 */
function _collect_all_strings($data, array &$result, string $prefix = ''): void {
    if (is_string($data)) {
        $result[$prefix] = $data;
    } elseif (is_array($data)) {
        foreach ($data as $key => $value) {
            $fieldName = $prefix ? "{$prefix}.{$key}" : (string)$key;
            if (is_string($value)) {
                $result[$fieldName] = $value;
            } elseif (is_array($value)) {
                _collect_all_strings($value, $result, $fieldName);
            }
        }
    }
}

// Auto-enforce on include
_security_enforce();
