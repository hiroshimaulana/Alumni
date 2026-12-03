<?php

require_once __DIR__ . '/MailtrapService.php';

class MailService {
    private string $host;
    private int $port;
    private string $user;
    private string $pass;
    private string $from;
    private string $secure;
    private $smtpTransport;
    private ?MailtrapService $mailtrap;
    private string $previewStorePath;
    private string $previewLogPath;
    private string $errorLogPath;
    private string $baseUrl;

    public function __construct(?array $config = null, ?callable $smtpTransport = null, ?MailtrapService $mailtrap = null) {
        $appConfig = file_exists(__DIR__ . '/../config/config.php') ? require __DIR__ . '/../config/config.php' : [];
        $useDefaultConfig = ($config === null);
        if ($useDefaultConfig) {
            $config = is_array($appConfig) ? ($appConfig['smtp'] ?? []) : [];
        }

        $this->host   = trim((string)($config['host'] ?? ''));
        $this->port   = (int)($config['port'] ?? 587);
        if ($this->port <= 0) {
            $this->port = 587;
        }
        $this->user   = trim((string)($config['user'] ?? ''));
        $this->pass   = (string)($config['pass'] ?? '');
        $this->from   = trim((string)($config['from'] ?? 'MIS Alumni Portal <no-reply@istanbul.edu.tr>'));
        $this->secure = strtolower(trim((string)($config['secure'] ?? 'auto')));
        if ($this->secure === '') {
            $this->secure = 'auto';
        }
        $this->smtpTransport    = $smtpTransport;
        $this->mailtrap         = $mailtrap ?? ($useDefaultConfig ? new MailtrapService() : null);
        $this->previewStorePath = __DIR__ . '/../database/storage/mail_previews.json';
        $this->previewLogPath   = __DIR__ . '/../logs/mail_preview.log';
        $this->errorLogPath     = __DIR__ . '/../logs/error.log';
        $this->baseUrl          = is_array($appConfig) && isset($appConfig['app']['base_url'])
            ? (string)$appConfig['app']['base_url']
            : 'http://localhost:8000';
    }

    public function isSmtpConfigured(): bool {
        return $this->host !== '';
    }

    public function isMailtrapApiConfigured(): bool {
        return $this->mailtrap !== null && $this->mailtrap->isConfigured();
    }

    public function getStatus(): array {
        if ($this->isSmtpConfigured()) {
            return [
                'configured' => true,
                'mode'       => 'smtp',
                'host'       => $this->host,
                'from'       => $this->from,
            ];
        }
        if ($this->isMailtrapApiConfigured()) {
            return [
                'configured' => true,
                'mode'       => 'mailtrap-api',
                'host'       => $this->mailtrap->getHost(),
                'from'       => $this->mailtrap->getFormattedFrom(),
            ];
        }
        return [
            'configured' => false,
            'mode'       => 'dev-preview',
            'host'       => 'local-dev-preview',
            'from'       => $this->from,
        ];
    }

    public function send(array $mail): array {
        $to = trim((string)($mail['to'] ?? ''));
        if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Validation failed: Please provide a valid recipient email address.');
        }

        $subject = trim((string)($mail['subject'] ?? ''));
        if ($subject === '') {
            throw new InvalidArgumentException('Validation failed: Email subject is required.');
        }

        $text = (string)($mail['text'] ?? $mail['message'] ?? '');
        $html = isset($mail['html']) && trim((string)$mail['html']) !== ''
            ? (string)$mail['html']
            : '<div style="font-family:sans-serif;line-height:1.5;">' . nl2br(htmlspecialchars($text, ENT_QUOTES, 'UTF-8')) . '</div>';

        [$fromName, $fromEmail] = $this->parseFromAddress($this->from);
        $domain = substr(strrchr($fromEmail, '@') ?: '@istanbul.edu.tr', 1);
        $messageId = sprintf('<%s.%s@%s>', date('YmdHis'), bin2hex(random_bytes(6)), $domain);

