<?php
/**
 * Istanbul University MIS Alumni Portal
 * REST API Route Definitions (with AuthN & RBAC Middleware Wiring)
 */

require_once __DIR__ . '/../middleware/AuthMiddleware.php';

return function (Router $router): void {
    $requireAuth         = AuthMiddleware::guardAuth();
    $requireAdmin        = AuthMiddleware::guardRole('ADMIN');
    $requireJobPublisher = AuthMiddleware::guardRole('ALUMNI', 'ADMIN');
    $requireApplicant    = AuthMiddleware::guardRole('STUDENT', 'ALUMNI', 'ADMIN');

    // -------------------------------------------------------------
    // REST API: Health Check
    // -------------------------------------------------------------
    $router->get('/api/health', function (): void {
        require_once __DIR__ . '/../config/db.php';
        $connected = false;
        try {
            $pdo = getDbConnection();
            if ($pdo !== null) {
                $stmt = $pdo->query('SELECT 1');
                $connected = ($stmt !== false && $stmt->fetchColumn() !== false);
            }
        } catch (Throwable) {
            $connected = false;
        }

        http_response_code($connected ? 200 : 503);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'status'    => $connected ? 'ok' : 'error',
            'database'  => $connected ? 'connected' : 'disconnected',
            'timestamp' => gmdate('c'),
        ], JSON_UNESCAPED_SLASHES);
        exit;
    });

    // -------------------------------------------------------------
    // REST API: Authentication & Self Profile
    // -------------------------------------------------------------
    $router->post('/api/register',        ['ApiAuthController', 'register']);
    $router->post('/api/login',           ['ApiAuthController', 'login']);
    $router->post('/api/logout',          ['ApiAuthController', 'logout'],         [$requireAuth]);
    $router->post('/api/forgot-password', ['ApiAuthController', 'forgotPassword']);
    $router->post('/api/password/forgot', ['ApiAuthController', 'forgotPassword']);
    $router->post('/api/reset-password',  ['ApiAuthController', 'resetPassword']);
    $router->post('/api/password/reset',  ['ApiAuthController', 'resetPassword']);
    $router->get('/api/profile',    ['ApiAuthController', 'profile'],       [$requireAuth]);
    $router->put('/api/profile',           ['ApiAuthController', 'updateProfile'], [$requireAuth]);
    $router->patch('/api/profile',         ['ApiAuthController', 'updateProfile'], [$requireAuth]);
    $router->post('/api/profile/avatar',   ['ApiAuthController', 'uploadAvatar'],  [$requireAuth]);
    $router->delete('/api/profile/avatar', ['ApiAuthController', 'deleteAvatar'],  [$requireAuth]);
    $router->get('/api/me',                ['ApiAuthController', 'profile'],       [$requireAuth]);

    // -------------------------------------------------------------
    // REST API: Admin Panel & Governance (/api/admin/* — ADMIN only)
    // -------------------------------------------------------------
    $router->get('/api/admin',                       ['ApiAdminController', 'summary'],          [$requireAdmin]);
    $router->get('/api/admin/stats',                 ['ApiAdminController', 'summary'],          [$requireAdmin]);

    // Admin Users & Pending Approvals CRUD
    $router->get('/api/admin/users',                 ['ApiAdminController', 'listUsers'],        [$requireAdmin]);
    $router->post('/api/admin/users',                ['ApiAdminController', 'createUser'],       [$requireAdmin]);
    $router->put('/api/admin/users/{id}',            ['ApiAdminController', 'updateUser'],       [$requireAdmin]);
    $router->patch('/api/admin/users/{id}',          ['ApiAdminController', 'updateUser'],       [$requireAdmin]);
    $router->delete('/api/admin/users/{id}',         ['ApiAdminController', 'deleteUser'],       [$requireAdmin]);
    $router->get('/api/admin/pending-users',         ['ApiAuthController',  'pendingUsers'],     [$requireAdmin]);
    $router->patch('/api/admin/users/{id}/status',   ['ApiAdminController', 'updateUserStatus'], [$requireAdmin]);
    $router->put('/api/admin/users/{id}/status',     ['ApiAdminController', 'updateUserStatus'], [$requireAdmin]);
    $router->patch('/api/admin/users/{id}/role',     ['ApiAdminController', 'updateUserRole'],   [$requireAdmin]);
    $router->put('/api/admin/users/{id}/role',       ['ApiAdminController', 'updateUserRole'],   [$requireAdmin]);
    $router->post('/api/admin/users/{id}/approve',   ['ApiAuthController',  'approveUser'],      [$requireAdmin]);
    $router->post('/api/admin/users/{id}/reject',    ['ApiAuthController',  'rejectUser'],       [$requireAdmin]);

    // Admin Domain Data Manipulation: Job Postings
    $router->get('/api/admin/job-postings',          ['ApiAdminController', 'listJobPostings'],   [$requireAdmin]);
    $router->post('/api/admin/job-postings',         ['ApiAdminController', 'createJobPosting'],  [$requireAdmin]);
    $router->put('/api/admin/job-postings/{id}',     ['ApiAdminController', 'updateJobPosting'],  [$requireAdmin]);
    $router->patch('/api/admin/job-postings/{id}',   ['ApiAdminController', 'updateJobPosting'],  [$requireAdmin]);
    $router->delete('/api/admin/job-postings/{id}',  ['ApiAdminController', 'deleteJobPosting'],  [$requireAdmin]);

    // Admin Domain Data Manipulation: Applications
    $router->get('/api/admin/applications',          ['ApiAdminController', 'listApplications'],  [$requireAdmin]);
    $router->post('/api/admin/applications',         ['ApiAdminController', 'createApplication'], [$requireAdmin]);
    $router->put('/api/admin/applications/{id}',     ['ApiAdminController', 'updateApplication'], [$requireAdmin]);
    $router->patch('/api/admin/applications/{id}',   ['ApiAdminController', 'updateApplication'], [$requireAdmin]);
    $router->delete('/api/admin/applications/{id}',  ['ApiAdminController', 'deleteApplication'], [$requireAdmin]);

    // Admin Mail Testing & Status
    $router->get('/api/admin/mail/status',           ['ApiAdminController', 'mailStatus'],        [$requireAdmin]);
    $router->post('/api/admin/mail/test',            ['ApiAdminController', 'sendTestMail'],      [$requireAdmin]);

    // -------------------------------------------------------------
    // REST API: Development / Testing Utilities
    // -------------------------------------------------------------
    $router->get('/api/trigger-500', function (): void {
        throw new \Exception('Database connection failed');
    });

    // -------------------------------------------------------------
    // REST API: Users CRUD (ADMIN or `self` ownership)
    // -------------------------------------------------------------
    $router->get('/api/users',              ['ApiUserController', 'index'],   [$requireAdmin]);
    $router->post('/api/users',             ['ApiUserController', 'store'],   [$requireAdmin]);
    $router->get('/api/users/{id}',         ['ApiUserController', 'show'],    [$requireAuth]);
    $router->put('/api/users/{id}',         ['ApiUserController', 'update'],  [$requireAuth]);
    $router->patch('/api/users/{id}',       ['ApiUserController', 'update'],  [$requireAuth]);
    $router->post('/api/users/{id}',        ['ApiUserController', 'update'],  [$requireAuth]);
    $router->post('/api/users/{id}/update', ['ApiUserController', 'update'],  [$requireAuth]);
    $router->delete('/api/users/{id}',      ['ApiUserController', 'destroy'], [$requireAdmin]);
    $router->post('/api/users/{id}/delete', ['ApiUserController', 'destroy'], [$requireAdmin]);

    // -------------------------------------------------------------
    // REST API: Job Postings (Public Read; ALUMNI `self` / ADMIN Write)
    // -------------------------------------------------------------
    $router->get('/api/job-postings',              ['ApiJobPostingController', 'index']);
    $router->post('/api/job-postings',             ['ApiJobPostingController', 'store'],   [$requireJobPublisher]);
    $router->get('/api/job-postings/{id}',         ['ApiJobPostingController', 'show']);
    $router->put('/api/job-postings/{id}',         ['ApiJobPostingController', 'update'],  [$requireJobPublisher]);
    $router->patch('/api/job-postings/{id}',       ['ApiJobPostingController', 'update'],  [$requireJobPublisher]);
    $router->delete('/api/job-postings/{id}',      ['ApiJobPostingController', 'destroy'], [$requireJobPublisher]);
    $router->post('/api/job-postings/{id}/delete', ['ApiJobPostingController', 'destroy'], [$requireJobPublisher]);

    // Nested Job Postings Read Endpoints (Public)
    $router->get('/api/companies/{id}/job-postings', ['ApiJobPostingController', 'byCompany']);
    $router->get('/api/users/{id}/job-postings',     ['ApiJobPostingController', 'byUser']);

    // -------------------------------------------------------------
    // REST API: Applications (Protected with `self` / Poster / ADMIN rules)
    // -------------------------------------------------------------
    $router->get('/api/applications',              ['ApiApplicationController', 'index'],   [$requireAdmin]);
    $router->post('/api/applications',             ['ApiApplicationController', 'store'],   [$requireApplicant]);
    $router->get('/api/applications/{id}',         ['ApiApplicationController', 'show'],    [$requireAuth]);
    $router->put('/api/applications/{id}',         ['ApiApplicationController', 'update'],  [$requireAuth]);
    $router->patch('/api/applications/{id}',       ['ApiApplicationController', 'update'],  [$requireAuth]);
    $router->delete('/api/applications/{id}',      ['ApiApplicationController', 'destroy'], [$requireAuth]);
    $router->post('/api/applications/{id}/delete', ['ApiApplicationController', 'destroy'], [$requireAuth]);

    // Nested Applications Endpoints
    $router->get('/api/job-postings/{id}/applications',  ['ApiApplicationController', 'byJobPosting'], [$requireJobPublisher]);
    $router->post('/api/job-postings/{id}/applications', ['ApiApplicationController', 'apply'],        [$requireApplicant]);
    $router->get('/api/users/{id}/applications',         ['ApiApplicationController', 'byUser'],       [$requireAuth]);
};
