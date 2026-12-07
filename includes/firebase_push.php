<?php
/** FCM HTTP v1 sender for app notifications from the existing website cron. */
declare(strict_types=1);

final class FirebasePush
{
    private const OAUTH_URL = 'https://oauth2.googleapis.com/token';
    private const FCM_SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';
    private static ?string $accessToken = null;
    private static int $accessTokenExpiresAt = 0;

    private static function b64url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private static function serviceAccount(): array
    {
        $localConfig = __DIR__ . '/fcm_config.php';
        if (is_file($localConfig)) require_once $localConfig;
        $path = trim((string)(getenv('FCM_SERVICE_ACCOUNT_PATH') ?: ($_SERVER['FCM_SERVICE_ACCOUNT_PATH'] ?? '')));
        if (defined('FCM_SERVICE_ACCOUNT_PATH') && trim((string)FCM_SERVICE_ACCOUNT_PATH) !== '') {
            $path = trim((string)FCM_SERVICE_ACCOUNT_PATH);
        }
        if ($path === '' || !is_file($path) || !is_readable($path)) {
            throw new RuntimeException('FCM_SERVICE_ACCOUNT_PATH is missing or unreadable.');
        }
        $account = json_decode((string)file_get_contents($path), true);
        if (!is_array($account)
            || empty($account['project_id'])
            || empty($account['client_email'])
            || empty($account['private_key'])) {
            throw new RuntimeException('Firebase service-account JSON is invalid.');
        }
        return $account;
    }

    private static function accessToken(array $account): string
    {
        if (self::$accessToken !== null && self::$accessTokenExpiresAt > time() + 60) {
            return self::$accessToken;
        }
        if (!function_exists('openssl_sign') || !function_exists('curl_init')) {
            throw new RuntimeException('PHP OpenSSL and cURL extensions are required for FCM.');
        }
        $now = time();
        $header = self::b64url(json_encode(['alg' => 'RS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
        $claims = self::b64url(json_encode([
            'iss' => $account['client_email'],
            'scope' => self::FCM_SCOPE,
            'aud' => self::OAUTH_URL,
            'iat' => $now,
            'exp' => $now + 3600,
        ], JSON_THROW_ON_ERROR));
        $unsigned = $header . '.' . $claims;
        $privateKey = openssl_pkey_get_private((string)$account['private_key']);
        if ($privateKey === false || !openssl_sign($unsigned, $signature, $privateKey, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Could not sign the Firebase server assertion.');
        }

        $ch = curl_init(self::OAUTH_URL);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query([
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $unsigned . '.' . self::b64url($signature),
            ]),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
        ]);
        $raw = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        $result = is_string($raw) ? json_decode($raw, true) : null;
        if ($status < 200 || $status >= 300 || !is_array($result) || empty($result['access_token'])) {
            throw new RuntimeException('Firebase OAuth token request failed (HTTP ' . $status . ')' . ($error ? ': ' . $error : '.'));
        }
        self::$accessToken = (string)$result['access_token'];
        self::$accessTokenExpiresAt = $now + (int)($result['expires_in'] ?? 3600);
        return self::$accessToken;
    }

    public static function sendToToken(string $token, string $title, string $body, string $url, string $kind, string $ref): array
    {
        try {
            $account = self::serviceAccount();
            $accessToken = self::accessToken($account);
            $endpoint = 'https://fcm.googleapis.com/v1/projects/' . rawurlencode((string)$account['project_id']) . '/messages:send';
            $payload = [
                'message' => [
                    'token' => $token,
                    'notification' => ['title' => $title, 'body' => $body],
                    'data' => ['url' => $url, 'kind' => $kind, 'ref' => $ref],
                    'android' => ['priority' => 'HIGH', 'notification' => ['sound' => 'default']],
                    'apns' => ['payload' => ['aps' => ['sound' => 'default']]],
                ],
            ];
            $ch = curl_init($endpoint);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => json_encode($payload, JSON_THROW_ON_ERROR),
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => 20,
                CURLOPT_HTTPHEADER => [
                    'Authorization: Bearer ' . $accessToken,
                    'Content-Type: application/json; charset=utf-8',
                ],
            ]);
            $raw = curl_exec($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_error($ch);
            curl_close($ch);
            $response = is_string($raw) ? json_decode($raw, true) : null;
            $errorCode = '';
            if (is_array($response)) {
                foreach (($response['error']['details'] ?? []) as $detail) {
                    if (is_array($detail) && isset($detail['errorCode'])) {
                        $errorCode = (string)$detail['errorCode'];
                        break;
                    }
                }
            }
            return [
                'ok' => $status >= 200 && $status < 300,
                'code' => $status,
                'gone' => $errorCode === 'UNREGISTERED' || $status === 404,
                'error' => $status >= 200 && $status < 300 ? '' : ($error !== '' ? $error : 'FCM HTTP ' . $status),
            ];
        } catch (Throwable $e) {
            return ['ok' => false, 'code' => 0, 'gone' => false, 'error' => $e->getMessage()];
        }
    }
}
