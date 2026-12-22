# Capstone Nexus — Security Test Report

**Execution Date:** 2026-12-22  
**Test Runner:** `php tests/security_test.php`

| Test ID | Description | Status | Evidence |
|---|---|---|---|
| SEC-09 | Concurrent / single-use OTP consumption | **PASS** | First `UPDATE ... RETURNING id` succeeded; second returned `false` |
| SEC-11 | CSRF token validation | **PASS** | `Csrf::validate()` accepted valid token and rejected invalid token |
| SEC-12 | GET logout rejected | **PASS** | `logout.php` enforces `POST` + `Csrf::enforce()` |
| SEC-14 | Stored XSS payload escaped | **PASS** | `Validator::e('<script>alert(1)</script>')` returned escaped HTML |
| SEC-16 | Delete user preserves primary keys | **PASS** | `UPDATE users SET id = id - 1` removed from `admin/users.php` |
| SEC-17 | Audit log modification blocked | **PASS** | `clear_logs` handler removed from `admin/audit_logs.php` |
| SEC-21 | Rate-limit bypass with new session | **PASS** | `RateLimiter::check()` blocked after 2 hits in PostgreSQL `rate_limits` |
| SEC-23 | MFA encryption & recovery code reuse | **PASS** | AES-256-GCM decrypt matched; second recovery code use returned `false` |
| SEC-01..08, 10, 13, 15, 18..20, 22, 24, 25 | Remaining manual/DAST scenarios | **NOT RUN** | Requires full HTTP/OWASP ZAP & `fileinfo`/`zip` extension run |

