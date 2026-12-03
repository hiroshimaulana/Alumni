<?php
/**
 * Automated Test Suite for Alumni Portal API, Router, Admin Approval & JWT RBAC
 * Istanbul University MIS
 */

foreach (['SMTP_HOST', 'MAILTRAP_API_TOKEN', 'MAILTRAP_INBOX_ID', 'CLOUDINARY_CLOUD_NAME', 'CLOUDINARY_API_KEY', 'CLOUDINARY_API_SECRET'] as $k) {
    putenv("{$k}=");
    $_ENV[$k] = '';
    $_SERVER[$k] = '';
}

require_once __DIR__ . '/../models/User.php';
require_once __DIR__ . '/../models/JobPosting.php';
require_once __DIR__ . '/../models/Application.php';
require_once __DIR__ . '/../middleware/JwtService.php';
require_once __DIR__ . '/../middleware/AuthMiddleware.php';
require_once __DIR__ . '/../database/seeders/UserSeeder.php';
require_once __DIR__ . '/../services/MailService.php';
require_once __DIR__ . '/../services/CloudinaryService.php';

class ApiTester {
    private int $passed = 0;
    private int $failed = 0;

    private function resetAll(): void {
        User::reset();
        User::resetPasswordTokens();
        JobPosting::reset();
        Application::reset();
        AuthMiddleware::resetRevocations();
        MailService::resetPreviews();
    }

