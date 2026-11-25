<?php
/**
 * Istanbul University MIS Alumni Portal
 * REST API Application Controller
 *
 * Enforces RBAC and `self` ownership rules:
 * - index: ADMIN only
 * - store / apply: STUDENT, ALUMNI, or ADMIN (bound to req.user.id for non-admins)
 * - show: `self` (applicant or job poster) or ADMIN
 * - update: `self` (applicant updates submission fields while submitted; job poster updates status/feedback) or ADMIN
 * - destroy: `self` (applicant withdrawal) or ADMIN
 * - byJobPosting: ALUMNI (`self` job poster) or ADMIN
 * - byUser: `self` (id === req.user.id) or ADMIN
 */

require_once __DIR__ . '/../models/Application.php';
require_once __DIR__ . '/../models/JobPosting.php';
require_once __DIR__ . '/../middleware/AuthMiddleware.php';

class ApiApplicationController {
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
     * List all applications across the system (`ADMIN` only).
     * Route: GET /api/applications
     */
    public function index(): void {
        AuthMiddleware::requireRole('ADMIN');

        $filters = [];
        if (!empty($_GET['status'])) {
            $filters['status'] = trim($_GET['status']);
        }
        if (!empty($_GET['job_posting_id'])) {
            $filters['job_posting_id'] = (int)$_GET['job_posting_id'];
        }
        if (!empty($_GET['user_id'])) {
            $filters['user_id'] = (int)$_GET['user_id'];
        }

        $apps = Application::all($filters);
        $this->jsonResponse([
            'status' => 'success',
            'count'  => count($apps),
            'data'   => $apps,
        ]);
    }

    /**
     * Get a specific application by ID (`self` applicant, `self` job poster, or `ADMIN`).
     * Route: GET /api/applications/{id}
     */
    public function show(int $id): void {
        $authUser = AuthMiddleware::requireAuth();

        $app = Application::findById($id);
        if ($app === null) {
            $this->jsonResponse([
                'status'  => 'error',
                'message' => "Application with ID {$id} not found",
            ], 404);
        }

        $isApplicant = ((int)$app['user_id'] === (int)$authUser['id']);
        $job = JobPosting::findById((int)$app['job_posting_id']);
        $isJobOwner = ($authUser['role'] === 'ALUMNI' && $job !== null && (int)$job['posted_by_user_id'] === (int)$authUser['id']);

        if ($authUser['role'] !== 'ADMIN' && !$isApplicant && !$isJobOwner) {
            $this->jsonResponse([
                'status'  => 'error',
                'message' => 'Forbidden: You do not have permission to view this application.',
            ], 403);
        }

        $this->jsonResponse([
            'status' => 'success',
            'data'   => $app,
        ]);
    }

    /**
     * Submit a new application (`STUDENT`, `ALUMNI`, or `ADMIN`).
     * Route: POST /api/applications
     */
    public function store(array $payload): void {
        $authUser = AuthMiddleware::requireRole('STUDENT', 'ALUMNI', 'ADMIN');

        if ($authUser['role'] !== 'ADMIN') {
            if (isset($payload['user_id']) && (int)$payload['user_id'] !== (int)$authUser['id']) {
                $this->jsonResponse([
                    'status'  => 'error',
                    'message' => 'Forbidden: Cannot submit an application on behalf of another user.',
                ], 403);
            }
            $payload['user_id'] = (int)$authUser['id'];
            if (empty($payload['applicant_name'])) {
                $payload['applicant_name'] = $authUser['name'];
            }
            if (empty($payload['applicant_email'])) {
                $payload['applicant_email'] = $authUser['email'];
            }
            unset($payload['status'], $payload['feedback']);
        } elseif (empty($payload['user_id'])) {
            $payload['user_id'] = (int)$authUser['id'];
        }

        try {
            $app = Application::create($payload);
            $this->jsonResponse([
                'status'  => 'success',
                'message' => 'Application submitted successfully',
                'data'    => $app,
            ], 201);
        } catch (InvalidArgumentException $e) {
            $this->jsonResponse([
                'status'  => 'error',
                'message' => $e->getMessage(),
            ], 400);
        }
    }

