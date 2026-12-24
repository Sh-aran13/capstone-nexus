<div align="center">

# 🎓 Capstone Nexus
### Enterprise University Project Supervision, Progress Monitoring & Evaluation Platform

[![PHP Version](https://img.shields.io/badge/PHP-8.2%2B-777BB4?style=for-the-badge&logo=php&logoColor=white)](https://www.php.net/)
[![PostgreSQL](https://img.shields.io/badge/PostgreSQL-15%2B-336791?style=for-the-badge&logo=postgresql&logoColor=white)](https://www.postgresql.org/)
[![Frontend](https://img.shields.io/badge/Frontend-SSR%20%7C%20Vanilla%20CSS3%20%7C%20ES6%2B-F7DF1E?style=for-the-badge&logo=javascript&logoColor=black)](https://developer.mozilla.org/)
[![Chart.js](https://img.shields.io/badge/Analytics-Chart.js%204.4-FF6384?style=for-the-badge&logo=chartdotjs&logoColor=white)](https://www.chartjs.org/)
[![Security](https://img.shields.io/badge/Security-CSRF%20%7C%20RBAC%20%7C%20PRG%20%7C%20MIME%20Shield-10B981?style=for-the-badge&logo=auth0&logoColor=white)](https://owasp.org/)
[![Database](https://img.shields.io/badge/Schema-25%20Normalized%20Tables-0EA5E9?style=for-the-badge&logo=databricks&logoColor=white)](#-database-architecture--entity-relationships)

<p align="center">
  <b>A unified, zero-framework academic governance platform connecting Administrators, Project Coordinators, Faculty Guides, Student Teams, and Evaluators across the entire capstone lifecycle.</b>
</p>

[Architecture](#-system-architecture) • [Workflow](#-end-to-end-academic-workflow) • [RBAC Matrix](#-role-based-access-control-rbac) • [Core Modules](#-core-functional-modules) • [Database ERD](#-database-architecture--entity-relationships) • [API Reference](#-api-endpoints-reference) • [Setup](#-installation--deployment-guide) • [Security](#-security--defense-in-depth)

---

</div>

## 📌 Executive Overview

**Capstone Nexus** replaces fragmented spreadsheets, untracked emails, and disconnected departmental portals with a single, synchronized academic project governance platform. Built for university engineering, science, and computing departments, it enforces academic cycle deadlines, team capacity bounds, faculty mentorship caps, rubric-based oral evaluations, and tamper-evident audit logging.

### 🌟 Architectural Highlights
- **Zero-Build SSR Architecture:** Pure Server-Side Rendered (SSR) PHP 8.2+ with strict typing (`declare(strict_types=1)`), semantic HTML5, and a custom Vanilla CSS3 design system—no Node/Webpack build step or external CSS framework overhead.
- **Strict PostgreSQL Integrity:** 25 normalized tables with foreign key cascades, `CHECK` constraints, unique composite keys, and indexed lookups via PDO prepared statements.
- **5-Persona RBAC & Leader Governance:** Granular route-level and record-level authorization across *Administrator*, *Project Coordinator*, *Faculty Guide*, *Student* (Team Leader & Member), and *Project Evaluator*.
- **Post/Redirect/Get (PRG) & Flash Messaging:** State-changing `POST` handlers redirect cleanly to `GET` with session-backed flash notifications, preventing duplicate submissions on browser refresh.
- **Protected Document Vault:** Versioned deliverables stored outside the public web root (`storage/protected-uploads/`) with randomized filenames, `finfo` MIME inspection, and authorized-only streaming downloads.
- **Tab-Visibility-Aware Real-Time Polling:** Background AJAX polling (`api/notifications.php`) pauses automatically when the browser tab is hidden to conserve server resources.

---

## 🏛️ System Architecture

### High-Level Component Architecture

```mermaid
graph TD
    Client["Web Browser (Desktop & Mobile Chrome/Firefox/Safari/Edge)"]

    subgraph Presentation["Presentation Layer (SSR + Vanilla ES6+)"]
        Shell["Responsive Shell (includes/header.php, footer.php)"]
        Charts["Chart.js 4.4 Analytics"]
        Poller["Visibility-Aware AJAX Poller (20s interval)"]
        Toasts["Glassmorphic Toast & Sign-Out Modal"]
    end

    subgraph Security["Security & Request Perimeter"]
        Auth["Auth::requireRole() & Session Authority (includes/auth.php)"]
        CSRF["Csrf::enforce() Timing-Safe Token Guard (includes/csrf.php)"]
        RateLimit["IP + Email Brute-Force Rate Limiter (5 / 15m)"]
        Validator["Input Validator & XSS Escaper (includes/validation.php)"]
        MIMEShield["finfo MIME & Extension Allowlist"]
    end

    subgraph Application["Application & Domain Layer (PHP 8.2+)"]
        Portals["Role Portals: admin/ | coordinator/ | faculty/ | student/ | evaluator/"]
        API["JSON Endpoints: api/notifications.php | dashboard_stats.php | project_status.php"]
        HealthEngine["Project Health Evaluation Engine (includes/functions.php)"]
        NotifMgr["NotificationManager (includes/notifications.php)"]
        PRG["PRG Flash Controller ($_SESSION flash_success / flash_error)"]
    end

    subgraph Persistence["Persistence & Storage Layer"]
        PG[("PostgreSQL 15+ (25 Normalized Tables via PDO)")]
        Vault[("Private Filesystem Vault (storage/protected-uploads/)")]
    end

    Client --> Presentation
    Presentation --> Security
    Security --> Application
    Application --> PG
    Application --> Vault
```

### Request Lifecycle & PRG Sequence

```mermaid
sequenceDiagram
    autonumber
    actor User as Authenticated User
    participant Browser as Browser
    participant Guard as Auth & CSRF Guard
    participant Handler as PHP Portal Handler
    participant DB as PostgreSQL 15+

    User->>Browser: Submit Form (POST)
    Browser->>Guard: POST /student/milestones.php + CSRF Token
    Guard->>Guard: Auth::requireRole() & Csrf::enforce()
    Guard->>Handler: Validated Request
    Handler->>DB: PDO Prepared Statement (Transaction)
    DB-->>Handler: Commit Result
    Handler->>Handler: Store $_SESSION['flash_success' | 'flash_error']
    Handler-->>Browser: HTTP 302 Redirect -> GET milestones.php
    Browser->>Handler: GET /student/milestones.php
    Handler->>DB: Fetch Fresh State
    DB-->>Handler: Updated Records
    Handler-->>Browser: Render HTML + Consume Flash Toast
```

---

## 🔄 End-to-End Academic Workflow

```mermaid
flowchart LR
    A["1. Admin: Academic Cycle & Dept Setup"] --> B["2. Student: Team Formation (TM-YYYY-XXXXXX)"]
    B --> C["3. Student: Proposal Submission (v1..vn)"]
    C --> D{"4. Coordinator: Proposal Review"}
    D -- "Revision Requested" --> C
    D -- "Approved" --> E["5. Coordinator: Guide Allocation (Workload Cap)"]
    E --> F["6. Faculty: Milestone Definition (100% Weightage)"]
    F --> G["7. Student: Task Breakdown & Deliverables"]
    G --> H["8. Student: Versioned Document Uploads"]
    H --> I["9. Faculty: Meetings, MoM & Feedback"]
    I --> J["10. Coordinator: Review Rounds & Rubrics"]
    J --> K["11. Evaluator: Oral Defense Scoring"]
    K --> L["12. Final Thesis Archive & CSV Reports"]
```

---

## 🎯 Role-Based Access Control (RBAC)

| Role | Portal Directory | Core Capabilities & Governance Rules |
|---|---|---|
| **Administrator** | [`admin/`](admin/dashboard.php) | Manage users & account status, configure departments & HODs, manage academic cycles (single active cycle enforcement, team size bounds), inspect, filter, export, and clear `audit_logs` (with confirmation modal). |
| **Project Coordinator** | [`coordinator/`](coordinator/dashboard.php) | Review/approve/reject/request-revisions on proposals, allocate faculty guides with mentorship workload caps, configure review rounds & rubrics, export formula-safe CSV reports. |
| **Faculty Guide** | [`faculty/`](faculty/dashboard.php) | Define weighted milestones, approve/reject student milestone submissions, schedule supervision meetings & log MoM/action items, publish categorized feedback & critical blockers, inspect team documents. |
| **Student (Leader & Member)** | [`student/`](student/dashboard.php) | Create teams & invite peers by roll number, submit/revise proposals, manage milestone task boards (`todo`, `in_progress`, `review`, `done`), upload versioned documents, track meeting actions, submit final defense package. *Note: Team Leaders govern task creation/assignment and milestone deliverable submissions.* |
| **Project Evaluator** | [`evaluator/`](evaluator/dashboard.php) | View assigned oral review schedules & project abstracts, submit rubric-bounded scores & jury recommendations, review historical evaluations. |

---

## 📦 Core Functional Modules

| # | Module | Key Capabilities |
|---|---|---|
| **1** | **Authentication & RBAC** | Unified login with IP/email rate limiting (3 attempts / 90 seconds), bcrypt (cost 12) hashing, session regeneration on login, roll-number student registration. |
| **2** | **Academic Cycle & Departments** | Single active cycle enforcement, strict date chronology (`end_date > start_date`), configurable team bounds (e.g. 2–4 members), department & HOD cataloging. |
| **3** | **Teams & Guide Allocation** | Unique team codes (`TM-YYYY-XXXXXX`), peer invitations via institutional roll numbers, duplicate membership prevention, faculty mentorship workload cap enforcement. |
| **4** | **Proposal & Approval Workflow** | Problem statement, architecture, methodology & tech stack submission; iterative versioning (`v1`, `v2`, `v3`); coordinator decision engine with mandatory comments. |
| **5** | **Project Workspace Hub** | Centralized project summary, approved abstract, team roster with Leader/Member badges, assigned guide profile, and quick navigation. |
| **6** | **Milestones & Task Board** | Weighted milestones totaling 100%, overdue deadline tracking (`due_date < CURRENT_DATE`), task status transitions (`todo` → `in_progress` → `review` → `done`), PRG-protected forms. |
| **7** | **Document Repository** | Categorized deliverables (SRS, Architecture, Code Archive, Interim Report, Final Thesis), `.pdf/.docx/.pptx/.zip/.png/.jpg` allowlist, 15 MB cap, `finfo` MIME check, version history. |
| **8** | **Meetings & Feedback** | Calendar scheduling, agenda & venue/link tracking, Minutes of Meeting (MoM), assigned action items, categorized feedback with Critical Blocker alerts. |
| **9** | **Reviews & Rubric Scoring** | Configurable review rounds, multi-criteria rubrics with max-mark bounds, independent evaluator assignments, scorecard validation. |
| **10** | **Real-Time Notifications** | Database-backed alerts for all academic events, 20-second visibility-aware AJAX polling, interactive drawer with mark-read / mark-all-read. |
| **11** | **Project Health Analytics** | Automated health engine (`On Track`, `Needs Attention`, `Delayed`, `Insufficient Data`) + Chart.js doughnut visualizations. |
| **12** | **Final Submission & Reports** | Defense readiness guard (verifies SRS, Code ZIP, and Thesis are archived), CSV exports with formula-injection protection, immutable `audit_logs`. |

---

## 📈 Project Health Evaluation Engine

The health engine evaluates each active project dynamically from milestone and task states:

| Status | Indicator | Evaluation Criteria |
|---|---|---|
| **On Track** | 🟢 Emerald | Milestones defined; no overdue milestones and fewer than 3 overdue tasks. |
| **Needs Attention** | 🟡 Amber | Approaching deadlines or 1–2 overdue tasks requiring mentor follow-up. |
| **Delayed** | 🔴 Crimson | One or more overdue milestones (`due_date < CURRENT_DATE` and not approved) or 3+ overdue tasks. |
| **Insufficient Data** | ⚪ Neutral | No milestones have been defined for the project yet. |

---

## 🗄️ Database Architecture & Entity Relationships

The PostgreSQL 15+ database comprises **25 normalized tables** defined in [`database/schema.sql`](database/schema.sql) and [`database/erd.mmd`](database/erd.mmd).

```mermaid
erDiagram
    ROLES ||--o{ USERS : "assigned to"
    DEPARTMENTS ||--o{ STUDENT_PROFILES : "enrolled in"
    DEPARTMENTS ||--o{ FACULTY_PROFILES : "belongs to"
    DEPARTMENTS ||--o{ TEAMS : "hosts"
    DEPARTMENTS ||--o{ PROJECTS : "owns"

    USERS ||--|| STUDENT_PROFILES : "has"
    USERS ||--|| FACULTY_PROFILES : "has"
    USERS ||--o{ TEAMS : "creates"
    USERS ||--o{ TEAM_MEMBERS : "joins"
    USERS ||--o{ GUIDE_ALLOCATIONS : "mentors"
    USERS ||--o{ TASKS : "assigned"
    USERS ||--o{ MEETINGS : "conducts"
    USERS ||--o{ FEEDBACK : "publishes"
    USERS ||--o{ REVIEW_ASSIGNMENTS : "evaluates"
    USERS ||--o{ NOTIFICATIONS : "receives"
    USERS ||--o{ AUDIT_LOGS : "triggers"

    ACADEMIC_CYCLES ||--o{ TEAMS : "scopes"
    ACADEMIC_CYCLES ||--o{ PROJECTS : "contains"
    ACADEMIC_CYCLES ||--o{ REVIEW_ROUNDS : "schedules"

    TEAMS ||--o{ TEAM_MEMBERS : "contains"
    TEAMS ||--|| PROJECTS : "undertakes"

    PROJECTS ||--o{ PROPOSALS : "proposes"
    PROJECTS ||--o{ GUIDE_ALLOCATIONS : "guided by"
    PROJECTS ||--o{ MILESTONES : "decomposes into"
    PROJECTS ||--o{ DOCUMENTS : "owns"
    PROJECTS ||--o{ MEETINGS : "logs"
    PROJECTS ||--o{ FEEDBACK : "receives"
    PROJECTS ||--o{ REVIEW_ASSIGNMENTS : "evaluated in"

    MILESTONES ||--o{ TASKS : "tracks"
    DOCUMENTS ||--o{ DOCUMENT_VERSIONS : "versions"
    MEETINGS ||--o{ MEETING_ACTIONS : "generates"

    REVIEW_ROUNDS ||--o{ EVALUATION_RUBRICS : "defines"
    REVIEW_ROUNDS ||--o{ REVIEW_ASSIGNMENTS : "schedules"

    REVIEW_ASSIGNMENTS ||--|| EVALUATIONS : "results in"
    EVALUATIONS ||--o{ EVALUATION_SCORES : "contains"
    EVALUATION_RUBRICS ||--o{ EVALUATION_SCORES : "scored against"
```

---

## 🔌 API Endpoints Reference

All API endpoints require an active authenticated session and return `application/json`.

| Endpoint | Method | Purpose |
|---|---|---|
| [`api/notifications.php`](api/notifications.php) | `GET` / `POST` | Polls unread notification count & recent items; marks individual or all notifications as read. |
| [`api/dashboard_stats.php`](api/dashboard_stats.php) | `GET` | Returns role-scoped KPI metrics and Chart.js distribution datasets. |
| [`api/project_status.php`](api/project_status.php) | `GET` | Computes real-time project health status (`On Track`, `Needs Attention`, `Delayed`, `Insufficient Data`). |

---

## 📂 Complete Project Directory Structure

```text
f:/Capstone Nexus/
├── .env                           # Active environment credentials (git-ignored)
├── .env.example                   # Environment configuration template
├── .gitignore                     # Repository hygiene rules
├── README.md                      # System & architecture documentation
├── TEST_PLAN.md                   # Verification matrix & QA report
├── index.php                      # Public university landing page
├── login.php                      # Unified authentication portal & toast handler
├── logout.php                     # Secure logout & session invalidator
├── register.php                   # Multi-role registration (student active; staff pending admin approval)
├── verify_login.php               # Two-step Email OTP verification (5-min expiry, 60s resend cooldown)
├── forgot_password.php            # Password reset request (generates SHA-256 token & emails link)
├── reset_password.php             # Secure password reset (15-min single-use token validation)
│
├── config/
│   ├── database.php               # PDO PostgreSQL singleton & .env loader
│   └── mail.php                   # SMTP mail configuration (reads MAIL_* env vars)
│
├── includes/
│   ├── auth.php                   # Authentication authority, rate limiting, RBAC
│   ├── csrf.php                   # Cryptographic anti-CSRF token guard
│   ├── validation.php             # Server-side input validation & sanitization
│   ├── functions.php              # Shared utilities, client IP resolution & project health
│   ├── mailer.php                 # SMTP HTML mailer (OTP & password reset templates)
│   ├── rate_limiter.php           # Centralized PostgreSQL-backed rate limiter
│   ├── security_headers.php       # Centralized HTTP security headers & CSP
│   ├── notifications.php          # In-app notification dispatcher
│   ├── header.php                 # Responsive navigation shell & sign-out modal
│   └── footer.php                 # Visibility-aware polling & toast engine
│
├── admin/
│   ├── academic_cycles.php        # Academic years & team-size constraints
│   ├── audit_logs.php             # System audit trail, filters & clear-all confirmation modal
│   ├── dashboard.php              # Institutional metrics & audits
│   ├── departments.php            # Department cataloging & HOD assignments
│   ├── mfa_management.php         # Admin & staff MFA enrollment and recovery management
│   └── users.php                  # User directory, provisioning & status toggling
│
├── coordinator/
│   ├── dashboard.php              # Coordinator KPIs & health doughnut chart
│   ├── guide_allocation.php       # Faculty allocation with mentor workload caps
│   ├── projects.php               # Departmental project directory
│   ├── proposals.php              # Proposal reviews, approvals & revision requests
│   ├── reports.php                # Formula-injection protected, ascending-ordered CSV exports
│   └── review_schedule.php        # Review rounds, rubrics & evaluator scheduling
│
├── faculty/
│   ├── dashboard.php              # Supervised teams, submissions & meetings
│   ├── documents.php              # Supervised deliverables inspection
│   ├── feedback.php               # Categorized feedback & critical alerts
│   ├── meetings.php               # Supervision meeting logs & action items
│   ├── milestones.php             # Milestone creation & submission approval
│   └── projects.php               # Mentored project details & student rosters
│
├── student/
│   ├── dashboard.php              # Student workspace dashboard & mentor guidance
│   ├── documents.php              # Protected uploads & version history repository
│   ├── final_submission.php       # Final checklist & thesis defense package
│   ├── meetings.php               # Supervision meeting minutes & action items
│   ├── milestones.php             # Deliverables progress & task management board
│   ├── proposal.php               # Proposal submission & revision management
│   ├── team.php                   # Team creation & peer roll-number invitations
│   └── workspace.php              # Central project overview & guide details
│
├── evaluator/
│   ├── dashboard.php              # Assigned oral reviews & scoring metrics
│   ├── evaluation.php             # Rubric-based scoring & jury recommendations
│   ├── history.php                # Historical scorecards & feedback summaries
│   └── schedule.php               # Review presentation venues & abstracts
│
├── api/
│   ├── dashboard_stats.php        # Real-time authorized KPI JSON endpoint
│   ├── notifications.php          # AJAX notification polling & mark-read endpoint
│   └── project_status.php         # Real-time project health status calculator
│
├── database/
│   ├── erd.mmd                    # Mermaid Entity-Relationship Diagram source
│   ├── schema.sql                 # Complete PostgreSQL DDL (25 tables)
│   └── seed.sql                   # Realistic demo university dataset
│
└── storage/
    └── protected-uploads/         # Private, non-public document archives
```

---

## 🚀 Installation & Deployment Guide

### Prerequisites
- **PHP 8.2+** with extensions: `pdo_pgsql`, `pgsql`, `fileinfo`, `session`, `json`
- **PostgreSQL 15+** installed and running

### 1. Navigate to Workspace
```powershell
cd "f:\Capstone Nexus"
```

### 2. Configure Environment Variables
```powershell
Copy-Item .env.example .env
```
Update `.env` with your PostgreSQL credentials:
```ini
APP_NAME="Capstone Nexus"
APP_ENV=development
APP_URL=http://localhost:8000

DB_HOST=127.0.0.1
DB_PORT=5432
DB_NAME=capstone_nexus
DB_USER=postgres
DB_PASS=postgres

UPLOAD_DIR=storage/protected-uploads
MAX_UPLOAD_SIZE_MB=15

SESSION_LIFETIME_SECONDS=7200
CSRF_SECRET=capstone_nexus_secure_csrf_secret_salt_2026_xyz
RATE_LIMIT_LOGIN_ATTEMPTS=5
RATE_LIMIT_WINDOW_SECONDS=900
```

### 3. Initialize Database & Seed Data
```powershell
psql -U postgres -c "CREATE DATABASE capstone_nexus;"
psql -U postgres -d capstone_nexus -f database/schema.sql
psql -U postgres -d capstone_nexus -f database/seed.sql
```

### 4. Start Development Server
```powershell
php -S localhost:8000
```
Open [**http://localhost:8000**](http://localhost:8000) in your browser.

---

## 🔑 Pre-Seeded Demo Accounts

All seed accounts use the password: **`Password@123`**

| Role | User Name | Institutional Email | Portal |
|---|---|---|---|
| **Administrator** | Prof. Arthur Pendelton | `admin@university.edu` | [`admin/dashboard.php`](admin/dashboard.php) |
| **Project Coordinator** | Dr. Marcus Vance | `coordinator@university.edu` | [`coordinator/dashboard.php`](coordinator/dashboard.php) |
| **Faculty Guide** | Dr. Alistair Finch | `guide1@university.edu` | [`faculty/dashboard.php`](faculty/dashboard.php) |
| **Faculty Guide** | Prof. Clara Higgins | `guide2@university.edu` | [`faculty/dashboard.php`](faculty/dashboard.php) |
| **Student (Leader)** | Alex Mercer | `student1@university.edu` | [`student/dashboard.php`](student/dashboard.php) |
| **Student (Member)** | Bianca Chen | `student2@university.edu` | [`student/dashboard.php`](student/dashboard.php) |
| **Project Evaluator** | Dr. Gregory Thorne | `evaluator1@university.edu` | [`evaluator/dashboard.php`](evaluator/dashboard.php) |

---

## 🛡️ Security & Defense-in-Depth

1. **Anti-CSRF Protection:** Every state-changing form and API mutation embeds `Csrf::input()` and validates via timing-safe `hash_equals()` (`Csrf::enforce()`). `logout.php` is `POST`-only.
2. **SQL Injection Prevention:** 100% PDO prepared statements with strict parameter binding.
3. **XSS & Header Hardening:** All dynamic output escaped with `htmlspecialchars($var, ENT_QUOTES, 'UTF-8')`, plus centralized security headers (`includes/security_headers.php`: `CSP frame-ancestors 'self'`, `X-Content-Type-Options: nosniff`, `Referrer-Policy`, `HSTS`).
4. **Fail-Closed Centralized Rate Limiting:** PostgreSQL-backed `RateLimiter` (`includes/rate_limiter.php`) tracks attempts by IP + identifier, trusts forwarded headers only from `TRUSTED_PROXIES`, and fails closed on DB errors.
5. **TOTP Multi-Factor Authentication:** RFC 6238 TOTP (`includes/totp.php`, `includes/mfa.php`, `account/mfa_setup.php`, `account/mfa_verify.php`, `account/mfa_disable.php`, `admin/mfa_management.php`) with AES-256-GCM encrypted secrets at rest and hashed single-use recovery codes.
6. **Session Revocation & Safe Deactivation:** `users.session_version` is verified on every request (`Auth::check()` fails closed on DB error) and incremented on password reset, MFA reset, or account deactivation (`admin/users.php` preserves primary keys and academic history).
7. **Protected Document Vault & Archive Validation:** Files are stored in `UPLOAD_DIR` (outside web root) with randomized names, strict `finfo` MIME validation (fail-closed if unavailable), and `ZipArchive` inspection (entry count, uncompressed size, path traversal, executable blocking).
8. **Append-Only Audit Trail:** Logs security events in `audit_logs` without unrestricted clear-all deletion, and protects CSV exports against formula injection.
9. **Backup, Recovery & Secure Release Packaging:** Includes `scripts/backup_db.sh`, `scripts/restore_db.sh`, `scripts/package_release.sh`, and operational runbooks (`SECURITY_AUDIT.md`, `PRODUCTION_DEPLOYMENT.md`, `DATABASE_BACKUP_RECOVERY.md`, `INCIDENT_RESPONSE.md`, `RELEASE_SECURITY_CHECKLIST.md`).

---

## 🧪 Quality Assurance & Testing

Full verification scenarios are documented in [`TEST_PLAN.md`](TEST_PLAN.md) and [`SECURITY_TEST_REPORT.md`](SECURITY_TEST_REPORT.md).

```powershell
# Run PHP syntax lint across all codebase files
Get-ChildItem -Recurse -Filter "*.php" | ForEach-Object { php -l $_.FullName }

# Run automated security verification suite
php tests/security_test.php
```

| Verification Domain | Scenarios Covered | Status |
|---|---|---|
| **Authentication & Sessions** | Rate limiting, bcrypt verification, session regeneration & logout invalidation | ✅ Passed |
| **Role Authorization (RBAC)** | Unauthorized route access blocked with HTTP 403 | ✅ Passed |
| **Document Security** | Unauthorized downloads rejected, path traversal blocked, `finfo` MIME validated | ✅ Passed |
| **Relational Integrity** | Duplicate team memberships & conflicting allocations blocked by DB constraints | ✅ Passed |
| **Workflow Transitions** | Proposal state machine & milestone/task updates persist safely with PRG | ✅ Passed |
| **Report Generation** | CSV exports generated with formula-injection sanitization | ✅ Passed |

---

## Email OTP Login & Secure Password Reset

### 1. Two-Step Email OTP Login (`login.php` → `verify_login.php`)
- **Non-admin roles** (`student`, `faculty`, `coordinator`, `evaluator`) must verify a 6-digit OTP sent to their registered email before their authenticated session is created.
- **Admin** bypasses login OTP and signs in directly to `admin/dashboard.php`; admins can use the Forgot Password flow to update their password.
- **Security Controls**:
  - `random_int(0, 999999)` 6-digit OTP stored as `password_hash()` in `login_otp_challenges`.
  - **5-minute** expiration, **5-attempt** maximum limit, **single-use** (`used_at`), and **60-second** resend cooldown.
  - Issuing a new OTP automatically invalidates prior active challenges for that user.
  - Session ID is regenerated (`session_regenerate_id(true)`) only after successful OTP verification.

```mermaid
flowchart LR
    A["login.php (Email + Password)"] --> B{"Valid Credentials & Active?"}
    B -- No --> C["Rate Limit (3 tries / 90s)"]
    B -- Yes --> D{"Role == admin?"}
    D -- Yes --> E["admin/dashboard.php"]
    D -- No --> F["Generate 6-digit OTP (5m expiry)"]
    F --> G["Mailer::sendLoginOtp() via SMTP"]
    G --> H["verify_login.php (Max 5 attempts, 60s resend)"]
    H -- Valid --> I["Regenerate Session & Role Dashboard"]
```

### 2. Forgot Password & Secure Reset (`forgot_password.php` → `reset_password.php`)
- **Anti-Enumeration**: `forgot_password.php` always displays a generic confirmation message regardless of whether the email exists.
- **Token Security**:
  - Generates a 64-character hex token via `bin2hex(random_bytes(32))` and stores only its **SHA-256** hash in `password_reset_tokens`.
  - **15-minute** expiration and **single-use** enforcement; previous unused tokens are invalidated on new requests.
- **Transactional Update**: `reset_password.php` updates `users.password_hash`, marks the token `used_at`, invalidates all other reset tokens and active login OTP challenges, and logs `PASSWORD_RESET` in `audit_logs` inside a PostgreSQL transaction.

```mermaid
flowchart LR
    A["forgot_password.php"] --> B["Generate random_bytes(32) Token"]
    B --> C["Store SHA-256 Hash (15m expiry)"]
    C --> D["Mailer::sendPasswordResetLink()"]
    D --> E["reset_password.php?token=..."]
    E --> F{"Valid, Unused & Not Expired?"}
    F -- No --> G["Show Error & Request New Link"]
    F -- Yes --> H["Update Password (DB Transaction) + Invalidate Tokens & OTPs"]
    H --> I["Redirect to login.php?reset=1"]
```

### 3. SMTP Configuration (`config/mail.php` & `includes/mailer.php`)
Configure SMTP via environment variables (never commit real credentials):
- `MAIL_HOST` (e.g. `smtp.gmail.com`), `MAIL_PORT` (`587`), `MAIL_ENCRYPTION` (`tls`)
- `MAIL_USER`, `MAIL_PASS` (Gmail App Password), `MAIL_FROM`, `MAIL_FROM_NAME`
- Ensure `extension=openssl` is enabled in `php.ini`. When SMTP credentials are unset, `Mailer` logs emails to `storage/mail_log.txt` for local testing.

---

<div align="center">
  <sub>Built with PHP 8.2+ & PostgreSQL 15+ for University Academic Project Governance.</sub><br>
  <sub><b>Capstone Nexus</b> • University Project Supervision, Progress Monitoring & Evaluation Platform</sub>
</div>