    public function run(): void {
        echo "========================================================\n";
        echo "  Starting Istanbul University MIS API Endpoint Tests   \n";
        echo "========================================================\n\n";

        $this->resetAll();

        // Issue fresh signed JWTs for seeded APPROVED accounts (Admin #1, Alumni #3, Student #4)
        $adminJwt   = JwtService::sign(['id' => 1, 'name' => 'MIS Portal Admin', 'email' => 'admin@istanbul.edu.tr', 'role' => 'ADMIN']);
        $alumniJwt  = JwtService::sign(['id' => 3, 'name' => 'Mert Yılmaz', 'email' => 'alumni.mert@example.com', 'role' => 'ALUMNI']);
        $studentJwt = JwtService::sign(['id' => 4, 'name' => 'Ayşe Öztürk', 'email' => 'student.ayse@ogr.iu.edu.tr', 'role' => 'STUDENT']);

        $adminHeaders   = ['HTTP_AUTHORIZATION' => 'Bearer ' . $adminJwt,   'CONTENT_TYPE' => 'application/json'];
        $alumniHeaders  = ['HTTP_AUTHORIZATION' => 'Bearer ' . $alumniJwt,  'CONTENT_TYPE' => 'application/json'];
        $studentHeaders = ['HTTP_AUTHORIZATION' => 'Bearer ' . $studentJwt, 'CONTENT_TYPE' => 'application/json'];

        // --------------------------------------------------------
        // Core Router & Public View Tests
        // --------------------------------------------------------
        $res = $this->simulateRequest('GET', '/auto');
        $this->assert("GET /auto returns 'ok'", $res['body'] === 'ok');
        $this->assert("GET /auto status is 200", $res['status'] === 200);

        $res = $this->simulateRequest('GET', '/auto/');
        $this->assert("GET /auto/ returns 'ok'", $res['body'] === 'ok');

        $res = $this->simulateRequest('GET', '/auto/hello');
        $this->assert("GET /auto/hello returns 'Hello, World!'", $res['body'] === 'Hello, World!');

        $res = $this->simulateRequest('GET', '/auto/hello/senol');
        $this->assert("GET /auto/hello/senol returns 'Hello, senol!'", $res['body'] === 'Hello, senol!');

        $res = $this->simulateRequest('GET', '/auto/sum/10/5');
        $json = json_decode($res['body'], true);
        $this->assert("GET /auto/sum/10/5 returns JSON with sum = 15", isset($json['sum']) && $json['sum'] === 15);

        $res = $this->simulateRequest('GET', '/auto/sum/invalid/5');
        $json = json_decode($res['body'], true);
        $this->assert("GET /auto/sum/invalid/5 returns 400 validation error", $res['status'] === 400 && isset($json['error']));

        $res = $this->simulateRequest('GET', '/');
        $this->assert("GET / renders main HTML view with auth.js", strpos($res['body'], 'Faculty of Economics') !== false && strpos($res['body'], '/auth.js') !== false);

        $res = $this->simulateRequest('GET', '/about');
        $this->assert("GET /about renders about HTML view", strpos($res['body'], 'About Our Department') !== false);

        $res = $this->simulateRequest('GET', '/register');
        $this->assert("GET /register renders Registration UI with required fields",
            $res['status'] === 200
            && strpos($res['body'], 'registerForm') !== false
            && strpos($res['body'], 'regStudentId') !== false
            && strpos($res['body'], 'regGraduationYear') !== false
        );

        $res = $this->simulateRequest('GET', '/login');
        $this->assert("GET /login renders Login UI", $res['status'] === 200 && strpos($res['body'], 'loginForm') !== false);

        $res = $this->simulateRequest('GET', '/admin/approvals');
        $this->assert("GET /admin/approvals renders Admin Approvals UI", $res['status'] === 200 && strpos($res['body'], 'Registration Approvals') !== false);

        $res = $this->simulateRequest('GET', '/admin');
        $this->assert("GET /admin renders unified Admin Panel UI", $res['status'] === 200 && strpos($res['body'], 'MIS Portal Admin Panel') !== false);

        $res = $this->simulateRequest('GET', '/profile');
        $this->assert("GET /profile renders My Profile UI", $res['status'] === 200 && strpos($res['body'], 'profileForm') !== false);

        $res = $this->simulateRequest('GET', '/dashboard');
        $this->assert("GET /dashboard renders Role Workspace Router", $res['status'] === 200 && strpos($res['body'], 'Opening Your Dashboard') !== false);

        $res = $this->simulateRequest('GET', '/dashboard/student');
        $this->assert("GET /dashboard/student renders Student Dashboard UI", $res['status'] === 200 && strpos($res['body'], 'Student Dashboard') !== false);

        $res = $this->simulateRequest('GET', '/dashboard/alumni');
        $this->assert("GET /dashboard/alumni renders Alumni Dashboard UI", $res['status'] === 200 && strpos($res['body'], 'Alumni Dashboard') !== false);

        $res = $this->simulateRequest('GET', '/auth.js');
        $this->assert("GET /auth.js delivers shared client auth script", $res['status'] === 200 && strpos($res['body'], 'PortalAuth') !== false);

        $res = $this->simulateRequest('GET', '/alumni');
        $json = json_decode($res['body'], true);
        $this->assert("GET /alumni returns valid JSON with status success", isset($json['status']) && $json['status'] === 'success');

        // --------------------------------------------------------
        // User Model & Default Seeded Admin Tests
        // --------------------------------------------------------
        $this->resetAll();
        $initialCount = User::count();
        $this->assert("User Model initializes with 5 seeded records", $initialCount === 5, "Expected 5, got: {$initialCount}");

        $seededAdmin = User::findByEmail('admin@istanbul.edu.tr');
        $this->assert("Default ADMIN is seeded with role=ADMIN and status=APPROVED",
            $seededAdmin !== null
            && $seededAdmin['role'] === 'ADMIN'
            && $seededAdmin['status'] === 'APPROVED'
            && !isset($seededAdmin['passwordHash'])
        );

        $created = User::create([
            'name'           => 'Unit Test Student',
            'email'          => 'unit.test@istanbul.edu.tr',
            'password'       => 'UnitPass123!',
            'role'           => 'STUDENT',
            'studentId'      => '2025050001',
            'department'     => 'Management Information Systems',
            'graduationYear' => 2029,
        ]);
        $this->assert("User Model creates STUDENT record defaulting to status=PENDING without exposing passwordHash",
            $created['id'] === 6
            && $created['role'] === 'STUDENT'
            && $created['status'] === 'PENDING'
            && $created['studentId'] === '2025050001'
            && $created['graduationYear'] === 2029
            && !isset($created['passwordHash'])
        );
        $this->resetAll();

        // --------------------------------------------------------
        // Task 2: Public Registration (POST /api/register)
        // --------------------------------------------------------
        // Reject role = ADMIN
        $res = $this->simulateRequest('POST', '/api/register', json_encode([
            'name'           => 'Malicious Escalator',
            'email'          => 'hacker@example.com',
            'password'       => 'Secret123!',
            'role'           => 'ADMIN',
            'studentId'      => '0000',
            'department'     => 'MIS',
            'graduationYear' => 2026,
        ]), ['CONTENT_TYPE' => 'application/json']);
        $this->assert("POST /api/register with role=ADMIN is strictly rejected (403)", $res['status'] === 403);

        // Reject missing / invalid fields
        $res = $this->simulateRequest('POST', '/api/register', json_encode([
            'email' => 'incomplete@ogr.iu.edu.tr',
        ]), ['CONTENT_TYPE' => 'application/json']);
        $this->assert("POST /api/register with missing fields returns 400", $res['status'] === 400);

        $res = $this->simulateRequest('POST', '/api/register', json_encode([
            'name'     => 'Bad Email',
            'email'    => 'not-an-email',
            'password' => 'Secret123!',
            'role'     => 'STUDENT',
        ]), ['CONTENT_TYPE' => 'application/json']);
        $this->assert("POST /api/register with invalid email returns 400", $res['status'] === 400);

        // Valid STUDENT registration -> 201, status = PENDING, NO token issued
        $res = $this->simulateRequest('POST', '/api/register', json_encode([
            'name'            => 'Elif Demir',
            'email'           => 'elif.demir@ogr.iu.edu.tr',
            'password'        => 'ElifPass2026!',
            'confirmPassword' => 'ElifPass2026!',
            'role'            => 'STUDENT',
            'studentId'       => '2024050199',
            'department'      => 'Management Information Systems',
            'graduationYear'  => 2028,
        ]), ['CONTENT_TYPE' => 'application/json']);
        $regJson = json_decode($res['body'], true);
        $this->assert("POST /api/register creates PENDING account with 201 and NO active token",
            $res['status'] === 201
            && ($regJson['user']['status'] ?? '') === 'PENDING'
            && ($regJson['user']['role'] ?? '') === 'STUDENT'
            && ($regJson['user']['studentId'] ?? '') === '2024050199'
            && !isset($regJson['token'])
        );
        $newPendingId = (int)($regJson['user']['id'] ?? 0);

        // Duplicate email registration -> 409 Conflict
        $res = $this->simulateRequest('POST', '/api/register', json_encode([
            'name'     => 'Elif Duplicate',
            'email'    => 'elif.demir@ogr.iu.edu.tr',
            'password' => 'ElifPass2026!',
            'role'     => 'ALUMNI',
        ]), ['CONTENT_TYPE' => 'application/json']);
        $this->assert("POST /api/register duplicate email returns 409 Conflict", $res['status'] === 409);

        // --------------------------------------------------------
        // Task 3: Login, Approval Gates, JWT & Logout
        // --------------------------------------------------------
        // Anti-enumeration check: unknown email vs wrong password return identical 401 message
        $resUnknown = $this->simulateRequest('POST', '/api/login', json_encode([
            'email'    => 'nonexistent.person@example.com',
            'password' => 'WrongPass123!',
        ]), ['CONTENT_TYPE' => 'application/json']);
        $jsonUnknown = json_decode($resUnknown['body'], true);

        $resWrongPw = $this->simulateRequest('POST', '/api/login', json_encode([
            'email'    => 'admin@istanbul.edu.tr',
            'password' => 'WrongPass123!',
        ]), ['CONTENT_TYPE' => 'application/json']);
        $jsonWrongPw = json_decode($resWrongPw['body'], true);

        $this->assert("POST /api/login unknown email returns 401 'Invalid email or password'",
            $resUnknown['status'] === 401 && ($jsonUnknown['message'] ?? '') === 'Invalid email or password'
        );
        $this->assert("POST /api/login wrong password returns identical 401 'Invalid email or password'",
            $resWrongPw['status'] === 401 && ($jsonWrongPw['message'] ?? '') === ($jsonUnknown['message'] ?? 'mismatch')
        );

        // Login with valid password while status === PENDING -> 403
        $resPendingLogin = $this->simulateRequest('POST', '/api/login', json_encode([
            'email'    => 'elif.demir@ogr.iu.edu.tr',
            'password' => 'ElifPass2026!',
        ]), ['CONTENT_TYPE' => 'application/json']);
        $jsonPendingLogin = json_decode($resPendingLogin['body'], true);
        $this->assert("POST /api/login for PENDING user returns 403 'Your account is pending admin approval'",
            $resPendingLogin['status'] === 403
            && ($jsonPendingLogin['message'] ?? '') === 'Your account is pending admin approval'
        );

        // Seeded ADMIN login -> 200 with signed JWT containing { id, name, email, role, exp }
        $resAdminLogin = $this->simulateRequest('POST', '/api/login', json_encode([
            'email'    => 'admin@istanbul.edu.tr',
            'password' => 'AdminMis2026!',
        ]), ['CONTENT_TYPE' => 'application/json']);
        $jsonAdminLogin = json_decode($resAdminLogin['body'], true);
        $liveAdminToken = $jsonAdminLogin['token'] ?? '';
        $verifiedClaims = JwtService::verify($liveAdminToken);
        $this->assert("POST /api/login for APPROVED ADMIN returns 200 and signed HS256 JWT with exp",
            $resAdminLogin['status'] === 200
            && is_array($verifiedClaims)
            && ($verifiedClaims['role'] ?? '') === 'ADMIN'
            && isset($verifiedClaims['exp'])
            && ($jsonAdminLogin['user']['email'] ?? '') === 'admin@istanbul.edu.tr'
        );

        // Non-admin cannot access Admin Approvals queue or approve users (403)
        $resStudentAdminList = $this->simulateRequest('GET', '/api/admin/users?status=PENDING', '', $studentHeaders);
        $this->assert("GET /api/admin/users with STUDENT token returns 403 Forbidden", $resStudentAdminList['status'] === 403);

        $resStudentApprove = $this->simulateRequest('PATCH', "/api/admin/users/{$newPendingId}/status", json_encode(['status' => 'APPROVED']), $studentHeaders);
        $this->assert("PATCH /api/admin/users/{id}/status with STUDENT token returns 403 Forbidden", $resStudentApprove['status'] === 403);

        // ADMIN fetches PENDING queue -> includes newly registered user
        $resPendingQueue = $this->simulateRequest('GET', '/api/admin/users?status=PENDING', '', ['HTTP_AUTHORIZATION' => 'Bearer ' . $liveAdminToken]);
        $queueJson = json_decode($resPendingQueue['body'], true);
        $this->assert("ADMIN GET /api/admin/users?status=PENDING lists pending users",
            $resPendingQueue['status'] === 200 && ($queueJson['count'] ?? 0) >= 2
        );

        // ADMIN rejects seeded pending user #5 (Can Aydın) -> login returns 403 declined
        $resReject = $this->simulateRequest('PATCH', '/api/admin/users/5/status', json_encode(['status' => 'REJECTED']), [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $liveAdminToken,
            'CONTENT_TYPE'       => 'application/json',
        ]);
        $this->assert("ADMIN PATCH /api/admin/users/5/status rejects user #5", $resReject['status'] === 200);

        $resRejectedLogin = $this->simulateRequest('POST', '/api/login', json_encode([
            'email'    => 'student.can@ogr.iu.edu.tr',
            'password' => 'StudentPass123!',
        ]), ['CONTENT_TYPE' => 'application/json']);
        $jsonRejectedLogin = json_decode($resRejectedLogin['body'], true);
        $this->assert("POST /api/login for REJECTED user returns 403 'Your registration request was declined'",
            $resRejectedLogin['status'] === 403
            && ($jsonRejectedLogin['message'] ?? '') === 'Your registration request was declined'
        );

        // ADMIN approves Elif (#$newPendingId) -> Elif can now log in and receive JWT!
        $resApprove = $this->simulateRequest('PATCH', "/api/admin/users/{$newPendingId}/status", json_encode(['status' => 'APPROVED']), [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $liveAdminToken,
            'CONTENT_TYPE'       => 'application/json',
        ]);
        $this->assert("ADMIN PATCH /api/admin/users/{id}/status approves pending user", $resApprove['status'] === 200);

        $resElifLogin = $this->simulateRequest('POST', '/api/login', json_encode([
            'email'    => 'elif.demir@ogr.iu.edu.tr',
            'password' => 'ElifPass2026!',
        ]), ['CONTENT_TYPE' => 'application/json']);
        $jsonElifLogin = json_decode($resElifLogin['body'], true);
        $elifToken = $jsonElifLogin['token'] ?? '';
        $this->assert("Approved user logs in with 200 and receives valid JWT",
            $resElifLogin['status'] === 200 && $elifToken !== '' && ($jsonElifLogin['user']['role'] ?? '') === 'STUDENT'
        );

        // Logout revokes token -> subsequent protected call returns 401
        $resLogout = $this->simulateRequest('POST', '/api/logout', '{}', [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $elifToken,
            'CONTENT_TYPE'       => 'application/json',
        ]);
        $this->assert("POST /api/logout succeeds with 200 OK", $resLogout['status'] === 200);

        $resAfterLogout = $this->simulateRequest('GET', '/api/profile', '', ['HTTP_AUTHORIZATION' => 'Bearer ' . $elifToken]);
        $this->assert("Revoked token after logout returns 401 Unauthorized on GET /api/profile", $resAfterLogout['status'] === 401);

        // Re-login as Elif, then ADMIN sets Elif's status to REJECTED -> live status check rejects unexpired JWT with 401
        $resElifLogin2 = $this->simulateRequest('POST', '/api/login', json_encode([
            'email'    => 'elif.demir@ogr.iu.edu.tr',
            'password' => 'ElifPass2026!',
        ]), ['CONTENT_TYPE' => 'application/json']);
        $elifToken2 = json_decode($resElifLogin2['body'], true)['token'] ?? '';
        $this->simulateRequest('PATCH', "/api/admin/users/{$newPendingId}/status", json_encode(['status' => 'REJECTED']), [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $liveAdminToken,
            'CONTENT_TYPE'       => 'application/json',
        ]);
        $resRevokedStatus = $this->simulateRequest('GET', '/api/profile', '', ['HTTP_AUTHORIZATION' => 'Bearer ' . $elifToken2]);
        $this->assert("Unexpired JWT of user whose status changed from APPROVED to REJECTED returns 401", $resRevokedStatus['status'] === 401);

        // --------------------------------------------------------
        // Task 4: Middleware Edge Cases & `self` Ownership Enforcement
        // --------------------------------------------------------
        // Missing, tampered, and expired JWT checks
        $resNoToken = $this->simulateRequest('GET', '/api/profile');
        $this->assert("GET /api/profile without token returns 401 Unauthorized", $resNoToken['status'] === 401);

        $resTampered = $this->simulateRequest('GET', '/api/profile', '', ['HTTP_AUTHORIZATION' => 'Bearer ' . $studentJwt . 'tampered']);
        $this->assert("GET /api/profile with tampered JWT signature returns 401", $resTampered['status'] === 401);

        $expiredJwt = JwtService::sign(['id' => 4, 'name' => 'Ayşe Öztürk', 'email' => 'student.ayse@ogr.iu.edu.tr', 'role' => 'STUDENT'], -30);
        $resExpired = $this->simulateRequest('GET', '/api/profile', '', ['HTTP_AUTHORIZATION' => 'Bearer ' . $expiredJwt]);
        $this->assert("GET /api/profile with expired JWT returns 401", $resExpired['status'] === 401);

        // Valid STUDENT token on GET /api/profile
        $resProfile = $this->simulateRequest('GET', '/api/profile', '', $studentHeaders);
        $profJson = json_decode($resProfile['body'], true);
        $this->assert("GET /api/profile with valid STUDENT token returns 200 and user context",
            $resProfile['status'] === 200 && ($profJson['user']['id'] ?? 0) === 4
        );

        // Users RBAC & `self` ownership
        $resListUsersForbidden = $this->simulateRequest('GET', '/api/users', '', $studentHeaders);
        $this->assert("STUDENT GET /api/users returns 403 Forbidden", $resListUsersForbidden['status'] === 403);

        $resListUsersAdmin = $this->simulateRequest('GET', '/api/users', '', $adminHeaders);
        $this->assert("ADMIN GET /api/users returns 200 OK", $resListUsersAdmin['status'] === 200);

        $resSelfShow = $this->simulateRequest('GET', '/api/users/4', '', $studentHeaders);
        $this->assert("STUDENT GET /api/users/4 (`self`) returns 200 OK", $resSelfShow['status'] === 200);

        $resOtherShow = $this->simulateRequest('GET', '/api/users/3', '', $studentHeaders);
        $this->assert("STUDENT GET /api/users/3 (other user) returns 403 Forbidden", $resOtherShow['status'] === 403);

        $resSelfUpdate = $this->simulateRequest('PUT', '/api/users/4', json_encode(['department' => 'MIS Honors Track']), $studentHeaders);
        $this->assert("STUDENT PUT /api/users/4 (`self` profile field) returns 200 OK", $resSelfUpdate['status'] === 200);

        $resEscalate = $this->simulateRequest('PUT', '/api/users/4', json_encode(['role' => 'ADMIN']), $studentHeaders);
        $this->assert("STUDENT PUT /api/users/4 attempting role=ADMIN returns 403 Forbidden", $resEscalate['status'] === 403);

        $resOtherUpdate = $this->simulateRequest('PUT', '/api/users/3', json_encode(['name' => 'Hijack']), $studentHeaders);
        $this->assert("STUDENT PUT /api/users/3 (other user) returns 403 Forbidden", $resOtherUpdate['status'] === 403);

        // Job Postings RBAC & `self` poster ownership
        $resPublicJobs = $this->simulateRequest('GET', '/api/job-postings');
        $this->assert("Guest GET /api/job-postings is allowed (200 OK)", $resPublicJobs['status'] === 200);

        $resGuestCreateJob = $this->simulateRequest('POST', '/api/job-postings', json_encode([
            'company_name' => 'Anon Co', 'title' => 'Role', 'description' => 'Desc'
        ]), ['CONTENT_TYPE' => 'application/json']);
        $this->assert("Guest POST /api/job-postings returns 401 Unauthorized", $resGuestCreateJob['status'] === 401);

        $resStudentCreateJob = $this->simulateRequest('POST', '/api/job-postings', json_encode([
            'company_name' => 'Student Co', 'title' => 'Intern', 'description' => 'Desc'
        ]), $studentHeaders);
        $this->assert("STUDENT POST /api/job-postings returns 403 Forbidden", $resStudentCreateJob['status'] === 403);

        $resAlumniCreateJob = $this->simulateRequest('POST', '/api/job-postings', json_encode([
            'company_name'     => 'Turkcell Technology',
            'title'            => 'BI Analyst Graduate',
            'description'      => 'Business intelligence data visualization and SQL analytics.',
            'employment_type'  => 'full_time',
            'location'         => 'Istanbul, Turkey',
            'experience_level' => 'entry',
        ]), $alumniHeaders);
        $createdJobJson = json_decode($resAlumniCreateJob['body'], true);
        $alumniJobId = (int)($createdJobJson['data']['id'] ?? 0);
        $this->assert("ALUMNI POST /api/job-postings creates job owned by req.user.id (201)",
            $resAlumniCreateJob['status'] === 201 && (int)($createdJobJson['data']['posted_by_user_id'] ?? 0) === 3
        );

        // Alumni #3 tries to edit Job #1 (owned by user #1) -> 403; edits own Job #$alumniJobId -> 200
        $resEditOtherJob = $this->simulateRequest('PUT', '/api/job-postings/1', json_encode(['title' => 'Unauthorized Edit']), $alumniHeaders);
        $this->assert("ALUMNI PUT /api/job-postings/1 (not owner) returns 403 Forbidden", $resEditOtherJob['status'] === 403);

        $resEditOwnJob = $this->simulateRequest('PUT', "/api/job-postings/{$alumniJobId}", json_encode(['title' => 'Lead BI Analyst', 'salary' => 85000]), $alumniHeaders);
        $this->assert("ALUMNI PUT own job posting (`self`) returns 200 OK", $resEditOwnJob['status'] === 200);

        // Validation 422 on JobPosting update (ADMIN updating job #1)
        $resInvalidJob = $this->simulateRequest('PUT', '/api/job-postings/1', json_encode(['title' => '', 'salary' => -500]), $adminHeaders);
        $invalidJobJson = json_decode($resInvalidJob['body'], true);
        $this->assert("PUT /api/job-postings with empty title and negative salary returns 422 with details",
            $resInvalidJob['status'] === 422
            && isset($invalidJobJson['details']['title'])
            && isset($invalidJobJson['details']['salary'])
        );

        // Applications RBAC & `self` candidate vs. job-owner checks
        $resStudentApply = $this->simulateRequest('POST', "/api/job-postings/{$alumniJobId}/applications", json_encode([
            'cover_letter' => 'Excited to apply as an IU MIS student!',
            'resume_url'   => '/uploads/resumes/ayse_cv.pdf',
        ]), $studentHeaders);
        $studentAppJson = json_decode($resStudentApply['body'], true);
        $studentAppId = (int)($studentAppJson['data']['id'] ?? 0);
        $this->assert("STUDENT POST /api/job-postings/{id}/applications submits own application (201)",
            $resStudentApply['status'] === 201 && (int)($studentAppJson['data']['user_id'] ?? 0) === 4
        );

        // Student cannot self-approve their own application status -> 403
        $resSelfAccept = $this->simulateRequest('PUT', "/api/applications/{$studentAppId}", json_encode(['status' => 'accepted']), $studentHeaders);
        $this->assert("STUDENT PUT /api/applications/{id} attempting to change status returns 403", $resSelfAccept['status'] === 403);

        // Alumni job owner (#3) CAN list applications for their job and transition status -> 200
        $resPosterListApps = $this->simulateRequest('GET', "/api/job-postings/{$alumniJobId}/applications", '', $alumniHeaders);
        $this->assert("ALUMNI job owner GET /api/job-postings/{id}/applications returns 200 OK", $resPosterListApps['status'] === 200);

        $resPosterReview = $this->simulateRequest('PUT', "/api/applications/{$studentAppId}", json_encode([
            'status'   => 'shortlisted',
            'feedback' => 'Invited to technical interview.',
        ]), $alumniHeaders);
        $this->assert("ALUMNI job owner PUT /api/applications/{id} updates status to shortlisted (200)", $resPosterReview['status'] === 200);

        // Student views own application history (`self`) -> 200; other user's -> 403
        $resOwnHistory = $this->simulateRequest('GET', '/api/users/4/applications', '', $studentHeaders);
        $this->assert("STUDENT GET /api/users/4/applications (`self`) returns 200 OK", $resOwnHistory['status'] === 200);

        $resOtherHistory = $this->simulateRequest('GET', '/api/users/3/applications', '', $studentHeaders);
        $this->assert("STUDENT GET /api/users/3/applications (other user) returns 403 Forbidden", $resOtherHistory['status'] === 403);

        // --------------------------------------------------------
        // Tasks 5–7: Self Profile API, Admin Panel CRUD, Role Promotion & CLI Script
        // --------------------------------------------------------
        $resSelfProfilePut = $this->simulateRequest('PUT', '/api/profile', json_encode([
            'currentCompany'          => 'AWS Cloud Lab',
            'currentTitle'            => 'MIS Data Intern',
            'isAvailableForMentoring' => 0,
        ]), $studentHeaders);
        $profPutJson = json_decode($resSelfProfilePut['body'], true);
        $this->assert("PUT /api/profile updates authenticated user's own career details (200)",
            $resSelfProfilePut['status'] === 200 && ($profPutJson['data']['currentCompany'] ?? '') === 'AWS Cloud Lab'
        );

        $resSelfProfileEscalate = $this->simulateRequest('PUT', '/api/profile', json_encode(['role' => 'ADMIN']), $studentHeaders);
        $this->assert("PUT /api/profile attempting role=ADMIN returns 403 Forbidden", $resSelfProfileEscalate['status'] === 403);

        // Admin summary stats & domain endpoints
        $resAdminStats = $this->simulateRequest('GET', '/api/admin/stats', '', $adminHeaders);
        $statsJson = json_decode($resAdminStats['body'], true);
        $this->assert("GET /api/admin/stats returns user, role, job, and application counts",
            $resAdminStats['status'] === 200
            && isset($statsJson['data']['students_count'], $statsJson['data']['alumni_count'], $statsJson['data']['job_postings_count'], $statsJson['data']['applications_count'])
        );

        // Admin self-demote & self-delete safeguards
        $resSelfDemote = $this->simulateRequest('PATCH', '/api/admin/users/1/role', json_encode(['role' => 'STUDENT']), $adminHeaders);
        $this->assert("ADMIN cannot demote their own active ADMIN account (400)", $resSelfDemote['status'] === 400);

        $resSelfDelete = $this->simulateRequest('DELETE', '/api/admin/users/1', '', $adminHeaders);
        $this->assert("ADMIN cannot delete their own active ADMIN account (400)", $resSelfDelete['status'] === 400);

        // Admin promotes another user's role
        $resPromoteRole = $this->simulateRequest('PATCH', '/api/admin/users/2/role', json_encode(['role' => 'ADMIN']), $adminHeaders);
        $promoteJson = json_decode($resPromoteRole['body'], true);
        $this->assert("ADMIN PATCH /api/admin/users/2/role promotes user #2 to ADMIN (200)",
            $resPromoteRole['status'] === 200 && ($promoteJson['data']['role'] ?? '') === 'ADMIN'
        );

        // Non-admin blocked from /api/admin/job-postings and /api/admin/applications
        $resAlumniAdminJobs = $this->simulateRequest('GET', '/api/admin/job-postings', '', $alumniHeaders);
        $this->assert("ALUMNI GET /api/admin/job-postings returns 403 Forbidden", $resAlumniAdminJobs['status'] === 403);

        // Admin domain CRUD on /api/admin/job-postings & /api/admin/applications
        $resAdminCreateJob = $this->simulateRequest('POST', '/api/admin/job-postings', json_encode([
            'title'            => 'MIS Research Assistant',
            'company_name'     => 'Istanbul University MIS Dept',
            'description'      => 'Assist faculty accreditation and data analytics research.',
            'employment_type'  => 'part_time',
            'experience_level' => 'entry',
            'location'         => 'Beyazit Campus',
        ]), $adminHeaders);
        $adminJobId = (int)(json_decode($resAdminCreateJob['body'], true)['data']['id'] ?? 0);
        $this->assert("ADMIN POST /api/admin/job-postings creates domain job record (201)", $resAdminCreateJob['status'] === 201 && $adminJobId > 0);

        $resAdminDeleteJob = $this->simulateRequest('DELETE', "/api/admin/job-postings/{$adminJobId}", '', $adminHeaders);
        $this->assert("ADMIN DELETE /api/admin/job-postings/{id} deletes domain job record (200)", $resAdminDeleteJob['status'] === 200);

        // CLI Script: database/promote-admin.php promotes an email to role=ADMIN, status=APPROVED
        $cliScript = escapeshellarg(realpath(__DIR__ . '/../database/promote-admin.php'));
        $cliOut = shell_exec("php {$cliScript} cli.promoted@istanbul.edu.tr --name=\"CLI Admin\" --password=\"CliAdmin2026!\"");
        User::reload();
        $cliUser = User::findByEmail('cli.promoted@istanbul.edu.tr');
        $this->assert("CLI promote-admin.php creates/promotes account with role=ADMIN and status=APPROVED",
            $cliUser !== null
            && $cliUser['role'] === 'ADMIN'
            && $cliUser['status'] === 'APPROVED'
            && strpos((string)$cliOut, '[OK]') !== false
        );

        $resCliLogin = $this->simulateRequest('POST', '/api/login', json_encode([
            'email'    => 'cli.promoted@istanbul.edu.tr',
            'password' => 'CliAdmin2026!',
        ]), ['CONTENT_TYPE' => 'application/json']);
        $cliLoginJson = json_decode($resCliLogin['body'], true);
        $this->assert("CLI-promoted ADMIN can immediately log in and receive ADMIN JWT (200)",
            $resCliLogin['status'] === 200 && ($cliLoginJson['user']['role'] ?? '') === 'ADMIN'
        );

        // Idempotent Test Accounts Seeder (4 pre-approved accounts: admin1, admin2, alumni, student)
        $userSeeder = new UserSeeder();
        $firstRun = $userSeeder->run();
        $countAfterFirstSeed = User::count();
        $secondRun = $userSeeder->run();
        $countAfterSecondSeed = User::count();
        $this->assert("UserSeeder runs idempotently across multiple executions without duplicates",
            $firstRun['created'] === 4
            && $secondRun['created'] === 0
            && $secondRun['updated'] === 4
            && $countAfterFirstSeed === $countAfterSecondSeed
        );

        $expectedLogins = [
            ['email' => 'admin1@alumni.edu',  'password' => 'Admin123!',   'role' => 'ADMIN',   'name' => 'System Admin'],
            ['email' => 'admin2@alumni.edu',  'password' => 'Admin123!',   'role' => 'ADMIN',   'name' => 'Backup Admin'],
            ['email' => 'alumni@alumni.edu',  'password' => 'Alumni123!',  'role' => 'ALUMNI',  'name' => 'Alex Rivera'],
            ['email' => 'student@alumni.edu', 'password' => 'Student123!', 'role' => 'STUDENT', 'name' => 'Sam Carter'],
        ];
        foreach ($expectedLogins as $acct) {
            $loginRes = $this->simulateRequest('POST', '/api/login', json_encode([
                'email'    => $acct['email'],
                'password' => $acct['password'],
            ]), ['CONTENT_TYPE' => 'application/json']);
            $loginJson = json_decode($loginRes['body'], true);
            $this->assert("Seeded account {$acct['email']} logs in with 200 and role={$acct['role']}",
                $loginRes['status'] === 200
                && !empty($loginJson['token'])
                && ($loginJson['user']['role'] ?? '') === $acct['role']
                && ($loginJson['user']['name'] ?? '') === $acct['name']
            );
        }

        // --------------------------------------------------------
        // Admin Mail Status & Mail Testing (Dev Preview + SMTP Unit Checks)
        // --------------------------------------------------------
        $resMailStatusGuest = $this->simulateRequest('GET', '/api/admin/mail/status');
        $this->assert("GET /api/admin/mail/status without token returns 401 Unauthorized", $resMailStatusGuest['status'] === 401);

        $resMailStatusStudent = $this->simulateRequest('GET', '/api/admin/mail/status', '', $studentHeaders);
        $this->assert("GET /api/admin/mail/status with STUDENT token returns 403 Forbidden", $resMailStatusStudent['status'] === 403);

        $resMailStatusAdmin = $this->simulateRequest('GET', '/api/admin/mail/status', '', $adminHeaders);
        $mailStatusJson = json_decode($resMailStatusAdmin['body'], true);
        $this->assert("GET /api/admin/mail/status with ADMIN token returns 200 and safe dev-preview metadata",
            $resMailStatusAdmin['status'] === 200
            && ($mailStatusJson['mode'] ?? '') === 'dev-preview'
            && ($mailStatusJson['configured'] ?? true) === false
            && !isset($mailStatusJson['pass'], $mailStatusJson['password'])
        );

        $resMailTestStudent = $this->simulateRequest('POST', '/api/admin/mail/test', json_encode(['to' => 'student@alumni.edu']), $studentHeaders);
        $this->assert("POST /api/admin/mail/test with STUDENT token returns 403 Forbidden", $resMailTestStudent['status'] === 403);

        $resMailTestBadEmail = $this->simulateRequest('POST', '/api/admin/mail/test', json_encode(['to' => 'not-an-email']), $adminHeaders);
        $this->assert("POST /api/admin/mail/test with invalid email returns 400 Bad Request", $resMailTestBadEmail['status'] === 400);

        $resMailTestOk = $this->simulateRequest('POST', '/api/admin/mail/test', json_encode([
            'to'      => 'admin1@alumni.edu',
            'subject' => 'Test Email - Alumni System',
            'message' => 'Hello from automated test!',
        ]), $adminHeaders);
        $mailTestJson = json_decode($resMailTestOk['body'], true);
        $previewPath = parse_url((string)($mailTestJson['previewUrl'] ?? ''), PHP_URL_PATH) ?: '';
        $this->assert("POST /api/admin/mail/test succeeds (200) in dev-preview mode with messageId and previewUrl",
            $resMailTestOk['status'] === 200
            && ($mailTestJson['success'] ?? false) === true
            && ($mailTestJson['mode'] ?? '') === 'dev-preview'
            && !empty($mailTestJson['messageId'])
            && str_starts_with($previewPath, '/mail-preview/')
        );

        $resPreviewPage = $this->simulateRequest('GET', $previewPath);
        $this->assert("GET {$previewPath} renders captured HTML email preview (200)",
            $resPreviewPage['status'] === 200
            && strpos($resPreviewPage['body'], 'Test Email - Alumni System') !== false
            && strpos($resPreviewPage['body'], 'Hello from automated test!') !== false
        );

        // Direct MailService SMTP mode unit checks (mocked transport, no network)
        $smtpCaptured = null;
        $smtpService = new MailService([
            'host'   => 'smtp.example.edu',
            'port'   => 587,
            'user'   => 'mailer@example.edu',
            'pass'   => 'super-secret-smtp-pass',
            'from'   => 'MIS Portal <no-reply@example.edu>',
            'secure' => 'tls',
        ], function (array $payload) use (&$smtpCaptured): void {
            $smtpCaptured = $payload;
        });
        $smtpStatus = $smtpService->getStatus();
        $smtpSend = $smtpService->send(['to' => 'alumni@alumni.edu', 'subject' => 'SMTP Check', 'text' => 'Body']);
        $this->assert("MailService SMTP mode reports configured=true, mode=smtp, and never leaks SMTP_PASS",
            $smtpStatus['configured'] === true
            && $smtpStatus['mode'] === 'smtp'
            && !isset($smtpStatus['pass'], $smtpStatus['user'])
            && $smtpSend['success'] === true
            && $smtpSend['mode'] === 'smtp'
            && ($smtpCaptured['to'] ?? '') === 'alumni@alumni.edu'
        );

        $failingSmtpService = new MailService([
            'host' => 'smtp.example.edu',
            'port' => 587,
            'pass' => 'super-secret-smtp-pass',
        ], function (): void {
            throw new RuntimeException('SMTP connection refused');
        });
        $approvalFallback = $failingSmtpService->sendApprovalStatusEmail([
            'email' => 'student@alumni.edu',
            'name'  => 'Sam Carter',
            'role'  => 'STUDENT',
        ], 'APPROVED');
        $this->assert("MailService::sendApprovalStatusEmail() fails gracefully (non-blocking) on SMTP error", $approvalFallback === null);

        $mockMailtrap = new MailtrapService([
            'api_token'    => 'unit-test-token',
            'sender_email' => 'no-reply@istanbul.edu.tr',
            'sender_name'  => 'MIS Portal',
            'inbox_id'     => '999999',
            'use_sandbox'  => true,
        ], fn(): array => [
            'status' => 200,
            'body'   => '{"success":true,"message_ids":["mt-unit-123"]}',
        ]);
        $apiBridgeService = new MailService(['host' => ''], null, $mockMailtrap);
        $apiStatus = $apiBridgeService->getStatus();
        $apiSend = $apiBridgeService->send(['to' => 'student@alumni.edu', 'subject' => 'API Bridge', 'text' => 'Hi']);
        $this->assert("MailService bridges to MailtrapService when SMTP_HOST is empty and Mailtrap API is configured",
            $apiStatus['configured'] === true
            && $apiStatus['mode'] === 'mailtrap-api'
            && $apiStatus['host'] === 'sandbox.api.mailtrap.io'
            && $apiSend['success'] === true
            && $apiSend['mode'] === 'mailtrap-api'
            && $apiSend['messageId'] === 'mt-unit-123'
        );

        // --------------------------------------------------------
        // Registration Email, Forgot Password & Reset Password Flow
        // --------------------------------------------------------
        $resForgotView = $this->simulateRequest('GET', '/forgot-password');
        $this->assert("GET /forgot-password renders Forgot Password UI (200)",
            $resForgotView['status'] === 200 && strpos($resForgotView['body'], 'Forgot Password') !== false
        );

        $resResetView = $this->simulateRequest('GET', '/reset-password');
        $this->assert("GET /reset-password renders Reset Password UI (200)",
            $resResetView['status'] === 200 && strpos($resResetView['body'], 'Reset Password') !== false
        );

        $resRegMail = $this->simulateRequest('POST', '/api/register', json_encode([
            'name'           => 'Mail Flow Tester',
            'email'          => 'mailflow.tester@ogr.iu.edu.tr',
            'password'       => 'TestPass123!',
            'role'           => 'STUDENT',
            'studentId'      => '2025050999',
            'department'     => 'Management Information Systems',
            'graduationYear' => 2027,
        ]), ['CONTENT_TYPE' => 'application/json']);
        $regMailJson = json_decode($resRegMail['body'], true);
        $regPreviewPath = parse_url((string)($regMailJson['previewUrl'] ?? ''), PHP_URL_PATH) ?: '';
        $resRegPreview = $regPreviewPath !== '' ? $this->simulateRequest('GET', $regPreviewPath) : ['status' => 0, 'body' => ''];
        $this->assert("POST /api/register sends registration confirmation email (mailSent=true) and captures preview",
            $resRegMail['status'] === 201
            && ($regMailJson['mailSent'] ?? false) === true
            && $regPreviewPath !== ''
            && $resRegPreview['status'] === 200
            && strpos($resRegPreview['body'], 'Registration Received') !== false
        );

        $resForgotBad = $this->simulateRequest('POST', '/api/forgot-password', json_encode(['email' => 'bad-email']), ['CONTENT_TYPE' => 'application/json']);
        $this->assert("POST /api/forgot-password with invalid email returns 400", $resForgotBad['status'] === 400);

        $resForgotUnknown = $this->simulateRequest('POST', '/api/forgot-password', json_encode(['email' => 'nobody@example.edu']), ['CONTENT_TYPE' => 'application/json']);
        $forgotUnknownJson = json_decode($resForgotUnknown['body'], true);
        $this->assert("POST /api/forgot-password for unknown email returns 200 anti-enumeration without previewUrl",
            $resForgotUnknown['status'] === 200 && empty($forgotUnknownJson['previewUrl'])
        );

        $resForgotKnown = $this->simulateRequest('POST', '/api/forgot-password', json_encode(['email' => 'student@alumni.edu']), ['CONTENT_TYPE' => 'application/json']);
        $forgotKnownJson = json_decode($resForgotKnown['body'], true);
        $resetPreviewPath = parse_url((string)($forgotKnownJson['previewUrl'] ?? ''), PHP_URL_PATH) ?: '';
        $resResetEmailPreview = $resetPreviewPath !== '' ? $this->simulateRequest('GET', $resetPreviewPath) : ['status' => 0, 'body' => ''];
        $extractedResetToken = '';
        if (preg_match('/\/reset-password\?token=([a-f0-9]+)/i', $resResetEmailPreview['body'], $tm)) {
            $extractedResetToken = $tm[1];
        }
        $this->assert("POST /api/forgot-password for existing user captures reset email with /reset-password?token=",
            $resForgotKnown['status'] === 200
            && $resResetEmailPreview['status'] === 200
            && $extractedResetToken !== ''
        );

        $resResetShort = $this->simulateRequest('POST', '/api/reset-password', json_encode([
            'token'    => $extractedResetToken,
            'password' => '123',
        ]), ['CONTENT_TYPE' => 'application/json']);
        $this->assert("POST /api/reset-password with short password returns 400", $resResetShort['status'] === 400);

        $resResetOk = $this->simulateRequest('POST', '/api/reset-password', json_encode([
            'token'           => $extractedResetToken,
            'password'        => 'NewPass2026!',
            'confirmPassword' => 'NewPass2026!',
        ]), ['CONTENT_TYPE' => 'application/json']);
        $this->assert("POST /api/reset-password with valid token updates password (200)", $resResetOk['status'] === 200);

        $resLoginNewPass = $this->simulateRequest('POST', '/api/login', json_encode([
            'email'    => 'student@alumni.edu',
            'password' => 'NewPass2026!',
        ]), ['CONTENT_TYPE' => 'application/json']);
        $this->assert("POST /api/login succeeds (200) with newly reset password",
            $resLoginNewPass['status'] === 200 && !empty(json_decode($resLoginNewPass['body'], true)['token'])
        );

        $resResetReused = $this->simulateRequest('POST', '/api/reset-password', json_encode([
            'token'    => $extractedResetToken,
            'password' => 'AnotherPass2026!',
        ]), ['CONTENT_TYPE' => 'application/json']);
        $this->assert("POST /api/reset-password rejects already-used token (400)", $resResetReused['status'] === 400);

        // Restore seeded student@alumni.edu password to Student123!
        (new UserSeeder())->run();

        // --------------------------------------------------------
        // Cloudinary Avatar Upload & Delete Flow (Mocked Transport)
        // --------------------------------------------------------
        $resAvatarUnauth = $this->simulateRequest('POST', '/api/profile/avatar');
        $this->assert("POST /api/profile/avatar without token returns 401 Unauthorized", $resAvatarUnauth['status'] === 401);

        $resAvatarMissing = $this->simulateRequest('POST', '/api/profile/avatar', '', $studentHeaders);
        $this->assert("POST /api/profile/avatar without 'avatar' file returns 400", $resAvatarMissing['status'] === 400);

        $tinyPng = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
        $this->assert("CloudinaryService::detectAllowedMime validates PNG and rejects non-image bytes",
            CloudinaryService::detectAllowedMime($tinyPng) === 'image/png'
            && CloudinaryService::detectAllowedMime('not-an-image') === null
        );

        $cldCalls = [];
        CloudinaryService::setTestTransport(function (string $url, array $payload) use (&$cldCalls): array {
            $cldCalls[] = ['url' => $url, 'payload' => $payload];
            if (str_ends_with($url, '/image/upload')) {
                $idx = count($cldCalls);
                return [
                    'status' => 200,
                    'body'   => json_encode([
                        'secure_url' => "https://res.cloudinary.com/demo_cloud/image/upload/v{$idx}/alumni-system/avatars/u{$idx}.png",
                        'public_id'  => "alumni-system/avatars/u{$idx}",
                    ]),
                ];
            }
            return ['status' => 200, 'body' => '{"result":"ok"}'];
        });

        $cld = new CloudinaryService([
            'cloud_name' => 'demo_cloud',
            'api_key'    => 'demo_key',
            'api_secret' => 'demo_secret',
        ]);
        $up1 = $cld->uploadAvatar($tinyPng, 'image/png');
        User::reload();
        User::update(4, [
            'avatarUrl'      => $up1['avatarUrl'],
            'avatarPublicId' => $up1['avatarPublicId'],
        ]);

        $this->assert("CloudinaryService::uploadAvatar targets alumni-system/avatars with 400x400 face crop",
            str_contains($up1['avatarUrl'], 'c_fill,g_face,w_400,h_400,q_auto,f_auto')
            && (($cldCalls[0]['payload']['folder'] ?? '') === 'alumni-system/avatars')
        );

        $resProfWithAvatar = $this->simulateRequest('GET', '/api/profile', '', $studentHeaders);
        $profAvatarJson = json_decode($resProfWithAvatar['body'], true);
        $this->assert("GET /api/profile includes avatarUrl after upload",
            $resProfWithAvatar['status'] === 200 && ($profAvatarJson['data']['avatarUrl'] ?? '') === $up1['avatarUrl']
        );

        $resAdminUsersAvatar = $this->simulateRequest('GET', '/api/admin/users', '', $adminHeaders);
        $adminUsersJson = json_decode($resAdminUsersAvatar['body'], true);
        $studentRow = array_values(array_filter($adminUsersJson['data'] ?? [], fn($u) => (int)($u['id'] ?? 0) === 4));
        $this->assert("GET /api/admin/users includes avatarUrl for user",
            $resAdminUsersAvatar['status'] === 200 && ($studentRow[0]['avatarUrl'] ?? '') === $up1['avatarUrl']
        );

        $cld->deleteAvatar($up1['avatarPublicId']);
        $destroyCalled = count(array_filter($cldCalls, fn($c) => str_ends_with($c['url'], '/image/destroy') && ($c['payload']['public_id'] ?? '') === 'alumni-system/avatars/u1')) > 0;

        $resAvatarDel = $this->simulateRequest('DELETE', '/api/profile/avatar', '', $studentHeaders);
        $avatarDelJson = json_decode($resAvatarDel['body'], true);
        $this->assert("CloudinaryService::deleteAvatar destroys public_id and DELETE /api/profile/avatar clears avatarUrl",
            $destroyCalled
            && $resAvatarDel['status'] === 200
            && array_key_exists('avatarUrl', $avatarDelJson)
            && $avatarDelJson['avatarUrl'] === null
            && array_key_exists('avatarUrl', $avatarDelJson['user'] ?? [])
            && $avatarDelJson['user']['avatarUrl'] === null
        );

        CloudinaryService::setTestTransport(null);

        // --------------------------------------------------------
        // 404, 405 & 500 Guardian Tests
        // --------------------------------------------------------
        $res = $this->simulateRequest('GET', '/invalid-endpoint');
        $this->assert("GET /invalid-endpoint returns 404 status with path",
            $res['status'] === 404 && strpos($res['body'], '404 Not Found') !== false && strpos($res['body'], '/invalid-endpoint') !== false
        );

        $res = $this->simulateRequest('POST', '/users/create');
        $this->assert("POST /users/create returns 405 Method Not Allowed", $res['status'] === 405);

        $res = $this->simulateRequest('GET', '/api/trigger-500');
        $json500 = json_decode($res['body'], true);
        $this->assert("GET /api/trigger-500 returns clean 500 JSON without stack trace",
            $res['status'] === 500
            && ($json500['error'] ?? '') === '500 Internal Server Error'
            && strpos($res['body'], 'Stack trace') === false
        );

        // Leave storage in clean seeded state (including the 4 pre-approved test accounts) after suite completes
        $this->resetAll();
        (new UserSeeder())->run();

        echo "\n--------------------------------------------------------\n";
        echo "Results: {$this->passed} Passed, {$this->failed} Failed\n";
        echo "========================================================\n";

        if ($this->failed > 0) {
            exit(1);
        }
    }

