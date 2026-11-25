# Domain-Driven Design (DDD) Specification
## Istanbul University Faculty of Economics — Management Information Systems (MIS) Alumni Portal
### Subdomains: Identity & Access Management (IAM), Career Services & Opportunities & Application Tracking

---

## 1. Strategic Domain Design

### 1.1 Domain Overview
The **Career Services & Mentorship Ecosystem** bridges Istanbul University MIS alumni, students, partner enterprises, and faculty administration. It empowers alumni and corporate recruiters to post verified internships and career openings, while enabling MIS graduates and students to submit job applications, track candidate statuses, and connect with prospective employers.

```
┌──────────────────────────────────────────────────────────────────────────────────────┐
│                            Istanbul University MIS Alumni Portal                     │
└──────────────────────────────────────────┬───────────────────────────────────────────┘
                                           │
         ┌─────────────────────────────────┼─────────────────────────────────┐
         ▼                                 ▼                                 ▼
┌─────────────────────────┐   ┌─────────────────────────┐   ┌─────────────────────────┐
│ Identity & Access (IAM) │   │ Career Services Context │   │ Application Tracking    │
│  (Users, RBAC, Profiles)│   │ (Job Postings, Company) │   │ (Submissions, Review)   │
└─────────────────────────┘   └─────────────────────────┘   └─────────────────────────┘
```

### 1.2 Bounded Contexts
1. **Identity & Access Management (IAM) Context**:
   - Manages core user identities, registration with **Admin Approval** (`PENDING` -> `APPROVED` | `REJECTED`), signed JWT authentication (AuthN), and role-based access control (AuthZ) across system roles (`STUDENT`, `ALUMNI`, `ADMIN`) and unauthenticated `Guest` actors.
2. **Career Services Context**:
   - Manages company identities, opportunity listings, requirements, employment categories, experience expectations, compensation bounds, and publication lifecycles.
3. **Application Tracking Context**:
   - Manages candidate submissions, resumes, cover letters, application review state machines, recruiter notes, and hiring notifications.

### 1.3 Users & Roles Overview
The system defines **four actors/roles** spanning unauthenticated visitors, academic members (`STUDENT` and `ALUMNI`), and platform administrators (`ADMIN`). Persisted accounts store one canonical role (`STUDENT | ALUMNI | ADMIN`) alongside an approval lifecycle status (`PENDING | APPROVED | REJECTED`), while unauthenticated clients operate as `Guest`.

| Actor / Role | Identifier (`users.role`) | Persistence | Initial Approval Status | Institutional Persona & Domain Scope |
|---|---|---|---|---|
| **Guest** | *(Unauthenticated / `null`)* | Transient (no JWT) | N/A | Public visitor, prospective student, or unauthenticated user. May browse public portal views, public alumni directory cards, and active job postings, or submit registration (`POST /api/register`) and login (`POST /api/login`) requests. Blocked (`401 Unauthorized`) from all protected endpoints. |
| **Student** | `STUDENT` | Persisted (`users`) | `PENDING` *(until Admin approves)* | Enrolled IU MIS undergraduate or graduate student. Once `APPROVED`, may log in, maintain their own profile (`self`), browse active opportunities, submit job applications, and view/update/withdraw their own applications (`self`). Cannot publish job postings or access admin controls. |
| **Alumni** | `ALUMNI` | Persisted (`users` + `alumni_profiles`) | `PENDING` *(until Admin approves)* | Graduated IU MIS member, mentor, or hiring lead. Once `APPROVED`, may log in, maintain their own profile (`self`), create job postings, update/delete job postings they own (`self`), review and update statuses on applications submitted to their own postings (`self`), and apply to peer job openings. |
| **Admin** | `ADMIN` | Persisted (`users`, seeded via `.env` / DB seed) | `APPROVED` *(pre-approved on seed)* | Institutional & system administrator for the MIS Department. Reviews `PENDING` student/alumni registrations (`APPROVED` or `REJECTED`), manages all users, job postings, and applications across the platform, and accesses administrative analytics. |

#### Detailed Role Responsibilities & Boundaries
1. **Guest (Unauthenticated Actor)**:
   - **Purpose**: Allows public discovery of the department, public alumni directory entries, and active career opportunities, plus self-service onboarding.
   - **Scope**: Read-only access to public pages (`/`, `/about`, `/login`, `/register`, `/job-postings`, `/alumni`, `/api/job-postings`) and write access only to `POST /api/register` and `POST /api/login`.
2. **Student (`STUDENT`)**:
   - **Purpose**: Connects enrolled MIS students with verified internships, junior positions, and alumni career pathways.
   - **Scope**: Registers via `/register` (`status = PENDING`). After an `ADMIN` sets `status = APPROVED`, can authenticate to view/edit their own profile (`self`) and create/track/withdraw their own `Application` records (`self`).
