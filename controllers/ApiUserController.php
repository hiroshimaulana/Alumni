<?php
/**
 * Istanbul University MIS Alumni Portal
 * REST API User Controller
 *
 * Enforces RBAC and `self` ownership rules via AuthMiddleware:
 * - index / store / destroy: ADMIN only
 * - show / update: `self` (user.id === req.user.id) or ADMIN
 *   (non-admins cannot escalate `role` or `status`)
 */

require_once __DIR__ . '/../models/User.php';
require_once __DIR__ . '/../middleware/AuthMiddleware.php';

class ApiUserController {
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
     * List all users (`ADMIN` only).
     * Route: GET /api/users
     */
    public function index(): void {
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
        ]);
    }

    /**
     * Get a specific user by ID (`self` or `ADMIN`).
     * Route: GET /api/users/{id}
     */
    public function show(int $id): void {
        AuthMiddleware::requireSelfOrAdmin($id);

        $user = User::findById($id);
        if ($user === null) {
            $this->jsonResponse([
                'status'  => 'error',
                'message' => "User with ID {$id} not found",
            ], 404);
        }

        $this->jsonResponse([
            'status' => 'success',
            'data'   => $user,
        ]);
    }

    /**
     * Create a new user (`ADMIN` provisioning).
     * Route: POST /api/users
     */
    public function store(array $payload): void {
        AuthMiddleware::requireRole('ADMIN');

        if (!empty($payload['email']) && User::findByEmail((string)$payload['email']) !== null) {
            $this->jsonResponse([
                'status'  => 'error',
                'message' => 'A user with this email address already exists.',
            ], 409);
        }

        try {
            $user = User::create($payload);
            $this->jsonResponse([
                'status'  => 'success',
                'message' => 'User created successfully',
                'data'    => $user,
            ], 201);
        } catch (InvalidArgumentException $e) {
            $this->jsonResponse([
                'status'  => 'error',
                'message' => $e->getMessage(),
            ], 400);
        }
    }

    /**
     * Update an existing user (`self` or `ADMIN`).
     * Non-admin users cannot alter `role` or `status` (`is_verified`).
     * Route: PUT / PATCH /api/users/{id}
     */
    public function update(int $id, array $payload): void {
        $authUser = AuthMiddleware::requireSelfOrAdmin($id);

        $existing = User::findById($id);
        if ($existing === null) {
            $this->jsonResponse([
                'status'  => 'error',
                'message' => "User with ID {$id} not found",
            ], 404);
        }

        if ($authUser['role'] !== 'ADMIN') {
            if (array_key_exists('role', $payload) && strtoupper(trim((string)$payload['role'])) !== $existing['role']) {
                $this->jsonResponse([
                    'status'  => 'error',
                    'message' => 'Forbidden: Only administrators can change user roles.',
                ], 403);
            }
            if (array_key_exists('status', $payload) || array_key_exists('is_verified', $payload)) {
                $this->jsonResponse([
                    'status'  => 'error',
                    'message' => 'Forbidden: Only administrators can change account approval status.',
                ], 403);
            }
            unset($payload['role'], $payload['status'], $payload['is_verified']);
        }

        try {
            $updated = User::update($id, $payload);
            $this->jsonResponse([
                'status'  => 'success',
                'message' => 'User updated successfully',
                'data'    => $updated,
            ], 200);
        } catch (InvalidArgumentException $e) {
            $code = str_contains(strtolower($e->getMessage()), 'already exists') ? 409 : 400;
            $this->jsonResponse([
                'status'  => 'error',
                'message' => $e->getMessage(),
            ], $code);
        }
    }

    /**
     * Delete an existing user (`ADMIN` only).
     * Route: DELETE /api/users/{id}
     */
    public function destroy(int $id): void {
        $admin = AuthMiddleware::requireRole('ADMIN');

        if ((int)$admin['id'] === $id) {
            $this->jsonResponse([
                'status'  => 'error',
                'message' => 'Cannot delete your own active ADMIN account.',
            ], 400);
        }

        $deleted = User::delete($id);
        if (!$deleted) {
            $this->jsonResponse([
                'status'  => 'error',
                'message' => "User with ID {$id} not found",
            ], 404);
        }

        $this->jsonResponse([
            'status'  => 'success',
            'message' => "User with ID {$id} deleted successfully",
        ], 200);
    }
}