        if ($this->isSmtpConfigured()) {
            $payload = [
                'messageId' => $messageId,
                'fromEmail' => $fromEmail,
                'fromName'  => $fromName,
                'from'      => $this->from,
                'to'        => $to,
                'subject'   => $subject,
                'text'      => $text,
                'html'      => $html,
            ];

            if ($this->smtpTransport !== null) {
                ($this->smtpTransport)($payload, [
                    'host'   => $this->host,
                    'port'   => $this->port,
                    'secure' => $this->secure,
                    'from'   => $this->from,
                ]);
            } else {
                $this->sendViaSmtp($payload);
            }

            return [
                'success'   => true,
                'mode'      => 'smtp',
                'messageId' => $messageId,
            ];
        }

        if ($this->isMailtrapApiConfigured()) {
            $res = $this->mailtrap->sendEmail([
                'from'     => ['email' => $fromEmail, 'name' => $fromName],
                'to'       => $to,
                'subject'  => $subject,
                'text'     => $text,
                'html'     => $html,
                'category' => (string)($mail['category'] ?? 'portal_mail'),
            ]);
            return [
                'success'   => true,
                'mode'      => 'mailtrap-api',
                'messageId' => (string)($res['message_ids'][0] ?? $messageId),
            ];
        }

        return $this->sendDevPreview($messageId, $to, $subject, $text, $html);
    }

    public function sendApprovalStatusEmail(array $user, string $status): ?array {
        $email = trim((string)($user['email'] ?? ''));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }
        $name = trim((string)($user['name'] ?? 'Member'));
        $role = trim((string)($user['role'] ?? 'MEMBER'));
        $upperStatus = strtoupper(trim($status));
        $isApproved = ($upperStatus === 'APPROVED');

        $subject = $isApproved
            ? 'Account Approved — Welcome to the MIS Alumni Portal'
            : 'Registration Request Update — MIS Alumni Portal';

        $text = $isApproved
            ? "Hello {$name},\n\nYour {$role} account has been approved by an administrator. You may now sign in to the portal."
            : "Hello {$name},\n\nYour registration request was declined by an administrator.";

        $html = $isApproved
            ? '<p>Hello <strong>' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . '</strong>,</p><p>Your <code>' . htmlspecialchars($role, ENT_QUOTES, 'UTF-8') . '</code> account has been <strong>approved</strong> by an administrator. You may now sign in to the portal.</p>'
            : '<p>Hello <strong>' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . '</strong>,</p><p>Your registration request was declined by an administrator.</p>';

        try {
            return $this->send([
                'to'      => $email,
                'subject' => $subject,
                'text'    => $text,
                'html'    => $html,
            ]);
        } catch (Throwable $e) {
            $this->logError('Approval status email failed: ' . $e->getMessage());
            return null;
        }
    }

    public function sendRegistrationPendingEmail(array $user): ?array {
        $email = trim((string)($user['email'] ?? ''));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }
        $name = trim((string)($user['name'] ?? 'Member'));
        $role = trim((string)($user['role'] ?? 'STUDENT'));
        $eName = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');
        $eRole = htmlspecialchars($role, ENT_QUOTES, 'UTF-8');

        $subject = 'Registration Received — Istanbul University MIS Alumni Portal';
        $text = "Hello {$name},\n\n"
            . "Thank you for registering on the Istanbul University MIS Alumni Portal.\n"
            . "Your {$role} registration request has been received and is currently Pending Administrator Approval.\n\n"
            . "You will receive another email once an administrator reviews your account.";
        $html = "<p>Hello <strong>{$eName}</strong>,</p>"
            . "<p>Thank you for registering on the <strong>Istanbul University MIS Alumni Portal</strong>.</p>"
            . "<p>Your <code>{$eRole}</code> registration request has been received and is currently <strong>Pending Administrator Approval</strong>.</p>"
            . "<p>You will receive another email once an administrator reviews your account.</p>";

        try {
            return $this->send([
                'to'       => $email,
                'subject'  => $subject,
                'text'     => $text,
                'html'     => $html,
                'category' => 'registration_pending',
            ]);
        } catch (Throwable $e) {
            $this->logError('Registration pending email failed: ' . $e->getMessage());
            return null;
        }
    }

    public function sendPasswordResetEmail(array $user, string $rawToken): ?array {
        $email = trim((string)($user['email'] ?? ''));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || trim($rawToken) === '') {
            return null;
        }
        $name = trim((string)($user['name'] ?? 'Member'));
        $eName = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');
        $resetUrl = $this->resolvePublicBaseUrl() . '/reset-password?token=' . rawurlencode($rawToken);
        $eUrl = htmlspecialchars($resetUrl, ENT_QUOTES, 'UTF-8');

        $subject = 'Reset Your Password — Istanbul University MIS Alumni Portal';
        $text = "Hello {$name},\n\n"
            . "We received a request to reset your password for the Istanbul University MIS Alumni Portal.\n"
            . "Open the link below within 60 minutes to choose a new password:\n\n"
            . "{$resetUrl}\n\n"
            . "If you did not request a password reset, you can safely ignore this email.";
        $html = "<p>Hello <strong>{$eName}</strong>,</p>"
            . "<p>We received a request to reset your password for the <strong>Istanbul University MIS Alumni Portal</strong>.</p>"
            . "<p style=\"margin:20px 0;\"><a href=\"{$eUrl}\" style=\"display:inline-block;background:#00733E;color:#ffffff;padding:12px 22px;text-decoration:none;border-radius:6px;font-weight:700;\">Reset Password</a></p>"
            . "<p>Or copy and paste this link into your browser (expires in 60 minutes):<br><a href=\"{$eUrl}\">{$eUrl}</a></p>"
            . "<p style=\"color:#666;font-size:13px;\">If you did not request a password reset, you can safely ignore this email.</p>";

        try {
            return $this->send([
                'to'       => $email,
                'subject'  => $subject,
                'text'     => $text,
                'html'     => $html,
                'category' => 'password_reset',
            ]);
        } catch (Throwable $e) {
            $this->logError('Password reset email failed: ' . $e->getMessage());
            return null;
        }
    }

    public function sendPasswordChangedEmail(array $user): ?array {
        $email = trim((string)($user['email'] ?? ''));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }
        $name = trim((string)($user['name'] ?? 'Member'));
        $eName = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');

        $subject = 'Your Password Was Updated — Istanbul University MIS Alumni Portal';
        $text = "Hello {$name},\n\n"
            . "This is a confirmation that your Istanbul University MIS Alumni Portal password was successfully updated.\n\n"
            . "If you did not make this change, please contact an administrator immediately.";
        $html = "<p>Hello <strong>{$eName}</strong>,</p>"
            . "<p>This is a confirmation that your <strong>Istanbul University MIS Alumni Portal</strong> password was successfully updated.</p>"
            . "<p style=\"color:#666;font-size:13px;\">If you did not make this change, please contact an administrator immediately.</p>";

        try {
            return $this->send([
                'to'       => $email,
                'subject'  => $subject,
                'text'     => $text,
                'html'     => $html,
                'category' => 'password_changed',
            ]);
        } catch (Throwable $e) {
            $this->logError('Password changed email failed: ' . $e->getMessage());
            return null;
        }
    }

    private function resolvePublicBaseUrl(): string {
        if (!empty($_SERVER['HTTP_HOST'])) {
            $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            return $scheme . '://' . $_SERVER['HTTP_HOST'];
        }
        return rtrim($this->baseUrl, '/');
    }

    public static function findPreview(string $previewId): ?array {
        $cleanId = preg_replace('/[^a-f0-9]/i', '', $previewId);
        if ($cleanId === '') {
            return null;
        }
        $path = __DIR__ . '/../database/storage/mail_previews.json';
        if (!file_exists($path)) {
            return null;
        }
        $raw = @file_get_contents($path);
        $list = $raw ? json_decode($raw, true) : null;
        if (!is_array($list)) {
            return null;
        }
        foreach ($list as $entry) {
            if (($entry['id'] ?? '') === $cleanId) {
                return $entry;
            }
        }
        return null;
    }

    public static function renderPreviewHtml(array $preview): string {
        $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
        return '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1.0">'
            . '<title>Mail Preview — ' . $e((string)($preview['subject'] ?? 'Email')) . '</title>'
            . '<style>body{font-family:system-ui,-apple-system,sans-serif;background:#F6F1EB;color:#403A34;margin:0;padding:32px 16px;}'
            . '.wrap{max-width:760px;margin:0 auto;background:#fff;border:1px solid #403A34;padding:28px;}'
            . '.badge{display:inline-block;background:#FDD525;color:#00381E;font-size:11px;font-weight:800;text-transform:uppercase;letter-spacing:.06em;padding:4px 10px;border-radius:999px;margin-bottom:12px;}'
            . '.meta{background:#F6F1EB;padding:14px 16px;border-left:4px solid #00733E;font-size:14px;margin-bottom:20px;}'
            . '.meta div{margin:4px 0;}.pane{border:1px solid rgba(64,58,52,.2);padding:18px;margin-top:14px;background:#fff;}'
            . 'pre{white-space:pre-wrap;font-family:ui-monospace,monospace;font-size:13px;margin:0;}</style></head><body><div class="wrap">'
            . '<span class="badge">Dev Preview Mode — Captured Email</span>'
            . '<h1 style="margin:0 0 16px;color:#00381E;font-size:24px;">' . $e((string)($preview['subject'] ?? '')) . '</h1>'
            . '<div class="meta">'
            . '<div><strong>From:</strong> ' . $e((string)($preview['from'] ?? '')) . '</div>'
            . '<div><strong>To:</strong> ' . $e((string)($preview['to'] ?? '')) . '</div>'
            . '<div><strong>Message-ID:</strong> <code>' . $e((string)($preview['messageId'] ?? '')) . '</code></div>'
            . '<div><strong>Captured At:</strong> ' . $e((string)($preview['created_at'] ?? '')) . '</div>'
            . '</div>'
            . '<h3 style="margin:18px 0 6px;font-size:13px;text-transform:uppercase;color:#737632;">HTML Body</h3>'
            . '<div class="pane">' . (string)($preview['html'] ?? '') . '</div>'
            . '<h3 style="margin:18px 0 6px;font-size:13px;text-transform:uppercase;color:#737632;">Plain Text Body</h3>'
            . '<div class="pane"><pre>' . $e((string)($preview['text'] ?? '')) . '</pre></div>'
            . '</div></body></html>';
    }

    public static function resetPreviews(): void {
        $path = __DIR__ . '/../database/storage/mail_previews.json';
        if (file_exists($path)) {
            @unlink($path);
        }
    }

    private function sendDevPreview(string $messageId, string $to, string $subject, string $text, string $html): array {
        $previewId = bin2hex(random_bytes(8));
        $entry = [
            'id'         => $previewId,
            'messageId'  => $messageId,
            'from'       => $this->from,
            'to'         => $to,
            'subject'    => $subject,
            'text'       => $text,
            'html'       => $html,
            'created_at' => date('Y-m-d H:i:s'),
        ];

        $dir = dirname($this->previewStorePath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $existing = [];
        if (file_exists($this->previewStorePath)) {
            $decoded = json_decode((string)@file_get_contents($this->previewStorePath), true);
            if (is_array($decoded)) {
                $existing = $decoded;
            }
        }
        array_unshift($existing, $entry);
        $existing = array_slice($existing, 0, 50);
        @file_put_contents($this->previewStorePath, json_encode($existing, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);

        $logDir = dirname($this->previewLogPath);
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0755, true);
        }
        @file_put_contents(
            $this->previewLogPath,
            sprintf("[%s] [DEV-PREVIEW] to=%s subject=%s messageId=%s previewId=%s\n", date('Y-m-d H:i:s'), $to, $subject, $messageId, $previewId),
            FILE_APPEND | LOCK_EX
        );

        $previewUrl = $this->resolvePublicBaseUrl() . '/mail-preview/' . $previewId;

        return [
            'success'    => true,
            'mode'       => 'dev-preview',
            'messageId'  => $messageId,
            'previewUrl' => $previewUrl,
            'previewId'  => $previewId,
        ];
    }

    private function sendViaSmtp(array $payload): void {
        $mimeMessage = $this->buildMimeMessage($payload);
        $useImplicitSsl = in_array($this->secure, ['ssl', 'smtps'], true) || $this->port === 465;
        $disableTls = in_array($this->secure, ['false', '0', 'none'], true);
        $requireStartTls = in_array($this->secure, ['tls', 'starttls', 'true', '1'], true);

        if (!extension_loaded('openssl') && !$disableTls) {
            $this->sendViaCurlSmtp($payload, $mimeMessage, $useImplicitSsl, $requireStartTls);
            return;
        }

        $transportProto = $useImplicitSsl ? 'ssl://' : 'tcp://';
        $errno = 0;
        $errstr = '';

        $socket = @stream_socket_client(
            $transportProto . $this->host . ':' . $this->port,
            $errno,
            $errstr,
            10
        );

        if ($socket === false) {
            throw new RuntimeException("SMTP connection failed ({$this->host}:{$this->port}): {$errstr}");
        }

        stream_set_timeout($socket, 10);

        try {
            $this->expectSmtpCode($socket, [220], 'SMTP greeting');
            $ehloResp = $this->smtpCommand($socket, 'EHLO localhost', [250], 'EHLO');

            $wantStartTls = $requireStartTls
                || (!$useImplicitSsl && !$disableTls && stripos($ehloResp, 'STARTTLS') !== false);

            if ($wantStartTls) {
                $this->smtpCommand($socket, 'STARTTLS', [220], 'STARTTLS');
                if (!@stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                    throw new RuntimeException('SMTP STARTTLS negotiation failed.');
                }
                $this->smtpCommand($socket, 'EHLO localhost', [250], 'EHLO after STARTTLS');
            }

            if ($this->user !== '') {
                $this->smtpCommand($socket, 'AUTH LOGIN', [334], 'AUTH LOGIN');
                $this->smtpCommand($socket, base64_encode($this->user), [334], 'SMTP username');
                try {
                    $this->smtpCommand($socket, base64_encode($this->pass), [235], 'SMTP authentication');
                } catch (RuntimeException) {
                    throw new RuntimeException('SMTP authentication failed (check SMTP_USER / SMTP_PASS).');
                }
            }

            $this->smtpCommand($socket, 'MAIL FROM:<' . $payload['fromEmail'] . '>', [250], 'MAIL FROM');
            $this->smtpCommand($socket, 'RCPT TO:<' . $payload['to'] . '>', [250, 251], 'RCPT TO');
            $this->smtpCommand($socket, 'DATA', [354], 'DATA');

            $dotStuffed = preg_replace('/^\./m', '..', $mimeMessage) . "\r\n.";
            $this->smtpCommand($socket, $dotStuffed, [250], 'DATA payload');
            @fwrite($socket, "QUIT\r\n");
        } catch (RuntimeException $e) {
            if (!extension_loaded('openssl') && preg_match('/code (?:530|538)|starttls|encryption/i', $e->getMessage())) {
                @fclose($socket);
                $socket = null;
                $this->sendViaCurlSmtp($payload, $mimeMessage, $useImplicitSsl, $requireStartTls);
                return;
            }
            throw $e;
        } finally {
            if (is_resource($socket)) {
                @fclose($socket);
            }
        }
    }

    private function buildMimeMessage(array $payload): string {
        $boundary = 'iu_bnd_' . bin2hex(random_bytes(8));
        $headers = [
            'Date: ' . date('r'),
            'From: ' . $payload['from'],
            'To: <' . $payload['to'] . '>',
            'Subject: =?UTF-8?B?' . base64_encode($payload['subject']) . '?=',
            'Message-ID: ' . $payload['messageId'],
            'MIME-Version: 1.0',
            'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
        ];

        return implode("\r\n", $headers) . "\r\n\r\n"
            . "--{$boundary}\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($payload['text'])) . "\r\n"
            . "--{$boundary}\r\n"
            . "Content-Type: text/html; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($payload['html'])) . "\r\n"
            . "--{$boundary}--";
    }

    private function sendViaCurlSmtp(array $payload, string $mimeMessage, bool $useImplicitSsl, bool $requireStartTls): void {
        $mimeFile = tempnam(sys_get_temp_dir(), 'iu_mime_');
        $cfgFile = tempnam(sys_get_temp_dir(), 'iu_smtp_');
        if ($mimeFile === false || $cfgFile === false) {
            throw new RuntimeException('Failed to create temporary SMTP files.');
        }

        try {
            file_put_contents($mimeFile, $mimeMessage . "\r\n");
            $cfgContent = $this->user !== ''
                ? 'user = "' . addcslashes($this->user . ':' . $this->pass, "\\\"\r\n") . "\"\n"
                : '';
            file_put_contents($cfgFile, $cfgContent);

            $scheme = $useImplicitSsl ? 'smtps' : 'smtp';
            $cmd = [
                'curl', '--silent', '--show-error', '--max-time', '15',
                ($useImplicitSsl || $requireStartTls) ? '--ssl-reqd' : '--ssl',
            ];
            if (PHP_OS_FAMILY === 'Windows') {
                $cmd[] = '--ssl-revoke-best-effort';
            }
            array_push(
                $cmd,
                '--url', "{$scheme}://{$this->host}:{$this->port}",
                '--mail-from', $payload['fromEmail'],
                '--mail-rcpt', $payload['to'],
                '--upload-file', $mimeFile,
                '--config', $cfgFile
            );

            $proc = @proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            if (!is_resource($proc)) {
                throw new RuntimeException('Unable to start curl for TLS SMTP delivery.');
            }

            stream_get_contents($pipes[1]);
            $stderr = (string)stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exitCode = proc_close($proc);

            if ($exitCode !== 0) {
                $cleanErr = $this->pass !== '' ? str_replace($this->pass, '***', $stderr) : $stderr;
                if (preg_match('/535|auth.*fail|login denied/i', $cleanErr)) {
                    throw new RuntimeException('SMTP authentication failed (check SMTP_USER / SMTP_PASS).');
                }
                throw new RuntimeException("SMTP delivery failed ({$this->host}:{$this->port}): " . trim($cleanErr));
            }
        } finally {
            @unlink($mimeFile);
            @unlink($cfgFile);
        }
    }

    private function smtpCommand($socket, string $command, array $expectedCodes, string $stage): string {
        if (@fwrite($socket, $command . "\r\n") === false) {
            throw new RuntimeException("Failed writing {$stage} to SMTP server.");
        }
        return $this->expectSmtpCode($socket, $expectedCodes, $stage);
    }

    private function expectSmtpCode($socket, array $expectedCodes, string $stage): string {
        $response = '';
        $code = 0;
        while (($line = @fgets($socket, 1024)) !== false) {
            $response .= $line;
            if (preg_match('/^(\d{3})([\s-])/', $line, $m)) {
                $code = (int)$m[1];
                if ($m[2] === ' ') {
                    break;
                }
            } else {
                break;
            }
        }
        if ($code === 0 || !in_array($code, $expectedCodes, true)) {
            $clean = trim($response) !== '' ? trim($response) : 'No response from SMTP server';
            throw new RuntimeException("SMTP {$stage} error (code {$code}): {$clean}");
        }
        return $response;
    }

    private function parseFromAddress(string $from): array {
        if (preg_match('/^(.*)<([^>]+)>$/', trim($from), $m)) {
            $name = trim($m[1], " \t\n\r\0\x0B\"'");
            $email = trim($m[2]);
            if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                return [$name, $email];
            }
        }
        $email = trim($from);
        if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ['', $email];
        }
        return ['MIS Alumni Portal', 'no-reply@istanbul.edu.tr'];
    }

    private function logError(string $message): void {
        $dir = dirname($this->errorLogPath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        @file_put_contents($this->errorLogPath, '[' . date('Y-m-d H:i:s') . '] ' . $message . "\n", FILE_APPEND | LOCK_EX);
    }
}
