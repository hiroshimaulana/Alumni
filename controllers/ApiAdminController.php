<?php
/**
 * Istanbul University MIS Alumni Portal
 * Administrative Panel REST API Controller (/api/admin/*)
 *
 * Every action enforces AuthMiddleware::requireAuth() + AuthMiddleware::requireRole('ADMIN').
 * Provides:
 * - Summary Statistics (users, pending, students, alumni, jobs, applications)
 * - Pending Approvals Management (approve / reject)
 * - Full Users CRUD + Role Promotion/Assignment (with self-delete & self-demote guards)
 * - Full Domain Data Manipulation (JobPosting CRUD & Application CRUD)
 */

require_once __DIR__ . '/../models/User.php';
require_once __DIR__ . '/../models/JobPosting.php';
require_once __DIR__ . '/../models/Application.php';
require_once __DIR__ . '/../middleware/AuthMiddleware.php';
require_once __DIR__ . '/../services/MailtrapService.php';
require_once __DIR__ . '/../services/MailService.php';

class ApiAdminController {
    private function guardAdmin(): array {
        AuthMiddleware::requireAuth();
        return AuthMiddleware::requireRole('ADMIN');
    }

    private function jsonResponse(array $data, int $statusCode = 200): void {
        http_response_code($statusCode);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }

    /**
     * GET /api/admin & GET /api/admin/stats
     * Summary dashboard telemetry across Users, Roles, Approvals, Job Postings, and Applications.
     */
    public function summary(): void {
        $admin = $this->guardAdmin();

        $this->jsonResponse([
            'status'  => 'success',
            'message' => 'Administrative dashboard access granted.',
            'data'    => [
                'admin_user'                 => $admin,
                'users_count'                => User::count(),
                'pending_count'              => User::count(['status' => 'PENDING']),
                'approved_count'             => User::count(['status' => 'APPROVED']),
                'rejected_count'             => User::count(['status' => 'REJECTED']),
                'students_count'             => User::count(['role' => 'STUDENT']),
                'alumni_count'               => User::count(['role' => 'ALUMNI']),
                'admins_count'               => User::count(['role' => 'ADMIN']),
                'job_postings_count'         => JobPosting::count(),
                'active_jobs_count'          => JobPosting::count(['status' => 'active']),
                'applications_count'         => Application::count(),
                'pending_applications_count' => Application::count(['status' => 'submitted']),
                'system_status'              => 'operational',
                'timestamp'                  => date('c'),
            ],
        ], 200);
    }

    // =============================================================
    // Users & Pending Approvals Management
    // =============================================================

