<?php
/**
 * Istanbul University MIS Alumni Portal
 * Core Authentication & Admin Approval API Controller
 *
 * Endpoints:
 * - POST  /api/register                 (Public registration -> status=PENDING, 201, no token)
 * - POST  /api/login                    (AuthN + approval gate -> signed HS256 JWT)
 * - POST  /api/logout                   (Token revocation + session cleanup)
 * - GET   /api/profile  | /api/me       (Authenticated user profile)
 * - GET   /api/admin                    (Admin telemetry & approval summary)
 * - GET   /api/admin/users              (Admin user list, filterable by ?status=PENDING)
 * - PATCH /api/admin/users/{id}/status  (Admin approve / reject workflow)
 * - POST  /api/admin/users/{id}/approve (Convenience approve endpoint)
 * - POST  /api/admin/users/{id}/reject  (Convenience reject endpoint)
 */

require_once __DIR__ . '/../models/User.php';
require_once __DIR__ . '/../middleware/JwtService.php';
require_once __DIR__ . '/../middleware/AuthMiddleware.php';
require_once __DIR__ . '/../services/MailService.php';
require_once __DIR__ . '/../services/CloudinaryService.php';

class ApiAuthController {
    private function jsonResponse(array $data, int $statusCode = 200): void {
        http_response_code($statusCode);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }

    /**
     * Validate Content-Type header and parse JSON request body.
     */
    public static function validateJsonRequest(): array {
        $contentType = $_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? '';
        if ($contentType === '' || stripos($contentType, 'application/json') === false) {
            errorResponse(400, "Invalid or missing Content-Type header. Expected 'application/json'.");
        }

        $rawInput = file_get_contents('php://input');
        if ($rawInput === false || trim($rawInput) === '') {
            errorResponse(400, 'Request body cannot be empty. Valid JSON payload expected.');
        }

        $data = json_decode($rawInput, true);
        if ($data === null && json_last_error() !== JSON_ERROR_NONE) {
            errorResponse(400, 'Malformed JSON payload: ' . json_last_error_msg());
        }

        if (!is_array($data)) {
            errorResponse(400, 'Malformed JSON payload: Root must be a valid JSON object.');
        }

        return $data;
    }

    /**
     * Compatibility aliases delegating to AuthMiddleware.
     */
    public static function authenticate(): array {
        return AuthMiddleware::requireAuth();
    }

    public static function authorizeAdmin(): array {
        return AuthMiddleware::requireRole('ADMIN');
    }