    private function assert(string $testName, bool $condition, string $detail = ''): void {
        if ($condition) {
            echo " [PASS] {$testName}\n";
            $this->passed++;
        } else {
            echo " [FAIL] {$testName}" . ($detail ? " — {$detail}" : "") . "\n";
            $this->failed++;
        }
    }

    private function simulateRequest(string $method, string $uri, string $rawBody = '', array $headers = []): array {
        $indexScript = realpath(__DIR__ . '/../index.php');

        $envSetup = [
            "register_shutdown_function(function() { echo PHP_EOL . '__HTTP_STATUS__:' . http_response_code(); });",
            "\$GLOBALS['_SERVER']['REQUEST_METHOD'] = " . var_export($method, true) . ";",
            "\$GLOBALS['_SERVER']['REQUEST_URI'] = " . var_export($uri, true) . ";",
            "\$GLOBALS['_SERVER']['SCRIPT_NAME'] = '/index.php';",
            "\$GLOBALS['_SERVER']['HTTP_HOST'] = 'localhost:8000';",
        ];

        foreach ($headers as $k => $v) {
            $envSetup[] = "\$GLOBALS['_SERVER'][" . var_export($k, true) . "] = " . var_export($v, true) . ";";
        }

        $bodyFile = '';
        if ($rawBody !== '') {
            $tempFile = tempnam(sys_get_temp_dir(), 'test_body_');
            file_put_contents($tempFile, $rawBody);
            $envSetup[] = "stream_wrapper_unregister('php');";
            $envSetup[] = "class TestPhpStream { public \$context; private \$handle; function stream_open(\$p, \$m, \$o, &\$opened_path) { \$this->handle = fopen(" . var_export($tempFile, true) . ", 'r'); return true; } function stream_read(\$c) { return fread(\$this->handle, \$c); } function stream_eof() { return feof(\$this->handle); } function stream_stat() { return fstat(\$this->handle); } }";
            $envSetup[] = "stream_wrapper_register('php', 'TestPhpStream');";
            $bodyFile = $tempFile;
        }

        $code = implode(' ', $envSetup) . " require " . var_export($indexScript, true) . ";";

        $descriptorSpec = [
            0 => ["pipe", "r"],
            1 => ["pipe", "w"],
            2 => ["pipe", "w"],
        ];

        $process = proc_open("php -r \"$code\"", $descriptorSpec, $pipes);

        $output = '';
        $stderr = '';
        if (is_resource($process)) {
            fclose($pipes[0]);
            $output = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[2]);
            proc_close($process);
        }

        if ($bodyFile !== '' && file_exists($bodyFile)) {
            unlink($bodyFile);
        }

        $httpStatus = 200;
        if (strpos($output, '__HTTP_STATUS__:') !== false) {
            $parts = explode('__HTTP_STATUS__:', $output);
            $output = rtrim($parts[0]);
            $httpStatus = (int)trim($parts[1]);
        }

        return [
            'status' => $httpStatus,
            'body'   => $output,
            'stderr' => $stderr,
        ];
    }
}

$tester = new ApiTester();
$tester->run();
