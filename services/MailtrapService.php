<?php

class MailtrapException extends RuntimeException {
    private int $statusCode;
    private array $errors;

    public function __construct(string $message, int $statusCode = 0, array $errors = [], ?Throwable $previous = null) {
        parent::__construct($message, $statusCode, $previous);
        $this->statusCode = $statusCode;
        $this->errors = $errors;
    }

    public function getStatusCode(): int {
        return $this->statusCode;
    }

    public function getErrors(): array {
        return $this->errors;
    }
}

class MailtrapService {
    public const SANDBOX_BASE_URL = 'https://sandbox.api.mailtrap.io/api/send';
    public const SEND_BASE_URL    = 'https://send.api.mailtrap.io/api/send';

    private string $apiToken;
    private string $senderEmail;
    private string $senderName;
    private string $inboxId;
    private bool $useSandbox;
    private $transport;
    private string $logFile;

    public function __construct(?array $config = null, ?callable $transport = null, ?string $logFile = null) {
        if ($config === null) {
            $appConfig = file_exists(__DIR__ . '/../config/config.php') ? require __DIR__ . '/../config/config.php' : [];
            $config = is_array($appConfig) ? ($appConfig['mailtrap'] ?? []) : [];
        }

        $this->apiToken    = trim((string)($config['api_token'] ?? ''));
        $this->senderEmail = trim((string)($config['sender_email'] ?? ''));
        $this->senderName  = trim((string)($config['sender_name'] ?? ''));
        $this->inboxId     = trim((string)($config['inbox_id'] ?? ''));
        $this->useSandbox  = (bool)($config['use_sandbox'] ?? true);
        $this->transport   = $transport;
        $this->logFile     = $logFile ?? (__DIR__ . '/../logs/error.log');
    }

    public function isConfigured(): bool {
        if ($this->apiToken === '' || $this->senderEmail === '') {
            return false;
        }
        return !$this->useSandbox || $this->inboxId !== '';
    }

    public function getHost(): string {
        return $this->useSandbox ? 'sandbox.api.mailtrap.io' : 'send.api.mailtrap.io';
    }

    public function getFormattedFrom(): string {
        return $this->senderName !== ''
            ? "{$this->senderName} <{$this->senderEmail}>"
            : $this->senderEmail;
    }

    public function resolveEndpoint(): string {
        if ($this->useSandbox) {
            if ($this->inboxId === '') {
                throw new MailtrapException('Mailtrap sandbox inbox ID is not configured.', 0);
            }
            return self::SANDBOX_BASE_URL . '/' . rawurlencode($this->inboxId);
        }
        return self::SEND_BASE_URL;
    }

    public function sendEmail(array $message): array {
        if ($this->apiToken === '' || $this->senderEmail === '') {
            throw new MailtrapException('Mailtrap API token or sender email is not configured.', 0);
        }

        $payload = $this->buildPayload($message);
        $url = $this->resolveEndpoint();
        $jsonBody = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($jsonBody === false) {
            throw new InvalidArgumentException('Failed to encode Mailtrap payload to JSON.');
        }

        $headers = [
            'Authorization: Bearer ' . $this->apiToken,
            'Api-Token: ' . $this->apiToken,
            'Content-Type: application/json',
            'Accept: application/json',
        ];

        $response = $this->transport !== null
            ? ($this->transport)($url, $headers, $jsonBody)
            : $this->defaultTransport($url, $headers, $jsonBody);

        $status = (int)($response['status'] ?? 0);
        $rawBody = (string)($response['body'] ?? '');
        $transportError = (string)($response['error'] ?? '');
        $decoded = $rawBody !== '' ? json_decode($rawBody, true) : null;

        if (
            $transportError !== '' ||
            $status < 200 ||
            $status >= 300 ||
            !is_array($decoded) ||
            ($decoded['success'] ?? false) !== true ||
            !isset($decoded['message_ids']) ||
            !is_array($decoded['message_ids'])
        ) {
            $errors = (is_array($decoded) && isset($decoded['errors']) && is_array($decoded['errors']))
                ? array_values(array_map('strval', $decoded['errors']))
                : [];

            $detail = !empty($errors)
                ? implode('; ', $errors)
                : ($transportError !== '' ? $transportError : 'Unexpected Mailtrap API response.');
            $msg = "Mailtrap API error ({$status}): {$detail}";

            $this->logFailure($status, count($payload['to']), $detail);
            throw new MailtrapException($msg, $status, $errors);
        }

        return [
            'success'     => true,
            'status'      => $status,
            'message_ids' => $decoded['message_ids'],
        ];
    }