    /**
     * Action: POST /api/register
     * Public registration for STUDENT or ALUMNI only.
     * Creates account with status = PENDING and returns 201 without issuing an auth token.
     */
    public function register(): void {
        $data = self::validateJsonRequest();

        // 1. Strictly forbid registering as ADMIN before any other persistence logic
        if (isset($data['role']) && trim((string)$data['role']) !== '') {
            $rawRole = strtoupper(trim((string)$data['role']));
            if (in_array($rawRole, ['ADMIN', 'SUPER_ADMIN', 'FACULTY_ADMIN'], true)) {
                errorResponse(403, 'Registration with ADMIN role is forbidden.');
            }
            if (!in_array($rawRole, User::PUBLIC_REGISTRATION_ROLES, true)) {
                errorResponse(400, 'Invalid role: public registration only allows STUDENT or ALUMNI.');
            }
            $role = $rawRole;
        } else {
            $role = 'STUDENT';
        }

        // 2. Extract and validate name, email, password, and optional academic fields
        $name = trim((string)($data['name'] ?? ''));
        if ($name === '' && (!empty($data['first_name']) || !empty($data['last_name']))) {
            $name = trim((string)($data['first_name'] ?? '') . ' ' . (string)($data['last_name'] ?? ''));
        }
        $email = strtolower(trim((string)($data['email'] ?? '')));
        $password = (string)($data['password'] ?? '');

        $missing = [];
        if ($name === '') {
            $missing[] = 'name';
        }
        if ($email === '') {
            $missing[] = 'email';
        }
        if ($password === '') {
            $missing[] = 'password';
        }
        if (!empty($missing)) {
            errorResponse(400, 'Validation failed: Missing required fields: ' . implode(', ', $missing) . '.');
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            errorResponse(400, 'Validation failed: Invalid email address format.');
        }

        if (strlen($password) < 6) {
            errorResponse(400, 'Validation failed: Password must be at least 6 characters long.');
        }

        if (isset($data['confirmPassword']) && (string)$data['confirmPassword'] !== $password) {
            errorResponse(400, 'Validation failed: Password confirmation does not match.');
        }

        $gradYearRaw = $data['graduationYear'] ?? $data['graduation_year'] ?? null;
        if ($gradYearRaw !== null && trim((string)$gradYearRaw) !== '') {
            if (!is_numeric($gradYearRaw) || (int)$gradYearRaw < 1950 || (int)$gradYearRaw > 2100) {
                errorResponse(400, 'Validation failed: Graduation year must be between 1950 and 2100.');
            }
        }

        // 3. Reject duplicate emails with 409 Conflict
        if (User::findByEmail($email) !== null) {
            errorResponse(409, 'An account with this email address already exists.');
        }

        // 4. Persist user with status = PENDING (never trust client-supplied status)
        try {
            $newUser = User::create([
                'name'           => $name,
                'email'          => $email,
                'password'       => $password,
                'role'           => $role,
                'status'         => 'PENDING',
                'studentId'      => $data['studentId'] ?? $data['student_id'] ?? null,
                'department'     => $data['department'] ?? null,
                'graduationYear' => $gradYearRaw,
            ]);
        } catch (InvalidArgumentException $e) {
            errorResponse(400, $e->getMessage());
        }

        $mailRes = (new MailService())->sendRegistrationPendingEmail($newUser);

        $response = [
            'status'   => 'success',
            'message'  => 'Registration submitted! Your account is pending admin approval before you can log in.',
            'mailSent' => ($mailRes !== null),
            'user'     => [
                'id'             => (int)$newUser['id'],
                'name'           => $newUser['name'],
                'email'          => $newUser['email'],
                'role'           => $newUser['role'],
                'status'         => $newUser['status'],
                'studentId'      => $newUser['studentId'],
                'department'     => $newUser['department'],
                'graduationYear' => $newUser['graduationYear'],
            ],
        ];
        if (($mailRes['mode'] ?? '') === 'dev-preview' && !empty($mailRes['previewUrl'])) {
            $response['previewUrl'] = $mailRes['previewUrl'];
        }

        $this->jsonResponse($response, 201);
    }

    /**
     * Action: POST /api/login
     * Verifies credentials with anti-enumeration 401 message, enforces PENDING/REJECTED 403 gates,
     * and issues a signed HS256 JWT when status === "APPROVED".
     */
    public function login(): void {
        $data = self::validateJsonRequest();

        $email = isset($data['email']) ? trim((string)$data['email']) : '';
        $password = isset($data['password']) ? (string)$data['password'] : '';

        if ($email === '' || $password === '') {
            errorResponse(400, "Validation failed: 'email' and 'password' fields are required.");
        }

        // Constant-time credential verification (anti-enumeration: identical 401 message)
        $user = User::verifyCredentials($email, $password);
        if ($user === null) {
            errorResponse(401, 'Invalid email or password');
        }

        // Enforce Admin Approval workflow gates
        $status = strtoupper((string)($user['status'] ?? 'PENDING'));
        if ($status === 'PENDING') {
            errorResponse(403, 'Your account is pending admin approval');
        }
        if ($status === 'REJECTED') {
            errorResponse(403, 'Your registration request was declined');
        }
        if ($status !== 'APPROVED') {
            errorResponse(403, 'Account is not approved for access');
        }

        $publicUser = [
            'id'        => (int)$user['id'],
            'name'      => (string)$user['name'],
            'email'     => (string)$user['email'],
            'role'      => (string)$user['role'],
            'avatarUrl' => $user['avatarUrl'] ?? null,
        ];

        $token = JwtService::sign($publicUser);

        $this->jsonResponse([
            'status' => 'success',
            'token'  => $token,
            'user'   => $publicUser,
        ], 200);
    }

