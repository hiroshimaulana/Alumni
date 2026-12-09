<?php
/**
 * Istanbul University MIS Alumni Portal
 * Application Model (Application Tracking Domain)
 *
 * Implements complete CRUD operations, state machine transitions,
 * and relationships to JobPosting and User entities.
 */

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/User.php';
require_once __DIR__ . '/JobPosting.php';

class Application {
    /**
     * Allowed lifecycle statuses.
     */
    public const ALLOWED_STATUSES = ['submitted', 'under_review', 'shortlisted', 'rejected', 'accepted'];

    /**
     * Initial seed data representing real Istanbul University MIS student applications.
     */
    private static array $defaultSeed = [
        [
            'id' => 1,
            'job_posting_id' => 1,
            'user_id' => 4,
            'applicant_name' => 'Ayşe Öztürk',
            'applicant_email' => 'student.ayse@ogr.iu.edu.tr',
            'resume_url' => '/uploads/resumes/ayse_ozturk_cv.pdf',
            'cover_letter' => 'I am an IU MIS senior student specialized in Data Engineering with coursework in Big Data systems.',
            'portfolio_url' => 'https://github.com/ayseozturk',
            'status' => 'under_review',
            'feedback' => 'Strong academic track record in database systems and Python.',
            'applied_at' => '2026-03-02 09:30:00',
            'created_at' => '2026-03-02 09:30:00',
            'updated_at' => '2026-03-02 09:30:00'
        ],
        [
            'id' => 2,
            'job_posting_id' => 2,
            'user_id' => 5,
            'applicant_name' => 'Can Aydın',
            'applicant_email' => 'student.can@ogr.iu.edu.tr',
            'resume_url' => '/uploads/resumes/can_aydin_cv.pdf',
            'cover_letter' => 'Passionate about FinTech and Enterprise ERP systems. Looking forward to contributing to Garanti BBVA Technology.',
            'portfolio_url' => 'https://linkedin.com/in/canaydin',
            'status' => 'shortlisted',
            'feedback' => 'Passed technical phone screening. Scheduling interview with team lead.',
            'applied_at' => '2026-03-06 14:15:00',
            'created_at' => '2026-03-06 14:15:00',
            'updated_at' => '2026-03-06 14:15:00'
        ]
    ];

    /**
     * Static in-memory storage array.
     */
    private static ?array $storage = null;
    private static bool $dbChecked = false;
    private static ?PDO $pdoConn = null;

    private static function db(): ?PDO {
        if (!self::$dbChecked) {
            self::$dbChecked = true;
            self::$pdoConn = function_exists('getDbConnection') ? getDbConnection() : null;
        }
        return self::$pdoConn;
    }

    private static function mapDbRow(array $row): array {
        return [
            'id'              => (int)$row['id'],
            'job_posting_id'  => (int)$row['job_posting_id'],
            'user_id'         => (int)$row['user_id'],
            'applicant_name'  => (string)$row['applicant_name'],
            'applicant_email' => (string)$row['applicant_email'],
            'resume_url'      => $row['resume_url'] ?? null,
            'cover_letter'    => $row['cover_letter'] ?? null,
            'portfolio_url'   => $row['portfolio_url'] ?? null,
            'status'          => (string)$row['status'],
            'feedback'        => $row['feedback'] ?? null,
            'applied_at'      => $row['applied_at'] ?? null,
            'created_at'      => $row['created_at'] ?? null,
            'updated_at'      => $row['updated_at'] ?? null,
        ];
    }

    public static function storageFilePath(): string {
        return __DIR__ . '/../database/storage/applications.json';
    }

    /**
     * Initialize and retrieve storage reference.
     */
    private static function initStorage(): void {
        if (self::$storage !== null) {
            return;
        }

        $file = self::storageFilePath();
        if (file_exists($file)) {
            $raw = @file_get_contents($file);
            if ($raw !== false && trim($raw) !== '') {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    self::$storage = array_values($decoded);
                    if (session_status() === PHP_SESSION_ACTIVE) {
                        $_SESSION['in_memory_applications'] = self::$storage;
                    }
                    return;
                }
            }
        }

