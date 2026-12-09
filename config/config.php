<?php
/**
 * Application & Database Configuration
 * Istanbul University MIS Alumni Portal
 */

// Helper to load key-value pairs from .env file into environment
(function (): void {
    $envPath = __DIR__ . '/../.env';
    if (!file_exists($envPath)) {
        return;
    }

    $lines = file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        return;
    }

    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }

        if (strpos($line, '=') !== false) {
            [$key, $val] = explode('=', $line, 2);
            $key = trim($key);
            $val = trim($val);
            // Strip wrapping quotes
            if ((str_starts_with($val, '"') && str_ends_with($val, '"')) ||
                (str_starts_with($val, "'") && str_ends_with($val, "'"))) {
                $val = substr($val, 1, -1);
            }
            if (!array_key_exists($key, $_ENV) && !array_key_exists($key, $_SERVER)) {
                putenv("{$key}={$val}");
                $_ENV[$key] = $val;
                $_SERVER[$key] = $val;
            }
        }
    }
})();

$env = function (string $key, string $default = ''): string {
    $val = getenv($key);
    if ($val !== false && $val !== '') {
        return $val;
    }
    return $_ENV[$key] ?? $_SERVER[$key] ?? $default;
};

return [
    'app' => [
        'name'     => $env('APP_NAME', 'Istanbul University MIS Alumni Portal'),
        'env'      => $env('APP_ENV', 'development'),
        'base_url' => $env('APP_URL', 'http://localhost:8000'),
    ],
    'db' => [
        'connection' => $env('DB_CONNECTION', 'mysql'),
        'host'       => $env('DB_HOST', '127.0.0.1'),
        'port'       => $env('DB_PORT', '4000'),
        'database'   => $env('DB_NAME', $env('DB_DATABASE', 'iu_mis_alumni')),
        'username'   => $env('DB_USER', $env('DB_USERNAME', 'root')),
        'password'   => $env('DB_PASS', $env('DB_PASSWORD', '')),
        'ssl_ca'     => $env('DB_SSL_CA', ''),
        'charset'    => $env('DB_CHARSET', 'utf8mb4'),
    ],
    'institution' => [
        'university' => 'Istanbul University',
        'faculty'    => 'Faculty of Economics',
        'department' => 'Management Information Systems',
        'contact'    => 'mis-alumni@istanbul.edu.tr',
    ],
    'auth' => [
        'jwt_secret'     => $env('JWT_SECRET', 'iu-mis-alumni-portal-dev-jwt-secret-key-2026'),
        'jwt_expires_in' => (int)$env('JWT_EXPIRES_IN', '86400'),
        'admin_name'     => $env('ADMIN_NAME', 'MIS Portal Admin'),
        'admin_email'    => $env('ADMIN_EMAIL', 'admin@istanbul.edu.tr'),
        'admin_password' => $env('ADMIN_PASSWORD', 'AdminMis2026!'),
    ],
    'mailtrap' => [
        'api_token'    => $env('MAILTRAP_API_TOKEN', ''),
        'sender_email' => $env('MAILTRAP_SENDER_EMAIL', 'no-reply@istanbul.edu.tr'),
        'sender_name'  => $env('MAILTRAP_SENDER_NAME', 'Istanbul University MIS Alumni Portal'),
        'inbox_id'     => $env('MAILTRAP_INBOX_ID', ''),
        'use_sandbox'  => filter_var($env('MAILTRAP_USE_SANDBOX', 'true'), FILTER_VALIDATE_BOOLEAN),
    ],
    'smtp' => [
        'host'   => $env('SMTP_HOST', ''),
        'port'   => (int)$env('SMTP_PORT', '587'),
        'user'   => $env('SMTP_USER', ''),
        'pass'   => $env('SMTP_PASS', ''),
        'from'   => $env('SMTP_FROM', 'MIS Alumni Portal <no-reply@istanbul.edu.tr>'),
        'secure' => $env('SMTP_SECURE', 'auto'),
    ],
    'cloudinary' => [
        'cloud_name' => $env('CLOUDINARY_CLOUD_NAME', ''),
        'api_key'    => $env('CLOUDINARY_API_KEY', ''),
        'api_secret' => $env('CLOUDINARY_API_SECRET', ''),
    ],
];
