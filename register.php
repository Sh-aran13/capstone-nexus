<?php
/**
 * Capstone Nexus - Dynamic Multi-Role Registration Portal (register.php)
 * Featuring:
 *   - Pure light-mode university glassmorphism aesthetic
 *   - Luminous animated sky-blue & periwinkle ambient mesh backdrop
 *   - Crystalline frosted-glass card with specular highlights and soft multi-layer shadows
 *   - Clean, animated SVG password show/hide eye toggle buttons for both password fields
 *   - Modern typography pairing (Outfit + Inter)
 *   - Dedicated tabbed persona switcher (Student, Faculty Mentor, Coordinator, Evaluator)
 *   - Full CSRF enforcement, role-based database provisioning, and audit tracking
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/validation.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/config/database.php';

use CapstoneNexus\Auth\Auth;
use CapstoneNexus\Config\Database;
use CapstoneNexus\Security\Csrf;
use CapstoneNexus\Security\Validator;
use CapstoneNexus\Utils\Functions;

if (Auth::check()) {
    $role = Auth::role();
    header("Location: {$role}/dashboard.php");
    exit;
}

$baseUrl = Functions::baseUrl();
$error = null;
$success = false;
$departments = [];

// Determine requested role tab from GET parameter
$requestedRole = strtolower(trim((string)($_GET['role'] ?? 'student')));
$allowedRoles = ['student', 'faculty', 'coordinator', 'evaluator'];
if (!in_array($requestedRole, $allowedRoles, true)) {
    $requestedRole = 'student';
}

try {
    $pdo = Database::getConnection();
    $stmt = $pdo->query("SELECT id, code, name FROM departments ORDER BY name ASC");
    $departments = $stmt->fetchAll();
} catch (\Throwable $e) {
    // Graceful fallback
}

$formData = [
    'role'             => $requestedRole,
    'full_name'        => '',
    'email'            => '',
    'phone'            => '',
    // Student specific
    'roll_number'      => '',
    'batch_year'       => date('Y'),
    'cgpa'             => '',
    // Faculty / Coordinator / Evaluator specific
    'employee_id'      => '',
    'dept_id'          => '',
    'designation'      => '',
    'specialization'   => '',
    'max_capacity'     => '4',
    'affiliation'      => '',
    'domain_expertise' => ''
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::enforce();

    foreach ($formData as $k => $v) {
        if (isset($_POST[$k])) {
            $formData[$k] = trim((string)$_POST[$k]);
        }
    }
    $targetRole = strtolower(trim((string)($_POST['role'] ?? 'student')));
    if (!in_array($targetRole, $allowedRoles, true)) {
        $targetRole = 'student';
    }
    $formData['role'] = $targetRole;
    $requestedRole = $targetRole;

    $password = (string)($_POST['password'] ?? '');
    $passwordConfirm = (string)($_POST['password_confirm'] ?? '');

    $validator = new Validator(array_merge($formData, ['password' => $password]));
    $validator->required('full_name', 'Full Name')
              ->required('email', 'Email Address')->email('email')
              ->required('password', 'Password')->minLength('password', 8);

    // Role-specific required fields
    if ($targetRole === 'student') {
        $validator->required('roll_number', 'Roll Number')
                  ->required('dept_id', 'Department');
    } elseif ($targetRole === 'faculty') {
        $validator->required('employee_id', 'Employee ID')
                  ->required('dept_id', 'Department')
                  ->required('designation', 'Designation')
                  ->required('specialization', 'Specialization Area');
    } elseif ($targetRole === 'coordinator') {
        $validator->required('employee_id', 'Employee ID')
                  ->required('dept_id', 'Department')
                  ->required('designation', 'Designation');
    } elseif ($targetRole === 'evaluator') {
        $validator->required('employee_id', 'Evaluator / Faculty ID')
                  ->required('designation', 'Designation / Academic Title')
                  ->required('specialization', 'Core Domain Expertise');
    }

    if ($password !== $passwordConfirm) {
        $error = 'Password confirmation does not match.';
    } elseif (!$validator->isValid()) {
        $error = $validator->getFirstError();
    } else {
        try {
            $pdo = Database::getConnection();

            // Check if email already registered
            $stmt = $pdo->prepare("SELECT id FROM users WHERE LOWER(email) = LOWER(:email)");
            $stmt->execute([':email' => $formData['email']]);
            if ($stmt->fetch()) {
                $error = 'This institutional email address is already registered.';
            } else {
                $roleTableCheckPassed = true;

                // Check identifier uniqueness based on role
                if ($targetRole === 'student') {
                    $stmtId = $pdo->prepare("SELECT user_id FROM student_profiles WHERE LOWER(roll_number) = LOWER(:id)");
                    $stmtId->execute([':id' => $formData['roll_number']]);
                    if ($stmtId->fetch()) {
                        $error = "Student roll number '{$formData['roll_number']}' is already in use.";
                        $roleTableCheckPassed = false;
                    }
                } else {
                    $stmtId = $pdo->prepare("SELECT user_id FROM faculty_profiles WHERE LOWER(employee_id) = LOWER(:id)");
                    $stmtId->execute([':id' => $formData['employee_id']]);
                    if ($stmtId->fetch()) {
                        $error = "Employee/Evaluator ID '{$formData['employee_id']}' is already registered.";
                        $roleTableCheckPassed = false;
                    }
                }

                if ($roleTableCheckPassed) {
                    $pdo->beginTransaction();

                    // Query role ID from roles table
                    $stmtRole = $pdo->prepare("SELECT id FROM roles WHERE name = :name");
                    $stmtRole->execute([':name' => $targetRole]);
                    $roleId = (int)$stmtRole->fetchColumn();

                    $passwordHash = password_hash($password, PASSWORD_BCRYPT);

                    // Students are active immediately; staff roles (faculty, coordinator, evaluator) remain pending until admin approval
                    $initialStatus = ($targetRole === 'student') ? 'active' : 'pending';

                    // Insert into users
                    $stmtUser = $pdo->prepare("
                        INSERT INTO users (role_id, email, password_hash, full_name, phone, status)
                        VALUES (:role_id, :email, :hash, :name, :phone, :status)
                        RETURNING id
                    ");
                    $stmtUser->execute([
                        ':role_id' => $roleId,
                        ':email'   => $formData['email'],
                        ':hash'    => $passwordHash,
                        ':name'    => $formData['full_name'],
                        ':phone'   => $formData['phone'] ?: null,
                        ':status'  => $initialStatus,
                    ]);
                    $newUserId = (int)$stmtUser->fetchColumn();

                    // Insert corresponding profile
                    if ($targetRole === 'student') {
                        $stmtProf = $pdo->prepare("
                            INSERT INTO student_profiles (user_id, roll_number, department_id, batch_year, cgpa)
                            VALUES (:uid, :roll, :dept, :batch, :cgpa)
                        ");
                        $stmtProf->execute([
                            ':uid'   => $newUserId,
                            ':roll'  => strtoupper($formData['roll_number']),
                            ':dept'  => (int)$formData['dept_id'],
                            ':batch' => (int)($formData['batch_year'] ?: date('Y')),
                            ':cgpa'  => $formData['cgpa'] !== '' ? (float)$formData['cgpa'] : null,
                        ]);
                    } else {
                        // Faculty, Coordinator, or Evaluator into faculty_profiles
                        $deptId = !empty($formData['dept_id']) ? (int)$formData['dept_id'] : ($departments[0]['id'] ?? 1);
                        $capacity = (int)($formData['max_capacity'] ?? 4);
                        if ($targetRole === 'evaluator') {
                            $capacity = 6;
                        }

                        $stmtProf = $pdo->prepare("
                            INSERT INTO faculty_profiles (user_id, employee_id, department_id, designation, specialization, max_teams_capacity)
                            VALUES (:uid, :emp_id, :dept, :desig, :spec, :cap)
                        ");
                        $stmtProf->execute([
                            ':uid'    => $newUserId,
                            ':emp_id' => strtoupper($formData['employee_id']),
                            ':dept'   => $deptId,
                            ':desig'  => $formData['designation'],
                            ':spec'   => $formData['specialization'] ?: 'General Academic Project Evaluation',
                            ':cap'    => $capacity
                        ]);
                    }

                    // Audit Log
                    $stmtAudit = $pdo->prepare("
                        INSERT INTO audit_logs (user_id, ip_address, action, entity_type, entity_id, details)
                        VALUES (:uid, :ip, 'USER_REGISTERED', 'users', :uid, :details)
                    ");
                    $stmtAudit->execute([
                        ':uid'     => $newUserId,
                        ':ip'      => \CapstoneNexus\Utils\Functions::getClientIp(),
                        ':details' => json_encode(['email' => $formData['email'], 'role' => $targetRole])
                    ]);

                    $pdo->commit();
                    $success = true;
                }
            }
        } catch (\Throwable $e) {
            if ($pdo && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log("Registration error: " . $e->getMessage());
            $error = 'Failed to create account due to database constraints: ' . $e->getMessage();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Role Registration | Capstone Nexus</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Outfit:wght@500;600;700;800;900&display=swap" rel="stylesheet">
    
    <style>
        :root {
            /* Luminous University Light Palette */
            --bg-base: #f0f6ff;
            --surface-glass: rgba(255, 255, 255, 0.78);
            --surface-glass-hover: rgba(255, 255, 255, 0.95);
            --border-glass: rgba(255, 255, 255, 0.9);
            --border-subtle: rgba(186, 230, 253, 0.65);
            
            /* Typography Hierarchy */
            --text-heading: #0f172a;
            --text-body: #475569;
            --text-muted: #64748b;
            --text-sub: #334155;
            
            /* Light Accents */
            --primary: #0284c7;
            --primary-dark: #0369a1;
            --sky-accent: #38bdf8;
            --sky-glow: rgba(56, 189, 248, 0.28);
            --indigo-accent: #6366f1;
            --emerald-accent: #059669;
            --danger: #e11d48;
            --danger-bg: rgba(225, 29, 72, 0.08);
            --danger-border: rgba(225, 29, 72, 0.25);
            
            /* Layered Soft Shadows */
            --shadow-subtle: 0 4px 20px -2px rgba(14, 165, 233, 0.08), 0 2px 6px -1px rgba(0, 0, 0, 0.04);
            --shadow-hover: 0 18px 36px -8px rgba(2, 132, 199, 0.18), 0 6px 16px -4px rgba(0, 0, 0, 0.05);
            --shadow-card: 0 25px 60px -15px rgba(14, 165, 233, 0.22), 0 0 0 1px rgba(255, 255, 255, 0.95);
        }

        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }

        body {
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, sans-serif;
            background-color: var(--bg-base);
            color: var(--text-body);
            line-height: 1.6;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 40px 20px;
            position: relative;
            overflow-x: hidden;
        }

        /* Ambient Animated Light Mesh Backdrop */
        .bg-mesh {
            position: fixed;
            top: 0;
            left: 0;
            width: 100vw;
            height: 100vh;
            z-index: -1;
            pointer-events: none;
            overflow: hidden;
        }

        .aurora-blob {
            position: absolute;
            border-radius: 50%;
            filter: blur(100px);
            opacity: 0.65;
            animation: pulse-aurora 14s infinite alternate cubic-bezier(0.4, 0, 0.2, 1);
        }

        .blob-1 {
            top: -15%;
            left: 15%;
            width: 50vw;
            height: 50vw;
            background: radial-gradient(circle, rgba(56, 189, 248, 0.45) 0%, rgba(56, 189, 248, 0) 70%);
            animation-duration: 16s;
        }

        .blob-2 {
            top: 35%;
            right: -10%;
            width: 48vw;
            height: 48vw;
            background: radial-gradient(circle, rgba(99, 102, 241, 0.25) 0%, rgba(99, 102, 241, 0) 70%);
            animation-duration: 20s;
            animation-delay: -3s;
        }

        .blob-3 {
            bottom: -15%;
            left: 5%;
            width: 50vw;
            height: 50vw;
            background: radial-gradient(circle, rgba(14, 165, 233, 0.3) 0%, rgba(14, 165, 233, 0) 70%);
            animation-duration: 22s;
            animation-delay: -6s;
        }

        .bg-grid {
            position: absolute;
            inset: 0;
            background-image: 
                linear-gradient(rgba(2, 132, 199, 0.05) 1px, transparent 1px),
                linear-gradient(90deg, rgba(2, 132, 199, 0.05) 1px, transparent 1px);
            background-size: 48px 48px;
            mask-image: radial-gradient(ellipse at center, rgba(0, 0, 0, 1) 15%, rgba(0, 0, 0, 0) 80%);
            -webkit-mask-image: radial-gradient(ellipse at center, rgba(0, 0, 0, 1) 15%, rgba(0, 0, 0, 0) 80%);
        }

        @keyframes pulse-aurora {
            0% { transform: scale(1) translate(0, 0); }
            50% { transform: scale(1.12) translate(-25px, 30px); }
            100% { transform: scale(0.92) translate(30px, -20px); }
        }

        .reg-shell {
            width: 100%;
            max-width: 720px;
            background: var(--surface-glass);
            backdrop-filter: blur(28px);
            -webkit-backdrop-filter: blur(28px);
            border: 1px solid var(--border-glass);
            border-radius: 28px;
            padding: 44px 40px;
            box-shadow: var(--shadow-card);
            position: relative;
            overflow: hidden;
            z-index: 10;
        }

        .reg-shell::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            height: 3px;
            background: linear-gradient(90deg, #0284c7, #38bdf8, #6366f1);
        }

        .reg-header {
            text-align: center;
            margin-bottom: 30px;
        }

        .brand-pill {
            display: inline-flex;
            align-items: center;
            gap: 10px;
            background: rgba(255, 255, 255, 0.85);
            border: 1px solid var(--border-subtle);
            padding: 6px 16px;
            border-radius: 100px;
            margin-bottom: 16px;
            box-shadow: var(--shadow-subtle);
            text-decoration: none;
            transition: all 0.25s ease;
        }

        .brand-pill:hover {
            transform: translateY(-1px);
            border-color: var(--primary);
        }

        .brand-badge {
            width: 28px;
            height: 28px;
            border-radius: 8px;
            background: linear-gradient(135deg, #0284c7, #38bdf8);
            display: flex;
            align-items: center;
            justify-content: center;
            font-family: 'Outfit', sans-serif;
            font-weight: 800;
            font-size: 0.85rem;
            color: #ffffff;
            box-shadow: 0 4px 10px rgba(2, 132, 199, 0.3);
        }

        .brand-pill span {
            font-family: 'Outfit', sans-serif;
            font-size: 0.82rem;
            font-weight: 700;
            color: var(--text-sub);
            letter-spacing: 0.02em;
        }

        .reg-header h1 {
            font-family: 'Outfit', sans-serif;
            font-size: 1.95rem;
            font-weight: 800;
            color: var(--text-heading);
            letter-spacing: -0.03em;
            margin-bottom: 6px;
        }

        .reg-header p {
            font-size: 0.92rem;
            color: var(--text-muted);
        }

        /* Role Selection Tabs */
        .role-tabs {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 8px;
            background: rgba(255, 255, 255, 0.65);
            border: 1px solid var(--border-subtle);
            border-radius: 16px;
            padding: 6px;
            margin-bottom: 30px;
        }

        .role-tab-btn {
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            padding: 10px 8px;
            border-radius: 12px;
            color: var(--text-muted);
            font-family: 'Outfit', sans-serif;
            font-size: 0.8rem;
            font-weight: 700;
            text-decoration: none;
            transition: all 0.25s cubic-bezier(0.16, 1, 0.3, 1);
            text-align: center;
            cursor: pointer;
            border: 1px solid transparent;
        }

        .role-tab-btn:hover {
            color: var(--primary);
            background: rgba(255, 255, 255, 0.85);
        }

        .role-tab-btn.active {
            background: #ffffff;
            color: var(--primary-dark);
            border-color: rgba(2, 132, 199, 0.3);
            box-shadow: 0 4px 14px rgba(2, 132, 199, 0.14);
        }

        .role-tab-btn .tab-icon {
            font-size: 1.25rem;
            margin-bottom: 3px;
        }

        .form-row {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 18px;
        }

        .form-group {
            margin-bottom: 20px;
        }

        .form-group label {
            display: block;
            font-family: 'Outfit', sans-serif;
            font-size: 0.82rem;
            font-weight: 700;
            color: var(--text-sub);
            margin-bottom: 7px;
            letter-spacing: 0.01em;
        }

        .form-control {
            width: 100%;
            padding: 12px 15px;
            font-size: 0.92rem;
            font-family: 'Inter', sans-serif;
            background-color: rgba(255, 255, 255, 0.9);
            border: 1px solid var(--border-subtle);
            border-radius: 12px;
            color: var(--text-heading);
            transition: all 0.25s cubic-bezier(0.16, 1, 0.3, 1);
            box-shadow: inset 0 2px 4px rgba(0, 0, 0, 0.02);
        }

        .form-control:focus {
            outline: none;
            background-color: #ffffff;
            border-color: var(--primary);
            box-shadow: 0 0 0 4px var(--sky-glow), 0 4px 12px rgba(2, 132, 199, 0.1);
        }

        .form-control::placeholder {
            color: #94a3b8;
        }

        select.form-control {
            cursor: pointer;
            appearance: none;
            background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' fill='none' viewBox='0 0 24 24' stroke='%2364748b'%3E%3Cpath stroke-linecap='round' stroke-linejoin='round' stroke-width='2' d='M19 9l-7 7-7-7'%3E%3C/path%3E%3C/svg%3E");
            background-repeat: no-repeat;
            background-position: right 14px center;
            background-size: 16px;
            padding-right: 40px;
        }

        /* Password Input Wrapper & Eye Toggle Button */
        .password-input-wrapper {
            position: relative;
            display: flex;
            align-items: center;
        }

        .password-input-wrapper .form-control {
            padding-right: 48px;
        }

        .password-toggle-btn {
            position: absolute;
            right: 12px;
            top: 50%;
            transform: translateY(-50%);
            background: transparent;
            border: none;
            cursor: pointer;
            padding: 6px;
            border-radius: 8px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            color: var(--text-muted);
            transition: color 0.2s ease, background-color 0.2s ease, transform 0.15s ease;
        }

        .password-toggle-btn:hover {
            color: var(--primary);
            background-color: rgba(2, 132, 199, 0.08);
        }

        .password-toggle-btn:active {
            transform: translateY(-50%) scale(0.92);
        }

        .password-toggle-btn:focus-visible {
            outline: none;
            box-shadow: 0 0 0 2px var(--sky-accent);
        }

        .password-toggle-btn svg {
            width: 20px;
            height: 20px;
            transition: stroke-dashoffset 0.3s cubic-bezier(0.16, 1, 0.3, 1), opacity 0.2s ease;
        }

        .eye-slash-path {
            stroke-dasharray: 28;
            stroke-dashoffset: 28;
            transition: stroke-dashoffset 0.28s cubic-bezier(0.16, 1, 0.3, 1);
        }

        .password-toggle-btn.is-revealed .eye-slash-path {
            stroke-dashoffset: 0;
        }

        .password-toggle-btn.is-revealed {
            color: var(--primary);
        }

        .btn-submit {
            width: 100%;
            padding: 14px 22px;
            background: linear-gradient(135deg, #0284c7 0%, #0369a1 100%);
            border: none;
            border-radius: 14px;
            color: #ffffff;
            font-family: 'Outfit', sans-serif;
            font-size: 1rem;
            font-weight: 700;
            cursor: pointer;
            transition: all 0.28s cubic-bezier(0.16, 1, 0.3, 1);
            box-shadow: 0 6px 20px -2px rgba(2, 132, 199, 0.4);
            margin-top: 10px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            border: 1px solid rgba(255, 255, 255, 0.3);
        }

        .btn-submit:hover {
            box-shadow: 0 10px 28px -2px rgba(2, 132, 199, 0.55);
            transform: translateY(-2px);
            background: linear-gradient(135deg, #0369a1 0%, #075985 100%);
        }

        .alert-error {
            background-color: var(--danger-bg);
            border: 1px solid var(--danger-border);
            color: var(--danger);
            padding: 13px 18px;
            border-radius: 12px;
            font-size: 0.88rem;
            margin-bottom: 24px;
            display: flex;
            align-items: center;
            gap: 12px;
            box-shadow: 0 4px 12px rgba(225, 29, 72, 0.08);
        }

        .alert-success {
            background-color: rgba(5, 150, 105, 0.08);
            border: 1px solid rgba(5, 150, 105, 0.28);
            color: var(--emerald-accent);
            padding: 28px;
            border-radius: 18px;
            font-size: 0.95rem;
            margin-bottom: 24px;
            text-align: center;
            box-shadow: var(--shadow-subtle);
        }

        .alert-success h3 {
            font-family: 'Outfit', sans-serif;
            font-size: 1.35rem;
            font-weight: 800;
            color: var(--text-heading);
            margin-bottom: 6px;
        }

        .auth-footer {
            margin-top: 26px;
            text-align: center;
            font-size: 0.88rem;
            color: var(--text-muted);
        }

        .auth-footer a {
            color: var(--primary);
            font-weight: 700;
            text-decoration: none;
            transition: color 0.2s ease;
        }

        .auth-footer a:hover {
            color: var(--primary-dark);
            text-decoration: underline;
        }

        /* Toast Component Styling */
        #toastContainer {
            position: fixed;
            top: 24px;
            right: 24px;
            z-index: 9999;
            display: flex;
            flex-direction: column;
            gap: 12px;
            pointer-events: none;
        }

        .nexus-toast {
            pointer-events: auto;
            min-width: 320px;
            max-width: 420px;
            background: rgba(255, 255, 255, 0.96);
            backdrop-filter: blur(20px);
            -webkit-backdrop-filter: blur(20px);
            border-radius: 16px;
            padding: 16px 18px;
            box-shadow: 0 20px 40px -10px rgba(14, 165, 233, 0.25), 0 4px 12px rgba(0, 0, 0, 0.05);
            border: 1px solid var(--border-glass);
            display: flex;
            align-items: flex-start;
            gap: 14px;
            color: var(--text-heading);
            transform: translateX(110%);
            opacity: 0;
            transition: all 0.35s cubic-bezier(0.16, 1, 0.3, 1);
            position: relative;
            overflow: hidden;
        }

        .nexus-toast.show {
            transform: translateX(0);
            opacity: 1;
        }

        .nexus-toast.toast-success {
            border-left: 5px solid var(--emerald-accent);
        }

        .toast-icon {
            width: 34px;
            height: 34px;
            border-radius: 10px;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
            background: rgba(5, 150, 105, 0.12);
            color: var(--emerald-accent);
        }

        .toast-content {
            flex-grow: 1;
        }

        .toast-title {
            font-family: 'Outfit', sans-serif;
            font-size: 0.92rem;
            font-weight: 700;
            color: var(--text-heading);
            margin-bottom: 2px;
        }

        .toast-msg {
            font-size: 0.82rem;
            color: var(--text-body);
            line-height: 1.45;
        }

        .toast-progress {
            position: absolute;
            bottom: 0;
            left: 0;
            height: 3px;
            background: linear-gradient(90deg, var(--emerald-accent), var(--sky-accent));
            width: 100%;
            transform-origin: left;
            animation: toastProgress 3s linear forwards;
        }

        @keyframes toastProgress {
            from { transform: scaleX(1); }
            to { transform: scaleX(0); }
        }

        @media (max-width: 680px) {
            .role-tabs {
                grid-template-columns: repeat(2, 1fr);
            }
            .form-row {
                grid-template-columns: 1fr;
            }
            .reg-shell {
                padding: 34px 22px;
            }
            .reg-header h1 {
                font-size: 1.6rem;
            }
        }
    </style>
</head>
<body>

<!-- Ambient Animated Light Mesh Backdrop -->
<div class="bg-mesh">
    <div class="bg-grid"></div>
    <div class="aurora-blob blob-1"></div>
    <div class="aurora-blob blob-2"></div>
    <div class="aurora-blob blob-3"></div>
</div>

<div class="reg-shell">
    <div class="reg-header">
        <a href="index.php" class="brand-pill">
            <div class="brand-badge">CN</div>
            <span>Capstone Nexus &bull; Academic Portal</span>
        </a>
        <h1>Institutional Account Registration</h1>
        <p>Select your authorized university persona to provision your account</p>
    </div>

    <!-- Role Selection Tabs -->
    <div class="role-tabs">
        <a href="register.php?role=student" class="role-tab-btn <?= $requestedRole === 'student' ? 'active' : '' ?>">
            <span class="tab-icon">🎓</span>
            <span>Student</span>
        </a>
        <a href="register.php?role=faculty" class="role-tab-btn <?= $requestedRole === 'faculty' ? 'active' : '' ?>">
            <span class="tab-icon">👨‍🏫</span>
            <span>Faculty Guide</span>
        </a>
        <a href="register.php?role=coordinator" class="role-tab-btn <?= $requestedRole === 'coordinator' ? 'active' : '' ?>">
            <span class="tab-icon">🏛️</span>
            <span>Coordinator</span>
        </a>
        <a href="register.php?role=evaluator" class="role-tab-btn <?= $requestedRole === 'evaluator' ? 'active' : '' ?>">
            <span class="tab-icon">⚖️</span>
            <span>Evaluator</span>
        </a>
    </div>

    <?php if ($error): ?>
        <div class="alert-error">
            <svg width="20" height="20" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
            <span><?= htmlspecialchars($error) ?></span>
        </div>
    <?php endif; ?>

    <?php if ($success): ?>
        <div class="alert-success">
            <?php if ($requestedRole === 'student'): ?>
                <h3>Account Created Successfully!</h3>
                <p>Your Student account is now active. Redirecting to the portal sign-in...</p>
            <?php else: ?>
                <h3>Registration Request Submitted!</h3>
                <p>Your <?= htmlspecialchars(ucfirst($requestedRole)) ?> account is pending administrator approval. You will be able to sign in once approved.</p>
            <?php endif; ?>
        </div>
        <script>
            document.addEventListener('DOMContentLoaded', () => {
                <?php if ($requestedRole === 'student'): ?>
                    showSuccessToast('Registration complete. Redirecting to login...', 'Account Activated');
                    setTimeout(() => {
                        window.location.href = 'login.php?registered=1';
                    }, 3000);
                <?php else: ?>
                    showSuccessToast('Your staff account request is pending administrator approval.', 'Pending Approval');
                <?php endif; ?>
            });
        </script>
    <?php else: ?>

    <form method="POST" action="register.php">
        <?= Csrf::input() ?>
        <input type="hidden" name="role" value="<?= htmlspecialchars($requestedRole) ?>">

        <div class="form-group">
            <label for="full_name">Full Legal Name *</label>
            <input type="text" id="full_name" name="full_name" class="form-control" placeholder="<?= $requestedRole === 'student' ? 'e.g. Devon Patel' : ($requestedRole === 'faculty' ? 'e.g. Dr. Alistair Finch' : 'e.g. Dr. Marcus Vance') ?>" required value="<?= htmlspecialchars($formData['full_name']) ?>">
        </div>

        <div class="form-row">
            <div class="form-group">
                <label for="email">Institutional Email Address *</label>
                <input type="email" id="email" name="email" class="form-control" placeholder="name@university.edu" required value="<?= htmlspecialchars($formData['email']) ?>" autocomplete="username">
            </div>
            <div class="form-group">
                <label for="phone">Phone Number</label>
                <input type="text" id="phone" name="phone" class="form-control" placeholder="+1 555-0100" value="<?= htmlspecialchars($formData['phone']) ?>" autocomplete="tel">
            </div>
        </div>

        <?php if ($requestedRole === 'student'): ?>
            <!-- Student Specific Fields -->
            <div class="form-row">
                <div class="form-group">
                    <label for="roll_number">University Roll Number *</label>
                    <input type="text" id="roll_number" name="roll_number" class="form-control" placeholder="e.g. 2022-CSE-099" required value="<?= htmlspecialchars($formData['roll_number']) ?>">
                </div>
                <div class="form-group">
                    <label for="dept_id">Academic Department *</label>
                    <select id="dept_id" name="dept_id" class="form-control" required>
                        <option value="">Select Department...</option>
                        <?php foreach ($departments as $d): ?>
                            <option value="<?= $d['id'] ?>" <?= $formData['dept_id'] == $d['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($d['name']) ?> (<?= htmlspecialchars($d['code']) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="form-row">
                <div class="form-group">
                    <label for="batch_year">Graduating Batch Year *</label>
                    <input type="number" id="batch_year" name="batch_year" class="form-control" value="<?= htmlspecialchars((string)$formData['batch_year']) ?>" required>
                </div>
                <div class="form-group">
                    <label for="cgpa">Current Cumulative CGPA</label>
                    <input type="number" step="0.01" min="0" max="10" id="cgpa" name="cgpa" class="form-control" placeholder="8.50" value="<?= htmlspecialchars($formData['cgpa']) ?>">
                </div>
            </div>

        <?php elseif ($requestedRole === 'faculty'): ?>
            <!-- Faculty Guide Specific Fields -->
            <div class="form-row">
                <div class="form-group">
                    <label for="employee_id">Faculty Employee ID *</label>
                    <input type="text" id="employee_id" name="employee_id" class="form-control" placeholder="e.g. FAC-CSE-012" required value="<?= htmlspecialchars($formData['employee_id']) ?>">
                </div>
                <div class="form-group">
                    <label for="dept_id">Department *</label>
                    <select id="dept_id" name="dept_id" class="form-control" required>
                        <option value="">Select Department...</option>
                        <?php foreach ($departments as $d): ?>
                            <option value="<?= $d['id'] ?>" <?= $formData['dept_id'] == $d['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($d['name']) ?> (<?= htmlspecialchars($d['code']) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="form-row">
                <div class="form-group">
                    <label for="designation">Academic Designation *</label>
                    <input type="text" id="designation" name="designation" class="form-control" placeholder="e.g. Associate Professor" required value="<?= htmlspecialchars($formData['designation']) ?>">
                </div>
                <div class="form-group">
                    <label for="max_capacity">Max Mentoring Teams Capacity</label>
                    <input type="number" id="max_capacity" name="max_capacity" class="form-control" value="<?= htmlspecialchars((string)$formData['max_capacity']) ?>" min="1" max="10">
                </div>
            </div>

            <div class="form-group">
                <label for="specialization">Research & Domain Specialization *</label>
                <input type="text" id="specialization" name="specialization" class="form-control" placeholder="e.g. Machine Learning, Cloud Systems, Cryptography" required value="<?= htmlspecialchars($formData['specialization']) ?>">
            </div>

        <?php elseif ($requestedRole === 'coordinator'): ?>
            <!-- Project Coordinator Specific Fields -->
            <div class="form-row">
                <div class="form-group">
                    <label for="employee_id">Coordinator Employee ID *</label>
                    <input type="text" id="employee_id" name="employee_id" class="form-control" placeholder="e.g. COORD-CSE-01" required value="<?= htmlspecialchars($formData['employee_id']) ?>">
                </div>
                <div class="form-group">
                    <label for="dept_id">Managed Department *</label>
                    <select id="dept_id" name="dept_id" class="form-control" required>
                        <option value="">Select Department...</option>
                        <?php foreach ($departments as $d): ?>
                            <option value="<?= $d['id'] ?>" <?= $formData['dept_id'] == $d['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($d['name']) ?> (<?= htmlspecialchars($d['code']) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="form-group">
                <label for="designation">Designation & Committee Role *</label>
                <input type="text" id="designation" name="designation" class="form-control" placeholder="e.g. Professor & Capstone Committee Head" required value="<?= htmlspecialchars($formData['designation']) ?>">
            </div>

            <div class="form-group">
                <label for="specialization">Research Domain</label>
                <input type="text" id="specialization" name="specialization" class="form-control" placeholder="e.g. Distributed Computing & Software Governance" value="<?= htmlspecialchars($formData['specialization']) ?>">
            </div>

        <?php elseif ($requestedRole === 'evaluator'): ?>
            <!-- Project Evaluator Specific Fields -->
            <div class="form-row">
                <div class="form-group">
                    <label for="employee_id">Evaluator / Jury ID *</label>
                    <input type="text" id="employee_id" name="employee_id" class="form-control" placeholder="e.g. EVAL-JURY-2026" required value="<?= htmlspecialchars($formData['employee_id']) ?>">
                </div>
                <div class="form-group">
                    <label for="designation">Academic Title / Affiliation *</label>
                    <input type="text" id="designation" name="designation" class="form-control" placeholder="e.g. Senior Evaluator / Industry Expert" required value="<?= htmlspecialchars($formData['designation']) ?>">
                </div>
            </div>

            <div class="form-group">
                <label for="specialization">Evaluation Domain Expertise *</label>
                <input type="text" id="specialization" name="specialization" class="form-control" placeholder="e.g. Deep Learning, Embedded Systems, Cyber-Physical Security" required value="<?= htmlspecialchars($formData['specialization']) ?>">
            </div>
        <?php endif; ?>

        <!-- Passwords with Toggle Buttons -->
        <div class="form-row">
            <div class="form-group">
                <label for="password">Password (Min. 8 chars) *</label>
                <div class="password-input-wrapper">
                    <input type="password" id="password" name="password" class="form-control" placeholder="••••••••••••" required autocomplete="new-password">
                    <button type="button" class="password-toggle-btn" data-target="password" aria-label="Toggle password visibility" aria-pressed="false">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M2 12s3-7 10-7 10 7 10 7-3 7-10 7-10-7-10-7Z"></path>
                            <circle cx="12" cy="12" r="3"></circle>
                            <line class="eye-slash-path" x1="3" y1="3" x2="21" y2="21"></line>
                        </svg>
                    </button>
                </div>
            </div>
            <div class="form-group">
                <label for="password_confirm">Confirm Password *</label>
                <div class="password-input-wrapper">
                    <input type="password" id="password_confirm" name="password_confirm" class="form-control" placeholder="••••••••••••" required autocomplete="new-password">
                    <button type="button" class="password-toggle-btn" data-target="password_confirm" aria-label="Toggle password confirmation visibility" aria-pressed="false">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M2 12s3-7 10-7 10 7 10 7-3 7-10 7-10-7-10-7Z"></path>
                            <circle cx="12" cy="12" r="3"></circle>
                            <line class="eye-slash-path" x1="3" y1="3" x2="21" y2="21"></line>
                        </svg>
                    </button>
                </div>
            </div>
        </div>

        <button type="submit" class="btn-submit">
            <span>Complete <?= ucfirst($requestedRole) ?> Registration</span>
            <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M14 5l7 7m0 0l-7 7m7-7H3"/></svg>
        </button>
    </form>
    <?php endif; ?>

    <div class="auth-footer">
        Already have an active account? <a href="login.php">Sign in directly &rarr;</a>
    </div>
</div>

<!-- Toast Container -->
<div id="toastContainer"></div>

<script>
// Reusable password visibility toggles
document.querySelectorAll('.password-toggle-btn').forEach(btn => {
    btn.addEventListener('click', () => {
        const targetId = btn.getAttribute('data-target');
        const input = document.getElementById(targetId);
        if (!input) return;

        const isPassword = input.getAttribute('type') === 'password';
        input.setAttribute('type', isPassword ? 'text' : 'password');
        btn.classList.toggle('is-revealed', isPassword);
        btn.setAttribute('aria-pressed', isPassword ? 'true' : 'false');
        btn.setAttribute('aria-label', isPassword ? 'Hide password' : 'Show password');
        input.focus();
    });
});

function showSuccessToast(message, title = 'Notice') {
    const container = document.getElementById('toastContainer');
    if (!container) return;

    const toast = document.createElement('div');
    toast.className = 'nexus-toast toast-success';
    toast.innerHTML = `
        <div class="toast-icon">
            <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/></svg>
        </div>
        <div class="toast-content">
            <div class="toast-title">${title}</div>
            <div class="toast-msg">${message}</div>
        </div>
        <div class="toast-progress"></div>
    `;
    container.appendChild(toast);
    requestAnimationFrame(() => toast.classList.add('show'));
    setTimeout(() => {
        toast.classList.remove('show');
        setTimeout(() => toast.remove(), 350);
    }, 3000);
}
</script>
</body>
</html>