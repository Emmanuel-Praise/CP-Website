<?php
/**
 * Minimal SMTP client with STARTTLS/SMTPS and MIME attachments.
 *
 * It is intentionally dependency-free: the portal can send e-mail through
 * Gmail or a cPanel mailbox without Composer or ext/openssl configuration
 * changes (PHP's OpenSSL extension is required and is present on the host).
 */
declare(strict_types=1);

final class CatucSmtpMailer
{
    private string $host;
    private int $port;
    private string $secure;
    private string $username;
    private string $password;
    private string $fromEmail;
    private string $fromName;
    private int $timeout;
    private bool $verifyPeer;

    /** @var resource|null */
    private $socket = null;

    public function __construct(array $config)
    {
        $this->host = (string)($config['host'] ?? 'smtp.gmail.com');
        $this->port = (int)($config['port'] ?? 587);
        $this->secure = strtolower((string)($config['secure'] ?? 'tls'));
        $this->username = (string)($config['username'] ?? '');
        $this->password = (string)($config['password'] ?? '');
        $this->fromEmail = (string)($config['from_email'] ?? $this->username);
        $this->fromName = (string)($config['from_name'] ?? 'CATUC Portal');
        $this->timeout = max(10, (int)($config['timeout'] ?? 30));
        $this->verifyPeer = !isset($config['verify_peer']) || (bool)$config['verify_peer'];
    }

    public static function config(): array
    {
        if (!defined('CATUC_SMTP_HOST')) {
            $configFile = __DIR__ . '/mail_config.php';
            if (is_file($configFile)) {
                require_once $configFile;
            }
        }

        $password = defined('CATUC_SMTP_PASS') ? (string)CATUC_SMTP_PASS : '';
        $configured = $password !== ''
            && !str_contains(strtoupper($password), 'CHANGE_ME')
            && !str_contains(strtoupper($password), 'YOUR_APP_PASSWORD');

        return [
            'host' => defined('CATUC_SMTP_HOST') ? (string)CATUC_SMTP_HOST : 'smtp.gmail.com',
            'port' => defined('CATUC_SMTP_PORT') ? (int)CATUC_SMTP_PORT : 587,
            'secure' => defined('CATUC_SMTP_SECURE') ? (string)CATUC_SMTP_SECURE : 'tls',
            'username' => defined('CATUC_SMTP_USER') ? (string)CATUC_SMTP_USER : 'portalcatuc@gmail.com',
            'password' => $password,
            'from_email' => defined('CATUC_MAIL_FROM') ? (string)CATUC_MAIL_FROM : (defined('CATUC_SMTP_USER') ? (string)CATUC_SMTP_USER : 'portalcatuc@gmail.com'),
            'from_name' => defined('CATUC_MAIL_FROM_NAME') ? (string)CATUC_MAIL_FROM_NAME : 'CATUC Examinations Authority',
            'timeout' => defined('CATUC_SMTP_TIMEOUT') ? (int)CATUC_SMTP_TIMEOUT : 30,
            'configured' => $configured,
        ];
    }

    public static function fromConfig(): self
    {
        $config = self::config();
        if (empty($config['configured'])) {
            throw new RuntimeException(
                'SMTP is not configured. Set the Gmail App Password in includes/mail_config.php on the server.'
            );
        }
        return new self($config);
    }