3. **Alumni (`ALUMNI`)**:
   - **Purpose**: Drives the alumni career network, opportunity board, and candidate evaluation workflow.
   - **Scope**: Registers via `/register` (`status = PENDING`). After an `ADMIN` sets `status = APPROVED`, can publish `JobPosting` entities, manage their own postings (`self` via `posted_by_user_id`), evaluate applications submitted to their postings (`self`), and maintain their own profile (`self`).
4. **Admin (`ADMIN`)**:
   - **Purpose**: Safeguards institutional authenticity through registrar/identity verification and oversees platform-wide operations.
   - **Scope**: Provisioned strictly through database seeding and environment configuration (`status = APPROVED`)—never through public registration. Holds full CRUD and approval authority across `users`, `job_postings`, and `applications`.

---

## 2. Tactical Domain Design

### 2.1 Aggregate: `JobPosting` (Career Services Context)

#### Aggregate Root: `JobPosting`
An entity that encapsulates all details, validation rules, and publication constraints for employment opportunities.

#### Value Objects:
* `EmploymentType`: `full_time` | `part_time` | `internship` | `contract` | `remote`
* `ExperienceLevel`: `entry` | `mid` | `senior` | `lead` | `executive`
* `JobStatus`: `draft` | `active` | `closed` | `archived`
* `Salary`: Optional positive decimal number (> 0).
* `ApplicationDeadline`: ISO 8601 Date (`YYYY-MM-DD`) indicating listing expiration

#### Domain Invariants & Rules:
1. Every job posting must be attributed to an authentic poster (`posted_by_user_id` referencing a valid `User`).
2. Title is required (max 120 characters) and a company must be specified. Description is optional.
3. If a deadline is defined, it must represent a valid future or current calendar date.
4. Only postings with `JobStatus::ACTIVE` accept new candidate submissions.
5. Deletion of a job posting cascades or soft-archives child applications according to regulatory data retention rules.

#### Entity Validation Rules
- **`title`**: Required, maximum 120 characters.
- **`Company`**: Required (`company_name` must be non-empty; `company_id` stays optional).
- **`salary`**: Optional. If provided, it must be a positive number.
- **`description`**: Optional (text string).

> These rules apply to `store` and `update` in both `JobPostingController` and `ApiJobPostingController`.

---

### 2.2 Aggregate: `Application` (Application Tracking Context)

#### Aggregate Root: `Application`
Represents an applicant's formal expression of interest and submission bundle for a specific `JobPosting`.

#### Value Objects:
* `ApplicationStatus`:
  * `submitted`: Application successfully delivered by candidate.
  * `under_review`: Candidate dossier opened by recruiter / hiring alumni.
  * `shortlisted`: Candidate passed initial screening and invited to interview.
  * `accepted`: Candidate received an offer or formal placement.
  * `rejected`: Application declined.
* `ResumeUrl`: Validated URI or secure relative path to candidate resume/CV document.
* `CoverLetter`: Candidate's statement of qualifications and personal narrative.

#### State Machine & Status Transitions:
```
           ┌──────────────┐
           │  submitted   │
           └──────┬───────┘
                  │
                  ▼
         ┌──────────────────┐
    ┌───►│   under_review   ├────┐
    │    └────────┬─────────┘    │
    │             │              │
    │             ▼              │
    │    ┌──────────────────┐    │
    │    │   shortlisted    │    │
    │    └────────┬─────────┘    │
    │             │              │
    ▼             ▼              ▼
┌────────┐   ┌─────────┐   ┌──────────┐
│rejected│   │accepted │   │ rejected │
└────────┘   └─────────┘   └──────────┘
```

#### Domain Invariants & Rules:
1. An application must reference both an existing `JobPosting` and an existing `User`.
2. A user cannot apply multiple times to the exact same job posting while an application is active (uniqueness constraint on `[job_posting_id, user_id]`).
3. An application cannot be submitted to a `JobPosting` whose status is `closed` or `archived`.
4. Status transitions are unidirectional towards terminal states (`accepted` or `rejected`).

---

### 2.3 Aggregate: `User` (Identity & Access Management Context)

#### Aggregate Root: `User`
Represents a registered person's canonical identity, academic credentials, password hash, approval lifecycle status, and authorization role (`models/User.php`, `users` table). Serves as the upstream identity principal referenced by `JobPosting` (`posted_by_user_id`) and `Application` (`user_id`).

#### Core Attributes:
* `id`: Unique integer identifier.
* `name`: Full display name (`VARCHAR(200)`).
* `email`: Unique, case-normalized email address (`VARCHAR(255) UNIQUE`).
* `passwordHash` (`password_hash`): One-way Bcrypt/Argon2 password hash (`VARCHAR(255)`).
* `role`: `STUDENT` | `ALUMNI` | `ADMIN`.
* `status`: `PENDING` | `APPROVED` | `REJECTED`.
* `studentId` (`student_id`): University student/registrar number (`VARCHAR(50)`).
* `department`: Academic department/major (e.g., `Management Information Systems`).
* `graduationYear` (`graduation_year`): Expected or completed graduation year (`INT`).

