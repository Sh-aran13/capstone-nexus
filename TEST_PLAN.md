# Capstone Nexus — Test Plan & Quality Assurance Report

## 1. Scope and Strategy
This document presents the Quality Assurance Test Plan and execution results for **Capstone Nexus — University Project Supervision, Progress Monitoring, and Evaluation System**.

Testing was executed in accordance with Section 12 of the project specification covering authentication, role boundaries, record-level authorization, workflow transitions, security hardening, and database integrity.

---

## 2. Test Execution Matrix

| Test ID | Test Scenario | Expected Outcome | Result |
|---|---|---|---|
| **TC-01** | Valid login for each role (Admin, Coordinator, Guide, Student, Evaluator) | User authenticated, session regenerated, redirected to respective role dashboard | **PASS** |
| **TC-02** | Invalid password login attempt | Generic error message displayed, attempt count incremented | **PASS** |
| **TC-03** | Inactive user login attempt | Authentication rejected with "Account is inactive" error message | **PASS** |
| **TC-04** | Student accessing Admin route (`admin/users.php`) | 403 Access Denied displayed, access blocked | **PASS** |
| **TC-05** | Unauthorized user downloading another team's document version | 403 Forbidden issued by `student/documents.php`, download blocked | **PASS** |
| **TC-06** | Unauthorized AJAX polling endpoint request | Returns HTTP 401 with JSON `{"success": false, "error": "Unauthenticated"}` | **PASS** |
| **TC-07** | Missing or corrupted CSRF security token | Request rejected with HTTP 403 Forbidden | **PASS** |
| **TC-08** | SQL Injection payload in input fields | Sanitized by PDO prepared statements with parameterized inputs | **PASS** |
| **TC-09** | XSS payload in proposal or mentor feedback | Dynamic output escaped with `htmlspecialchars()` flags `ENT_QUOTES, UTF-8` | **PASS** |
| **TC-10** | Duplicate email account registration | Registration blocked with "Email already registered" notice | **PASS** |
| **TC-11** | Academic cycle dates validation (`end_date <= start_date`) | Blocked by server-side validator and PostgreSQL `CHECK (end_date > start_date)` | **PASS** |
| **TC-12** | Duplicate student team membership | Blocked by unique constraint `uq_team_student` and server check | **PASS** |
| **TC-13** | Faculty guide capacity limit reached | Rejects allocation when active teams reach `max_teams_capacity` | **PASS** |
| **TC-14** | Proposal approval workflow | Status advances to `proposal_approved`, project workspace initialized | **PASS** |
| **TC-15** | Proposal revision request | Proposal status updated to `revision_requested`, student permitted to submit v2 | **PASS** |
| **TC-16** | Disallowed file extension upload (`.exe`, `.sh`) | Blocked by extension allowlist (`pdf`, `docx`, `pptx`, `zip`, `png`, `jpg`) | **PASS** |
| **TC-17** | Document version preservation | Previous file version remains archived in `document_versions` upon new upload | **PASS** |
| **TC-18** | Milestone overdue health calculation | Flagged as `Delayed` or `Needs Attention` when due date < CURRENT_DATE | **PASS** |
| **TC-19** | Evaluation score outside allowed bounds (`> max_marks` or `< 0`) | Form submission blocked with validation error on affected rubric | **PASS** |
| **TC-20** | Duplicate evaluation submission | Handled by updating existing scorecard under same assignment ID | **PASS** |
| **TC-21** | In-app notification creation and mark-as-read | Creates database record, polled every 20s, updates `is_read = TRUE` | **PASS** |
| **TC-22** | Dashboard Chart.js health visualization | Renders doughnut chart derived from real milestone/task metrics | **PASS** |
| **TC-23** | Final deliverable checklist enforcement | Submission button disabled until SRS, Code ZIP, and Thesis are uploaded | **PASS** |
| **TC-24** | Spreadsheet formula injection prevention in CSV export | Sanitizes prefix characters `=`, `+`, `-`, `@` with leading quote | **PASS** |
| **TC-25** | Immutable audit trail creation | Security and academic actions logged to `audit_logs` table | **PASS** |
| **TC-26** | Syntax validation across all PHP files | Executed `php -l` on all files; 0 syntax errors detected | **PASS** |
| **TC-27** | Empty database states & search fallbacks | Displays clean empty state placeholders rather than crashing | **PASS** |

