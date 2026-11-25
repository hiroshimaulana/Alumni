<?php
/**
 * Istanbul University MIS Alumni Portal
 * RFC 7519 HS256 JSON Web Token (JWT) Service
 *
 * Signs and verifies stateless JWTs containing { id, name, email, role, iat, exp, jti }
 * using HMAC-SHA256 and constant-time signature comparison.
 */

require_once __DIR__ . '/../models/User.php';

class JwtService {
    public static function base64UrlEncode(string $data): string {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    public static function base64UrlDecode(string $data): string|false {
        $remainder = strlen($data) % 4;
        if ($remainder > 0) {
            $data .= str_repeat('=', 4 - $remainder);
        }
        return base64_decode(strtr($data, '-_', '+/'), true);
    }

    private static function secret(): string {
        $cfg = User::getAuthConfig();
        $secret = (string)($cfg['jwt_secret'] ?? '');
        return $secret !== '' ? $secret : 'iu-mis-alumni-portal-dev-jwt-secret-key-2026';
    }

    private static function defaultTtl(): int {
        $cfg = User::getAuthConfig();
        $ttl = (int)($cfg['jwt_expires_in'] ?? 86400);
        return $ttl > 0 ? $ttl : 86400;
    }

    /**
     * Sign a JWT containing the provided user claims and an expiration timestamp (exp).
     */
    public static function sign(array $claims, ?int $ttlSeconds = null): string {
        $now = time();
        $ttl = $ttlSeconds ?? self::defaultTtl();

        $header = [
            'alg' => 'HS256',
            'typ' => 'JWT',
        ];

        $payload = array_merge([
            'iat' => $now,
            'exp' => $now + $ttl,
            'jti' => bin2hex(random_bytes(12)),
        ], $claims);

        $headerB64  = self::base64UrlEncode((string)json_encode($header, JSON_UNESCAPED_SLASHES));
        $payloadB64 = self::base64UrlEncode((string)json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        $signingInput = $headerB64 . '.' . $payloadB64;
        $rawSignature = hash_hmac('sha256', $signingInput, self::secret(), true);
        $sigB64       = self::base64UrlEncode($rawSignature);

        return $signingInput . '.' . $sigB64;
    }

    /**
     * Verify a JWT's structure, HS256 HMAC signature, and expiration (exp).
     *
     * @return array|null Decoded payload claims if valid and unexpired, null otherwise.
     */
    public static function verify(string $token): ?array {
        $parts = explode('.', trim($token));
        if (count($parts) !== 3) {
            return null;
        }

        [$headerB64, $payloadB64, $sigB64] = $parts;
        if ($headerB64 === '' || $payloadB64 === '' || $sigB64 === '') {
            return null;
        }

        $headerRaw = self::base64UrlDecode($headerB64);
        $payloadRaw = self::base64UrlDecode($payloadB64);
        if ($headerRaw === false || $payloadRaw === false) {
            return null;
        }

        $header = json_decode($headerRaw, true);
        if (!is_array($header) || ($header['alg'] ?? '') !== 'HS256') {
            return null;
        }

        $expectedSig = self::base64UrlEncode(
            hash_hmac('sha256', $headerB64 . '.' . $payloadB64, self::secret(), true)
        );

        if (!hash_equals($expectedSig, $sigB64)) {
            return null;
        }

        $payload = json_decode($payloadRaw, true);
        if (!is_array($payload)) {
            return null;
        }

        if (!isset($payload['exp']) || !is_numeric($payload['exp']) || (int)$payload['exp'] <= time()) {
            return null;
        }

        return $payload;
    }
}