    /**
     * Action: POST /api/logout
     * Revokes the caller's active JWT and clears server session auth state.
     */
    public function logout(): void {
        AuthMiddleware::requireAuth();
        $token = AuthMiddleware::extractBearerToken();
        if ($token !== null) {
            AuthMiddleware::revokeToken($token);
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            unset($_SESSION['auth_tokens'], $_SESSION['auth_user']);
        }

        $this->jsonResponse([
            'status'  => 'success',
            'message' => 'Logged out successfully',
        ], 200);
    }

    /**
     * Action: POST /api/forgot-password
     * Issues a single-use password reset token (1h TTL) and emails the reset link.
     * Uses anti-enumeration responses so unknown emails also return 200.
     */
    public function forgotPassword(): void {
        $data = self::validateJsonRequest();
        $email = strtolower(trim((string)($data['email'] ?? '')));

        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            errorResponse(400, 'Validation failed: Please enter a valid email address.');
        }

        $response = [
            'status'  => 'success',
            'message' => 'If an account exists for that email address, a password reset link has been sent.',
        ];

        $resetData = User::createPasswordResetToken($email, 3600);
        if ($resetData !== null) {
            $mailRes = (new MailService())->sendPasswordResetEmail($resetData['user'], $resetData['token']);
            if (($mailRes['mode'] ?? '') === 'dev-preview' && !empty($mailRes['previewUrl'])) {
                $response['previewUrl'] = $mailRes['previewUrl'];
            }
        }