#### Associated Entities:
* `AlumniProfile` (`alumni_profiles` table): Optional `1:1` extended profile entity linked via `user_id` (`UNIQUE`, `ON DELETE CASCADE`) capturing career placement (`current_company`, `current_title`, `industry`, `location`), degree level (`B.Sc.` | `M.Sc.` | `Ph.D.`), mentorship availability, and biography.

#### Value Objects & Enumerations:
* `Role` (`UserRole`): `STUDENT` | `ALUMNI` | `ADMIN` (plus unauthenticated `Guest` actor state).
* `AccountStatus` (`ApprovalStatus`):
  * `PENDING`: Initial state assigned on public registration; login and protected API access are blocked (`403`).
  * `APPROVED`: Verified by an `ADMIN` (or seeded for initial `ADMIN`); eligible for JWT issuance and role-scoped access.
  * `REJECTED`: Registration declined by an `ADMIN`; login is blocked (`403`).
* `PasswordCredential` (`passwordHash`): One-way cryptographic digest computed with `password_hash(..., PASSWORD_BCRYPT)`. Plaintext passwords are never stored or returned.
* `SignedJwt` (`BearerToken`): HS256-signed JSON Web Token (`header.payload.signature`) carrying `{ id, name, email, role, iat, exp, jti }`.

#### Approval State Machine:
```
  Public Registration (STUDENT | ALUMNI)           Seed / Env Config (ADMIN)
                    │                                          │
                    ▼                                          ▼
            ┌───────────────┐                          ┌───────────────┐
            │    PENDING    │─── Admin Approves ──────►│   APPROVED    │
            └───────┬───────┘                          └───────────────┘
                    │
                    └─── Admin Rejects ───────────────►┌───────────────┐
                                                       │   REJECTED    │
                                                       └───────────────┘
```

#### Registration, Seeding & Verification Business Rules:
1. **Public Registration Role Restriction**: Public registration (`POST /api/register`) strictly permits `STUDENT` or `ALUMNI` only. Any attempt to register with `role = ADMIN` is rejected immediately (`403 Forbidden` / `400 Bad Request`).
2. **Mandatory Admin Approval (`PENDING` Default)**: Newly registered `STUDENT` and `ALUMNI` accounts always start with `status = PENDING`. `POST /api/register` returns `201 Created` **without** issuing an authentication token, and the account cannot log in or access protected features until an `ADMIN` transitions its `status` to `APPROVED` (or `REJECTED`).
3. **Seeded Initial `ADMIN` Accounts**: Initial `ADMIN` accounts are provisioned via database seed / environment configuration (`ADMIN_NAME`, `ADMIN_EMAIL`, `ADMIN_PASSWORD` in `.env` / `.env.example`) with `role = ADMIN` and `status = APPROVED`.
4. **Single-Role Cardinality & Anti-Escalation**: Each `User` holds a single `role`. Non-admin users (`STUDENT`, `ALUMNI`) cannot modify their own `role` or `status` fields when updating their profile.

#### Domain Invariants & Entity Validation Rules:
1. **`name`**: Required, non-empty string.
2. **`email`**: Required, valid email syntax (`FILTER_VALIDATE_EMAIL`), globally unique across all `User` records (`409 Conflict` on duplicate registration).
3. **`password`**: Required on registration; minimum 6 characters prior to Bcrypt hashing.
4. **`role`**: Must be `STUDENT` or `ALUMNI` on public registration; `ADMIN` allowed only via seed or `ADMIN` provisioning.
5. **`studentId`, `department`, `graduationYear`**: Captured during registration to enable `ADMIN` verification against university records (`graduationYear` validated as a 4-digit year).

---

## 3. Relational Database Schema Specification