    /**
     * @param array{from?:string,from_name?:string,to:string|array,cc?:string|array,bcc?:string|array,subject:string,html:string,text?:string,attachments?:array<int,array{path:string,name?:string,mime?:string}>} $message
     */
    public function send(array $message): void
    {
        $to = $this->addresses($message['to'] ?? []);
        $cc = $this->addresses($message['cc'] ?? []);
        $bcc = $this->addresses($message['bcc'] ?? []);
        if (!$to) {
            throw new InvalidArgumentException('No valid e-mail recipient was provided.');
        }

        $fromEmail = (string)($message['from'] ?? $this->fromEmail);
        if (!filter_var($fromEmail, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('The sender e-mail address is invalid.');
        }
        $fromName = (string)($message['from_name'] ?? $this->fromName);

        $this->connect();
        try {
            $this->command('EHLO ' . $this->ehloHost(), [250]);
            if ($this->secure === 'tls') {
                $this->command('STARTTLS', [220]);
                $crypto = STREAM_CRYPTO_METHOD_TLS_CLIENT;
                if (defined('STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT')) {
                    $crypto |= STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
                }
                if (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT')) {
                    $crypto |= STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
                }
                $ok = @stream_socket_enable_crypto($this->socket, true, $crypto);
                if ($ok !== true) {
                    throw new RuntimeException('Unable to start TLS with the SMTP server.');
                }
                $this->command('EHLO ' . $this->ehloHost(), [250]);
            }

            if ($this->username !== '') {
                $this->command('AUTH LOGIN', [334], 'AUTH LOGIN');
                $this->command(base64_encode($this->username), [334], 'AUTH username');
                $this->command(base64_encode($this->password), [235], 'AUTH password');
            }

            $this->command('MAIL FROM:<' . $fromEmail . '>', [250], 'MAIL FROM');
            foreach (array_merge($to, $cc, $bcc) as $recipient) {
                $this->command('RCPT TO:<' . $recipient . '>', [250, 251], 'RCPT TO');
            }

            $this->command('DATA', [354], 'DATA');
            $mime = $this->buildMime($message, $fromEmail, $fromName, $to, $cc);
            $this->writeData($mime);
            $this->readExpect([250], 'end of message');
            $this->command('QUIT', [221], 'QUIT');
        } finally {
            $this->close();
        }
    }

    private function connect(): void
    {
        $scheme = $this->secure === 'ssl' ? 'ssl://' : 'tcp://';
        $context = stream_context_create([
            'ssl' => [
                'verify_peer' => $this->verifyPeer,
                'verify_peer_name' => $this->verifyPeer,
                'allow_self_signed' => !$this->verifyPeer,
                'peer_name' => $this->host,
                'SNI_enabled' => true,
            ],
        ]);

        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client(
            $scheme . $this->host . ':' . $this->port,
            $errno,
            $errstr,
            $this->timeout,
            STREAM_CLIENT_CONNECT,
            $context
        );
        if ($socket === false) {
            throw new RuntimeException(
                'Unable to connect to the SMTP server ' . $this->host . ':' . $this->port
                . ($errstr !== '' ? ' (' . $errstr . ')' : '') . '.'
            );
        }
        $this->socket = $socket;
        stream_set_timeout($this->socket, $this->timeout);
        $this->readExpect([220], 'SMTP greeting');
    }

    private function ehloHost(): string
    {
        $name = gethostname();
        if (!$name || !preg_match('/^[A-Za-z0-9.-]+$/', $name)) {
            $name = 'localhost';
        }
        return $name;
    }

    /**
     * @param int[] $expected
     */
    private function command(string $line, array $expected, ?string $label = null): void
    {
        $this->writeLine($line);
        $this->readExpect($expected, $label ?? strtok($line, ' '));
    }

    /**
     * @param int[] $expected
     */
    private function readExpect(array $expected, string $label): void
    {
        [$code, $text] = $this->readResponse();
        if (!in_array($code, $expected, true)) {
            $safeText = trim(preg_replace('/\s+/', ' ', $text) ?? '');
            throw new RuntimeException('SMTP ' . $label . ' failed (' . $code . '): ' . $safeText);
        }
    }

    private function writeLine(string $line): void
    {
        if (preg_match('/[\r\n]/', $line)) {
            throw new InvalidArgumentException('Invalid SMTP command.');
        }
        $this->writeRaw($line . "\r\n");
    }

    private function writeData(string $data): void
    {
        $data = str_replace(["\r\n", "\r"], "\n", $data);
        $data = str_replace("\n", "\r\n", $data);
        $data = preg_replace('/^\./m', '..', $data) ?? $data;
        if (!str_ends_with($data, "\r\n")) {
            $data .= "\r\n";
        }
        $this->writeRaw($data . ".\r\n");
    }

    private function writeRaw(string $data): void
    {
        if (!$this->socket) {
            throw new RuntimeException('SMTP connection is not open.');
        }
        $written = 0;
        $length = strlen($data);
        while ($written < $length) {
            $n = fwrite($this->socket, substr($data, $written));
            if ($n === false || $n === 0) {
                throw new RuntimeException('Unable to write to the SMTP server.');
            }
            $written += $n;
        }
    }

    /**
     * @return array{0:int,1:string}
     */
    private function readResponse(): array
    {
        if (!$this->socket) {
            throw new RuntimeException('SMTP connection is not open.');
        }
        $lines = [];
        $code = 0;
        while (true) {
            $line = fgets($this->socket, 4096);
            if ($line === false) {
                $meta = stream_get_meta_data($this->socket);
                $reason = !empty($meta['timed_out']) ? 'SMTP server timed out.' : 'SMTP connection closed unexpectedly.';
                throw new RuntimeException($reason);
            }
            $line = rtrim($line, "\r\n");
            $lines[] = $line;
            if (preg_match('/^(\d{3})([ -])(.*)$/', $line, $m)) {
                $code = (int)$m[1];
                if ($m[2] === ' ') {
                    break;
                }
                continue;
            }
            break;
        }
        return [$code, implode("\n", $lines)];
    }

    private function close(): void
    {
        if ($this->socket) {
            @fclose($this->socket);
            $this->socket = null;
        }
    }

    private function addresses(string|array $value): array
    {
        $items = is_array($value) ? $value : preg_split('/[,;]+/', $value);
        $out = [];
        foreach ($items ?: [] as $email) {
            $email = trim((string)$email);
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $out[strtolower($email)] = $email;
            }
        }
        return array_values($out);
    }

