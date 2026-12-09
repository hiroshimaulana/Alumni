<?php
/**
 * Istanbul University MIS Alumni Portal
 * User Domain Model (Identity & Access Management)
 *
 * Supports:
 * - Fields: id, name, email (unique), passwordHash, role (STUDENT | ALUMNI | ADMIN),
 *   status (PENDING | APPROVED | REJECTED), studentId, department, graduationYear
 * - Persistent file-backed JSON repository (database/storage/users.json) + session sync
 *   for zero-DB local execution, plus optional MySQL synchronization.
 * - Automatic seeding of the default ADMIN account (status = APPROVED) from .env / config.
 */

require_once __DIR__ . '/../config/db.php';

class User {
    public const ALLOWED_ROLES = ['STUDENT', 'ALUMNI', 'ADMIN'];
    public const PUBLIC_REGISTRATION_ROLES = ['STUDENT', 'ALUMNI'];
    public const ALLOWED_STATUSES = ['PENDING', 'APPROVED', 'REJECTED'];

    /** Dummy bcrypt hash used for constant-time anti-enumeration checks when email is unknown. */
    private const DUMMY_BCRYPT_HASH = '$2y$10$wyntqim4KXj92kXjSFopsu95n48Z/LKB.jij6RfAT0KnvqhnuVto.';

    /** Precomputed bcrypt hashes for default local dev seed credentials. */
    private const DEFAULT_ADMIN_HASH   = '$2y$10$wyntqim4KXj92kXjSFopsu95n48Z/LKB.jij6RfAT0KnvqhnuVto.'; // AdminMis2026!
    private const DEFAULT_ALUMNI_HASH  = '$2y$10$jQaWUGPZTIh9fov0Xez7iunJJD1R1OLUc2tzIv6gsOyNltFK5X2ga'; // AlumniPass123!
    private const DEFAULT_STUDENT_HASH = '$2y$10$TulPk3dCw7c.YvjUz9Jr4eDs0b.JbcB.1JExVQXiuTw4oc9l9leAO'; // StudentPass123!

    private static ?array $storage = null;
    private static bool $dbChecked = false;
    private static ?PDO $pdoConn = null;
    private static ?bool $avatarColsExist = null;

    private static function db(): ?PDO {
        if (!self::$dbChecked) {
            self::$dbChecked = true;
            self::$pdoConn = function_exists('getDbConnection') ? getDbConnection() : null;
        }
        return self::$pdoConn;
    }

    private static function hasAvatarColumns(PDO $pdo): bool {
        if (self::$avatarColsExist !== null) {
            return self::$avatarColsExist;
        }
        try {
            $stmt = $pdo->query("SHOW COLUMNS FROM `users` LIKE 'avatar_url'");
            self::$avatarColsExist = $stmt !== false && $stmt->fetch() !== false;
        } catch (Throwable) {
            self::$avatarColsExist = false;
        }
        return self::$avatarColsExist;
    }

    private static function mapDbRow(array $row): array {
        $gradYear = isset($row['graduation_year']) && $row['graduation_year'] !== null ? (int)$row['graduation_year'] : null;
        return [
            'id'                        => (int)$row['id'],
            'name'                      => (string)$row['name'],
            'first_name'                => (string)$row['first_name'],
            'last_name'                 => (string)$row['last_name'],
            'email'                     => (string)$row['email'],
            'passwordHash'              => (string)($row['password_hash'] ?? ''),
            'password_hash'             => (string)($row['password_hash'] ?? ''),
            'role'                      => (string)$row['role'],
            'status'                    => (string)$row['status'],
            'studentId'                 => $row['student_id'] ?? null,
            'student_id'                => $row['student_id'] ?? null,
            'department'                => $row['department'] ?? null,
            'graduationYear'            => $gradYear,
            'graduation_year'           => $gradYear,
            'currentCompany'            => $row['current_company'] ?? null,
            'current_company'           => $row['current_company'] ?? null,
            'currentTitle'              => $row['current_title'] ?? null,
            'current_title'             => $row['current_title'] ?? null,
            'industry'                  => $row['industry'] ?? null,
            'location'                  => $row['location'] ?? null,
            'bio'                       => $row['bio'] ?? null,
            'linkedinUrl'               => $row['linkedin_url'] ?? null,
            'linkedin_url'              => $row['linkedin_url'] ?? null,
            'isAvailableForMentoring'   => isset($row['is_available_for_mentoring']) ? (int)(bool)$row['is_available_for_mentoring'] : 0,
            'is_available_for_mentoring' => isset($row['is_available_for_mentoring']) ? (int)(bool)$row['is_available_for_mentoring'] : 0,
            'avatarUrl'                 => $row['avatar_url'] ?? null,
            'avatar_url'                => $row['avatar_url'] ?? null,
            'avatarPublicId'            => $row['avatar_public_id'] ?? null,
            'avatar_public_id'          => $row['avatar_public_id'] ?? null,
            'is_verified'               => isset($row['is_verified']) ? (int)(bool)$row['is_verified'] : 0,
            'created_at'                => $row['created_at'] ?? null,
            'updated_at'                => $row['updated_at'] ?? null,
        ];
    }

    private static function syncAlumniProfileDb(PDO $pdo, int $userId, ?string $studentId, ?int $graduationYear, array $data): void {
        $stmt = $pdo->prepare(
            "INSERT INTO `alumni_profiles` (`user_id`, `student_id`, `graduation_year`, `current_company`, `current_title`, `industry`, `location`, `is_available_for_mentoring`, `bio`)
             VALUES (:uid, :sid, :gy, :comp, :title, :ind, :loc, :mentor, :bio)
             ON DUPLICATE KEY UPDATE
                `student_id` = VALUES(`student_id`),
                `graduation_year` = VALUES(`graduation_year`),
                `current_company` = VALUES(`current_company`),
                `current_title` = VALUES(`current_title`),
                `industry` = VALUES(`industry`),
                `location` = VALUES(`location`),
                `is_available_for_mentoring` = VALUES(`is_available_for_mentoring`),
                `bio` = VALUES(`bio`)"
        );
        $stmt->execute([
            ':uid'    => $userId,
            ':sid'    => $studentId,
            ':gy'     => $graduationYear ?? (int)date('Y'),
            ':comp'   => $data['currentCompany'] ?? $data['current_company'] ?? null,
            ':title'  => $data['currentTitle'] ?? $data['current_title'] ?? null,
            ':ind'    => $data['industry'] ?? null,
            ':loc'    => $data['location'] ?? null,
            ':mentor' => !empty($data['isAvailableForMentoring']) || !empty($data['is_available_for_mentoring']) ? 1 : 0,
            ':bio'    => $data['bio'] ?? null,
        ]);
    }