    /**
     * GET /api/admin/users
     */
    public function listUsers(): void {
        $this->guardAdmin();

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
     * POST /api/admin/users
     */
    public function createUser(array $payload = []): void {
        $this->guardAdmin();

        if (!empty($payload['email']) && User::findByEmail((string)$payload['email']) !== null) {
            errorResponse(409, 'A user with this email address already exists.');
        }

        try {
            $created = User::create($payload);
            $this->jsonResponse([
                'status'  => 'success',
                'message' => 'User account created by administrator.',
                'data'    => $created,
            ], 201);
        } catch (InvalidArgumentException $e) {
            errorResponse(400, $e->getMessage());
        }
    }

    /**
     * PUT / PATCH /api/admin/users/{id}
     * Edit user details, approval status, and role (prevents self-demotion and self-rejection).
     */
    public function updateUser(int $id, array $payload = []): void {
        $admin = $this->guardAdmin();

        $target = User::findById($id);
        if ($target === null) {
            errorResponse(404, "User with ID {$id} not found.");
        }

        if ((int)$admin['id'] === $id) {
            if (isset($payload['role']) && strtoupper(trim((string)$payload['role'])) !== 'ADMIN') {
                errorResponse(400, 'Cannot demote your own active ADMIN account.');
            }
            if (isset($payload['status']) && strtoupper(trim((string)$payload['status'])) !== 'APPROVED') {
                errorResponse(400, 'Cannot revoke approval status on your own active ADMIN account.');
            }
        }

        try {
            $updated = User::update($id, $payload);
            $this->jsonResponse([
                'status'  => 'success',
                'message' => "User #{$id} updated successfully.",
                'data'    => $updated,
            ], 200);
        } catch (InvalidArgumentException $e) {
            $code = str_contains(strtolower($e->getMessage()), 'already exists') ? 409 : 400;
            errorResponse($code, $e->getMessage());
        }
    }

    /**
     * PATCH / PUT /api/admin/users/{id}/role
     * Change a user's role (STUDENT | ALUMNI | ADMIN), preventing self-demotion.
     */
    public function updateUserRole(int $id, array $payload = []): void {
        $admin = $this->guardAdmin();

        $target = User::findById($id);
        if ($target === null) {
            errorResponse(404, "User with ID {$id} not found.");
        }

        $rawRole = isset($payload['role']) ? strtoupper(trim((string)$payload['role'])) : '';
        if (!in_array($rawRole, User::ALLOWED_ROLES, true)) {
            errorResponse(400, 'Invalid role. Allowed roles: STUDENT, ALUMNI, ADMIN.');
        }

        if ((int)$admin['id'] === $id && $rawRole !== 'ADMIN') {
            errorResponse(400, 'Cannot demote your own active ADMIN account.');
        }

        $updateFields = ['role' => $rawRole];
        // Promoting a user to ADMIN automatically ensures status = APPROVED if requested or pending
        if ($rawRole === 'ADMIN' && ($target['status'] ?? '') === 'PENDING') {
            $updateFields['status'] = 'APPROVED';
        }

        $updated = User::update($id, $updateFields);
        $this->jsonResponse([
            'status'  => 'success',
            'message' => "User #{$id} role updated to {$rawRole}.",
            'data'    => $updated,
        ], 200);
    }

    /**
     * PATCH / PUT /api/admin/users/{id}/status
     */
    public function updateUserStatus(int $id, array $payload = []): void {
        $admin = $this->guardAdmin();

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
     * DELETE /api/admin/users/{id}
     * Prevents the currently logged-in admin from deleting themselves.
     */
    public function deleteUser(int $id): void {
        $admin = $this->guardAdmin();

        if ((int)$admin['id'] === $id) {
            errorResponse(400, 'Cannot delete your own active ADMIN account.');
        }

        if (User::findById($id) === null) {
            errorResponse(404, "User with ID {$id} not found.");
        }

        User::delete($id);
        $this->jsonResponse([
            'status'  => 'success',
            'message' => "User #{$id} deleted successfully.",
        ], 200);
    }

    // =============================================================
    // Domain Entity 1: Job Postings Manipulation (/api/admin/job-postings*)
    // =============================================================

    public function listJobPostings(): void {
        $this->guardAdmin();

        $filters = [];
        if (!empty($_GET['status'])) {
            $filters['status'] = trim((string)$_GET['status']);
        }
        if (!empty($_GET['search'])) {
            $filters['search'] = trim((string)$_GET['search']);
        }

        $jobs = JobPosting::all($filters);
        // Enrich with poster name/email for Admin table display
        foreach ($jobs as &$job) {
            $poster = User::findById((int)($job['posted_by_user_id'] ?? 0));
            $job['poster_name']  = $poster['name'] ?? ('User #' . ($job['posted_by_user_id'] ?? '?'));
            $job['poster_email'] = $poster['email'] ?? '';
        }
        unset($job);

        $this->jsonResponse([
            'status' => 'success',
            'count'  => count($jobs),
            'data'   => $jobs,
        ], 200);
    }

    public function createJobPosting(array $payload = []): void {
        $admin = $this->guardAdmin();
        if (empty($payload['posted_by_user_id'])) {
            $payload['posted_by_user_id'] = (int)$admin['id'];
        }

        if (array_key_exists('salary', $payload) && $payload['salary'] !== null && $payload['salary'] !== '') {
            if (!is_numeric($payload['salary']) || (float)$payload['salary'] <= 0) {
                errorResponse(422, 'Salary must be a positive number.');
            }
        }

        try {
            $created = JobPosting::create($payload);
            $this->jsonResponse([
                'status'  => 'success',
                'message' => 'Job posting created successfully.',
                'data'    => $created,
            ], 201);
        } catch (InvalidArgumentException $e) {
            errorResponse(400, $e->getMessage());
        }
    }

    public function updateJobPosting(int $id, array $payload = []): void {
        $this->guardAdmin();

        if (JobPosting::findById($id) === null) {
            errorResponse(404, "Job posting with ID {$id} not found.");
        }

        if (array_key_exists('salary', $payload) && $payload['salary'] !== null && $payload['salary'] !== '') {
            if (!is_numeric($payload['salary']) || (float)$payload['salary'] <= 0) {
                errorResponse(422, 'Salary must be a positive number.');
            }
        }

        try {
            $updated = JobPosting::update($id, $payload);
            $this->jsonResponse([
                'status'  => 'success',
                'message' => "Job posting #{$id} updated successfully.",
                'data'    => $updated,
            ], 200);
        } catch (InvalidArgumentException $e) {
            errorResponse(400, $e->getMessage());
        }
    }

    public function deleteJobPosting(int $id): void {
        $this->guardAdmin();

        if (!JobPosting::delete($id)) {
            errorResponse(404, "Job posting with ID {$id} not found.");
        }

        $this->jsonResponse([
            'status'  => 'success',
            'message' => "Job posting #{$id} deleted successfully.",
        ], 200);
    }

    // =============================================================
    // Domain Entity 2: Applications Manipulation (/api/admin/applications*)
    // =============================================================

    public function listApplications(): void {
        $this->guardAdmin();

        $filters = [];
        if (!empty($_GET['status'])) {
            $filters['status'] = trim((string)$_GET['status']);
        }
        if (!empty($_GET['job_posting_id'])) {
            $filters['job_posting_id'] = (int)$_GET['job_posting_id'];
        }

        $apps = Application::all($filters);
        foreach ($apps as &$app) {
            $job = JobPosting::findById((int)($app['job_posting_id'] ?? 0));
            $app['job_title']    = $job['title'] ?? ('Job #' . ($app['job_posting_id'] ?? '?'));
            $app['company_name'] = $job['company_name'] ?? '';
        }
        unset($app);

        $this->jsonResponse([
            'status' => 'success',
            'count'  => count($apps),
            'data'   => $apps,
        ], 200);
    }

    public function createApplication(array $payload = []): void {
        $admin = $this->guardAdmin();
        if (empty($payload['user_id'])) {
            $payload['user_id'] = (int)$admin['id'];
        }

        try {
            $created = Application::create($payload);
            $this->jsonResponse([
                'status'  => 'success',
                'message' => 'Application record created successfully.',
                'data'    => $created,
            ], 201);
        } catch (InvalidArgumentException $e) {
            errorResponse(400, $e->getMessage());
        }
    }

    public function updateApplication(int $id, array $payload = []): void {
        $this->guardAdmin();

        if (Application::findById($id) === null) {
            errorResponse(404, "Application with ID {$id} not found.");
        }

        try {
            $updated = Application::update($id, $payload);
            $this->jsonResponse([
                'status'  => 'success',
                'message' => "Application #{$id} updated successfully.",
                'data'    => $updated,
            ], 200);
        } catch (InvalidArgumentException $e) {
            errorResponse(400, $e->getMessage());
        }
    }

    public function deleteApplication(int $id): void {
        $this->guardAdmin();

        if (!Application::delete($id)) {
            errorResponse(404, "Application with ID {$id} not found.");
        }

        $this->jsonResponse([
            'status'  => 'success',
            'message' => "Application #{$id} deleted successfully.",
        ], 200);
    }

    // =============================================================
    // Outbound Mail Status & Testing (/api/admin/mail/*)
    // =============================================================

    public function mailStatus(): void {
        $this->guardAdmin();
        $status = (new MailService())->getStatus();
        $this->jsonResponse($status, 200);
    }

    public function sendTestMail(array $payload = []): void {
        $admin = $this->guardAdmin();

        $to = isset($payload['to']) && trim((string)$payload['to']) !== ''
            ? trim((string)$payload['to'])
            : (string)$admin['email'];

        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            errorResponse(400, 'Validation failed: Please provide a valid recipient email address.');
        }

        $subject = isset($payload['subject']) && trim((string)$payload['subject']) !== ''
            ? trim((string)$payload['subject'])
            : 'Test Email - Alumni System';

        $message = isset($payload['message']) && trim((string)$payload['message']) !== ''
            ? trim((string)$payload['message'])
            : 'This is a test email from the Istanbul University MIS Alumni Portal Admin Panel verifying outbound mail configuration.';

        try {
            $res = (new MailService())->send([
                'to'      => $to,
                'subject' => $subject,
                'text'    => $message,
            ]);
        } catch (InvalidArgumentException $e) {
            errorResponse(400, $e->getMessage());
        } catch (Throwable $e) {
            errorResponse(500, 'Mail delivery failed: ' . $e->getMessage());
        }

        $response = [
            'success'   => true,
            'mode'      => $res['mode'],
            'messageId' => $res['messageId'],
        ];
        if (!empty($res['previewUrl'])) {
            $response['previewUrl'] = $res['previewUrl'];
        }

        $this->jsonResponse($response, 200);
    }
}
