<?php
/**
 * Istanbul University MIS Alumni Portal
 * Admin Promotion CLI Utility
 *
 * Assigns role = "ADMIN" and status = "APPROVED" to an existing user account
 * (or creates a new approved ADMIN account if the email is not yet registered).
 *
 * Usage:
 *   php database/promote-admin.php <email> [--name="Full Name"] [--password="YourPassword123!"]
 *
 * Examples:
 *   php database/promote-admin.php my.account@istanbul.edu.tr
 *   php database/promote-admin.php my.account@istanbul.edu.tr --name="Şenol Demir" --password="MySecureAdminPass1!"
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Forbidden: promote-admin.php may only be executed from the command line.\n");
}

require_once __DIR__ . '/../models/User.php';
require_once __DIR__ . '/../config/db.php';

$args = array_slice($argv ?? [], 1);
$email = '';
$nameOpt = null;
$passwordOpt = null;

foreach ($args as $arg) {
    if (str_starts_with($arg, '--name=')) {
        $nameOpt = trim(substr($arg, strlen('--name=')));
    } elseif (str_starts_with($arg, '--password=')) {
        $passwordOpt = substr($arg, strlen('--password='));
    } elseif (!str_starts_with($arg, '-') && $email === '') {
        $email = strtolower(trim($arg));
    }
}

if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    fwrite(STDERR, "Usage: php database/promote-admin.php <valid-email> [--name=\"Full Name\"] [--password=\"SecretPass!\"]\n");
    exit(1);
}

if ($passwordOpt !== null && strlen($passwordOpt) < 6) {
    fwrite(STDERR, "[ERROR] Password must be at least 6 characters long.\n");
    exit(1);
}

$existing = User::findByEmail($email);

if ($existing !== null) {
    $updatePayload = [
        'role'   => 'ADMIN',
        'status' => 'APPROVED',
    ];
    if ($nameOpt !== null && $nameOpt !== '') {
        $updatePayload['name'] = $nameOpt;
    }
    if ($passwordOpt !== null && $passwordOpt !== '') {
        $updatePayload['password'] = $passwordOpt;
    }
    $promoted = User::update((int)$existing['id'], $updatePayload);
    $actionLabel = 'Promoted existing user';
} else {
    $derivedName = $nameOpt !== null && $nameOpt !== ''
        ? $nameOpt
        : ucwords(str_replace(['.', '_', '-'], ' ', explode('@', $email)[0]));

    $authCfg = User::getAuthConfig();
    $passwordToUse = ($passwordOpt !== null && $passwordOpt !== '')
        ? $passwordOpt
        : (string)($authCfg['admin_password'] ?? 'AdminMis2026!');

    $promoted = User::create([
        'name'       => $derivedName,
        'email'      => $email,
        'password'   => $passwordToUse,
        'role'       => 'ADMIN',
        'status'     => 'APPROVED',
        'department' => 'Management Information Systems',
    ]);
    $actionLabel = 'Created new ADMIN user';
}

// Sync to live MySQL if connected
$pdo = getDbConnection();
if ($pdo !== null && $promoted !== null) {
    try {
        $raw = User::findRawByEmail($email);
        $stmt = $pdo->prepare("
            INSERT INTO `users`
            (`name`, `first_name`, `last_name`, `email`, `password_hash`, `role`, `status`, `department`, `is_verified`)
            VALUES (?, ?, ?, ?, ?, 'ADMIN', 'APPROVED', ?, 1)
            ON DUPLICATE KEY UPDATE
                `name` = VALUES(`name`),
                `password_hash` = VALUES(`password_hash`),
                `role` = 'ADMIN',
                `status` = 'APPROVED',
                `is_verified` = 1
        ");
        $stmt->execute([
            $promoted['name'],
            $promoted['first_name'],
            $promoted['last_name'],
            $promoted['email'],
            $raw['passwordHash'] ?? '',
            $promoted['department'] ?? 'Management Information Systems',
        ]);
    } catch (PDOException $e) {
        // Local JSON store remains authoritative when MySQL is offline/unmigrated
    }
}

echo "========================================================\n";
echo "  [OK] {$actionLabel} to ADMIN\n";
echo "========================================================\n";
echo "  ID     : #{$promoted['id']}\n";
echo "  Name   : {$promoted['name']}\n";
echo "  Email  : {$promoted['email']}\n";
echo "  Role   : {$promoted['role']}\n";
echo "  Status : {$promoted['status']}\n";
if ($existing === null && ($passwordOpt === null || $passwordOpt === '')) {
    echo "  Note   : Created using ADMIN_PASSWORD from .env / config.php\n";
}
echo "========================================================\n";