    /**
     * Path to persistent local JSON store so stateless HTTP / JWT calls share state.
     */
    public static function storageFilePath(): string {
        return __DIR__ . '/../database/storage/users.json';
    }

    /**
     * Load auth configuration (including default seeded admin credentials) from config/config.php.
     */
    public static function getAuthConfig(): array {
        $configPath = __DIR__ . '/../config/config.php';
        if (file_exists($configPath)) {
            $cfg = require $configPath;
            if (is_array($cfg) && isset($cfg['auth']) && is_array($cfg['auth'])) {
                return $cfg['auth'];
            }
        }
        return [
            'jwt_secret'     => getenv('JWT_SECRET') ?: 'iu-mis-alumni-portal-dev-jwt-secret-key-2026',
            'jwt_expires_in' => (int)(getenv('JWT_EXPIRES_IN') ?: 86400),
            'admin_name'     => getenv('ADMIN_NAME') ?: 'MIS Portal Admin',
            'admin_email'    => getenv('ADMIN_EMAIL') ?: 'admin@istanbul.edu.tr',
            'admin_password' => getenv('ADMIN_PASSWORD') ?: 'AdminMis2026!',
        ];
    }

    /**
     * Split a full name into [first_name, last_name] for backward-compatible views.
     */
    private static function splitName(string $fullName): array {
        $trimmed = trim(preg_replace('/\s+/', ' ', $fullName) ?? '');
        if ($trimmed === '') {
            return ['', ''];
        }
        $parts = explode(' ', $trimmed);
        if (count($parts) === 1) {
            return [$parts[0], $parts[0]];
        }
        $lastName = array_pop($parts);
        $firstName = implode(' ', $parts);
        return [$firstName, $lastName];
    }

    /**
     * Build the initial 5-record seed array, reading the default ADMIN from .env / config.
     */
    public static function buildDefaultSeed(): array {
        $authCfg = self::getAuthConfig();
        $adminName = trim((string)($authCfg['admin_name'] ?? 'MIS Portal Admin')) ?: 'MIS Portal Admin';
        $adminEmail = strtolower(trim((string)($authCfg['admin_email'] ?? 'admin@istanbul.edu.tr'))) ?: 'admin@istanbul.edu.tr';
        $adminPass = (string)($authCfg['admin_password'] ?? 'AdminMis2026!');

        $adminHash = ($adminPass === 'AdminMis2026!')
            ? self::DEFAULT_ADMIN_HASH
            : self::hashPassword($adminPass);

        [$adminFirst, $adminLast] = self::splitName($adminName);

        return [
            [
                'id'             => 1,
                'name'           => $adminName,
                'first_name'     => $adminFirst,
                'last_name'      => $adminLast,
                'email'          => $adminEmail,
                'passwordHash'   => $adminHash,
                'role'           => 'ADMIN',
                'status'         => 'APPROVED',
                'studentId'      => null,
                'department'     => 'Management Information Systems',
                'graduationYear' => null,
                'is_verified'    => 1,
                'created_at'     => '2026-01-10 09:00:00',
                'updated_at'     => '2026-01-10 09:00:00',
            ],
            [
                'id'             => 2,
                'name'           => 'Zeynep Kaya',
                'first_name'     => 'Zeynep',
                'last_name'      => 'Kaya',
                'email'          => 'alumni.zeynep@example.com',
                'passwordHash'   => self::DEFAULT_ALUMNI_HASH,
                'role'           => 'ALUMNI',
                'status'         => 'APPROVED',
                'studentId'      => '2014050102',
                'department'     => 'Management Information Systems',
                'graduationYear' => 2018,
                'currentCompany' => 'Garanti BBVA Technology',
                'currentTitle'   => 'Lead Business Analyst',
                'industry'       => 'FinTech / Banking',
                'location'       => 'Istanbul, Turkey',
                'bio'            => 'IU MIS 2018 graduate leading core banking digital transformation squads.',
                'linkedinUrl'    => 'https://linkedin.com/in/zeynepkaya',
                'isAvailableForMentoring' => 1,
                'is_verified'    => 1,
                'created_at'     => '2026-01-11 10:15:00',
                'updated_at'     => '2026-01-11 10:15:00',
            ],
            [
                'id'             => 3,
                'name'           => 'Mert Yılmaz',
                'first_name'     => 'Mert',
                'last_name'      => 'Yılmaz',
                'email'          => 'alumni.mert@example.com',
                'passwordHash'   => self::DEFAULT_ALUMNI_HASH,
                'role'           => 'ALUMNI',
                'status'         => 'APPROVED',
                'studentId'      => '2016050118',
                'department'     => 'Management Information Systems',
                'graduationYear' => 2020,
                'currentCompany' => 'Trendyol Group',
                'currentTitle'   => 'Senior Cloud Data Engineer',
                'industry'       => 'E-Commerce / Cloud',
                'location'       => 'Istanbul, Turkey',
                'bio'            => 'Building real-time Big Data and streaming analytics platforms. Happy to mentor MIS students.',
                'linkedinUrl'    => 'https://linkedin.com/in/mertyilmaz',
                'isAvailableForMentoring' => 1,
                'is_verified'    => 1,
                'created_at'     => '2026-01-15 11:30:00',
                'updated_at'     => '2026-01-15 11:30:00',
            ],
            [
                'id'             => 4,
                'name'           => 'Ayşe Öztürk',
                'first_name'     => 'Ayşe',
                'last_name'      => 'Öztürk',
                'email'          => 'student.ayse@ogr.iu.edu.tr',
                'passwordHash'   => self::DEFAULT_STUDENT_HASH,
                'role'           => 'STUDENT',
                'status'         => 'APPROVED',
                'studentId'      => '2023050044',
                'department'     => 'Management Information Systems',
                'graduationYear' => 2027,
                'is_verified'    => 1,
                'created_at'     => '2026-02-01 14:00:00',
                'updated_at'     => '2026-02-01 14:00:00',
            ],
            [
                'id'             => 5,
                'name'           => 'Can Aydın',
                'first_name'     => 'Can',
                'last_name'      => 'Aydın',
                'email'          => 'student.can@ogr.iu.edu.tr',
                'passwordHash'   => self::DEFAULT_STUDENT_HASH,
                'role'           => 'STUDENT',
                'status'         => 'PENDING',
                'studentId'      => '2024050089',
                'department'     => 'Management Information Systems',
                'graduationYear' => 2028,
                'is_verified'    => 0,
                'created_at'     => '2026-03-05 16:20:00',
                'updated_at'     => '2026-03-05 16:20:00',
            ],
        ];
    }