    public function notifySafely(array $message): bool {
        if (!$this->isConfigured()) {
            return false;
        }
        try {
            $this->sendEmail($message);
            return true;
        } catch (Throwable) {
            return false;
        }
    }

    private function buildPayload(array $message): array {
        $from = $this->normalizeSingleAddress($message['from'] ?? [
            'email' => $this->senderEmail,
            'name'  => $this->senderName,
        ], 'from');

        $to = $this->normalizeAddressList($message['to'] ?? null, 'to');
        if (empty($to)) {
            throw new InvalidArgumentException("At least one valid 'to' recipient is required.");
        }

        $payload = [
            'from' => $from,
            'to'   => $to,
        ];

        foreach (['cc', 'bcc'] as $field) {
            if (!empty($message[$field])) {
                $payload[$field] = $this->normalizeAddressList($message[$field], $field);
            }
        }

        $hasTemplate = isset($message['template_uuid']) && trim((string)$message['template_uuid']) !== '';
        if ($hasTemplate) {
            $payload['template_uuid'] = trim((string)$message['template_uuid']);
            if (isset($message['template_variables']) && is_array($message['template_variables'])) {
                $payload['template_variables'] = $message['template_variables'];
            }
        } else {
            $subject = trim((string)($message['subject'] ?? ''));
            $text = isset($message['text']) ? (string)$message['text'] : '';
            $html = isset($message['html']) ? (string)$message['html'] : '';
            if ($subject === '' || ($text === '' && $html === '')) {
                throw new InvalidArgumentException("Email requires 'subject' and 'text' or 'html' (or 'template_uuid').");
            }
            $payload['subject'] = $subject;
            if ($text !== '') {
                $payload['text'] = $text;
            }
            if ($html !== '') {
                $payload['html'] = $html;
            }
        }

        if (isset($message['category']) && trim((string)$message['category']) !== '') {
            $payload['category'] = trim((string)$message['category']);
        }
        if (!empty($message['headers']) && is_array($message['headers'])) {
            $payload['headers'] = $message['headers'];
        }
        if (!empty($message['custom_variables']) && is_array($message['custom_variables'])) {
            $payload['custom_variables'] = $message['custom_variables'];
        }
        if (!empty($message['attachments']) && is_array($message['attachments'])) {
            $attachments = [];
            foreach ($message['attachments'] as $att) {
                if (!is_array($att) || empty($att['content']) || empty($att['filename'])) {
                    throw new InvalidArgumentException("Each attachment requires 'content' and 'filename'.");
                }
                $item = [
                    'content'  => (string)$att['content'],
                    'filename' => (string)$att['filename'],
                ];
                if (!empty($att['type'])) {
                    $item['type'] = (string)$att['type'];
                }
                if (!empty($att['disposition'])) {
                    $item['disposition'] = (string)$att['disposition'];
                }
                $attachments[] = $item;
            }
            $payload['attachments'] = $attachments;
        }

        return $payload;
    }

    private function normalizeSingleAddress(mixed $input, string $field): array {
        if (is_string($input)) {
            $email = trim($input);
            $name = '';
        } elseif (is_array($input)) {
            $email = trim((string)($input['email'] ?? ''));
            $name = trim((string)($input['name'] ?? ''));
        } else {
            throw new InvalidArgumentException("Invalid '{$field}' address format.");
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException("Invalid email address in '{$field}': {$email}");
        }

        $addr = ['email' => $email];
        if ($name !== '') {
            $addr['name'] = $name;
        }
        return $addr;
    }

