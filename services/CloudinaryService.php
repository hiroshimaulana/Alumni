<?php

class CloudinaryService {
    public const MAX_BYTES = 2097152; // 2MB
    public const ALLOWED_MIMES = ['image/jpeg', 'image/png', 'image/webp'];
    public const AVATAR_FOLDER = 'alumni-system/avatars';
    public const UPLOAD_TRANSFORMATION = 'c_fill,g_face,h_400,w_400,q_auto';
    public const DELIVERY_TRANSFORMATION = 'c_fill,g_face,w_400,h_400,q_auto,f_auto';

    private string $cloudName;
    private string $apiKey;
    private string $apiSecret;
    private static $testTransport = null;

    public function __construct(?array $config = null) {
        if ($config === null) {
            $appConfig = file_exists(__DIR__ . '/../config/config.php') ? require __DIR__ . '/../config/config.php' : [];
            $config = is_array($appConfig) ? ($appConfig['cloudinary'] ?? []) : [];
        }
        $this->cloudName = trim((string)($config['cloud_name'] ?? ''));
        $this->apiKey    = trim((string)($config['api_key'] ?? ''));
        $this->apiSecret = trim((string)($config['api_secret'] ?? ''));
    }

    public static function setTestTransport(?callable $transport): void {
        self::$testTransport = $transport;
    }

    public function isConfigured(): bool {
        return $this->cloudName !== '' && $this->apiKey !== '' && $this->apiSecret !== '';
    }

    private function assertConfigured(): void {
        if (!$this->isConfigured()) {
            throw new RuntimeException('Cloudinary is not configured. Please set CLOUDINARY_CLOUD_NAME, CLOUDINARY_API_KEY, and CLOUDINARY_API_SECRET in .env.');
        }
    }

    public static function detectAllowedMime(string $bytes): ?string {
        if ($bytes === '') {
            return null;
        }
        $magicMime = null;
        if (str_starts_with($bytes, "\xFF\xD8\xFF")) {
            $magicMime = 'image/jpeg';
        } elseif (str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) {
            $magicMime = 'image/png';
        } elseif (strlen($bytes) >= 12 && substr($bytes, 0, 4) === 'RIFF' && substr($bytes, 8, 4) === 'WEBP') {
            $magicMime = 'image/webp';
        }
        if ($magicMime === null) {
            return null;
        }
        $info = @getimagesizefromstring($bytes);
        if (!is_array($info) || empty($info['mime']) || $info['mime'] !== $magicMime) {
            return null;
        }
        return in_array($magicMime, self::ALLOWED_MIMES, true) ? $magicMime : null;
    }

    public function uploadAvatar(string $rawBytes, string $mimeType): array {
        $this->assertConfigured();

        $paramsToSign = [
            'folder'         => self::AVATAR_FOLDER,
            'overwrite'      => 'true',
            'timestamp'      => (string)time(),
            'transformation' => self::UPLOAD_TRANSFORMATION,
        ];
        ksort($paramsToSign);
        $signature = $this->signParams($paramsToSign);

        $body = array_merge($paramsToSign, [
            'file'      => 'data:' . $mimeType . ';base64,' . base64_encode($rawBytes),
            'api_key'   => $this->apiKey,
            'signature' => $signature,
        ]);

        $url = 'https://api.cloudinary.com/v1_1/' . rawurlencode($this->cloudName) . '/image/upload';
        $response = $this->postJson($url, $body);
        $status = (int)($response['status'] ?? 0);
        $decoded = !empty($response['body']) ? json_decode((string)$response['body'], true) : null;

        if ($status < 200 || $status >= 300 || !is_array($decoded) || empty($decoded['secure_url']) || empty($decoded['public_id'])) {
            $errMsg = is_array($decoded) && isset($decoded['error']['message'])
                ? (string)$decoded['error']['message']
                : ((string)($response['error'] ?? '') ?: 'Unexpected Cloudinary upload response.');
            throw new RuntimeException("Cloudinary upload failed: {$errMsg}");
        }

        return [
            'avatarUrl'      => $this->formatOptimizedUrl((string)$decoded['secure_url']),
            'avatarPublicId' => (string)$decoded['public_id'],
        ];
    }

    public function deleteAvatar(string $publicId): bool {
        $publicId = trim($publicId);
        if ($publicId === '' || !$this->isConfigured()) {
            return false;
        }

        $paramsToSign = [
            'invalidate' => 'true',
            'public_id'  => $publicId,
            'timestamp'  => (string)time(),
        ];
        ksort($paramsToSign);
        $signature = $this->signParams($paramsToSign);

        $body = array_merge($paramsToSign, [
            'api_key'   => $this->apiKey,
            'signature' => $signature,
        ]);

        $url = 'https://api.cloudinary.com/v1_1/' . rawurlencode($this->cloudName) . '/image/destroy';
        $response = $this->postJson($url, $body);
        $decoded = !empty($response['body']) ? json_decode((string)$response['body'], true) : null;

        return is_array($decoded) && (($decoded['result'] ?? '') === 'ok');
    }

    private function signParams(array $params): string {
        $pairs = [];
        foreach ($params as $k => $v) {
            $pairs[] = "{$k}={$v}";
        }
        return sha1(implode('&', $pairs) . $this->apiSecret);
    }

    private function formatOptimizedUrl(string $secureUrl): string {
        if (str_contains($secureUrl, '/image/upload/') && !str_contains($secureUrl, self::DELIVERY_TRANSFORMATION)) {
            return str_replace('/image/upload/', '/image/upload/' . self::DELIVERY_TRANSFORMATION . '/', $secureUrl);
        }
        return $secureUrl;
    }

    private function postJson(string $url, array $payload): array {
        $jsonBody = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($jsonBody === false) {
            throw new RuntimeException('Failed to encode Cloudinary payload.');
        }

        if (self::$testTransport !== null) {
            return (self::$testTransport)($url, $payload, $jsonBody);
        }

        $headers = [
            'Content-Type: application/json',
            'Accept: application/json',
        ];

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST           => true,
                CURLOPT_HTTPHEADER     => $headers,
                CURLOPT_POSTFIELDS     => $jsonBody,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 15,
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

        if (extension_loaded('openssl')) {
            $ctx = stream_context_create([
                'http' => [
                    'method'        => 'POST',
                    'header'        => implode("\r\n", $headers),
                    'content'       => $jsonBody,
                    'timeout'       => 15,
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

        $bodyFile = tempnam(sys_get_temp_dir(), 'iu_cld_');
        if ($bodyFile === false) {
            return ['status' => 0, 'body' => '', 'error' => 'Failed to create temporary upload payload file.'];
        }
        try {
            file_put_contents($bodyFile, $jsonBody);
            $cmd = [
                'curl', '--silent', '--show-error', '--max-time', '15',
                '-X', 'POST',
            ];
            if (PHP_OS_FAMILY === 'Windows') {
                $cmd[] = '--ssl-revoke-best-effort';
            }
            array_push(
                $cmd,
                '-H', 'Content-Type: application/json',
                '-H', 'Accept: application/json',
                '--url', $url,
                '--data-binary', '@' . $bodyFile,
                '-w', "\n%{http_code}"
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
        }
    }
}
