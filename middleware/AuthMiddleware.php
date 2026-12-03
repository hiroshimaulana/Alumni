<?php
/**
 * Istanbul University MIS Alumni Portal
 * Authentication & Role-Based Authorization Middleware
 *
 * Provides:
 * - requireAuth() / authMiddleware(): Extracts Bearer JWT, verifies signature & exp,
 *   confirms token is not revoked, verifies user still exists with status === "APPROVED",
 *   and attaches { id, name, email, role } to request context.
 * - requireRole(...$roles): Enforces RBAC role membership (403 Forbidden on mismatch).
 * - requireSelfOrAdmin(int $targetUserId): Enforces `self` ownership boundary (403 Forbidden).
 */

require_once __DIR__ . '/../models/User.php';
require_once __DIR__ . '/JwtService.php';

if (!function_exists('errorResponse')) {
    function errorResponse(int $statusCode, string $message, array $extra = []): void {
        $statusPhrases = [
            400 => '400 Bad Request',
            401 => '401 Unauthorized',
            403 => '403 Forbidden',
            404 => '404 Not Found',
            405 => '405 Method Not Allowed',
            409 => '409 Conflict',
            422 => '422 Unprocessable Entity',
            500 => '500 Internal Server Error',
        ];

        $errorText = $statusPhrases[$statusCode] ?? "{$statusCode} Error";
        $response = array_merge([
            'status'  => 'error',
            'error'   => $errorText,
            'message' => $message,
        ], $extra);

        http_response_code($statusCode);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($response, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }
}

class AuthMiddleware {
    /**
     * Authenticated user attached to the active HTTP request context:
     * ['id' => int, 'name' => string, 'email' => string, 'role' => string]
     */
    private static ?array $currentUser = null;

    private static function revokedStorePath(): string {
        return __DIR__ . '/../database/storage/revoked_tokens.json';
    }

    /**
     * Extract token from `Authorization: Bearer <token>`.
     */
    public static function extractBearerToken(): ?string {
        $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? null;

        if (!$header && function_exists('getallheaders')) {
            $headers = getallheaders();
            if (is_array($headers)) {
                $header = $headers['Authorization'] ?? $headers['authorization'] ?? null;
            }
        }

        if (!is_string($header) || trim($header) === '') {
            return null;
        }

        if (preg_match('/^Bearer\s+(.+)$/i', trim($header), $matches)) {
            $token = trim($matches[1]);
            return $token !== '' ? $token : null;
        }

        return null;
    }

    /**
     * Record a token in the server-side revocation list upon logout.
     */
    public static function revokeToken(string $token): void {
        $hash = hash('sha256', $token);
        $claims = JwtService::verify($token);
        $exp = isset($claims['exp']) ? (int)$claims['exp'] : (time() + 86400);

        $entries = self::loadRevokedTokens();
        $entries[$hash] = $exp;
        self::saveRevokedTokens($entries);
    }

    /**
     * Check whether a token has been revoked.
     */
    public static function isTokenRevoked(string $token): bool {
        $hash = hash('sha256', $token);
        $entries = self::loadRevokedTokens();
        return isset($entries[$hash]) && (int)$entries[$hash] > time();
    }

    /**
     * Clear revoked tokens (used by test resets).
     */
    public static function resetRevocations(): void {
        self::$currentUser = null;
        unset($GLOBALS['req_user']);
        $file = self::revokedStorePath();
        if (file_exists($file)) {
            @unlink($file);
        }
    }

    private static function loadRevokedTokens(): array {
        $file = self::revokedStorePath();
        if (!file_exists($file)) {
            return [];
        }
        $raw = @file_get_contents($file);
        if ($raw === false || trim($raw) === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }
        $now = time();
        $active = [];
        foreach ($decoded as $hash => $exp) {
            if ((int)$exp > $now) {
                $active[$hash] = (int)$exp;
            }
        }
        return $active;
    }

    private static function saveRevokedTokens(array $entries): void {
        $file = self::revokedStorePath();
        $dir = dirname($file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        @file_put_contents($file, json_encode($entries, JSON_PRETTY_PRINT), LOCK_EX);
    }

    /**
     * Authentication Middleware (`requireAuth` / `authMiddleware`):
     * - Extracts `Authorization: Bearer <token>`
     * - Verifies JWT signature, expiration, and non-revocation
     * - Verifies user still exists in storage with status === "APPROVED"
     * - Attaches { id, name, email, role } to request context
     * - Halts with 401 Unauthorized on any failure
     */
    public static function requireAuth(): array {
        $token = self::extractBearerToken();
        if ($token === null) {
            errorResponse(401, 'Authentication required: Provide a valid Authorization: Bearer <token> header.');
        }

        if (self::isTokenRevoked($token)) {
            errorResponse(401, 'Authentication failed: Token has been logged out or revoked.');
        }

        $claims = JwtService::verify($token);
        if ($claims === null || !isset($claims['id'])) {
            errorResponse(401, 'Authentication failed: Invalid or expired token.');
        }

        $liveUser = User::findById((int)$claims['id']);
        if ($liveUser === null || ($liveUser['status'] ?? '') !== 'APPROVED') {
            errorResponse(401, 'Authentication failed: Account no longer exists or is not approved.');
        }

        $contextUser = [
            'id'        => (int)$liveUser['id'],
            'name'      => (string)$liveUser['name'],
            'email'     => (string)$liveUser['email'],
            'role'      => (string)$liveUser['role'],
            'avatarUrl' => $liveUser['avatarUrl'] ?? null,
        ];

        self::$currentUser = $contextUser;
        $GLOBALS['req_user'] = $contextUser;

        return $contextUser;
    }

    /**
     * Alias for requireAuth().
     */
    public static function authMiddleware(): array {
        return self::requireAuth();
    }

    /**
     * Attempt non-blocking authentication when a Bearer token is optionally supplied.
     * Returns user context if valid & APPROVED, or null for Guest callers.
     */
    public static function optionalAuth(): ?array {
        $token = self::extractBearerToken();
        if ($token === null || self::isTokenRevoked($token)) {
            return null;
        }
        $claims = JwtService::verify($token);
        if ($claims === null || !isset($claims['id'])) {
            return null;
        }
        $liveUser = User::findById((int)$claims['id']);
        if ($liveUser === null || ($liveUser['status'] ?? '') !== 'APPROVED') {
            return null;
        }
        $contextUser = [
            'id'        => (int)$liveUser['id'],
            'name'      => (string)$liveUser['name'],
            'email'     => (string)$liveUser['email'],
            'role'      => (string)$liveUser['role'],
            'avatarUrl' => $liveUser['avatarUrl'] ?? null,
        ];
        self::$currentUser = $contextUser;
        $GLOBALS['req_user'] = $contextUser;
        return $contextUser;
    }

    /**
     * Retrieve the currently authenticated request user, if any.
     */
    public static function user(): ?array {
        return self::$currentUser;
    }

    /**
     * Authorization Middleware (`requireRole(...$roles)`):
     * Ensures caller is authenticated and holds one of the allowed roles;
     * otherwise halts with 403 Forbidden.
     */
    public static function requireRole(string ...$roles): array {
        $user = self::$currentUser ?? self::requireAuth();
        $allowed = array_map(static fn(string $r): string => strtoupper(trim($r)), $roles);

        if (!in_array(strtoupper((string)$user['role']), $allowed, true)) {
            errorResponse(403, 'Forbidden: You do not have permission to access this resource.');
        }

        return $user;
    }

    /**
     * Ownership Helper (`self` or `ADMIN`):
     * Permits access only if `req.user.role === 'ADMIN'` or `req.user.id === $ownerUserId`.
     * Otherwise halts with 403 Forbidden.
     */
    public static function requireSelfOrAdmin(int $ownerUserId): array {
        $user = self::$currentUser ?? self::requireAuth();
        if ($user['role'] === 'ADMIN' || (int)$user['id'] === $ownerUserId) {
            return $user;
        }

        errorResponse(403, 'Forbidden: You may only access or modify your own account data.');
        return [];
    }

    /**
     * Route middleware factory for requireAuth().
     */
    public static function guardAuth(): Closure {
        return static function (): void {
            self::requireAuth();
        };
    }

    /**
     * Route middleware factory for requireRole(...$roles).
     */
    public static function guardRole(string ...$roles): Closure {
        return static function () use ($roles): void {
            self::requireAuth();
            self::requireRole(...$roles);
        };
    }
}