    /**
     * Canonical password hashing utility matching password_verify() in /api/login.
     */
    public static function hashPassword(string $plainPassword): string {
        return password_hash($plainPassword, PASSWORD_BCRYPT);
    }

    /**
     * Normalize a role value to canonical STUDENT | ALUMNI | ADMIN.
     */
    public static function normalizeRole(string $role, bool $allowAdminAliases = true): ?string {
        $upper = strtoupper(trim($role));
        if (in_array($upper, ['STUDENT', 'ALUMNI'], true)) {
            return $upper;
        }
        if ($upper === 'ADMIN') {
            return 'ADMIN';
        }
        if ($allowAdminAliases && in_array($upper, ['SUPER_ADMIN', 'FACULTY_ADMIN'], true)) {
            return 'ADMIN';
        }
        return null;
    }

    /**
     * Normalize an approval status value to canonical PENDING | APPROVED | REJECTED.
     */
    public static function normalizeStatus(string $status): ?string {
        $upper = strtoupper(trim($status));
        return in_array($upper, self::ALLOWED_STATUSES, true) ? $upper : null;
    }

    /**
     * Strip sensitive password fields before returning user records externally.
     */
    public static function sanitize(array $user): array {
        unset($user['passwordHash'], $user['password_hash']);
        // Keep camelCase & snake_case aliases aligned for both API and HTML views
        $user['name'] = $user['name'] ?? trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? ''));
        if (empty($user['first_name']) || empty($user['last_name'])) {
            [$fn, $ln] = self::splitName($user['name']);
            $user['first_name'] = $user['first_name'] ?: $fn;
            $user['last_name']  = $user['last_name'] ?: $ln;
        }
        $user['studentId']      = $user['studentId'] ?? ($user['student_id'] ?? null);
        $user['student_id']     = $user['studentId'];
        $user['graduationYear'] = isset($user['graduationYear']) && $user['graduationYear'] !== null
            ? (int)$user['graduationYear']
            : (isset($user['graduation_year']) && $user['graduation_year'] !== null ? (int)$user['graduation_year'] : null);
        $user['graduation_year'] = $user['graduationYear'];
        $user['department']      = $user['department'] ?? null;
        $user['currentCompany']  = $user['currentCompany'] ?? ($user['current_company'] ?? null);
        $user['current_company'] = $user['currentCompany'];
        $user['currentTitle']    = $user['currentTitle'] ?? ($user['current_title'] ?? null);
        $user['current_title']   = $user['currentTitle'];
        $user['industry']        = $user['industry'] ?? null;
        $user['location']        = $user['location'] ?? null;
        $user['bio']             = $user['bio'] ?? null;
        $user['linkedinUrl']     = $user['linkedinUrl'] ?? ($user['linkedin_url'] ?? null);
        $user['linkedin_url']    = $user['linkedinUrl'];
        $user['isAvailableForMentoring'] = isset($user['isAvailableForMentoring'])
            ? (int)(bool)$user['isAvailableForMentoring']
            : (isset($user['is_available_for_mentoring']) ? (int)(bool)$user['is_available_for_mentoring'] : 0);
        $user['is_available_for_mentoring'] = $user['isAvailableForMentoring'];
        $user['avatarUrl']        = $user['avatarUrl'] ?? ($user['avatar_url'] ?? null);
        $user['avatar_url']       = $user['avatarUrl'];
        $user['avatarPublicId']   = $user['avatarPublicId'] ?? ($user['avatar_public_id'] ?? null);
        $user['avatar_public_id'] = $user['avatarPublicId'];
        $user['status']          = $user['status'] ?? (!empty($user['is_verified']) ? 'APPROVED' : 'PENDING');
        $user['is_verified']     = ($user['status'] === 'APPROVED') ? 1 : 0;
        return $user;
    }

    /**
     * Initialize storage from persistent JSON file (or seed it on first run).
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
                        $_SESSION['in_memory_users'] = self::$storage;
                    }
                    return;
                }
            }
        }

        self::$storage = self::buildDefaultSeed();
        self::syncStorage();
    }

    /**
     * Persist storage to disk JSON store and active session.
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
            $_SESSION['in_memory_users'] = self::$storage;
        }
    }

    /**
     * Ensure the default ADMIN user from .env / config exists with role = ADMIN and status = APPROVED.
     */
    public static function seedDefaultAdmin(): array {
        $authCfg = self::getAuthConfig();
        $adminName = trim((string)($authCfg['admin_name'] ?? 'MIS Portal Admin')) ?: 'MIS Portal Admin';
        $adminEmail = strtolower(trim((string)($authCfg['admin_email'] ?? 'admin@istanbul.edu.tr'))) ?: 'admin@istanbul.edu.tr';
        $adminPass = (string)($authCfg['admin_password'] ?? 'AdminMis2026!');

        $hash = ($adminPass === 'AdminMis2026!')
            ? self::DEFAULT_ADMIN_HASH
            : self::hashPassword($adminPass);

        [$firstName, $lastName] = self::splitName($adminName);

        if (self::db() !== null) {
            $existing = self::findRawByEmail($adminEmail);
            if ($existing !== null) {
                return self::update((int)$existing['id'], [
                    'name'         => $adminName,
                    'first_name'   => $firstName,
                    'last_name'    => $lastName,
                    'passwordHash' => $hash,
                    'role'         => 'ADMIN',
                    'status'       => 'APPROVED',
                ]);
            }
            return self::create([
                'name'         => $adminName,
                'email'        => $adminEmail,
                'passwordHash' => $hash,
                'role'         => 'ADMIN',
                'status'       => 'APPROVED',
                'department'   => 'Management Information Systems',
            ]);
        }

        self::initStorage();
        $now = date('Y-m-d H:i:s');

        foreach (self::$storage as $i => $user) {
            if (strtolower($user['email']) === $adminEmail) {
                self::$storage[$i]['name']         = $adminName;
                self::$storage[$i]['first_name']   = $firstName;
                self::$storage[$i]['last_name']    = $lastName;
                self::$storage[$i]['passwordHash'] = $hash;
                self::$storage[$i]['role']         = 'ADMIN';
                self::$storage[$i]['status']       = 'APPROVED';
                self::$storage[$i]['is_verified']  = 1;
                self::$storage[$i]['updated_at']   = $now;
                self::syncStorage();
                return self::sanitize(self::$storage[$i]);
            }
        }

        return self::create([
            'name'           => $adminName,
            'email'          => $adminEmail,
            'passwordHash'   => $hash,
            'role'           => 'ADMIN',
            'status'         => 'APPROVED',
            'department'     => 'Management Information Systems',
        ]);
    }

    /**
     * Retrieve all users (sanitized), optionally filtered by status, role, or search query.
     */
    public static function all(array $filters = []): array {
        $pdo = self::db();
        if ($pdo !== null) {
            $sql = "SELECT u.*, ap.current_company, ap.current_title, ap.industry, ap.location, ap.is_available_for_mentoring, ap.bio
                    FROM `users` u
                    LEFT JOIN `alumni_profiles` ap ON ap.user_id = u.id";
            $where = [];
            $params = [];

            if (!empty($filters['status'])) {
                $where[] = "UPPER(u.status) = :status";
                $params[':status'] = strtoupper(trim((string)$filters['status']));
            }
            if (!empty($filters['role'])) {
                $where[] = "UPPER(u.role) = :role";
                $params[':role'] = strtoupper(trim((string)$filters['role']));
            }
            if (!empty($filters['search'])) {
                $like = '%' . strtolower(trim((string)$filters['search'])) . '%';
                $where[] = "(LOWER(u.name) LIKE :q1 OR LOWER(u.email) LIKE :q2 OR LOWER(COALESCE(u.student_id, '')) LIKE :q3 OR LOWER(COALESCE(u.department, '')) LIKE :q4)";
                $params[':q1'] = $like;
                $params[':q2'] = $like;
                $params[':q3'] = $like;
                $params[':q4'] = $like;
            }

            if (!empty($where)) {
                $sql .= ' WHERE ' . implode(' AND ', $where);
            }
            $sql .= ' ORDER BY u.id ASC';

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $rows = $stmt->fetchAll();
            return array_values(array_map(fn(array $r): array => self::sanitize(self::mapDbRow($r)), $rows));
        }

        self::initStorage();
        $results = self::$storage;

        if (!empty($filters)) {
            $results = array_filter($results, function (array $user) use ($filters): bool {
                if (!empty($filters['status'])) {
                    if (strtoupper((string)($user['status'] ?? '')) !== strtoupper(trim((string)$filters['status']))) {
                        return false;
                    }
                }
                if (!empty($filters['role'])) {
                    if (strtoupper((string)($user['role'] ?? '')) !== strtoupper(trim((string)$filters['role']))) {
                        return false;
                    }
                }
                if (!empty($filters['search'])) {
                    $term = strtolower(trim((string)$filters['search']));
                    $haystack = strtolower(
                        ($user['name'] ?? '') . ' ' .
                        ($user['email'] ?? '') . ' ' .
                        ($user['studentId'] ?? '') . ' ' .
                        ($user['department'] ?? '')
                    );
                    if (!str_contains($haystack, $term)) {
                        return false;
                    }
                }
                return true;
            });
        }

        return array_values(array_map([self::class, 'sanitize'], $results));
    }

    /**
     * Find a single sanitized user by ID.
     */
    public static function findById(int $id): ?array {
        $raw = self::findRawById($id);
        return $raw !== null ? self::sanitize($raw) : null;
    }

    /**
     * Find raw internal user record (including passwordHash) by ID.
     */
    public static function findRawById(int $id): ?array {
        $pdo = self::db();
        if ($pdo !== null) {
            $stmt = $pdo->prepare(
                "SELECT u.*, ap.current_company, ap.current_title, ap.industry, ap.location, ap.is_available_for_mentoring, ap.bio
                 FROM `users` u
                 LEFT JOIN `alumni_profiles` ap ON ap.user_id = u.id
                 WHERE u.id = :id LIMIT 1"
            );
            $stmt->execute([':id' => $id]);
            $row = $stmt->fetch();
            return $row !== false ? self::mapDbRow($row) : null;
        }

        self::initStorage();
        foreach (self::$storage as $user) {
            if ((int)$user['id'] === $id) {
                return $user;
            }
        }
        return null;
    }

    /**
     * Find a single sanitized user by email address (case-insensitive).
     */
    public static function findByEmail(string $email): ?array {
        $raw = self::findRawByEmail($email);
        return $raw !== null ? self::sanitize($raw) : null;
    }

    /**
     * Find raw internal user record (including passwordHash) by email address.
     */
    public static function findRawByEmail(string $email): ?array {
        $normalizedEmail = strtolower(trim($email));
        if ($normalizedEmail === '') {
            return null;
        }

        $pdo = self::db();
        if ($pdo !== null) {
            $stmt = $pdo->prepare(
                "SELECT u.*, ap.current_company, ap.current_title, ap.industry, ap.location, ap.is_available_for_mentoring, ap.bio
                 FROM `users` u
                 LEFT JOIN `alumni_profiles` ap ON ap.user_id = u.id
                 WHERE LOWER(u.email) = :email LIMIT 1"
            );
            $stmt->execute([':email' => $normalizedEmail]);
            $row = $stmt->fetch();
            return $row !== false ? self::mapDbRow($row) : null;
        }

        self::initStorage();
        foreach (self::$storage as $user) {
            if (strtolower((string)$user['email']) === $normalizedEmail) {
                return $user;
            }
        }
        return null;
    }

    /**
     * Constant-time credential verification against stored passwordHash.
     * Runs a dummy bcrypt check when user is null to prevent timing-based email enumeration.
     *
     * @return array|null Sanitized user array if email + password match, null otherwise.
     */
    public static function verifyCredentials(string $email, string $plainPassword): ?array {
        $rawUser = self::findRawByEmail($email);
        if ($rawUser === null) {
            password_verify($plainPassword, self::DUMMY_BCRYPT_HASH);
            return null;
        }

        $hash = $rawUser['passwordHash'] ?? $rawUser['password_hash'] ?? '';
        if ($hash === '' || !password_verify($plainPassword, $hash)) {
            return null;
        }

        return self::sanitize($rawUser);
    }

    /**
     * Create a new user record.
     *
     * @throws InvalidArgumentException On validation or uniqueness errors.
     */
    public static function create(array $data): array {
        self::initStorage();

        $email = strtolower(trim((string)($data['email'] ?? '')));
        $fullName = trim((string)($data['name'] ?? ''));
        $firstName = trim((string)($data['first_name'] ?? ''));
        $lastName = trim((string)($data['last_name'] ?? ''));

        if ($fullName === '' && ($firstName !== '' || $lastName !== '')) {
            $fullName = trim($firstName . ' ' . $lastName);
        }
        if ($fullName !== '' && ($firstName === '' || $lastName === '')) {
            [$derivedFirst, $derivedLast] = self::splitName($fullName);
            $firstName = $firstName !== '' ? $firstName : $derivedFirst;
            $lastName  = $lastName !== '' ? $lastName : $derivedLast;
        }

        if ($fullName === '') {
            throw new InvalidArgumentException('Full name is required.');
        }

        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('A valid email address is required.');
        }

        $rawRole = (string)($data['role'] ?? 'ALUMNI');
        $role = self::normalizeRole($rawRole, true);
        if ($role === null) {
            throw new InvalidArgumentException('Invalid role specified. Allowed roles: ' . implode(', ', self::ALLOWED_ROLES));
        }

        if (isset($data['status']) && trim((string)$data['status']) !== '') {
            $status = self::normalizeStatus((string)$data['status']);
            if ($status === null) {
                throw new InvalidArgumentException('Invalid status specified. Allowed statuses: ' . implode(', ', self::ALLOWED_STATUSES));
            }
        } elseif (array_key_exists('is_verified', $data)) {
            $status = !empty($data['is_verified']) ? 'APPROVED' : 'PENDING';
        } else {
            $status = ($role === 'ADMIN') ? 'APPROVED' : 'PENDING';
        }

        if (self::findRawByEmail($email) !== null) {
            throw new InvalidArgumentException('A user with this email address already exists.');
        }

        $studentId = isset($data['studentId']) ? trim((string)$data['studentId']) : (isset($data['student_id']) ? trim((string)$data['student_id']) : '');
        $studentId = $studentId !== '' ? $studentId : null;

        $department = isset($data['department']) ? trim((string)$data['department']) : '';
        $department = $department !== '' ? $department : null;

        $gradYearRaw = $data['graduationYear'] ?? $data['graduation_year'] ?? null;
        $graduationYear = null;
        if ($gradYearRaw !== null && trim((string)$gradYearRaw) !== '') {
            if (!is_numeric($gradYearRaw) || (int)$gradYearRaw < 1950 || (int)$gradYearRaw > 2100) {
                throw new InvalidArgumentException('Graduation year must be a valid 4-digit year between 1950 and 2100.');
            }
            $graduationYear = (int)$gradYearRaw;
        }

        if (!empty($data['passwordHash'])) {
            $passwordHash = (string)$data['passwordHash'];
        } elseif (!empty($data['password_hash'])) {
            $passwordHash = (string)$data['password_hash'];
        } elseif (isset($data['password']) && (string)$data['password'] !== '') {
            $passwordHash = self::hashPassword((string)$data['password']);
        } else {
            // Admin/web-created records without an explicit password receive a non-empty random hash
            $passwordHash = self::hashPassword(bin2hex(random_bytes(16)));
        }

        $pdo = self::db();
        if ($pdo !== null) {
            $avatarUrl = isset($data['avatarUrl']) || isset($data['avatar_url'])
                ? (trim((string)($data['avatarUrl'] ?? $data['avatar_url'] ?? '')) ?: null)
                : null;
            $avatarPublicId = isset($data['avatarPublicId']) || isset($data['avatar_public_id'])
                ? (trim((string)($data['avatarPublicId'] ?? $data['avatar_public_id'] ?? '')) ?: null)
                : null;
            $isVerified = ($status === 'APPROVED') ? 1 : 0;

            try {
                if (self::hasAvatarColumns($pdo)) {
                    $stmt = $pdo->prepare(
                        "INSERT INTO `users` (`name`, `first_name`, `last_name`, `email`, `password_hash`, `role`, `status`, `student_id`, `department`, `graduation_year`, `avatar_url`, `avatar_public_id`, `is_verified`)
                         VALUES (:name, :fn, :ln, :email, :phash, :role, :status, :sid, :dept, :gy, :aurl, :apid, :verified)"
                    );
                    $stmt->execute([
                        ':name'     => $fullName,
                        ':fn'       => $firstName,
                        ':ln'       => $lastName,
                        ':email'    => $email,
                        ':phash'    => $passwordHash,
                        ':role'     => $role,
                        ':status'   => $status,
                        ':sid'      => $studentId,
                        ':dept'     => $department,
                        ':gy'       => $graduationYear,
                        ':aurl'     => $avatarUrl,
                        ':apid'     => $avatarPublicId,
                        ':verified' => $isVerified,
                    ]);
                } else {
                    $stmt = $pdo->prepare(
                        "INSERT INTO `users` (`name`, `first_name`, `last_name`, `email`, `password_hash`, `role`, `status`, `student_id`, `department`, `graduation_year`, `is_verified`)
                         VALUES (:name, :fn, :ln, :email, :phash, :role, :status, :sid, :dept, :gy, :verified)"
                    );
                    $stmt->execute([
                        ':name'     => $fullName,
                        ':fn'       => $firstName,
                        ':ln'       => $lastName,
                        ':email'    => $email,
                        ':phash'    => $passwordHash,
                        ':role'     => $role,
                        ':status'   => $status,
                        ':sid'      => $studentId,
                        ':dept'     => $department,
                        ':gy'       => $graduationYear,
                        ':verified' => $isVerified,
                    ]);
                }
            } catch (PDOException $e) {
                if ((string)$e->getCode() === '23000') {
                    throw new InvalidArgumentException('A user with this email address already exists.');
                }
                throw $e;
            }

            $newId = (int)$pdo->lastInsertId();
            $hasProfileData = isset($data['currentCompany']) || isset($data['current_company'])
                || isset($data['currentTitle']) || isset($data['current_title'])
                || isset($data['industry']) || isset($data['location'])
                || isset($data['bio']) || !empty($data['isAvailableForMentoring']) || !empty($data['is_available_for_mentoring']);
            if ($hasProfileData || $role === 'ALUMNI') {
                self::syncAlumniProfileDb($pdo, $newId, $studentId, $graduationYear, $data);
            }

            return self::findById($newId) ?? [];
        }

        $maxId = 0;
        foreach (self::$storage as $user) {
            if ((int)$user['id'] > $maxId) {
                $maxId = (int)$user['id'];
            }
        }
        $newId = $maxId + 1;
        $now = date('Y-m-d H:i:s');

        $newUser = [
            'id'             => $newId,
            'name'           => $fullName,
            'first_name'     => $firstName,
            'last_name'      => $lastName,
            'email'          => $email,
            'passwordHash'   => $passwordHash,
            'role'           => $role,
            'status'         => $status,
            'studentId'      => $studentId,
            'department'     => $department,
            'graduationYear' => $graduationYear,
            'currentCompany' => isset($data['currentCompany']) || isset($data['current_company'])
                ? (trim((string)($data['currentCompany'] ?? $data['current_company'])) ?: null)
                : null,
            'currentTitle'   => isset($data['currentTitle']) || isset($data['current_title'])
                ? (trim((string)($data['currentTitle'] ?? $data['current_title'])) ?: null)
                : null,
            'industry'       => isset($data['industry']) ? (trim((string)$data['industry']) ?: null) : null,
            'location'       => isset($data['location']) ? (trim((string)$data['location']) ?: null) : null,
            'bio'            => isset($data['bio']) ? (trim((string)$data['bio']) ?: null) : null,
            'linkedinUrl'    => isset($data['linkedinUrl']) || isset($data['linkedin_url'])
                ? (trim((string)($data['linkedinUrl'] ?? $data['linkedin_url'])) ?: null)
                : null,
            'isAvailableForMentoring' => !empty($data['isAvailableForMentoring']) || !empty($data['is_available_for_mentoring']) ? 1 : 0,
            'avatarUrl'      => isset($data['avatarUrl']) || isset($data['avatar_url'])
                ? (trim((string)($data['avatarUrl'] ?? $data['avatar_url'] ?? '')) ?: null)
                : null,
            'avatarPublicId' => isset($data['avatarPublicId']) || isset($data['avatar_public_id'])
                ? (trim((string)($data['avatarPublicId'] ?? $data['avatar_public_id'] ?? '')) ?: null)
                : null,
            'is_verified'    => ($status === 'APPROVED') ? 1 : 0,
            'created_at'     => $now,
            'updated_at'     => $now,
        ];

        self::$storage[] = $newUser;
        self::syncStorage();

        return self::sanitize($newUser);
    }

    /**
     * Update an existing user by ID.
     *
     * @throws InvalidArgumentException On validation failure.
     */
    public static function update(int $id, array $data): ?array {
        $pdo = self::db();
        if ($pdo !== null) {
            $user = self::findRawById($id);
            if ($user === null) {
                return null;
            }
        } else {
            self::initStorage();

            $targetIndex = null;
            foreach (self::$storage as $index => $u) {
                if ((int)$u['id'] === $id) {
                    $targetIndex = $index;
                    break;
                }
            }

            if ($targetIndex === null) {
                return null;
            }

            $user = self::$storage[$targetIndex];
        }

        if (isset($data['email'])) {
            $email = strtolower(trim((string)$data['email']));
            if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new InvalidArgumentException('A valid email address is required.');
            }
            $existing = self::findRawByEmail($email);
            if ($existing !== null && (int)$existing['id'] !== $id) {
                throw new InvalidArgumentException('A user with this email address already exists.');
            }
            $user['email'] = $email;
        }

        if (isset($data['name'])) {
            $name = trim((string)$data['name']);
            if ($name === '') {
                throw new InvalidArgumentException('Full name cannot be empty.');
            }
            $user['name'] = $name;
            [$fn, $ln] = self::splitName($name);
            $user['first_name'] = $fn;
            $user['last_name']  = $ln;
        } else {
            $nameChanged = false;
            if (isset($data['first_name'])) {
                $firstName = trim((string)$data['first_name']);
                if ($firstName === '') {
                    throw new InvalidArgumentException('First name cannot be empty.');
                }
                $user['first_name'] = $firstName;
                $nameChanged = true;
            }
            if (isset($data['last_name'])) {
                $lastName = trim((string)$data['last_name']);
                if ($lastName === '') {
                    throw new InvalidArgumentException('Last name cannot be empty.');
                }
                $user['last_name'] = $lastName;
                $nameChanged = true;
            }
            if ($nameChanged) {
                $user['name'] = trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? ''));
            }
        }

        if (isset($data['role'])) {
            $role = self::normalizeRole((string)$data['role'], true);
            if ($role === null) {
                throw new InvalidArgumentException('Invalid role specified. Allowed roles: ' . implode(', ', self::ALLOWED_ROLES));
            }
            $user['role'] = $role;
        }

        if (isset($data['status'])) {
            $status = self::normalizeStatus((string)$data['status']);
            if ($status === null) {
                throw new InvalidArgumentException('Invalid status specified. Allowed statuses: ' . implode(', ', self::ALLOWED_STATUSES));
            }
            $user['status'] = $status;
            $user['is_verified'] = ($status === 'APPROVED') ? 1 : 0;
        } elseif (isset($data['is_verified'])) {
            $verified = (int)(bool)$data['is_verified'];
            $user['is_verified'] = $verified;
            $user['status'] = $verified ? 'APPROVED' : 'PENDING';
        }

        if (array_key_exists('studentId', $data) || array_key_exists('student_id', $data)) {
            $sid = trim((string)($data['studentId'] ?? $data['student_id'] ?? ''));
            $user['studentId'] = $sid !== '' ? $sid : null;
        }

        if (array_key_exists('department', $data)) {
            $dept = trim((string)($data['department'] ?? ''));
            $user['department'] = $dept !== '' ? $dept : null;
        }

        if (array_key_exists('currentCompany', $data) || array_key_exists('current_company', $data)) {
            $val = trim((string)($data['currentCompany'] ?? $data['current_company'] ?? ''));
            $user['currentCompany'] = $val !== '' ? $val : null;
        }
        if (array_key_exists('currentTitle', $data) || array_key_exists('current_title', $data)) {
            $val = trim((string)($data['currentTitle'] ?? $data['current_title'] ?? ''));
            $user['currentTitle'] = $val !== '' ? $val : null;
        }
        if (array_key_exists('industry', $data)) {
            $val = trim((string)($data['industry'] ?? ''));
            $user['industry'] = $val !== '' ? $val : null;
        }
        if (array_key_exists('location', $data)) {
            $val = trim((string)($data['location'] ?? ''));
            $user['location'] = $val !== '' ? $val : null;
        }
        if (array_key_exists('bio', $data)) {
            $val = trim((string)($data['bio'] ?? ''));
            $user['bio'] = $val !== '' ? $val : null;
        }
        if (array_key_exists('linkedinUrl', $data) || array_key_exists('linkedin_url', $data)) {
            $val = trim((string)($data['linkedinUrl'] ?? $data['linkedin_url'] ?? ''));
            $user['linkedinUrl'] = $val !== '' ? $val : null;
        }
        if (array_key_exists('isAvailableForMentoring', $data) || array_key_exists('is_available_for_mentoring', $data)) {
            $rawMentor = $data['isAvailableForMentoring'] ?? $data['is_available_for_mentoring'] ?? 0;
            $user['isAvailableForMentoring'] = !empty($rawMentor) ? 1 : 0;
        }
        if (array_key_exists('avatarUrl', $data) || array_key_exists('avatar_url', $data)) {
            $val = trim((string)($data['avatarUrl'] ?? $data['avatar_url'] ?? ''));
            $user['avatarUrl'] = $val !== '' ? $val : null;
        }
        if (array_key_exists('avatarPublicId', $data) || array_key_exists('avatar_public_id', $data)) {
            $val = trim((string)($data['avatarPublicId'] ?? $data['avatar_public_id'] ?? ''));
            $user['avatarPublicId'] = $val !== '' ? $val : null;
        }

        if (array_key_exists('graduationYear', $data) || array_key_exists('graduation_year', $data)) {
            $gy = $data['graduationYear'] ?? $data['graduation_year'] ?? null;
            if ($gy === null || trim((string)$gy) === '') {
                $user['graduationYear'] = null;
            } else {
                if (!is_numeric($gy) || (int)$gy < 1950 || (int)$gy > 2100) {
                    throw new InvalidArgumentException('Graduation year must be a valid 4-digit year between 1950 and 2100.');
                }
                $user['graduationYear'] = (int)$gy;
            }
        }

        if (isset($data['password']) && trim((string)$data['password']) !== '') {
            if (strlen((string)$data['password']) < 6) {
                throw new InvalidArgumentException('Password must be at least 6 characters.');
            }
            $user['passwordHash'] = self::hashPassword((string)$data['password']);
        } elseif (!empty($data['passwordHash'])) {
            $user['passwordHash'] = (string)$data['passwordHash'];
        }

        if ($pdo !== null) {
            if (self::hasAvatarColumns($pdo)) {
                $stmt = $pdo->prepare(
                    "UPDATE `users` SET
                        `name` = :name,
                        `first_name` = :fn,
                        `last_name` = :ln,
                        `email` = :email,
                        `password_hash` = :phash,
                        `role` = :role,
                        `status` = :status,
                        `student_id` = :sid,
                        `department` = :dept,
                        `graduation_year` = :gy,
                        `avatar_url` = :aurl,
                        `avatar_public_id` = :apid,
                        `is_verified` = :verified
                     WHERE `id` = :id"
                );
                $stmt->execute([
                    ':name'     => $user['name'],
                    ':fn'       => $user['first_name'],
                    ':ln'       => $user['last_name'],
                    ':email'    => $user['email'],
                    ':phash'    => $user['passwordHash'] ?? $user['password_hash'] ?? '',
                    ':role'     => $user['role'],
                    ':status'   => $user['status'],
                    ':sid'      => $user['studentId'] ?? $user['student_id'] ?? null,
                    ':dept'     => $user['department'] ?? null,
                    ':gy'       => $user['graduationYear'] ?? $user['graduation_year'] ?? null,
                    ':aurl'     => $user['avatarUrl'] ?? $user['avatar_url'] ?? null,
                    ':apid'     => $user['avatarPublicId'] ?? $user['avatar_public_id'] ?? null,
                    ':verified' => (int)($user['is_verified'] ?? 0),
                    ':id'       => $id,
                ]);
            } else {
                $stmt = $pdo->prepare(
                    "UPDATE `users` SET
                        `name` = :name,
                        `first_name` = :fn,
                        `last_name` = :ln,
                        `email` = :email,
                        `password_hash` = :phash,
                        `role` = :role,
                        `status` = :status,
                        `student_id` = :sid,
                        `department` = :dept,
                        `graduation_year` = :gy,
                        `is_verified` = :verified
                     WHERE `id` = :id"
                );
                $stmt->execute([
                    ':name'     => $user['name'],
                    ':fn'       => $user['first_name'],
                    ':ln'       => $user['last_name'],
                    ':email'    => $user['email'],
                    ':phash'    => $user['passwordHash'] ?? $user['password_hash'] ?? '',
                    ':role'     => $user['role'],
                    ':status'   => $user['status'],
                    ':sid'      => $user['studentId'] ?? $user['student_id'] ?? null,
                    ':dept'     => $user['department'] ?? null,
                    ':gy'       => $user['graduationYear'] ?? $user['graduation_year'] ?? null,
                    ':verified' => (int)($user['is_verified'] ?? 0),
                    ':id'       => $id,
                ]);
            }

            $touchedProfile = array_key_exists('currentCompany', $data) || array_key_exists('current_company', $data)
                || array_key_exists('currentTitle', $data) || array_key_exists('current_title', $data)
                || array_key_exists('industry', $data) || array_key_exists('location', $data)
                || array_key_exists('bio', $data)
                || array_key_exists('isAvailableForMentoring', $data) || array_key_exists('is_available_for_mentoring', $data);
            if ($touchedProfile) {
                self::syncAlumniProfileDb(
                    $pdo,
                    $id,
                    $user['studentId'] ?? $user['student_id'] ?? null,
                    isset($user['graduationYear']) ? (int)$user['graduationYear'] : null,
                    $user
                );
            }

            return self::findById($id);
        }

        $user['updated_at'] = date('Y-m-d H:i:s');
        self::$storage[$targetIndex] = $user;
        self::syncStorage();

        return self::sanitize($user);
    }

    /**
     * Idempotently create or update a user matched by case-insensitive email.
     *
     * @return array{action: string, user: array}
     */
    public static function upsertByEmail(string $email, array $data): array {
        $normalizedEmail = strtolower(trim($email));
        $payload = array_merge($data, ['email' => $normalizedEmail]);

        $existing = self::findRawByEmail($normalizedEmail);
        if ($existing !== null) {
            $updated = self::update((int)$existing['id'], $payload);
            return [
                'action' => 'updated',
                'user'   => $updated,
            ];
        }

        $created = self::create($payload);
        return [
            'action' => 'created',
            'user'   => $created,
        ];
    }

    /**
     * Update only the approval status (PENDING | APPROVED | REJECTED) of a user.
     */
    public static function updateStatus(int $id, string $status): ?array {
        return self::update($id, ['status' => $status]);
    }

    /**
     * Delete a user by ID.
     */
    public static function delete(int $id): bool {
        $pdo = self::db();
        if ($pdo !== null) {
            $stmt = $pdo->prepare("DELETE FROM `users` WHERE `id` = :id");
            $stmt->execute([':id' => $id]);
            return $stmt->rowCount() > 0;
        }

        self::initStorage();

        foreach (self::$storage as $index => $user) {
            if ((int)$user['id'] === $id) {
                unset(self::$storage[$index]);
                self::$storage = array_values(self::$storage);
                self::syncStorage();
                return true;
            }
        }

        return false;
    }

    /**
     * Count users matching optional filters.
     */
    public static function count(array $filters = []): int {
        return count(self::all($filters));
    }

    /**
     * Reload in-memory cache from persistent disk storage.
     */
    public static function reload(): void {
        self::$storage = null;
        self::initStorage();
    }

    /**
     * Reset storage to clean initial seed state (including .env default ADMIN).
     */
    public static function reset(): void {
        self::$storage = self::buildDefaultSeed();
        self::syncStorage();
    }

    private static function passwordResetStorePath(): string {
        return __DIR__ . '/../database/storage/password_resets.json';
    }

    private static function loadPasswordResets(): array {
        $path = self::passwordResetStorePath();
        if (!file_exists($path)) {
            return [];
        }
        $raw = @file_get_contents($path);
        $decoded = $raw ? json_decode($raw, true) : null;
        if (!is_array($decoded)) {
            return [];
        }
        $now = time();
        return array_values(array_filter($decoded, static function ($entry) use ($now): bool {
            return is_array($entry) && (int)($entry['expiresAt'] ?? 0) >= $now;
        }));
    }

    private static function savePasswordResets(array $entries): void {
        $path = self::passwordResetStorePath();
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        @file_put_contents($path, json_encode(array_values($entries), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);
    }

    public static function createPasswordResetToken(string $email, int $ttlSeconds = 3600): ?array {
        $user = self::findByEmail($email);
        if ($user === null) {
            return null;
        }
        $rawToken = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $rawToken);
        $userId = (int)$user['id'];

        $entries = array_values(array_filter(self::loadPasswordResets(), static function ($entry) use ($userId): bool {
            return (int)($entry['userId'] ?? 0) !== $userId;
        }));

        $entries[] = [
            'userId'    => $userId,
            'email'     => $user['email'],
            'tokenHash' => $tokenHash,
            'expiresAt' => time() + $ttlSeconds,
            'createdAt' => date('Y-m-d H:i:s'),
        ];
        self::savePasswordResets($entries);

        return [
            'token'     => $rawToken,
            'user'      => $user,
            'expiresIn' => $ttlSeconds,
        ];
    }

    public static function verifyPasswordResetToken(string $rawToken): ?array {
        $rawToken = trim($rawToken);
        if ($rawToken === '') {
            return null;
        }
        $hash = hash('sha256', $rawToken);
        foreach (self::loadPasswordResets() as $entry) {
            if (hash_equals((string)($entry['tokenHash'] ?? ''), $hash)) {
                return self::findById((int)($entry['userId'] ?? 0));
            }
        }
        return null;
    }

    public static function resetPasswordWithToken(string $rawToken, string $newPassword): ?array {
        if (strlen($newPassword) < 6) {
            throw new InvalidArgumentException('Password must be at least 6 characters long.');
        }
        $user = self::verifyPasswordResetToken($rawToken);
        if ($user === null) {
            return null;
        }
        $userId = (int)$user['id'];
        $updated = self::update($userId, ['password' => $newPassword]);

        $remaining = array_values(array_filter(self::loadPasswordResets(), static function ($entry) use ($userId): bool {
            return (int)($entry['userId'] ?? 0) !== $userId;
        }));
        self::savePasswordResets($remaining);

        return $updated;
    }

    public static function resetPasswordTokens(): void {
        $path = self::passwordResetStorePath();
        if (file_exists($path)) {
            @unlink($path);
        }
    }
}
