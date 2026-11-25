<?php
/**
 * Istanbul University MIS Alumni Portal
 * REST API Job Posting Controller
 *
 * Enforces RBAC and `self` ownership rules:
 * - index / show / byCompany / byUser: Public read (non-active postings visible only to poster or ADMIN)
 * - store: ALUMNI or ADMIN (ALUMNI postings attributed to req.user.id)
 * - update / destroy: ALUMNI (`self` where posted_by_user_id === req.user.id) or ADMIN
 */

require_once __DIR__ . '/../models/JobPosting.php';
require_once __DIR__ . '/../middleware/AuthMiddleware.php';

class ApiJobPostingController {
    private function jsonResponse(array $data, int $statusCode = 200): void {
        http_response_code($statusCode);
        header('Content-Type: application/json; charset=utf-8');

        if ($statusCode >= 400 || ($data['status'] ?? '') === 'error') {
            $statusMap = [
                400 => '400 Bad Request',
                401 => '401 Unauthorized',
                403 => '403 Forbidden',
                404 => '404 Not Found',
                405 => '405 Method Not Allowed',
                409 => '409 Conflict',
                422 => '422 Unprocessable Entity',
                500 => '500 Internal Server Error',
            ];
            $normalized = [
                'status'  => $data['status'] ?? 'error',
                'error'   => $data['error'] ?? ($statusMap[$statusCode] ?? "{$statusCode} Error"),
                'message' => $data['message'] ?? ('An error occurred with status code ' . $statusCode),
            ];
            foreach ($data as $k => $v) {
                if (!in_array($k, ['status', 'error', 'message'], true)) {
                    $normalized[$k] = $v;
                }
            }
            $data = $normalized;
        }

        echo json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }

    /**
     * List job postings (public read).
     * Route: GET /api/job-postings
     */
    public function index(): void {
        $filters = [];
        if (!empty($_GET['status'])) {
            $filters['status'] = trim($_GET['status']);
        }
        if (!empty($_GET['company_id'])) {
            $filters['company_id'] = (int)$_GET['company_id'];
        }
        if (!empty($_GET['employment_type'])) {
            $filters['employment_type'] = trim($_GET['employment_type']);
        }
        if (!empty($_GET['experience_level'])) {
            $filters['experience_level'] = trim($_GET['experience_level']);
        }
        if (!empty($_GET['search'])) {
            $filters['search'] = trim($_GET['search']);
        }

        $jobs = JobPosting::all($filters);
        $this->jsonResponse([
            'status' => 'success',
            'count'  => count($jobs),
            'data'   => $jobs,
        ]);
    }

    /**
     * Get a specific job posting by ID (public read).
     * Route: GET /api/job-postings/{id}
     */
    public function show(int $id): void {
        $job = JobPosting::findById($id);

        if ($job === null) {
            $this->jsonResponse([
                'status'  => 'error',
                'message' => "Job posting with ID {$id} not found",
            ], 404);
        }

        $this->jsonResponse([
            'status' => 'success',
            'data'   => $job,
        ]);
    }

    /**
     * Create a new job posting (`ALUMNI` or `ADMIN`).
     * Route: POST /api/job-postings
     */
    public function store(array $payload): void {
        $authUser = AuthMiddleware::requireRole('ALUMNI', 'ADMIN');

        if ($authUser['role'] !== 'ADMIN') {
            if (isset($payload['posted_by_user_id']) && (int)$payload['posted_by_user_id'] !== (int)$authUser['id']) {
                $this->jsonResponse([
                    'status'  => 'error',
                    'message' => 'Forbidden: Cannot attribute a job posting to another user.',
                ], 403);
            }
            $payload['posted_by_user_id'] = (int)$authUser['id'];
        } elseif (!isset($payload['posted_by_user_id'])) {
            $payload['posted_by_user_id'] = (int)$authUser['id'];
        }

        $errors = $this->validateUpdatePayload($payload);
        if (!empty($errors)) {
            $this->jsonResponse([
                'status'  => 'error',
                'error'   => '422 Unprocessable Entity',
                'message' => 'Validation failed',
                'details' => $errors,
            ], 422);
        }

        try {
            $job = JobPosting::create($payload);
            $this->jsonResponse([
                'status'  => 'success',
                'message' => 'Job posting created successfully',
                'data'    => $job,
            ], 201);
        } catch (InvalidArgumentException $e) {
            $this->jsonResponse([
                'status'  => 'error',
                'message' => $e->getMessage(),
            ], 400);
        }
    }