    /**
     * Update an existing application (`self` applicant, `self` job poster, or `ADMIN`).
     * Route: PUT / PATCH /api/applications/{id}
     */
    public function update(int $id, array $payload): void {
        $authUser = AuthMiddleware::requireAuth();

        $app = Application::findById($id);
        if ($app === null) {
            $this->jsonResponse([
                'status'  => 'error',
                'message' => "Application with ID {$id} not found",
            ], 404);
        }

        $isApplicant = ((int)$app['user_id'] === (int)$authUser['id']);
        $job = JobPosting::findById((int)$app['job_posting_id']);
        $isJobOwner = ($authUser['role'] === 'ALUMNI' && $job !== null && (int)$job['posted_by_user_id'] === (int)$authUser['id']);

        if ($authUser['role'] !== 'ADMIN') {
            if (!$isApplicant && !$isJobOwner) {
                $this->jsonResponse([
                    'status'  => 'error',
                    'message' => 'Forbidden: You do not have permission to modify this application.',
                ], 403);
            }

            if ($isApplicant && !$isJobOwner) {
                if (array_key_exists('status', $payload) || array_key_exists('feedback', $payload)) {
                    $this->jsonResponse([
                        'status'  => 'error',
                        'message' => 'Forbidden: Candidates cannot modify application review status or recruiter feedback.',
                    ], 403);
                }
                if (($app['status'] ?? 'submitted') !== 'submitted') {
                    $this->jsonResponse([
                        'status'  => 'error',
                        'message' => 'Forbidden: Submission materials can only be edited while status is submitted.',
                    ], 403);
                }
            }

            if ($isJobOwner && !$isApplicant) {
                if (array_key_exists('resume_url', $payload) || array_key_exists('cover_letter', $payload) || array_key_exists('portfolio_url', $payload)) {
                    $this->jsonResponse([
                        'status'  => 'error',
                        'message' => 'Forbidden: Job posters can only update candidate status and feedback.',
                    ], 403);
                }
            }
        }

        try {
            $updated = Application::update($id, $payload);
            $this->jsonResponse([
                'status'  => 'success',
                'message' => 'Application updated successfully',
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
     * Withdraw / delete an application (`self` applicant or `ADMIN`).
     * Route: DELETE /api/applications/{id}
     */
    public function destroy(int $id): void {
        $authUser = AuthMiddleware::requireAuth();

        $app = Application::findById($id);
        if ($app === null) {
            $this->jsonResponse([
                'status'  => 'error',
                'message' => "Application with ID {$id} not found",
            ], 404);
        }

        if ($authUser['role'] !== 'ADMIN' && (int)$app['user_id'] !== (int)$authUser['id']) {
            $this->jsonResponse([
                'status'  => 'error',
                'message' => 'Forbidden: You may only withdraw your own applications.',
            ], 403);
        }

        Application::delete($id);

        $this->jsonResponse([
            'status'  => 'success',
            'message' => "Application with ID {$id} deleted successfully",
        ], 200);
    }

    /**
     * List applications for a specific job posting (`ALUMNI` `self` owner or `ADMIN`).
     * Route: GET /api/job-postings/{id}/applications
     */
    public function byJobPosting(int $id): void {
        $authUser = AuthMiddleware::requireRole('ALUMNI', 'ADMIN');

        $job = JobPosting::findById($id);
        if ($job === null) {
            $this->jsonResponse([
                'status'  => 'error',
                'message' => "Job posting with ID {$id} not found",
            ], 404);
        }

        if ($authUser['role'] !== 'ADMIN' && (int)$job['posted_by_user_id'] !== (int)$authUser['id']) {
            $this->jsonResponse([
                'status'  => 'error',
                'message' => 'Forbidden: You may only view applications submitted to your own job postings.',
            ], 403);
        }

        $apps = Application::findByJobPosting($id);
        $this->jsonResponse([
            'status'         => 'success',
            'job_posting_id' => $id,
            'job_title'      => $job['title'],
            'count'          => count($apps),
            'data'           => $apps,
        ]);
    }

    /**
     * Submit an application for a specific job posting (`STUDENT`, `ALUMNI`, or `ADMIN`).
     * Route: POST /api/job-postings/{id}/applications
     */
    public function apply(int $id, array $payload): void {
        $payload['job_posting_id'] = $id;
        $this->store($payload);
    }

    /**
     * List all applications submitted by a specific user (`self` or `ADMIN`).
     * Route: GET /api/users/{id}/applications
     */
    public function byUser(int $id): void {
        AuthMiddleware::requireSelfOrAdmin($id);

        $apps = Application::findByUser($id);
        $this->jsonResponse([
            'status'  => 'success',
            'user_id' => $id,
            'count'   => count($apps),
            'data'    => $apps,
        ]);
    }
}
