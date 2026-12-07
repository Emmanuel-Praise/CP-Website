<?php
/**
 * Minimal pure-PHP Web Push sender (RFC 8291 aes128gcm + RFC 8292 VAPID).
 * No Composer dependencies — uses ext-openssl, ext-curl, ext-bcmath, ext-hash.
 */
declare(strict_types=1);

require_once __DIR__ . '/push_config.php';
require_once __DIR__ . '/firebase_push.php';

final class WebPush
{
    // NIST P-256 domain parameters (decimal strings for bcmath)
    private const P_HEX = 'FFFFFFFF00000001000000000000000000000000FFFFFFFFFFFFFFFFFFFFFFFF';
    private const N_HEX = 'FFFFFFFF00000000FFFFFFFFFFFFFFFFBCE6FAADA7179E84F3B9CAC2FC632551';
    private const GX_HEX = '6B17D1F2E12C4247F8BCE6E563A440F277037D812DEB33A0F4A13945D898C296';
    private const GY_HEX = '4FE342E2FE1A7F9B8EE7EB4A7C0F9E162BCE33576B315ECECBB6406837BF51F5';

    /* ---------------- base64url ---------------- */
    public static function b64urlEncode(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    public static function b64urlDecode(string $s)
    {
        $s = strtr($s, '-_', '+/');
        $pad = strlen($s) % 4;
        if ($pad) $s .= str_repeat('=', 4 - $pad);
        $bin = base64_decode($s, true);
        return $bin === false ? false : $bin;
    }

    private static function hexToDec(string $hex): string
    {
        $hex = ltrim(strtolower(ltrim($hex, '0')), '0');
        if ($hex === '' || $hex === '0') return '0';
        $dec = '0';
        $len = strlen($hex);
        for ($i = 0; $i < $len; $i++) {
            $dec = bcadd(bcmul($dec, '16'), (string)hexdec($hex[$i]));
        }
        return $dec;
    }

    private static function decToBin(string $dec, int $len): string
    {
        $hex = '';
        $d = $dec;
        if (bccomp($d, '0') === 0) {
            $hex = '0';
        } else {
            while (bccomp($d, '0') > 0) {
                $r = bcmod($d, '16');
                $hex = dechex((int)$r) . $hex;
                $d = bcdiv($d, '16', 0);
            }
        }
        $hex = str_pad($hex, $len * 2, '0', STR_PAD_LEFT);
        return hex2bin($hex);
    }

    private static function binToDec(string $bin): string
    {
        return self::hexToDec(bin2hex($bin));
    }

    /* ---------------- P-256 field arithmetic (bcmath, values reduced mod p) ---------------- */
    private static ?string $Pdec = null;
    private static ?string $Ndec = null;
    private static function P(): string { if (self::$Pdec === null) self::$Pdec = self::hexToDec(self::P_HEX); return self::$Pdec; }
    private static function N(): string { if (self::$Ndec === null) self::$Ndec = self::hexToDec(self::N_HEX); return self::$Ndec; }

    private static function fadd(string $a, string $b): string { return bcmod(bcadd($a, $b), self::P()); }
    private static function fsub(string $a, string $b): string { $r = bcmod(bcsub($a, $b), self::P()); return bccomp($r, '0') < 0 ? bcadd($r, self::P()) : $r; }
    private static function fmul(string $a, string $b): string { return bcmod(bcmul($a, $b), self::P()); }
    private static function finv(string $a): string { return bcpowmod($a, bcsub(self::P(), '2'), self::P()); }

    /** Jacobian doubling (generic-a form; P-256 uses a = -3) */
    private static function jacobianDouble(?array $pt): ?array
    {
        if ($pt === null) return null;
        [$X, $Y, $Z] = $pt;
        if (bccomp($Y, '0') === 0) return null;
        $Ysq = self::fmul($Y, $Y);              // Y^2
        $S = self::fmul('4', self::fmul($X, $Ysq)); // S = 4*X*Y^2
        $ZZ = self::fmul($Z, $Z);
        // M = 3*X^2 + a*Z^4 with a = -3
        $M = self::fmul('3', self::fsub(self::fmul($X, $X), self::fmul($ZZ, $ZZ)));
        $X3 = self::fsub(self::fmul($M, $M), self::fadd($S, $S)); // M^2 - 2S
        $Y3 = self::fsub(
            self::fmul($M, self::fsub($S, $X3)),
            self::fmul('8', self::fmul($Ysq, $Ysq))
        );
        $Z3 = self::fmul(self::fadd($Y, $Y), $Z); // 2*Y*Z
        return [$X3, $Y3, $Z3];
    }

    private static function jacobianAdd(?array $P, ?array $Q): ?array
    {
        if ($P === null) return $Q;
        if ($Q === null) return $P;
        [$X1, $Y1, $Z1] = $P;
        [$X2, $Y2, $Z2] = $Q;
        $Z1Z1 = self::fmul($Z1, $Z1);
        $Z2Z2 = self::fmul($Z2, $Z2);
        $U1 = self::fmul($X1, $Z2Z2);
        $U2 = self::fmul($X2, $Z1Z1);
        $S1 = self::fmul($Y1, self::fmul($Z2, $Z2Z2));
        $S2 = self::fmul($Y2, self::fmul($Z1, $Z1Z1));
        if (bccomp($U1, $U2) === 0) {
            if (bccomp($S1, $S2) !== 0) return null;
            return self::jacobianDouble($P);
        }
        $H = self::fsub($U2, $U1);
        $I = self::fmul(self::fadd($H, $H), self::fadd($H, $H));
        $J = self::fmul($H, $I);
        $r = self::fsub($S2, $S1);
        $r = self::fadd($r, $r);
        $V = self::fmul($U1, $I);
        $X3 = self::fsub(self::fsub(self::fmul($r, $r), $J), self::fadd($V, $V));
        $Y3 = self::fsub(self::fmul($r, self::fsub($V, $X3)), self::fmul(self::fadd($S1, $S1), $J));
        $Z1H = self::fadd($Z1, $Z2);
        $Z3 = self::fmul(self::fsub(self::fsub(self::fmul($Z1H, $Z1H), $Z1Z1), $Z2Z2), $H);
        return [$X3, $Y3, $Z3];
    }

    private static function jacobianToAffine(?array $pt): ?array
    {
        if ($pt === null) return null;
        [$X, $Y, $Z] = $pt;
        $Zinv = self::finv($Z);
        $Zinv2 = self::fmul($Zinv, $Zinv);
        $x = self::fmul($X, $Zinv2);
        $y = self::fmul($Y, self::fmul($Zinv2, $Zinv));
        return [$x, $y];
    }

    private static function affineFromUncompressed(string $pub65): ?array
    {
        if (strlen($pub65) !== 65 || $pub65[0] !== "\x04") return null;
        $x = self::binToDec(substr($pub65, 1, 32));
        $y = self::binToDec(substr($pub65, 33, 32));
        // on-curve check: y^2 == x^3 - 3x + b (mod p)
        $P = self::P();
        $lhs = bcmod(bcmul($y, $y), $P);
        $x2 = bcmod(bcmul($x, $x), $P);
        $x3 = bcmod(bcmul($x2, $x), $P);
        $b = self::hexToDec('5AC635D8AA3A93E7B3EBBD55769886BC651D06B0CC53B0F63BCE3C3E27D2604B');
        $rhs = bcmod(bcadd(bcsub($x3, bcmul('3', $x)), $b), $P);
        if (bccomp($rhs, '0') < 0) $rhs = bcadd($rhs, $P);
        if (bccomp($lhs, $rhs) !== 0) return null;
        return [$x, $y, '1'];
    }

    /** scalar (32-byte bin) * Jacobian point -> affine [x, y] or null */
    public static function scalarMul(string $scalarBin, ?array $pointJ): ?array
    {
        $k = self::binToDec($scalarBin);
        $N = self::N();
        $k = bcmod($k, $N);
        if (bccomp($k, '0') === 0 || $pointJ === null) return null;
        $bits = '';
        $t = $k;
        while (bccomp($t, '0') > 0) { $bits = bcmod($t, '2') . $bits; $t = bcdiv($t, '2', 0); }
        $R = null;
        $len = strlen($bits);
        for ($i = 0; $i < $len; $i++) {
            $R = self::jacobianDouble($R);
            if ($bits[$i] === '1') $R = self::jacobianAdd($R, $pointJ);
        }
        return self::jacobianToAffine($R);
    }

    public static function generatorJ(): array
    {
        return [self::hexToDec(self::GX_HEX), self::hexToDec(self::GY_HEX), '1'];
    }

    /** Serialize affine [x_dec, y_dec] to 65-byte uncompressed point */
    public static function affineToUncompressed(array $aff): string
    {
        return "\x04" . self::decToBin($aff[0], 32) . self::decToBin($aff[1], 32);
    }

    /** ECDH: raw 32B priv * uncompressed 65B pub -> 32B shared X */
    public static function ecdh(string $privBin, string $pub65)
    {
        $Q = self::affineFromUncompressed($pub65);
        if ($Q === null) return false;
        $R = self::scalarMul($privBin, $Q);
        if ($R === null) return false;
        return self::decToBin($R[0], 32);
    }

    /* ---------------- VAPID JWT (ES256) ---------------- */
    private static function derEncodeLength(int $len): string
    {
        if ($len < 128) return chr($len);
        $h = ltrim(dechex($len), '0');
        if (strlen($h) % 2) $h = '0' . $h;
        $b = hex2bin($h);
        return chr(0x80 | strlen($b)) . $b;
    }

    /** Build SEC1 EC private key PEM from raw priv + raw uncompressed pub */
    public static function ecPrivatePem(string $privBin, string $pub65): string
    {
        $der = "\x02\x01\x01"
            . "\x04\x20" . $privBin
            . "\xA0\x0A\x06\x08\x2A\x86\x48\xCE\x3D\x03\x01\x07"
            . "\xA1\x44\x03\x42\x00" . $pub65;
        $der = "\x30" . self::derEncodeLength(strlen($der)) . $der;
        return "-----BEGIN EC PRIVATE KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END EC PRIVATE KEY-----\n";
    }

    public static function ecPublicPem(string $pub65): string
    {
        $der = "\x30\x59\x30\x13\x06\x07\x2A\x86\x48\xCE\x3D\x02\x01\x06\x08\x2A\x86\x48\xCE\x3D\x03\x01\x07\x03\x42\x00" . $pub65;
        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    private static function derToRawSig(string $derSig)
    {
        if (strlen($derSig) < 8 || $derSig[0] !== "\x30") return false;
        $p = 2;
        if ((ord($derSig[1]) & 0x80) !== 0) { $n = ord($derSig[1]) & 0x7F; $p = 2 + $n; }
        if ($derSig[$p] !== "\x02") return false;
        $p++;
        $rl = ord($derSig[$p++]);
        if (($rl & 0x80) !== 0) { $n = $rl & 0x7F; $rl = 0; for ($i = 0; $i < $n; $i++) $rl = ($rl << 8) + ord($derSig[$p++]); }
        $R = substr($derSig, $p, $rl); $p += $rl;
        if ($derSig[$p] !== "\x02") return false;
        $p++;
        $sl = ord($derSig[$p++]);
        if (($sl & 0x80) !== 0) { $n = $sl & 0x7F; $sl = 0; for ($i = 0; $i < $n; $i++) $sl = ($sl << 8) + ord($derSig[$p++]); }
        $S = substr($derSig, $p, $sl);
        $R = str_pad(ltrim($R, "\x00"), 32, "\x00", STR_PAD_LEFT);
        $S = str_pad(ltrim($S, "\x00"), 32, "\x00", STR_PAD_LEFT);
        if (strlen($R) !== 32 || strlen($S) !== 32) return false;
        return $R . $S;
    }

    public static function vapidJwt(string $audience)
    {
        $priv = self::b64urlDecode(PUSH_VAPID_PRIVATE_KEY);
        $pub = self::b64urlDecode(PUSH_VAPID_PUBLIC_KEY);
        if ($priv === false || strlen((string)$priv) !== 32) return false;
        if ($pub === false || strlen((string)$pub) !== 65) return false;
        $header = self::b64urlEncode(json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
        $payload = self::b64urlEncode(json_encode([
            'aud' => $audience,
            'exp' => time() + 43200,
            'sub' => PUSH_VAPID_SUBJECT,
        ]));
        $data = $header . '.' . $payload;
        $pem = self::ecPrivatePem($priv, $pub);
        $key = openssl_pkey_get_private($pem);
        if ($key === false) return false;
        $ok = openssl_sign($data, $derSig, $key, OPENSSL_ALGO_SHA256);
        if (!$ok) return false;
        $raw = self::derToRawSig($derSig);
        if ($raw === false) return false;
        return $data . '.' . self::b64urlEncode($raw);
    }

    /* ---------------- RFC 8291 aes128gcm ---------------- */
    private static function hkdf(string $salt, string $ikm, string $info, int $len): string
    {
        $prk = hash_hmac('sha256', $ikm, $salt, true);
        $okm = '';
        $T = '';
        $counter = 1;
        while (strlen($okm) < $len) {
            $T = hash_hmac('sha256', $T . $info . chr($counter), $prk, true);
            $okm .= $T;
            $counter++;
        }
        return substr($okm, 0, $len);
    }

    public static function encryptAes128Gcm(string $uaPub65, string $authSecret16, string $payload)
    {
        if (strlen($uaPub65) !== 65 || strlen($authSecret16) !== 16) return false;
        // fresh ephemeral pair
        $N = self::N();
        do {
            $ephPriv = random_bytes(32);
        } while (bccomp(self::binToDec($ephPriv), $N) >= 0 || self::binToDec($ephPriv) == 0);
        $ephPubAffine = self::scalarMul($ephPriv, self::generatorJ());
        if ($ephPubAffine === null) return false;
        $ephPub = "\x04" . self::decToBin($ephPubAffine[0], 32) . self::decToBin($ephPubAffine[1], 32);
        $shared = self::ecdh($ephPriv, $uaPub65);
        if ($shared === false) return false;
        $salt = random_bytes(16);
        $keyInfo = "WebPush: info\x00" . $uaPub65 . $ephPub;
        $ikm = self::hkdf($authSecret16, $shared, $keyInfo, 32);
        $cek = self::hkdf($salt, $ikm, "Content-Encoding: aes128gcm\x00", 16);
        $nonce = self::hkdf($salt, $ikm, "Content-Encoding: nonce\x00", 12);
        // RFC 8291 uses the RFC 8188 aes128gcm record format. The final
        // record has a 0x02 delimiter followed by zero padding (none here).
        $body = $payload . "\x02";
        $tag = '';
        $ct = openssl_encrypt($body, 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
        if ($ct === false || strlen($tag) !== 16) return false;
        // aes128gcm carries salt, record size, and key id in the body header.
        // The key id is the ephemeral application-server public key.
        $recordSize = 4096;
        $header = $salt . pack('N', $recordSize) . chr(strlen($ephPub)) . $ephPub;
        return ['ciphertext' => $header . $ct . $tag, 'salt' => $salt, 'eph_pub' => $ephPub];
    }

    /* ---------------- send one push ---------------- */
    /**
     * @param array $sub ['endpoint'=>..., 'p256dh'=>b64url, 'auth'=>b64url]
     * @return array ['ok'=>bool,'code'=>int,'error'=>?string,'gone'=>bool]
     */
    public static function send(array $sub, string $payload, int $ttl = 3600, string $urgency = 'normal'): array
    {
        $endpoint = $sub['endpoint'] ?? '';
        $uaPub = self::b64urlDecode((string)($sub['p256dh'] ?? ''));
        $auth = self::b64urlDecode((string)($sub['auth'] ?? ''));
        if (!is_string($endpoint) || !preg_match('#^https://#i', $endpoint)) {
            return ['ok' => false, 'code' => 0, 'error' => 'bad endpoint', 'gone' => true];
        }
        $parts = parse_url($endpoint);
        $audience = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '');
        if (!empty($parts['port'])) $audience .= ':' . $parts['port'];
        $jwt = self::vapidJwt($audience);
        if ($jwt === false) return ['ok' => false, 'code' => 0, 'error' => 'vapid sign failed', 'gone' => false];
        $enc = ($uaPub !== false && $auth !== false) ? self::encryptAes128Gcm($uaPub, $auth, $payload) : false;
        if ($enc === false) return ['ok' => false, 'code' => 0, 'error' => 'encrypt failed', 'gone' => false];

        $headers = [
            'Content-Type: application/octet-stream',
            'Content-Encoding: aes128gcm',
            'Authorization: vapid t=' . $jwt . ', k=' . PUSH_VAPID_PUBLIC_KEY,
            'TTL: ' . $ttl,
            'Urgency: ' . $urgency,
        ];
        $ch = curl_init($endpoint);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $enc['ciphertext'],
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        $ms = round((curl_getinfo($ch, CURLINFO_TOTAL_TIME) ?: 0) * 1000);
        curl_close($ch);
        $host = parse_url($endpoint, PHP_URL_HOST);
        self::dbgLog("send host=$host code=$code ms=$ms err=" . substr($err ?: '-', 0, 160));
        if ($resp === false) return ['ok' => false, 'code' => $code, 'error' => $err, 'gone' => false];
        if ($code >= 200 && $code < 300) return ['ok' => true, 'code' => $code, 'error' => null, 'gone' => false];
        return ['ok' => false, 'code' => $code, 'error' => 'push service ' . $code, 'gone' => in_array($code, [404, 410], true)];
    }

    /* ---------------- storage helpers ---------------- */
    public static function dbgLog(string $line): void
    {
        try {
            if (!defined('PUSH_DEBUG_LOG') || PUSH_DEBUG_LOG === '') return;
            $file = PUSH_DEBUG_LOG;
            if (is_file($file) && filesize($file) > 512000) {
                @rename($file, $file . '.1');
            }
            @file_put_contents($file, date('Y-m-d H:i:s') . ' ' . $line . "\n", FILE_APPEND);
        } catch (Throwable $e) { /* never break sending */
        }
    }
    public static function ensureTables(PDO $pdo): void
    {
        $pdo->exec("CREATE TABLE IF NOT EXISTS `push_subscriptions` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `user_id` VARCHAR(36) NOT NULL,
            `endpoint_hash` CHAR(64) NOT NULL,
            `endpoint` TEXT NOT NULL,
            `p256dh` VARCHAR(255) NOT NULL,
            `auth` VARCHAR(255) NOT NULL,
            `user_agent` VARCHAR(255) NULL,
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uniq_endpoint` (`endpoint_hash`),
            KEY `idx_user` (`user_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
        $pdo->exec("CREATE TABLE IF NOT EXISTS `app_push_tokens` (
            `token_hash` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            `user_id` VARCHAR(36) NOT NULL,
            `fcm_token` TEXT NOT NULL,
            `platform` VARCHAR(16) NOT NULL DEFAULT 'android',
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`token_hash`),
            KEY `idx_app_push_user` (`user_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
        $pdo->exec("CREATE TABLE IF NOT EXISTS `notifications_log` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `kind` VARCHAR(20) NOT NULL,
            `ref_key` VARCHAR(191) NOT NULL,
            `user_id` VARCHAR(36) NOT NULL,
            `title` VARCHAR(191) NULL,
            `status` VARCHAR(10) NOT NULL DEFAULT 'sent',
            `response_code` INT NULL,
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uniq_delivery` (`kind`, `ref_key`, `user_id`),
            KEY `idx_kind_ref` (`kind`, `ref_key`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
        $pdo->exec("CREATE TABLE IF NOT EXISTS `push_scan_state` (
            `state_key` VARCHAR(64) NOT NULL,
            `last_scanned_at` DATETIME NOT NULL,
            `last_id` VARCHAR(64) NOT NULL DEFAULT '',
            `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`state_key`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
        $pdo->exec("CREATE TABLE IF NOT EXISTS `attendance_push_queue` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `attendance_id` VARCHAR(36) NOT NULL,
            `user_id` VARCHAR(36) NOT NULL,
            `attendance_status` VARCHAR(10) NOT NULL,
            `class_date` DATE NOT NULL,
            `course_code` VARCHAR(32) NOT NULL,
            `course_name` VARCHAR(191) NULL,
            `delivery_status` VARCHAR(10) NOT NULL DEFAULT 'pending',
            `claimed_at` DATETIME NULL,
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            KEY `idx_attendance_push_pending` (`delivery_status`, `created_at`),
            KEY `idx_attendance_push_user` (`user_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    }

    /**
     * Claim a (kind, ref, user) delivery slot. Returns true if this process
     * should send (first claim wins — prevents duplicates across cron runs).
     */
    public static function claimDelivery(PDO $pdo, string $kind, string $ref, string $userId, string $title = ''): bool
    {
        try {
            $stmt = $pdo->prepare("INSERT INTO notifications_log (kind, ref_key, user_id, title, status) VALUES (?, ?, ?, ?, 'claimed')");
            $stmt->execute([$kind, $ref, $userId, mb_substr($title, 0, 190)]);
            return true;
        } catch (PDOException $e) {
            // Permit a later cron run to retry failed sends or reclaim a run
            // that died after claiming, while keeping sent events idempotent.
            try {
                $retry = $pdo->prepare("UPDATE notifications_log SET status = 'claimed', response_code = NULL,
                    title = ?, created_at = NOW()
                    WHERE kind = ? AND ref_key = ? AND user_id = ?
                      AND (status = 'failed' OR (status = 'claimed' AND created_at < NOW() - INTERVAL 30 MINUTE))");
                $retry->execute([mb_substr($title, 0, 190), $kind, $ref, $userId]);
                return $retry->rowCount() === 1;
            } catch (PDOException $retryError) {
                return false;
            }
        }
    }

    public static function markDelivery(PDO $pdo, string $kind, string $ref, string $userId, bool $ok, int $code): void
    {
        try {
            $pdo->prepare("UPDATE notifications_log SET status = ?, response_code = ? WHERE kind = ? AND ref_key = ? AND user_id = ?")
                ->execute([$ok ? 'sent' : 'failed', $code, $kind, $ref, $userId]);
        } catch (PDOException $e) { /* ignore */
        }
    }

    /**
     * Send payload to all subscriptions of given users (dedupe via claimDelivery).
     * @return array [sent, failed, pruned]
     */
    public static function pushToUsers(PDO $pdo, array $userIds, string $title, string $body, string $url, string $kind, string $ref, int $ttl = 3600, string $urgency = 'normal'): array
    {
        $userIds = array_values(array_unique(array_filter($userIds)));
        if (empty($userIds)) return [0, 0, 0];
        $sent = 0; $failed = 0; $pruned = 0;
        $stmt = $pdo->prepare("SELECT id, user_id, endpoint, p256dh, auth FROM push_subscriptions WHERE user_id = ?");
        $appStmt = $pdo->prepare("SELECT token_hash, fcm_token FROM app_push_tokens WHERE user_id = ?");
        $roleStmt = $pdo->prepare('SELECT role FROM users WHERE user_id = ? LIMIT 1');
        $dashboardPaths = [
            'student' => 'student/dashboard.php',
            'staff' => 'staff/dashboard.php', 'professor' => 'staff/dashboard.php', 'department_head' => 'staff/dashboard.php',
            'admin' => 'admin/dashboard.php', 'ea' => 'ea/dashboard.php', 'dean' => 'dean/dashboard.php',
            'developer' => 'developer/dashboard.php'
        ];
        foreach ($userIds as $uid) {
            if (!self::claimDelivery($pdo, $kind, $ref, (string)$uid, $title)) continue;
            $recipientUrl = $url;
            if (preg_match('/^dashboard\.php(\?.*)?$/', $url, $urlMatch)) {
                $roleStmt->execute([$uid]);
                $recipientUrl = ($dashboardPaths[(string)$roleStmt->fetchColumn()] ?? 'index.php') . ($urlMatch[1] ?? '');
            }
            $payload = json_encode(['title' => $title, 'body' => $body, 'url' => $recipientUrl, 'tag' => $kind . ':' . $ref]);
            $appStmt->execute([$uid]);
            $appTokens = $appStmt->fetchAll(PDO::FETCH_ASSOC);
            if (!empty($appTokens)) {
                $userOk = false;
                $allAppTokensGone = true;
                foreach ($appTokens as $appToken) {
                    $result = FirebasePush::sendToToken(
                        (string)$appToken['fcm_token'], $title, $body, $recipientUrl, $kind, $ref
                    );
                    if ($result['ok']) {
                        $userOk = true;
                        $allAppTokensGone = false;
                        $sent++;
                    } else {
                        $failed++;
                        if (!$result['gone']) $allAppTokensGone = false;
                        WebPush::dbgLog('FCM send failed user=' . (string)$uid . ' code=' . (int)$result['code'] . ' error=' . (string)$result['error']);
                        if ($result['gone']) {
                            try {
                                $pdo->prepare('DELETE FROM app_push_tokens WHERE token_hash = ?')->execute([$appToken['token_hash']]);
                                $pruned++;
                            } catch (PDOException $deleteError) {}
                        }
                    }
                }
                if (!$allAppTokensGone) {
                    self::markDelivery($pdo, $kind, $ref, (string)$uid, $userOk, $userOk ? 200 : 0);
                    continue;
                }
                // Every app token for this account was rejected as unregistered.
                // Fall through to its browser subscription for this delivery.
            }
            $stmt->execute([$uid]);
            $subs = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if (empty($subs)) { self::markDelivery($pdo, $kind, $ref, (string)$uid, true, 0); continue; }
            $userOk = false;
            foreach ($subs as $sub) {
                $r = self::send($sub, $payload, $ttl, $urgency);
                if ($r['ok']) { $userOk = true; $sent++; }
                else {
                    $failed++;
                    if ($r['gone']) {
                        try { $pdo->prepare("DELETE FROM push_subscriptions WHERE id = ?")->execute([$sub['id']]); $pruned++; } catch (PDOException $e) {}
                    }
                }
            }
            self::markDelivery($pdo, $kind, $ref, (string)$uid, $userOk, $userOk ? 201 : 0);
        }
        return [$sent, $failed, $pruned];
    }
}
