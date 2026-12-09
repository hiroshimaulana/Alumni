<?php
/**
 * Database Helper
 * Istanbul University MIS Alumni Portal
 */

function getDbConnection(): ?PDO {
    static $pdo = null;

    if ($pdo !== null) {
        return $pdo;
    }

    if (!class_exists('PDO') || !in_array('mysql', PDO::getAvailableDrivers(), true)) {
        return null;
    }

    $configFile = __DIR__ . '/config.php';
    $config = file_exists($configFile) ? require $configFile : [];
    $db = is_array($config) ? ($config['db'] ?? []) : [];

    $envVal = static function (string $key, string $fallback = ''): string {
        $val = getenv($key);
        if ($val !== false && $val !== '') {
            return $val;
        }
        if (isset($_ENV[$key]) && $_ENV[$key] !== '') {
            return (string)$_ENV[$key];
        }
        if (isset($_SERVER[$key]) && $_SERVER[$key] !== '') {
            return (string)$_SERVER[$key];
        }
        return $fallback;
    };

    $host     = $envVal('DB_HOST', (string)($db['host'] ?? '127.0.0.1'));
    $port     = $envVal('DB_PORT', (string)($db['port'] ?? '4000'));
    $database = $envVal('DB_NAME', $envVal('DB_DATABASE', (string)($db['database'] ?? 'iu_mis_alumni')));
    $username = $envVal('DB_USER', $envVal('DB_USERNAME', (string)($db['username'] ?? 'root')));
    $password = $envVal('DB_PASS', $envVal('DB_PASSWORD', (string)($db['password'] ?? '')));
    $charset  = $envVal('DB_CHARSET', (string)($db['charset'] ?? 'utf8mb4'));

    $defaultCa = __DIR__ . '/isrgrootx1.pem';
    $sslCaEnv = $envVal('DB_SSL_CA', (string)($db['ssl_ca'] ?? ''));
    $sslCaPath = null;
    if ($sslCaEnv !== '') {
        if (file_exists($sslCaEnv)) {
            $sslCaPath = $sslCaEnv;
        } elseif (file_exists(dirname(__DIR__) . '/' . ltrim($sslCaEnv, '/\\'))) {
            $sslCaPath = dirname(__DIR__) . '/' . ltrim($sslCaEnv, '/\\');
        } else {
            $sslCaPath = $sslCaEnv;
        }
    } elseif (file_exists($defaultCa)) {
        $sslCaPath = $defaultCa;
    }

    $dsn = "mysql:host={$host};port={$port};dbname={$database};charset={$charset}";
    $options = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
        PDO::ATTR_TIMEOUT            => 5,
    ];

    if ($sslCaPath !== null && defined('PDO::MYSQL_ATTR_SSL_CA')) {
        $options[PDO::MYSQL_ATTR_SSL_CA] = $sslCaPath;
        if (defined('PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT')) {
            $options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = true;
        }
    }

    try {
        $pdo = new PDO($dsn, $username, $password, $options);
        return $pdo;
    } catch (PDOException $e) {
        // If MySQL server is offline or database is not yet migrated, fail gracefully
        error_log('Database connection error: ' . $e->getMessage());
        return null;
    }
}
