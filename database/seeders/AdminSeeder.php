<?php
/**
 * Istanbul University MIS Alumni Portal
 * AdminSeeder
 *
 * Ensures the default ADMIN account (status = APPROVED) is created/updated
 * from environment configuration (.env / config.php) in both local model
 * storage and MySQL (when online).
 */

require_once __DIR__ . '/../../models/User.php';
require_once __DIR__ . '/../../config/db.php';

class AdminSeeder {
    public function run(): array {
        $admin = User::seedDefaultAdmin();
        $authCfg = User::getAuthConfig();
        $adminPass = (string)($authCfg['admin_password'] ?? 'AdminMis2026!');
        $passwordHash = User::hashPassword($adminPass);

        $dbSynced = false;
        $pdo = getDbConnection();
        if ($pdo !== null) {
            try {
                $stmt = $pdo->prepare("
                    INSERT INTO `users`
                    (`name`, `first_name`, `last_name`, `email`, `password_hash`, `role`, `status`, `department`, `is_verified`)
                    VALUES (?, ?, ?, ?, ?, 'ADMIN', 'APPROVED', ?, 1)
                    ON DUPLICATE KEY UPDATE
                        `name` = VALUES(`name`),
                        `first_name` = VALUES(`first_name`),
                        `last_name` = VALUES(`last_name`),
                        `password_hash` = VALUES(`password_hash`),
                        `role` = 'ADMIN',
                        `status` = 'APPROVED',
                        `is_verified` = 1
                ");
                $stmt->execute([
                    $admin['name'],
                    $admin['first_name'],
                    $admin['last_name'],
                    $admin['email'],
                    $passwordHash,
                    $admin['department'] ?? 'Management Information Systems',
                ]);
                $dbSynced = true;
            } catch (PDOException $e) {
                // Schema may not yet be migrated; local persistent User store remains active.
            }
        }

        return [
            'admin'     => $admin,
            'db_synced' => $dbSynced,
        ];
    }
}