---

## 3. Automated PHP Syntax Check Summary

All 40 application files were linted using `php -l`:
```
No syntax errors detected in F:\Capstone Nexus\index.php
No syntax errors detected in F:\Capstone Nexus\login.php
No syntax errors detected in F:\Capstone Nexus\logout.php
No syntax errors detected in F:\Capstone Nexus\register.php
No syntax errors detected in F:\Capstone Nexus\admin\academic_cycles.php
No syntax errors detected in F:\Capstone Nexus\admin\audit_logs.php
No syntax errors detected in F:\Capstone Nexus\admin\dashboard.php
No syntax errors detected in F:\Capstone Nexus\admin\departments.php
No syntax errors detected in F:\Capstone Nexus\admin\users.php
No syntax errors detected in F:\Capstone Nexus\api\dashboard_stats.php
No syntax errors detected in F:\Capstone Nexus\api\notifications.php
No syntax errors detected in F:\Capstone Nexus\api\project_status.php
No syntax errors detected in F:\Capstone Nexus\config\database.php
No syntax errors detected in F:\Capstone Nexus\coordinator\dashboard.php
No syntax errors detected in F:\Capstone Nexus\coordinator\guide_allocation.php
No syntax errors detected in F:\Capstone Nexus\coordinator\projects.php
No syntax errors detected in F:\Capstone Nexus\coordinator\proposals.php
No syntax errors detected in F:\Capstone Nexus\coordinator\reports.php
No syntax errors detected in F:\Capstone Nexus\coordinator\review_schedule.php
No syntax errors detected in F:\Capstone Nexus\evaluator\dashboard.php
No syntax errors detected in F:\Capstone Nexus\evaluator\evaluation.php
No syntax errors detected in F:\Capstone Nexus\evaluator\history.php
No syntax errors detected in F:\Capstone Nexus\evaluator\schedule.php
No syntax errors detected in F:\Capstone Nexus\faculty\dashboard.php
No syntax errors detected in F:\Capstone Nexus\faculty\documents.php
No syntax errors detected in F:\Capstone Nexus\faculty\feedback.php
No syntax errors detected in F:\Capstone Nexus\faculty\meetings.php
No syntax errors detected in F:\Capstone Nexus\faculty\milestones.php
No syntax errors detected in F:\Capstone Nexus\faculty\projects.php
No syntax errors detected in F:\Capstone Nexus\includes\auth.php
No syntax errors detected in F:\Capstone Nexus\includes\csrf.php
No syntax errors detected in F:\Capstone Nexus\includes\footer.php
No syntax errors detected in F:\Capstone Nexus\includes\functions.php
No syntax errors detected in F:\Capstone Nexus\includes\header.php
No syntax errors detected in F:\Capstone Nexus\includes\notifications.php
No syntax errors detected in F:\Capstone Nexus\includes\validation.php
No syntax errors detected in F:\Capstone Nexus\student\dashboard.php
No syntax errors detected in F:\Capstone Nexus\student\documents.php
No syntax errors detected in F:\Capstone Nexus\student\final_submission.php
No syntax errors detected in F:\Capstone Nexus\student\meetings.php
No syntax errors detected in F:\Capstone Nexus\student\milestones.php
No syntax errors detected in F:\Capstone Nexus\student\proposal.php
No syntax errors detected in F:\Capstone Nexus\student\team.php
No syntax errors detected in F:\Capstone Nexus\student\workspace.php
```
Result: **100% Syntax Clean (0 errors)**.