        self::$storage = self::$defaultSeed;
        self::syncStorage();
    }

    /**
     * Persist storage state to disk JSON store and session if available.
     */
    private static function syncStorage(): void {
        $file = self::storageFilePath();
        $dir = dirname($file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        @file_put_contents(
            $file,
            json_encode(array_values(self::$storage ?? []), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            LOCK_EX
        );
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION['in_memory_applications'] = self::$storage;
        }
    }

    /**
     * Retrieve all applications, optionally filtered.
     */
    public static function all(array $filters = []): array {
        $pdo = self::db();
        if ($pdo !== null) {
            $sql = "SELECT * FROM `applications`";
            $where = [];
            $params = [];

            if (isset($filters['job_posting_id']) && $filters['job_posting_id'] !== '') {
                $where[] = "`job_posting_id` = :jid";
                $params[':jid'] = (int)$filters['job_posting_id'];
            }
            if (isset($filters['user_id']) && $filters['user_id'] !== '') {
                $where[] = "`user_id` = :uid";
                $params[':uid'] = (int)$filters['user_id'];
            }
            if (isset($filters['status']) && $filters['status'] !== '') {
                $where[] = "`status` = :status";
                $params[':status'] = $filters['status'];
            }

            if (!empty($where)) {
                $sql .= ' WHERE ' . implode(' AND ', $where);
            }
            $sql .= ' ORDER BY `id` ASC';

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            return array_values(array_map([self::class, 'mapDbRow'], $stmt->fetchAll()));
        }

        self::initStorage();
        $results = self::$storage;

        if (!empty($filters)) {
            $results = array_filter($results, function (array $app) use ($filters): bool {
                if (isset($filters['job_posting_id']) && (int)$app['job_posting_id'] !== (int)$filters['job_posting_id']) {
                    return false;
                }
                if (isset($filters['user_id']) && (int)$app['user_id'] !== (int)$filters['user_id']) {
                    return false;
                }
                if (isset($filters['status']) && $app['status'] !== $filters['status']) {
                    return false;
                }
                return true;
            });
        }

        return array_values($results);
    }

    /**
     * Find a single application by ID.
     */
    public static function findById(int $id): ?array {
        $pdo = self::db();
        if ($pdo !== null) {
            $stmt = $pdo->prepare("SELECT * FROM `applications` WHERE `id` = :id LIMIT 1");
            $stmt->execute([':id' => $id]);
            $row = $stmt->fetch();
            return $row !== false ? self::mapDbRow($row) : null;
        }

        self::initStorage();
        foreach (self::$storage as $app) {
            if ((int)$app['id'] === $id) {
                return $app;
            }
        }
        return null;
    }

    /**
     * Retrieve applications submitted for a specific job posting.
     */
    public static function findByJobPosting(int $jobPostingId): array {
        return self::all(['job_posting_id' => $jobPostingId]);
    }

    /**
     * Retrieve applications submitted by a specific user.
     */
    public static function findByUser(int $userId): array {
        return self::all(['user_id' => $userId]);
    }

    /**
     * Create a new application.
     *
     * @throws InvalidArgumentException
     */
    public static function create(array $data): array {
        self::initStorage();

        $jobId = isset($data['job_posting_id']) ? (int)$data['job_posting_id'] : 0;
        $userId = isset($data['user_id']) ? (int)$data['user_id'] : 0;
        $name = trim($data['applicant_name'] ?? '');
        $email = trim($data['applicant_email'] ?? '');
        $status = trim($data['status'] ?? 'submitted');

        if ($jobId <= 0) {
            throw new InvalidArgumentException('A valid job_posting_id is required.');
        }

        // Verify referenced JobPosting exists
        $job = JobPosting::findById($jobId);
        if ($job === null) {
            throw new InvalidArgumentException("Job posting with ID {$jobId} not found.");
        }

        // Auto-fill applicant details if user exists
        if ($userId > 0) {
            $user = User::findById($userId);
            if ($user !== null) {
                if ($name === '') {
                    $name = $user['first_name'] . ' ' . $user['last_name'];
                }
                if ($email === '') {
                    $email = $user['email'];
                }
            }
        }

        if ($name === '') {
            throw new InvalidArgumentException('Applicant name is required.');
        }
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('A valid applicant email address is required.');
        }
        if (!in_array($status, self::ALLOWED_STATUSES, true)) {
            throw new InvalidArgumentException('Invalid status. Allowed: ' . implode(', ', self::ALLOWED_STATUSES));
        }

        $pdo = self::db();
        if ($pdo !== null) {
            if ($userId > 0) {
                $dupStmt = $pdo->prepare("SELECT `id` FROM `applications` WHERE `job_posting_id` = :jid AND `user_id` = :uid LIMIT 1");
                $dupStmt->execute([':jid' => $jobId, ':uid' => $userId]);
                if ($dupStmt->fetch() !== false) {
                    throw new InvalidArgumentException('You have already submitted an application for this job posting.');
                }
            }

            try {
                $stmt = $pdo->prepare(
                    "INSERT INTO `applications` (`job_posting_id`, `user_id`, `applicant_name`, `applicant_email`, `resume_url`, `cover_letter`, `portfolio_url`, `status`, `feedback`)
                     VALUES (:jid, :uid, :aname, :aemail, :resume, :cover, :portfolio, :status, :feedback)"
                );
                $stmt->execute([
                    ':jid'       => $jobId,
                    ':uid'       => $userId,
                    ':aname'     => $name,
                    ':aemail'    => $email,
                    ':resume'    => trim($data['resume_url'] ?? '') ?: null,
                    ':cover'     => trim($data['cover_letter'] ?? '') ?: null,
                    ':portfolio' => trim($data['portfolio_url'] ?? '') ?: null,
                    ':status'    => $status,
                    ':feedback'  => trim($data['feedback'] ?? '') ?: null,
                ]);
            } catch (PDOException $e) {
                if ((string)$e->getCode() === '23000') {
                    throw new InvalidArgumentException('You have already submitted an application for this job posting.');
                }
                throw $e;
            }

            return self::findById((int)$pdo->lastInsertId()) ?? [];
        }

        // Enforce uniqueness constraint (user can only apply once to a job)
        if ($userId > 0) {
            foreach (self::$storage as $existing) {
                if ((int)$existing['job_posting_id'] === $jobId && (int)$existing['user_id'] === $userId) {
                    throw new InvalidArgumentException('You have already submitted an application for this job posting.');
                }
            }
        }

        $maxId = 0;
        foreach (self::$storage as $app) {
            if ((int)$app['id'] > $maxId) {
                $maxId = (int)$app['id'];
            }
        }
        $newId = $maxId + 1;
        $now = date('Y-m-d H:i:s');

        $newApp = [
            'id' => $newId,
            'job_posting_id' => $jobId,
            'user_id' => $userId,
            'applicant_name' => $name,
            'applicant_email' => $email,
            'resume_url' => trim($data['resume_url'] ?? '') ?: null,
            'cover_letter' => trim($data['cover_letter'] ?? '') ?: null,
            'portfolio_url' => trim($data['portfolio_url'] ?? '') ?: null,
            'status' => $status,
            'feedback' => trim($data['feedback'] ?? '') ?: null,
            'applied_at' => $now,
            'created_at' => $now,
            'updated_at' => $now
        ];

        self::$storage[] = $newApp;
        self::syncStorage();
        return $newApp;
    }

    /**
     * Update an application.
     */
    public static function update(int $id, array $data): ?array {
        $pdo = self::db();
        if ($pdo !== null) {
            $app = self::findById($id);
            if ($app === null) {
                return null;
            }
        } else {
            self::initStorage();

            $index = null;
            foreach (self::$storage as $i => $a) {
                if ((int)$a['id'] === $id) {
                    $index = $i;
                    break;
                }
            }
            if ($index === null) {
                return null;
            }

            $app = self::$storage[$index];
        }

        if (isset($data['status'])) {
            $val = trim($data['status']);
            if (!in_array($val, self::ALLOWED_STATUSES, true)) {
                throw new InvalidArgumentException('Invalid status. Allowed: ' . implode(', ', self::ALLOWED_STATUSES));
            }
            $app['status'] = $val;
        }
        if (isset($data['applicant_name'])) {
            $val = trim($data['applicant_name']);
            if ($val === '') {
                throw new InvalidArgumentException('Applicant name cannot be empty.');
            }
            $app['applicant_name'] = $val;
        }
        if (isset($data['applicant_email'])) {
            $val = trim($data['applicant_email']);
            if ($val === '' || !filter_var($val, FILTER_VALIDATE_EMAIL)) {
                throw new InvalidArgumentException('A valid applicant email is required.');
            }
            $app['applicant_email'] = $val;
        }
        if (isset($data['resume_url'])) {
            $app['resume_url'] = trim($data['resume_url']) ?: null;
        }
        if (isset($data['cover_letter'])) {
            $app['cover_letter'] = trim($data['cover_letter']) ?: null;
        }
        if (isset($data['portfolio_url'])) {
            $app['portfolio_url'] = trim($data['portfolio_url']) ?: null;
        }
        if (isset($data['feedback'])) {
            $app['feedback'] = trim($data['feedback']) ?: null;
        }

        if ($pdo !== null) {
            $stmt = $pdo->prepare(
                "UPDATE `applications` SET
                    `status` = :status,
                    `applicant_name` = :aname,
                    `applicant_email` = :aemail,
                    `resume_url` = :resume,
                    `cover_letter` = :cover,
                    `portfolio_url` = :portfolio,
                    `feedback` = :feedback
                 WHERE `id` = :id"
            );
            $stmt->execute([
                ':status'    => $app['status'],
                ':aname'     => $app['applicant_name'],
                ':aemail'    => $app['applicant_email'],
                ':resume'    => $app['resume_url'],
                ':cover'     => $app['cover_letter'],
                ':portfolio' => $app['portfolio_url'],
                ':feedback'  => $app['feedback'],
                ':id'        => $id,
            ]);
            return self::findById($id);
        }

        $app['updated_at'] = date('Y-m-d H:i:s');
        self::$storage[$index] = $app;
        self::syncStorage();
        return $app;
    }

    /**
     * Transition application status with optional recruiter feedback.
     */
    public static function updateStatus(int $id, string $status, ?string $feedback = null): ?array {
        $data = ['status' => $status];
        if ($feedback !== null) {
            $data['feedback'] = $feedback;
        }
        return self::update($id, $data);
    }

    /**
     * Delete an application by ID.
     */
    public static function delete(int $id): bool {
        $pdo = self::db();
        if ($pdo !== null) {
            $stmt = $pdo->prepare("DELETE FROM `applications` WHERE `id` = :id");
            $stmt->execute([':id' => $id]);
            return $stmt->rowCount() > 0;
        }

        self::initStorage();
        foreach (self::$storage as $index => $app) {
            if ((int)$app['id'] === $id) {
                unset(self::$storage[$index]);
                self::$storage = array_values(self::$storage);
                self::syncStorage();
                return true;
            }
        }
        return false;
    }

    /**
     * Count applications matching filters.
     */
    public static function count(array $filters = []): int {
        return count(self::all($filters));
    }

    /**
     * Reset storage to initial state (for testing).
     */
    public static function reset(): void {
        self::$storage = self::$defaultSeed;
        self::syncStorage();
    }

    // -------------------------------------------------------------
    // Domain Relationships
    // -------------------------------------------------------------

    /**
     * Relationship: BelongsTo JobPosting.
     */
    public static function jobPosting(int $applicationId): ?array {
        $app = self::findById($applicationId);
        if ($app === null) {
            return null;
        }
        return JobPosting::findById((int)$app['job_posting_id']);
    }

    /**
     * Relationship: BelongsTo User (the applicant).
     */
    public static function user(int $applicationId): ?array {
        $app = self::findById($applicationId);
        if ($app === null || empty($app['user_id'])) {
            return null;
        }
        return User::findById((int)$app['user_id']);
    }
}