        $this->jsonResponse($response, 200);
    }

    /**
     * Action: POST /api/reset-password
     * Consumes a valid reset token, updates the password hash, and sends a confirmation email.
     */
    public function resetPassword(): void {
        $data = self::validateJsonRequest();
        $token = trim((string)($data['token'] ?? ''));
        $password = (string)($data['password'] ?? '');
        $confirm = $data['confirmPassword'] ?? null;

        if ($token === '' || $password === '') {
            errorResponse(400, "Validation failed: 'token' and 'password' fields are required.");
        }
        if (strlen($password) < 6) {
            errorResponse(400, 'Validation failed: Password must be at least 6 characters long.');
        }
        if ($confirm !== null && (string)$confirm !== $password) {
            errorResponse(400, 'Validation failed: Password confirmation does not match.');
        }

        try {
            $updatedUser = User::resetPasswordWithToken($token, $password);
        } catch (InvalidArgumentException $e) {
            errorResponse(400, $e->getMessage());
        }

        if ($updatedUser === null) {
            errorResponse(400, 'Invalid or expired password reset token. Please request a new reset link.');
        }

        (new MailService())->sendPasswordChangedEmail($updatedUser);

        $this->jsonResponse([
            'status'  => 'success',
            'message' => 'Your password has been reset successfully. You can now sign in with your new password.',
        ], 200);
    }

    /**
     * Action: GET /api/profile (and GET /api/me)
     * Returns authenticated user's profile.
     */
    public function profile(): void {
        $authUser = AuthMiddleware::requireAuth();
        $fullUser = User::findById((int)$authUser['id']) ?? $authUser;

        $this->jsonResponse([
            'status'  => 'success',
            'message' => 'Profile retrieved successfully.',
            'user'    => $authUser,
            'data'    => $fullUser,
        ], 200);
    }

    /**
     * Action: PUT / PATCH /api/profile
     * Updates the authenticated user's own profile (`self` rule) while strictly forbidding
     * self-escalation of `role` or `status`.
     */
    public function updateProfile(array $payload = []): void {
        $authUser = AuthMiddleware::requireAuth();
        $userId = (int)$authUser['id'];
        $existing = User::findById($userId);

        if ($existing === null) {
            errorResponse(404, 'Authenticated user account not found.');
        }

        if (array_key_exists('role', $payload) && strtoupper(trim((string)$payload['role'])) !== $existing['role']) {
            errorResponse(403, 'Forbidden: You cannot modify your own role.');
        }
        if (array_key_exists('status', $payload) && strtoupper(trim((string)$payload['status'])) !== $existing['status']) {
            errorResponse(403, 'Forbidden: You cannot modify your own approval status.');
        }

        unset($payload['role'], $payload['status'], $payload['is_verified'], $payload['id'], $payload['avatarUrl'], $payload['avatar_url'], $payload['avatarPublicId'], $payload['avatar_public_id']);

        try {
            $updated = User::update($userId, $payload);
            $updatedAuthContext = [
                'id'        => (int)$updated['id'],
                'name'      => (string)$updated['name'],
                'email'     => (string)$updated['email'],
                'role'      => (string)$updated['role'],
                'avatarUrl' => $updated['avatarUrl'] ?? null,
            ];

            $this->jsonResponse([
                'status'  => 'success',
                'message' => 'Profile updated successfully.',
                'user'    => $updatedAuthContext,
                'data'    => $updated,
            ], 200);
        } catch (InvalidArgumentException $e) {
            $code = str_contains(strtolower($e->getMessage()), 'already exists') ? 409 : 400;
            errorResponse($code, $e->getMessage());
        }
    }

    /**
     * Action: POST /api/profile/avatar
     * Uploads and optimizes the authenticated user's own avatar via Cloudinary.
     */
    public function uploadAvatar(): void {
        $authUser = AuthMiddleware::requireAuth();
        $userId = (int)$authUser['id'];

        if (!isset($_FILES['avatar']) || !is_array($_FILES['avatar'])) {
            errorResponse(400, "Multipart field 'avatar' is required.");
        }

        $file = $_FILES['avatar'];
        $err = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($err === UPLOAD_ERR_NO_FILE) {
            errorResponse(400, "Multipart field 'avatar' is required.");
        }
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
            errorResponse(400, 'Avatar image must not exceed 2MB.');
        }
        if ($err !== UPLOAD_ERR_OK) {
            errorResponse(400, 'Invalid file upload.');
        }

        $bytes = isset($file['content']) && is_string($file['content'])
            ? $file['content']
            : (string)@file_get_contents((string)($file['tmp_name'] ?? ''));

        if ($bytes === '') {
            errorResponse(400, 'Uploaded avatar file is empty.');
        }
        if (strlen($bytes) > CloudinaryService::MAX_BYTES) {
            errorResponse(400, 'Avatar image must not exceed 2MB.');
        }

        $mimeType = CloudinaryService::detectAllowedMime($bytes);
        if ($mimeType === null) {
            errorResponse(400, 'Invalid file type. Allowed types: image/jpeg, image/png, image/webp.');
        }

        $existing = User::findById($userId);
        if ($existing === null) {
            errorResponse(404, 'Authenticated user account not found.');
        }
        $oldPublicId = (string)($existing['avatarPublicId'] ?? '');

        try {
            $cloudinary = new CloudinaryService();
            $uploaded = $cloudinary->uploadAvatar($bytes, $mimeType);
        } catch (RuntimeException $e) {
            errorResponse(500, $e->getMessage());
        }

        $updated = User::update($userId, [
            'avatarUrl'      => $uploaded['avatarUrl'],
            'avatarPublicId' => $uploaded['avatarPublicId'],
        ]);

        if ($oldPublicId !== '' && $oldPublicId !== $uploaded['avatarPublicId']) {
            try {
                $cloudinary->deleteAvatar($oldPublicId);
            } catch (Throwable) {
            }
        }

        $this->jsonResponse([
            'status'    => 'success',
            'avatarUrl' => $updated['avatarUrl'],
            'user'      => [
                'id'        => (int)$updated['id'],
                'name'      => (string)$updated['name'],
                'email'     => (string)$updated['email'],
                'role'      => (string)$updated['role'],
                'avatarUrl' => $updated['avatarUrl'],
            ],
        ], 200);
    }

    /**
     * Action: DELETE /api/profile/avatar
     * Removes the authenticated user's avatar from Cloudinary and clears user fields.
     */
    public function deleteAvatar(): void {
        $authUser = AuthMiddleware::requireAuth();
        $userId = (int)$authUser['id'];
        $existing = User::findById($userId);
        if ($existing === null) {
            errorResponse(404, 'Authenticated user account not found.');
        }

        $oldPublicId = (string)($existing['avatarPublicId'] ?? '');
        if ($oldPublicId !== '') {
            try {
                (new CloudinaryService())->deleteAvatar($oldPublicId);
            } catch (Throwable) {
            }
        }

        $updated = User::update($userId, [
            'avatarUrl'      => null,
            'avatarPublicId' => null,
        ]);

        $this->jsonResponse([
            'status'    => 'success',
            'avatarUrl' => null,
            'user'      => [
                'id'        => (int)$updated['id'],
                'name'      => (string)$updated['name'],
                'email'     => (string)$updated['email'],
                'role'      => (string)$updated['role'],
                'avatarUrl' => null,
            ],
        ], 200);
    }

    /**
     * Action: GET /api/admin
     * Admin-only operational summary & pending approval counters.
     */
    public function admin(): void {
        require_once __DIR__ . '/ApiAdminController.php';
        (new ApiAdminController())->summary();
    }

    /**
     * Action: GET /api/admin/users
     * Admin-only endpoint listing users filtered by status / role / search.
     */
    public function listUsers(): void {
        AuthMiddleware::requireRole('ADMIN');

        $filters = [];
        if (!empty($_GET['status'])) {
            $filters['status'] = strtoupper(trim((string)$_GET['status']));
        }
        if (!empty($_GET['role'])) {
            $filters['role'] = strtoupper(trim((string)$_GET['role']));
        }
        if (!empty($_GET['search'])) {
            $filters['search'] = trim((string)$_GET['search']);
        }

        $users = User::all($filters);

        $this->jsonResponse([
            'status' => 'success',
            'count'  => count($users),
            'data'   => $users,
        ], 200);
    }

    /**
     * Action: GET /api/admin/pending-users
     * Convenience Admin-only endpoint listing all PENDING registration requests.
     */
    public function pendingUsers(): void {
        AuthMiddleware::requireRole('ADMIN');
        $pending = User::all(['status' => 'PENDING']);

        $this->jsonResponse([
            'status' => 'success',
            'count'  => count($pending),
            'data'   => $pending,
        ], 200);
    }

    /**
     * Action: PATCH /api/admin/users/{id}/status (also PUT)
     * Transitions a user's status to APPROVED or REJECTED (or PENDING).
     */
    public function updateUserStatus(int $id, array $payload = []): void {
        $admin = AuthMiddleware::requireRole('ADMIN');

        $target = User::findById($id);
        if ($target === null) {
            errorResponse(404, "User with ID {$id} not found.");
        }

        $rawStatus = isset($payload['status']) ? strtoupper(trim((string)$payload['status'])) : '';
        if (!in_array($rawStatus, User::ALLOWED_STATUSES, true)) {
            errorResponse(400, 'Invalid status. Expected APPROVED, REJECTED, or PENDING.');
        }

        if ((int)$admin['id'] === $id && $rawStatus !== 'APPROVED') {
            errorResponse(400, 'Cannot revoke approval status on your own active ADMIN account.');
        }

        $updated = User::updateStatus($id, $rawStatus);
        if ($updated !== null && in_array($rawStatus, ['APPROVED', 'REJECTED'], true)) {
            (new MailService())->sendApprovalStatusEmail($updated, $rawStatus);
        }

        $this->jsonResponse([
            'status'  => 'success',
            'message' => "User #{$id} status updated to {$rawStatus}.",
            'data'    => $updated,
        ], 200);
    }

    /**
     * Action: POST /api/admin/users/{id}/approve
     */
    public function approveUser(int $id): void {
        $this->updateUserStatus($id, ['status' => 'APPROVED']);
    }

    /**
     * Action: POST /api/admin/users/{id}/reject
     */
    public function rejectUser(int $id): void {
        $this->updateUserStatus($id, ['status' => 'REJECTED']);
    }
}