### 3.1 `job_postings` Table DDL
```sql
CREATE TABLE IF NOT EXISTS `job_postings` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `posted_by_user_id` INT NOT NULL,
    `company_name` VARCHAR(255) NOT NULL,
    `company_id` INT NULL,
    `title` VARCHAR(120) NOT NULL,
    `description` TEXT NULL,
    `employment_type` ENUM('full_time', 'part_time', 'internship', 'contract', 'remote') NOT NULL DEFAULT 'full_time',
    `location` VARCHAR(150) NOT NULL,
    `salary` DECIMAL(12,2) NULL,
    `experience_level` ENUM('entry', 'mid', 'senior', 'lead', 'executive') NOT NULL DEFAULT 'mid',
    `status` ENUM('draft', 'active', 'closed', 'archived') NOT NULL DEFAULT 'active',
    `requirements` TEXT NULL,
    `deadline` DATE NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT `fk_job_postings_posted_by` FOREIGN KEY (`posted_by_user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    CONSTRAINT `chk_job_postings_salary` CHECK (`salary` IS NULL OR `salary` > 0),
    INDEX `idx_job_postings_status` (`status`),
    INDEX `idx_job_postings_company_id` (`company_id`),
    INDEX `idx_job_postings_posted_by` (`posted_by_user_id`),
    INDEX `idx_job_postings_employment_type` (`employment_type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

### 3.2 `applications` Table DDL
```sql
CREATE TABLE IF NOT EXISTS `applications` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `job_posting_id` INT NOT NULL,
    `user_id` INT NOT NULL,
    `applicant_name` VARCHAR(150) NOT NULL,
    `applicant_email` VARCHAR(255) NOT NULL,
    `resume_url` VARCHAR(255) NULL,
    `cover_letter` TEXT NULL,
    `portfolio_url` VARCHAR(255) NULL,
    `status` ENUM('submitted', 'under_review', 'shortlisted', 'rejected', 'accepted') NOT NULL DEFAULT 'submitted',
    `feedback` TEXT NULL,
    `applied_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT `fk_applications_job` FOREIGN KEY (`job_posting_id`) REFERENCES `job_postings`(`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_applications_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    UNIQUE KEY `uniq_user_job_application` (`job_posting_id`, `user_id`),
    INDEX `idx_applications_job_id` (`job_posting_id`),
    INDEX `idx_applications_user_id` (`user_id`),
    INDEX `idx_applications_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

### 3.3 `users` Table DDL
```sql
CREATE TABLE IF NOT EXISTS `users` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(200) NOT NULL,
    `first_name` VARCHAR(100) NOT NULL,
    `last_name` VARCHAR(100) NOT NULL,
    `email` VARCHAR(255) NOT NULL UNIQUE,
    `password_hash` VARCHAR(255) NOT NULL,
    `role` ENUM('STUDENT', 'ALUMNI', 'ADMIN') NOT NULL DEFAULT 'STUDENT',
    `status` ENUM('PENDING', 'APPROVED', 'REJECTED') NOT NULL DEFAULT 'PENDING',
    `student_id` VARCHAR(50) NULL,
    `department` VARCHAR(150) NULL,
    `graduation_year` INT NULL,
    `is_verified` TINYINT(1) NOT NULL DEFAULT 0,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_users_role` (`role`),
    INDEX `idx_users_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

### 3.4 `alumni_profiles` Table DDL
```sql
CREATE TABLE IF NOT EXISTS `alumni_profiles` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT NOT NULL UNIQUE,
    `student_id` VARCHAR(50) NULL,
    `graduation_year` INT NOT NULL,
    `degree_level` ENUM('B.Sc.', 'M.Sc.', 'Ph.D.') DEFAULT 'B.Sc.',
    `current_company` VARCHAR(255) NULL,
    `current_title` VARCHAR(255) NULL,
    `industry` VARCHAR(100) NULL,
    `location` VARCHAR(100) NULL,
    `is_available_for_mentoring` TINYINT(1) DEFAULT 0,
    `bio` TEXT NULL,
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

---

## 4. Route Architecture & API Endpoints

### 4.1 Direct Job Postings Endpoints
| Verb | Path | Description | Controller Action |
|---|---|---|---|
| `GET` | `/job-postings` | Web UI: Explore job listings & search filter | `JobPostingController::index` |
| `GET` | `/job-postings/create` | Web UI: Job creation form / modal | `JobPostingController::create` |
| `POST` | `/job-postings` | Web Action: Submit new job posting | `JobPostingController::store` |
| `GET` | `/job-postings/{id}` | Web UI: Detailed job profile & application button | `JobPostingController::show` |
| `POST` | `/job-postings/{id}/update` | Web Action: Update job details | `JobPostingController::update` |
| `POST` | `/job-postings/{id}/delete` | Web Action: Remove job listing | `JobPostingController::delete` |
| `GET` | `/api/job-postings` | REST API: List job postings (with query filters) | `ApiJobPostingController::index` |
| `POST` | `/api/job-postings` | REST API: Create new job posting | `ApiJobPostingController::store` |
| `GET` | `/api/job-postings/{id}` | REST API: Retrieve single job posting details | `ApiJobPostingController::show` |
| `PUT` | `/api/job-postings/{id}` | REST API: Full / partial update of job posting | `ApiJobPostingController::update` |
| `DELETE` | `/api/job-postings/{id}` | REST API: Delete job posting | `ApiJobPostingController::destroy` |

### 4.2 Nested Job Postings Endpoints
| Verb | Path | Description | Controller Action |
|---|---|---|---|
| `GET` | `/companies/{id}/job-postings` | Web UI: Listings by company ID | `JobPostingController::byCompany` |
| `GET` | `/api/companies/{id}/job-postings`| REST API: Listings filtered by company ID | `ApiJobPostingController::byCompany` |
| `GET` | `/users/{id}/job-postings` | Web UI: Listings published by user ID | `JobPostingController::byUser` |
| `GET` | `/api/users/{id}/job-postings` | REST API: Listings published by user ID | `ApiJobPostingController::byUser` |

### 4.3 Direct Applications Endpoints
| Verb | Path | Description | Controller Action |
|---|---|---|---|
| `GET` | `/applications` | Web UI: View user's submitted applications / review dashboard | `ApplicationController::index` |
| `GET` | `/applications/{id}` | Web UI: Single application profile & status timeline | `ApplicationController::show` |
| `POST` | `/applications/{id}/status` | Web Action: Update candidate application status | `ApplicationController::updateStatus` |
| `GET` | `/api/applications` | REST API: List all applications | `ApiApplicationController::index` |
| `POST` | `/api/applications` | REST API: Submit a candidate application | `ApiApplicationController::store` |
| `GET` | `/api/applications/{id}` | REST API: Get application by ID | `ApiApplicationController::show` |
| `PUT` | `/api/applications/{id}` | REST API: Update application details / status | `ApiApplicationController::update` |
| `DELETE` | `/api/applications/{id}` | REST API: Withdraw / delete application | `ApiApplicationController::destroy` |

### 4.4 Nested Applications Endpoints
| Verb | Path | Description | Controller Action |
|---|---|---|---|
| `GET` | `/job-postings/{id}/applications` | Web UI: Review all applications for a specific job | `ApplicationController::byJobPosting` |
| `POST` | `/job-postings/{id}/applications` | Web Action: Submit candidate application for a specific job | `ApplicationController::apply` |
| `GET` | `/api/job-postings/{id}/applications` | REST API: List all applications submitted for a job | `ApiApplicationController::byJobPosting` |
| `POST` | `/api/job-postings/{id}/applications` | REST API: Submit new application for a job | `ApiApplicationController::apply` |
| `GET` | `/users/{id}/applications` | Web UI: Applications submitted by a specific user | `ApplicationController::byUser` |
| `GET` | `/api/users/{id}/applications` | REST API: Applications submitted by a specific user | `ApiApplicationController::byUser` |

### 4.5 Authentication, Role Dashboards & Admin Panel Endpoints
| Verb | Path | Description | Controller Action |
|---|---|---|---|
| `GET` | `/register` | Web UI: Student / Alumni registration request page | `renderView('register.html')` |
| `GET` | `/login` | Web UI: Portal login page | `renderView('login.html')` |
| `GET` | `/profile` | Web UI: Authenticated user's editable profile (`self`) | `renderView('profile.html')` |
| `GET` | `/dashboard` | Web UI: Role workspace router (`STUDENT` / `ALUMNI` / `ADMIN`) | `renderView('dashboard.html')` |
| `GET` | `/dashboard/student` | Web UI: Personalized Student Dashboard (`STUDENT` / `ADMIN`) | `renderView('student_dashboard.html')` |
| `GET` | `/dashboard/alumni` | Web UI: Personalized Alumni Dashboard (`ALUMNI` / `ADMIN`) | `renderView('alumni_dashboard.html')` |
| `GET` | `/admin` | Web UI: Unified Admin Panel (`ADMIN` only; `/admin/approvals` alias supported) | `renderView('admin.html')` |
| `POST` | `/api/register` | REST API: Submit `STUDENT` or `ALUMNI` registration (`status = PENDING`, returns `201` without token) | `ApiAuthController::register` |
| `POST` | `/api/login` | REST API: Verify credentials & `APPROVED` status, return signed JWT | `ApiAuthController::login` |
| `POST` | `/api/logout` | REST API: Revoke active Bearer JWT & terminate session | `ApiAuthController::logout` |
| `GET` | `/api/profile` | REST API: Retrieve authenticated caller's profile (`requireAuth`) | `ApiAuthController::profile` |
| `PUT` | `/api/profile` | REST API: Update authenticated caller's own profile (`self`, blocks `role`/`status` escalation) | `ApiAuthController::updateProfile` |
| `GET` | `/api/admin` | REST API: Admin summary stats across Users, Approvals, Jobs & Applications (`ADMIN` only) | `ApiAdminController::summary` |
| `GET` / `POST` | `/api/admin/users` | REST API: Search/filter all users or create user (`ADMIN` only) | `ApiAdminController::listUsers` / `createUser` |
| `PUT` / `DELETE` | `/api/admin/users/{id}` | REST API: Edit user details/role/status or delete user (blocks self-delete/demote, `ADMIN` only) | `ApiAdminController::updateUser` / `deleteUser` |
| `PATCH` | `/api/admin/users/{id}/status` | REST API: Approve or reject a user account (`APPROVED` / `REJECTED`, `ADMIN` only) | `ApiAdminController::updateUserStatus` |
| `PATCH` | `/api/admin/users/{id}/role` | REST API: Assign/promote user role (`STUDENT | ALUMNI | ADMIN`, blocks self-demote) | `ApiAdminController::updateUserRole` |
| `GET` / `POST` | `/api/admin/job-postings` | REST API: Admin domain CRUD — list or create job postings (`ADMIN` only) | `ApiAdminController::listJobPostings` / `createJobPosting` |
| `PUT` / `DELETE` | `/api/admin/job-postings/{id}` | REST API: Admin domain CRUD — update or delete job posting (`ADMIN` only) | `ApiAdminController::updateJobPosting` / `deleteJobPosting` |
| `GET` / `POST` | `/api/admin/applications` | REST API: Admin domain CRUD — list or create applications (`ADMIN` only) | `ApiAdminController::listApplications` / `createApplication` |
| `PUT` / `DELETE` | `/api/admin/applications/{id}` | REST API: Admin domain CRUD — update or delete application (`ADMIN` only) | `ApiAdminController::updateApplication` / `deleteApplication` |

### 4.6 User Management & Directory Endpoints
| Verb | Path | Description | Controller Action |
|---|---|---|---|
| `GET` | `/users` | Web UI: User directory & management dashboard | `UserController::index` |
| `GET` | `/users/create` | Web UI: User creation form modal | `UserController::create` |
| `POST` | `/users` | Web Action: Create user (CSRF-protected) | `UserController::store` |
| `GET` | `/users/{id}` | Web UI: Detailed user profile view | `UserController::show` |
| `GET` | `/users/{id}/edit` | Web UI: Edit user form modal | `UserController::edit` |
| `POST` | `/users/{id}/update` | Web Action: Update user record (CSRF-protected) | `UserController::update` |
| `POST` | `/users/{id}/delete` | Web Action: Delete user record (CSRF-protected) | `UserController::delete` |
| `GET` | `/api/users` | REST API: List all registered users (`ADMIN` only) | `ApiUserController::index` |
| `POST` | `/api/users` | REST API: Create new user record (`ADMIN` only) | `ApiUserController::store` |
| `GET` | `/api/users/{id}` | REST API: Retrieve single user by ID (`self` or `ADMIN`) | `ApiUserController::show` |
| `PUT` | `/api/users/{id}` | REST API: Update user profile (`self` or `ADMIN`; `PATCH` also supported) | `ApiUserController::update` |
| `DELETE` | `/api/users/{id}` | REST API: Delete user account (`ADMIN` only) | `ApiUserController::destroy` |
| `GET` | `/alumni` | Resource API: Query verified alumni directory profiles | `alumni.php` |

---

## 5. Authentication Flow (AuthN)

The portal combines an **Admin Approval onboarding gate** with stateless **HS256-signed JSON Web Token (JWT)** authentication (`JwtService` + `AuthMiddleware`).

### 5.1 Registration, Approval & JWT Authentication Lifecycle

```
┌──────────────────────┐                                      ┌────────────────────────────────────────┐
│        Client        │                                      │   Server (ApiAuthController / JWT)     │
└──────────┬───────────┘                                      └───────────────────┬────────────────────┘
           │                                                                      │
           │  1. POST /api/register (STUDENT | ALUMNI)                            │
           │     { name, email, password, role, studentId, department, ... }      │
           ├─────────────────────────────────────────────────────────────────────►│─► Reject role=ADMIN (403) / dup (409)
           │  HTTP 201 Created (status = PENDING, NO token issued)                │─► Hash password (Bcrypt)
           │◄─────────────────────────────────────────────────────────────────────┤
           │                                                                      │
           │  2. ADMIN reviews pending queue & PATCH /api/admin/users/{id}/status │
           │     { "status": "APPROVED" }                                         │─► status: PENDING -> APPROVED
           │                                                                      │
           │  3. POST /api/login { "email": "...", "password": "..." }            │
           ├─────────────────────────────────────────────────────────────────────►│─► Bad email/pass -> 401
           │                                                                      │─► PENDING/REJECTED -> 403
           │  HTTP 200 OK                                                         │─► Sign HS256 JWT {id,name,email,role,exp}
           │  { "token": "<jwt>", "user": { id, name, email, role } }             │
           │◄─────────────────────────────────────────────────────────────────────┤
           │                                                                      │
           │  4. Protected Request: Authorization: Bearer <jwt>                   │
           ├─────────────────────────────────────────────────────────────────────►│─► Verify HMAC sig, exp, non-revoked
           │  HTTP 200 OK (or 401 Unauthorized / 403 Forbidden)                   │─► Verify live user status === APPROVED
           │◄─────────────────────────────────────────────────────────────────────┤
```

1. **Step 1 — Public Registration (`POST /api/register`)**:
   - Accepts Full Name (`name`), `email`, `password`, `role` (`STUDENT` or `ALUMNI`), `studentId`, `department`, and `graduationYear`.
   - Rejects `role = ADMIN` (`403 Forbidden`), duplicate emails (`409 Conflict`), and invalid inputs (`400` / `422`).
   - Hashes the password with `PASSWORD_BCRYPT`, persists the user with `status = PENDING`, and returns `201 Created` **without** an authentication token.
2. **Step 2 — Credential Verification & Approval Check (`POST /api/login`)**:
   - Accepts `{ email, password }`.
   - If the email does not exist **or** the password fails `password_verify()`, returns HTTP `401 Unauthorized` with the exact generic message `"Invalid email or password"` to prevent email enumeration.
   - If credentials are valid but `status === "PENDING"`, returns HTTP `403 Forbidden` with `"Your account is pending admin approval"`.
   - If credentials are valid but `status === "REJECTED"`, returns HTTP `403 Forbidden` with `"Your registration request was declined"`.
   - If `status === "APPROVED"`, signs an HS256 JWT containing `{ id, name, email, role, iat, exp, jti }` and returns HTTP `200 OK` with `{ token, user: { id, name, email, role } }`.
3. **Step 3 — Subsequent Authenticated Requests (`AuthMiddleware::requireAuth`)**:
   - Client sends `Authorization: Bearer <token>`.
   - `AuthMiddleware::requireAuth()` verifies the HS256 signature (`hash_equals`), checks `exp > time()`, confirms the token has not been revoked on logout, and verifies the user still exists in storage with `status === "APPROVED"`.
   - On success, attaches `{ id, name, email, role }` to the request context (`AuthMiddleware::user()` / `$GLOBALS['req_user']`); otherwise returns `401 Unauthorized`.
4. **Step 4 — Logout (`POST /api/logout`)**:
   - Records the token identifier in the server-side revocation list so the JWT cannot be reused prior to `exp`, and the client clears stored auth state from `localStorage`.

### 5.2 Key Authentication Rules & Security Policies
* **Password Hashing**: Passwords are hashed exclusively with `password_hash($password, PASSWORD_BCRYPT)` and checked via constant-time `password_verify()` (including dummy hash verification when an email is not found).
* **Anti-Enumeration**: Login failures for unknown emails and wrong passwords produce identical HTTP `401` payloads (`"Invalid email or password"`).
* **JWT Expiration & Revocation**: Every token carries a mandatory `exp` claim (`JWT_EXPIRES_IN`, defaulting to `86400` seconds / 24 hours) signed with `JWT_SECRET`. Expired, tampered, revoked, or unapproved-user tokens immediately return `401 Unauthorized`.

---

## 6. Authorization & Role-Based Access Control (AuthZ)

Authorization is enforced via `AuthMiddleware::requireRole(...$roles)` and resource ownership guards (`AuthMiddleware::requireSelfOrAdmin()` and poster/applicant ownership checks).

### 6.1 "Who May Do What" Permissions Matrix

Legend:
* **`yes`** — Permitted for any authenticated user with this role (or unauthenticated caller for `Guest`).
* **`self`** — Permitted **only** when the user owns the target resource (e.g., own user profile `user.id === req.user.id`, own job posting `posted_by_user_id === req.user.id`, own application `application.user_id === req.user.id`, or applications submitted to one's own job posting).
* **`no`** — Denied (`401 Unauthorized` for `Guest`; `403 Forbidden` for authenticated users).

| Resource & Domain Action | Endpoint(s) | Guest | Student (`STUDENT`) | Alumni (`ALUMNI`) | Admin (`ADMIN`) |
|---|---|---|---|---|---|
| **Submit Public Registration (`STUDENT` / `ALUMNI` -> `PENDING`)** | `POST /api/register` | `yes` | `yes` | `yes` | `yes` |
| **Authenticate & Obtain JWT (`APPROVED` accounts)** | `POST /api/login` | `yes` | `yes` | `yes` | `yes` |
| **Logout & Revoke Current Token** | `POST /api/logout` | `no` | `yes` | `yes` | `yes` |
| **Read / Edit Own Authenticated Profile** | `GET /api/profile`, `PUT /api/profile`, `/profile` | `no` | `self` | `self` | `self` |
| **Access Personalized Student Dashboard** | `GET /dashboard/student` | `no` | `self` | `no` | `yes` |
| **Access Personalized Alumni Dashboard** | `GET /dashboard/alumni` | `no` | `no` | `self` | `yes` |
| **Access Admin Panel & Domain Manipulation** | `GET /admin`, `/api/admin/*` | `no` | `no` | `no` | `yes` |
| **Promote / Assign User Roles (`STUDENT | ALUMNI | ADMIN`)** | `PATCH /api/admin/users/{id}/role` *(not self-demote)* | `no` | `no` | `no` | `yes` |
| **Browse Public Alumni Directory** | `GET /alumni` | `yes` | `yes` | `yes` | `yes` |
| **List All Users** | `GET /api/users` | `no` | `no` | `no` | `yes` |
| **View User Account / Profile by ID** | `GET /api/users/{id}` | `no` | `self` | `self` | `yes` |
| **Create User Directly (Admin Provisioning)** | `POST /api/users` | `no` | `no` | `no` | `yes` |
| **Update User Profile (`name`, `department`, etc.)** | `PUT` / `PATCH /api/users/{id}` | `no` | `self` | `self` | `yes` |
| **Delete User Account** | `DELETE /api/users/{id}` | `no` | `no` | `no` | `yes` |
| **View Admin Dashboard & Pending Approvals Queue** | `GET /api/admin`, `GET /api/admin/users` | `no` | `no` | `no` | `yes` |
| **Approve or Reject User Registration (`APPROVED` / `REJECTED`)** | `PATCH /api/admin/users/{id}/status` | `no` | `no` | `no` | `yes` |
| **Browse & View Job Postings** | `GET /api/job-postings`, `GET /api/job-postings/{id}`, `byCompany`, `byUser` | `yes` | `yes` | `yes` | `yes` |
| **Create Job Posting** | `POST /api/job-postings` | `no` | `no` | `yes` | `yes` |
| **Update Job Posting** | `PUT` / `PATCH /api/job-postings/{id}` | `no` | `no` | `self` | `yes` |
| **Delete Job Posting** | `DELETE /api/job-postings/{id}` | `no` | `no` | `self` | `yes` |
| **Submit Job Application** | `POST /api/applications`, `POST /api/job-postings/{id}/applications` | `no` | `yes` | `yes` | `yes` |
| **List All Applications Across System** | `GET /api/applications` | `no` | `no` | `no` | `yes` |
| **List User's Own Submitted Applications** | `GET /api/users/{id}/applications` | `no` | `self` | `self` | `yes` |
| **List Applications Submitted to a Job Posting** | `GET /api/job-postings/{id}/applications` | `no` | `no` | `self` | `yes` |
| **View Single Application** *(applicant or job poster)* | `GET /api/applications/{id}` | `no` | `self` | `self` | `yes` |
| **Update Application** *(applicant materials or poster status/feedback)* | `PUT` / `PATCH /api/applications/{id}` | `no` | `self` | `self` | `yes` |
| **Withdraw / Delete Application** | `DELETE /api/applications/{id}` | `no` | `self` | `self` | `yes` |

### 6.2 Ownership & Boundary Rules (`self` vs. `ADMIN` & `403 Forbidden`)
1. **Profile Self-Ownership (`User`)**:
   - `STUDENT` and `ALUMNI` users may read and update only their own user record (`id === req.user.id`). Attempting to read or edit another user's ID returns `403 Forbidden`.
   - Non-admin users cannot alter privileged fields (`role`, `status`) even on their own user record (`403 Forbidden`).
2. **Job Posting Ownership (`JobPosting`)**:
   - Only `ALUMNI` and `ADMIN` roles may create job postings (`STUDENT` receives `403 Forbidden`).
   - An `ALUMNI` user may update or delete a `JobPosting` (and list its incoming applications via `GET /api/job-postings/{id}/applications`) only when `jobPosting.posted_by_user_id === req.user.id`; `ADMIN` may manage any posting.
3. **Application Ownership (`Application`)**:
   - When submitting an application, non-admin callers are bound to their own `req.user.id` (attempting to submit on behalf of another `user_id` returns `403 Forbidden`).
   - A `STUDENT` may view, update submission fields (`resume_url`, `cover_letter`, `portfolio_url` while `submitted`), or withdraw (`DELETE`) only applications where `application.user_id === req.user.id`, and cannot self-modify `status` or recruiter `feedback` (`403 Forbidden`).
   - An `ALUMNI` user may access an application either as its candidate (`application.user_id === req.user.id`) or as the hiring owner of its parent job (`jobPosting.posted_by_user_id === req.user.id` for reviewing and transitioning `status` / `feedback`).
4. **`401 Unauthorized` vs. `403 Forbidden` Semantics**:
   - **`401 Unauthorized`**: Returned whenever a request lacks a Bearer token, carries an invalid/expired/revoked JWT, or references a deleted/non-approved account.
   - **`403 Forbidden`**: Returned whenever a valid, `APPROVED` user lacks the required role (`requireRole`) or violates a `self` ownership rule—or during login when credentials match a `PENDING` or `REJECTED` account.