    private function buildMime(array $message, string $fromEmail, string $fromName, array $to, array $cc): string
    {
        $subject = (string)($message['subject'] ?? 'CATUC Attendance Report');
        $html = (string)($message['html'] ?? '');
        $text = (string)($message['text'] ?? trim(strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>'], "\n", $html))));
        $attachments = $message['attachments'] ?? [];

        $altBoundary = '=_catuc_alt_' . bin2hex(random_bytes(12));
        $mixedBoundary = '=_catuc_mix_' . bin2hex(random_bytes(12));

        $headers = [];
        $headers[] = 'Date: ' . date('r');
        $headers[] = 'From: ' . $this->formatAddress($fromEmail, $fromName);
        $headers[] = 'To: ' . implode(', ', array_map(fn($a) => $this->formatAddress($a), $to));
        if ($cc) {
            $headers[] = 'Cc: ' . implode(', ', array_map(fn($a) => $this->formatAddress($a), $cc));
        }
        $headers[] = 'Subject: =?UTF-8?B?' . base64_encode($this->stripHeader($subject)) . '?=';
        $headers[] = 'Message-ID: <' . bin2hex(random_bytes(16)) . '@' . $this->messageIdDomain() . '>';
        $headers[] = 'MIME-Version: 1.0';
        $headers[] = 'X-Mailer: CATUC Portal';

        if ($attachments) {
            $headers[] = 'Content-Type: multipart/mixed; boundary="' . $mixedBoundary . '"';
        } else {
            $headers[] = 'Content-Type: multipart/alternative; boundary="' . $altBoundary . '"';
        }

        $body = implode("\r\n", $headers) . "\r\n\r\n";

        $alternative = '--' . $altBoundary . "\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($text), 76, "\r\n")
            . '--' . $altBoundary . "\r\n"
            . "Content-Type: text/html; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($html), 76, "\r\n")
            . '--' . $altBoundary . "--\r\n";

        if (!$attachments) {
            return $body . $alternative;
        }

        $body .= '--' . $mixedBoundary . "\r\n"
            . 'Content-Type: multipart/alternative; boundary="' . $altBoundary . "\"\r\n\r\n"
            . $alternative;

        foreach ($attachments as $attachment) {
            $path = (string)($attachment['path'] ?? '');
            if ($path === '' || !is_file($path) || !is_readable($path)) {
                throw new RuntimeException('Attachment file is missing or unreadable.');
            }
            $name = $this->stripHeader((string)($attachment['name'] ?? basename($path)));
            $name = str_replace(['"', '\\'], ['_', '_'], $name);
            $mime = (string)($attachment['mime'] ?? 'application/octet-stream');
            $data = file_get_contents($path);
            if ($data === false) {
                throw new RuntimeException('Unable to read the attachment file.');
            }
            $body .= '--' . $mixedBoundary . "\r\n"
                . 'Content-Type: ' . $this->stripHeader($mime) . '; name="' . $name . "\"\r\n"
                . "Content-Transfer-Encoding: base64\r\n"
                . 'Content-Disposition: attachment; filename="' . $name . "\"\r\n\r\n"
                . chunk_split(base64_encode($data), 76, "\r\n");
        }
        $body .= '--' . $mixedBoundary . "--\r\n";

        return $body;
    }

    private function formatAddress(string $email, string $name = ''): string
    {
        $email = $this->stripHeader($email);
        $name = $this->stripHeader($name);
        if ($name === '') {
            return '<' . $email . '>';
        }
        return '=?UTF-8?B?' . base64_encode($name) . '?= <' . $email . '>';
    }

    private function stripHeader(string $value): string
    {
        return trim(preg_replace('/[\r\n]+/', ' ', $value) ?? '');
    }

    private function messageIdDomain(): string
    {
        $email = $this->fromEmail;
        $at = strrpos($email, '@');
        $domain = $at !== false ? substr($email, $at + 1) : 'localhost';
        return preg_replace('/[^A-Za-z0-9.-]/', '', $domain) ?: 'localhost';
    }
}