    private function normalizeAddressList(mixed $input, string $field): array {
        if ($input === null || $input === []) {
            return [];
        }
        if (is_string($input) || (is_array($input) && isset($input['email']))) {
            return [$this->normalizeSingleAddress($input, $field)];
        }
        if (!is_array($input)) {
            throw new InvalidArgumentException("Invalid '{$field}' recipient list.");
        }
        $list = [];
        foreach ($input as $entry) {
            $list[] = $this->normalizeSingleAddress($entry, $field);
        }
        return $list;
    }

    private function defaultTransport(string $url, array $headers, string $jsonBody): array {
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST           => true,
                CURLOPT_HTTPHEADER     => $headers,
                CURLOPT_POSTFIELDS     => $jsonBody,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 10,
            ]);
            $body = curl_exec($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err = $body === false ? curl_error($ch) : '';
            curl_close($ch);
            return [
                'status' => $status,
                'body'   => is_string($body) ? $body : '',
                'error'  => $err,
            ];
        }

        if (!extension_loaded('openssl') && str_starts_with(strtolower($url), 'https://')) {
            return $this->curlCliTransport($url, $headers, $jsonBody);
        }

        $ctx = stream_context_create([
            'http' => [
                'method'        => 'POST',
                'header'        => implode("\r\n", $headers),
                'content'       => $jsonBody,
                'timeout'       => 10,
                'ignore_errors' => true,
            ],
        ]);
        $body = @file_get_contents($url, false, $ctx);
        $status = 0;
        if (isset($http_response_header) && is_array($http_response_header)) {
            foreach ($http_response_header as $line) {
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
                    $status = (int)$m[1];
                }
            }
        }
        return [
            'status' => $status,
            'body'   => is_string($body) ? $body : '',
            'error'  => $body === false ? 'HTTP request failed' : '',
        ];
    }

    private function curlCliTransport(string $url, array $headers, string $jsonBody): array {
        $bodyFile = tempnam(sys_get_temp_dir(), 'iu_mt_body_');
        $cfgFile = tempnam(sys_get_temp_dir(), 'iu_mt_cfg_');
        if ($bodyFile === false || $cfgFile === false) {
            return ['status' => 0, 'body' => '', 'error' => 'Failed to create temporary curl files.'];
        }

        try {
            file_put_contents($bodyFile, $jsonBody);
            $cfgLines = [];
            foreach ($headers as $h) {
                $cfgLines[] = 'header = "' . addcslashes($h, "\\\"\r\n") . '"';
            }
            file_put_contents($cfgFile, implode("\n", $cfgLines) . "\n");

            $cmd = [
                'curl', '--silent', '--show-error', '--max-time', '10',
                '-X', 'POST',
            ];
            if (PHP_OS_FAMILY === 'Windows') {
                $cmd[] = '--ssl-revoke-best-effort';
            }
            array_push(
                $cmd,
                '--url', $url,
                '--data-binary', '@' . $bodyFile,
                '-w', "\n%{http_code}",
                '--config', $cfgFile
            );
            $proc = @proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            if (!is_resource($proc)) {
                return ['status' => 0, 'body' => '', 'error' => 'Unable to execute curl CLI.'];
            }

            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exitCode = proc_close($proc);

            $status = 0;
            $respBody = is_string($stdout) ? $stdout : '';
            if (preg_match('/\r?\n(\d{3})\s*$/', $respBody, $m, PREG_OFFSET_CAPTURE)) {
                $status = (int)$m[1][0];
                $respBody = substr($respBody, 0, $m[0][1]);
            }

            return [
                'status' => $status,
                'body'   => $respBody,
                'error'  => $exitCode !== 0 ? trim((string)$stderr) : '',
            ];
        } finally {
            @unlink($bodyFile);
            @unlink($cfgFile);
        }
    }

    private function logFailure(int $status, int $recipientCount, string $detail): void {
        $dir = dirname($this->logFile);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $line = sprintf(
            "[%s] Mailtrap failure (status=%d, recipients=%d): %s\n",
            date('Y-m-d H:i:s'),
            $status,
            $recipientCount,
            $detail
        );
        @file_put_contents($this->logFile, $line, FILE_APPEND | LOCK_EX);
    }
}