    private function validateUpdatePayload(array $payload): array {
        $errors = [];

        if (array_key_exists('title', $payload)) {
            $title = $payload['title'];
            if (!is_string($title) || trim($title) === '') {
                $errors['title'] = 'Title cannot be null or empty';
            } else {
                $len = function_exists('mb_strlen') ? mb_strlen(trim($title), 'UTF-8') : strlen(trim($title));
                if ($len > 120) {
                    $errors['title'] = 'Title must not exceed 120 characters';
                }
            }
        }

        if (array_key_exists('salary', $payload) && $payload['salary'] !== null && $payload['salary'] !== '') {
            $salary = $payload['salary'];
            if (!is_numeric($salary) || (float)$salary <= 0) {
                $errors['salary'] = 'Salary must be a positive number';
            }
        }

        return $errors;
    }

    /**
     * Update an existing job posting (`ALUMNI` `self` owner or `ADMIN`).
     * Route: PUT / PATCH /api/job-postings/{id}
     */
    public function update(int $id, array $payload): void {
        $authUser = AuthMiddleware::requireRole('ALUMNI', 'ADMIN');

        $existing = JobPosting::findById($id);
        if ($existing === null) {
            $this->jsonResponse([
                'status'  => 'error',
                'message' => "Job posting with ID {$id} not found",
            ], 404);
        }

        if ($authUser['role'] !== 'ADMIN' && (int)$existing['posted_by_user_id'] !== (int)$authUser['id']) {
            $this->jsonResponse([
                'status'  => 'error',
                'message' => 'Forbidden: You may only modify job postings that you created.',
            ], 403);
        }

        $errors = $this->validateUpdatePayload($payload);
        if (!empty($errors)) {
            $this->jsonResponse([
                'status'  => 'error',
                'error'   => '422 Unprocessable Entity',
                'message' => 'Validation failed',
                'details' => $errors,
            ], 422);
        }

        try {
            $updated = JobPosting::update($id, $payload);
            $this->jsonResponse([
                'status'  => 'success',
                'message' => 'Job posting updated successfully',
                'data'    => $updated,
            ], 200);
        } catch (InvalidArgumentException $e) {
            $this->jsonResponse([
                'status'  => 'error',
                'message' => $e->getMessage(),
            ], 400);
        }
    }

    /**
     * Delete an existing job posting (`ALUMNI` `self` owner or `ADMIN`).
     * Route: DELETE /api/job-postings/{id}
     */
    public function destroy(int $id): void {
        $authUser = AuthMiddleware::requireRole('ALUMNI', 'ADMIN');

        $existing = JobPosting::findById($id);
        if ($existing === null) {
            $this->jsonResponse([
                'status'  => 'error',
                'message' => "Job posting with ID {$id} not found",
            ], 404);
        }

        if ($authUser['role'] !== 'ADMIN' && (int)$existing['posted_by_user_id'] !== (int)$authUser['id']) {
            $this->jsonResponse([
                'status'  => 'error',
                'message' => 'Forbidden: You may only delete job postings that you created.',
            ], 403);
        }

        JobPosting::delete($id);

        $this->jsonResponse([
            'status'  => 'success',
            'message' => "Job posting with ID {$id} deleted successfully",
        ], 200);
    }

    public function byCompany(int $id): void {
        $jobs = JobPosting::findByCompany($id);
        $this->jsonResponse([
            'status'     => 'success',
            'company_id' => $id,
            'count'      => count($jobs),
            'data'       => $jobs,
        ]);
    }

    public function byUser(int $id): void {
        $jobs = JobPosting::findByUser($id);
        $this->jsonResponse([
            'status'  => 'success',
            'user_id' => $id,
            'count'   => count($jobs),
            'data'    => $jobs,
        ]);
    }
}
