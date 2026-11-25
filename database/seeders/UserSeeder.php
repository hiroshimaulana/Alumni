<?php
/**
 * Istanbul University MIS Alumni Portal
 * UserSeeder (Pre-Approved Test Accounts)
 *
 * Idempotently seeds the 4 canonical pre-approved test accounts across both
 * the local User repository and live MySQL (when connected), hashing every
 * password with User::hashPassword() (password_hash(..., PASSWORD_BCRYPT))
 * — the exact utility verified by /api/login.
 */

require_once __DIR__ . '/../../models/User.php';
require_once __DIR__ . '/../../config/db.php';

class UserSeeder {
    /**
     * Canonical pre-approved test account definitions.
     */
    public static function definitions(): array {
        return [
            [
                'role'           => 'ADMIN',
                'name'           => 'System Admin',
                'email'          => 'admin1@alumni.edu',
                'plain_password' => 'Admin123!',
                'status'         => 'APPROVED',
                'studentId'      => 'ADM-001',
                'department'     => 'Administration',
                'graduationYear' => null,
            ],
            [
                'role'           => 'ADMIN',
                'name'           => 'Backup Admin',
                'email'          => 'admin2@alumni.edu',
                'plain_password' => 'Admin123!',
                'status'         => 'APPROVED',
                'studentId'      => 'ADM-002',
                'department'     => 'Administration',
                'graduationYear' => null,
            ],
            [
                'role'           => 'ALUMNI',
                'name'           => 'Alex Rivera',
                'email'          => 'alumni@alumni.edu',
                'plain_password' => 'Alumni123!',
                'status'         => 'APPROVED',
                'studentId'      => 'ALU-2022-001',
                'department'     => 'Computer Science',
                'graduationYear' => 2022,
            ],
            [
                'role'           => 'STUDENT',
                'name'           => 'Sam Carter',
                'email'          => 'student@alumni.edu',
                'plain_password' => 'Student123!',
                'status'         => 'APPROVED',
                'studentId'      => 'STU-2027-001',
                'department'     => 'Software Engineering',
                'graduationYear' => 2027,
            ],
        ];
    }

    /**
     * Execute idempotent upsert for all 4 test accounts.
     */
    public function run(): array {
        $createdCount = 0;
        $updatedCount = 0;
        $dbSyncedCount = 0;
        $seededAccounts = [];

        $pdo = getDbConnection();

        foreach (self::definitions() as $def) {
            // Hash with the exact same User::hashPassword() utility verified by /api/login
            $passwordHash = User::hashPassword($def['plain_password']);

            $result = User::upsertByEmail($def['email'], [
                'name'           => $def['name'],
                'passwordHash'   => $passwordHash,
                'role'           => $def['role'],
                'status'         => 'APPROVED',
                'studentId'      => $def['studentId'],
                'department'     => $def['department'],
                'graduationYear' => $def['graduationYear'],
            ]);

            if ($result['action'] === 'created') {
                $createdCount++;
            } else {
                $updatedCount++;
            }

            $user = $result['user'];
            $seededAccounts[] = [
                'action' => $result['action'],
                'user'   => $user,
            ];

            if ($pdo !== null) {
                try {
                    $stmt = $pdo->prepare("
                        INSERT INTO `users`
                        (`name`, `first_name`, `last_name`, `email`, `password_hash`, `role`, `status`, `student_id`, `department`, `graduation_year`, `is_verified`)
                        VALUES (?, ?, ?, ?, ?, ?, 'APPROVED', ?, ?, ?, 1)
                        ON DUPLICATE KEY UPDATE
                            `name`            = VALUES(`name`),
                            `first_name`      = VALUES(`first_name`),
                            `last_name`       = VALUES(`last_name`),
                            `password_hash`   = VALUES(`password_hash`),
                            `role`            = VALUES(`role`),
                            `status`          = 'APPROVED',
                            `student_id`      = VALUES(`student_id`),
                            `department`      = VALUES(`department`),
                            `graduation_year` = VALUES(`graduation_year`),
                            `is_verified`     = 1
                    ");
                    $stmt->execute([
                        $user['name'],
                        $user['first_name'],
                        $user['last_name'],
                        $user['email'],
                        $passwordHash,
                        $user['role'],
                        $user['studentId'],
                        $user['department'],
                        $user['graduationYear'],
                    ]);
                    $dbSyncedCount++;
                } catch (PDOException $e) {
                    // Local User repository remains authoritative when MySQL is offline/unmigrated
                }
            }
        }

        return [
            'created'   => $createdCount,
            'updated'   => $updatedCount,
            'db_synced' => $dbSyncedCount,
            'accounts'  => $seededAccounts,
        ];
    }
}
