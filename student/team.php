<?php
/**
 * Capstone Nexus - Student Team Formation (student/team.php)
 * Module 3: Multidisciplinary team management, peer roll number enrollment,
 * team capacity boundary governance, and duplicate registration protection.
 *
 * Mobile-first responsive build (Android Chrome tuned):
 * - Fluid type, 16px form controls (no zoom-on-focus), 44-48px touch targets
 * - Squad roster collapses into clear member cards on phones (avatar, role,
 *   tap-to-mail / tap-to-call, labelled details) and stays a table on tablet/desktop
 * - Capacity meter, safe-area aware, reduced-motion aware
 */

declare(strict_types=1);

$pageTitle = 'Capstone Team Workspace';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/validation.php';
require_once __DIR__ . '/../includes/notifications.php';
require_once __DIR__ . '/../config/database.php';

use CapstoneNexus\Auth\Auth;
use CapstoneNexus\Config\Database;
use CapstoneNexus\Security\Csrf;
use CapstoneNexus\Security\Validator;
use CapstoneNexus\Notifications\NotificationManager;

Auth::requireRole('student');
require_once __DIR__ . '/../includes/header.php';

$studentId = Auth::id();
$error = null;
$success = null;
$team = null;
$members = [];
$activeCycle = null;

try {
    $pdo = Database::getConnection();

    // Active academic cycle
    $activeCycle = $pdo->query("SELECT * FROM academic_cycles WHERE is_active = TRUE LIMIT 1")->fetch();

    // Current student profile
    $stmtProfile = $pdo->prepare("SELECT * FROM student_profiles WHERE user_id = :uid");
    $stmtProfile->execute([':uid' => $studentId]);
    $myProfile = $stmtProfile->fetch();

    // Check existing active (non-completed) team membership
    $stmtMem = $pdo->prepare("
        SELECT tm.team_id, tm.role_in_team, t.team_code, t.team_name, t.status, t.academic_cycle_id, t.created_by_student_id
        FROM team_members tm
        JOIN teams t ON tm.team_id = t.id
        LEFT JOIN projects p ON p.team_id = t.id
        WHERE tm.student_id = :sid
          AND (p.id IS NULL OR (p.status != 'completed' AND COALESCE(p.final_submission_status, '') != 'accepted'))
        ORDER BY tm.id DESC
        LIMIT 1
    ");
    $stmtMem->execute([':sid' => $studentId]);
    $team = $stmtMem->fetch();

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        Csrf::enforce();
        $action = $_POST['action'] ?? '';

        if ($action === 'create_team') {
            if ($team) {
                $error = 'You are already an active member of a registered Capstone squad.';
            } elseif (!$activeCycle) {
                $error = 'No active academic cycle is currently open for project team provisioning.';
            } else {
                $teamName = trim((string)($_POST['team_name'] ?? ''));
                $validator = new Validator($_POST);
                $validator->required('team_name')->minLength('team_name', 3)->maxLength('team_name', 150);

                if (!$validator->isValid()) {
                    $error = $validator->getFirstError();
                } else {
                    $pdo->beginTransaction();

                    $teamCode = 'TM-' . date('Y') . '-' . strtoupper(bin2hex(random_bytes(3)));
                    $deptId = $myProfile ? (int)$myProfile['department_id'] : 1;

                    // Insert team
                    $stmtInsT = $pdo->prepare("
                        INSERT INTO teams (team_code, team_name, academic_cycle_id, department_id, created_by_student_id, status)
                        VALUES (:code, :name, :cycle_id, :dept_id, :sid, 'forming')
                        RETURNING id
                    ");
                    $stmtInsT->execute([
                        ':code'     => $teamCode,
                        ':name'     => $teamName,
                        ':cycle_id' => $activeCycle['id'],
                        ':dept_id'  => $deptId,
                        ':sid'      => $studentId
                    ]);
                    $newTeamId = (int)$stmtInsT->fetchColumn();

                    // Creator as leader
                    $stmtInsM = $pdo->prepare("
                        INSERT INTO team_members (team_id, student_id, role_in_team)
                        VALUES (:tid, :sid, 'leader')
                    ");
                    $stmtInsM->execute([':tid' => $newTeamId, ':sid' => $studentId]);

                    Auth::logAudit('TEAM_CREATED', 'teams', $newTeamId, ['team_name' => $teamName, 'code' => $teamCode]);
                    $pdo->commit();

                    header("Location: team.php?msg=created");
                    exit;
                }
            }
        } elseif ($action === 'add_member') {
            if (!$team || $team['role_in_team'] !== 'leader') {
                $error = 'Authorization denied: Only the designated squad leader can enroll peers.';
            } else {
                $identifier = trim((string)($_POST['student_identifier'] ?? $_POST['roll_number'] ?? ''));

                $stmtCount = $pdo->prepare("SELECT COUNT(*) FROM team_members WHERE team_id = :tid");
                $stmtCount->execute([':tid' => $team['team_id']]);
                $currentCount = (int)$stmtCount->fetchColumn();

                $maxSize = $activeCycle ? (int)$activeCycle['max_team_size'] : 4;

                if ($currentCount >= $maxSize) {
                    $error = "Squad capacity exceeded. Maximum permitted limit is {$maxSize} members.";
                } elseif ($identifier === '') {
                    $error = 'Please enter a valid university roll number or student institutional email.';
                } else {
                    // Match either by uppercase Roll Number OR case-insensitive institutional email
                    $stmtFind = $pdo->prepare("
                        SELECT u.id AS user_id, sp.roll_number, u.full_name, u.email 
                        FROM users u
                        JOIN roles r ON u.role_id = r.id
                        LEFT JOIN student_profiles sp ON u.id = sp.user_id
                        WHERE r.name = 'student'
                          AND (
                              (sp.roll_number IS NOT NULL AND UPPER(sp.roll_number) = UPPER(:id_roll))
                              OR LOWER(u.email) = LOWER(:id_email)
                          )
                        LIMIT 1
                    ");
                    $stmtFind->execute([
                        ':id_roll' => $identifier,
                        ':id_email' => $identifier
                    ]);
                    $targetStudent = $stmtFind->fetch();

                    if (!$targetStudent) {
                        $error = "Student verification failed: No registered student found matching '{$identifier}'.";
                    } else {
                        $targetUserId = (int)$targetStudent['user_id'];

                        $stmtCheckAny = $pdo->prepare("
                            SELECT tm.team_id
                            FROM team_members tm
                            LEFT JOIN projects p ON p.team_id = tm.team_id
                            WHERE tm.student_id = :sid
                              AND (p.id IS NULL OR (p.status != 'completed' AND COALESCE(p.final_submission_status, '') != 'accepted'))
                            LIMIT 1
                        ");
                        $stmtCheckAny->execute([':sid' => $targetUserId]);
                        if ($stmtCheckAny->fetch()) {
                            $error = "Student {$targetStudent['full_name']} is already enrolled in an active project squad.";
                        } else {
                            $stmtAdd = $pdo->prepare("
                                INSERT INTO team_members (team_id, student_id, role_in_team)
                                VALUES (:tid, :sid, 'member')
                            ");
                            $stmtAdd->execute([':tid' => $team['team_id'], ':sid' => $targetUserId]);

                            $rollDisplay = $targetStudent['roll_number'] ? " ({$targetStudent['roll_number']})" : " ({$targetStudent['email']})";
                            $success = "Colleague {$targetStudent['full_name']}{$rollDisplay} inducted into squad successfully.";
                        }
                    }
                }
            }
        } elseif ($action === 'remove_member') {
            if (!$team || $team['role_in_team'] !== 'leader') {
                $error = 'Authorization denied: Only the squad leader can remove team members.';
            } else {
                $targetStudentId = (int)($_POST['target_student_id'] ?? 0);
                if ($targetStudentId <= 0 || $targetStudentId === (int)$studentId) {
                    $error = 'Invalid teammate selected for removal.';
                } else {
                    try {
                        $pdo->beginTransaction();

                        // Reset affected milestones to pending so student & faculty views reflect incomplete work
                        $stmtResetMs = $pdo->prepare("
                            UPDATE milestones
                            SET status = 'pending'
                            WHERE id IN (
                                SELECT DISTINCT milestone_id
                                FROM tasks
                                WHERE assigned_to_user_id = :uid
                            )
                              AND project_id IN (SELECT id FROM projects WHERE team_id = :tid)
                              AND status != 'approved'
                        ");
                        $stmtResetMs->execute([
                            ':uid' => $targetStudentId,
                            ':tid' => $team['team_id']
                        ]);

                        // Unassign all tasks for this student on the team's project(s) and reset to To-Do
                        $stmtUnassign = $pdo->prepare("
                            UPDATE tasks
                            SET assigned_to_user_id = NULL, status = 'todo'
                            WHERE assigned_to_user_id = :uid
                              AND milestone_id IN (
                                  SELECT m.id
                                  FROM milestones m
                                  JOIN projects p ON m.project_id = p.id
                                  WHERE p.team_id = :tid
                              )
                        ");
                        $stmtUnassign->execute([
                            ':uid' => $targetStudentId,
                            ':tid' => $team['team_id']
                        ]);

                        // Remove from team_members so they are free to join or create another team
                        $stmtRemove = $pdo->prepare("
                            DELETE FROM team_members
                            WHERE team_id = :tid AND student_id = :uid AND role_in_team != 'leader'
                        ");
                        $stmtRemove->execute([
                            ':tid' => $team['team_id'],
                            ':uid' => $targetStudentId
                        ]);

                        if ($stmtRemove->rowCount() > 0) {
                            $pdo->commit();
                            Auth::logAudit('TEAM_MEMBER_REMOVED', 'teams', (int)$team['team_id'], [
                                'removed_student_id' => $targetStudentId
                            ]);
                            $success = 'Teammate removed and all their project tasks have been unassigned.';
                        } else {
                            $pdo->rollBack();
                            $error = 'Teammate not found or cannot be removed.';
                        }
                    } catch (\Throwable $e) {
                        if ($pdo->inTransaction()) {
                            $pdo->rollBack();
                        }
                        error_log("Remove member error: " . $e->getMessage());
                        $error = 'Unable to remove teammate right now.';
                    }
                }
            }
        } elseif ($action === 'update_team_name') {
            if (!$team || $team['role_in_team'] !== 'leader') {
                $error = 'Authorization denied: Only the designated squad leader can modify the team name.';
            } else {
                $newTeamName = trim((string)($_POST['team_name'] ?? ''));
                $validator = new Validator($_POST);
                $validator->required('team_name')->minLength('team_name', 3)->maxLength('team_name', 150);

                if ($validator->isValid()) {
                    $stmtUpd = $pdo->prepare("UPDATE teams SET team_name = :name WHERE id = :tid");
                    $stmtUpd->execute([
                        ':name' => $newTeamName,
                        ':tid'  => $team['team_id']
                    ]);

                    Auth::logAudit('TEAM_UPDATED', 'teams', (int)$team['team_id'], [
                        'old_team_name' => $team['team_name'],
                        'new_team_name' => $newTeamName
                    ]);

                    $team['team_name'] = $newTeamName;
                    $success = "Squad designation updated successfully to '{$newTeamName}'.";
                } else {
                    $error = $validator->getFirstError();
                }
            }
        }
    }

    // Load active roster
    if ($team) {
        $stmtMems = $pdo->prepare("
            SELECT tm.role_in_team, tm.joined_at, u.id as user_id, u.full_name, u.email, u.phone, sp.roll_number, sp.batch_year, sp.cgpa
            FROM team_members tm
            JOIN users u ON tm.student_id = u.id
            LEFT JOIN student_profiles sp ON u.id = sp.user_id
            WHERE tm.team_id = :tid
            ORDER BY 
                CASE WHEN tm.role_in_team = 'leader' THEN 0 ELSE 1 END ASC,
                u.full_name ASC
        ");
        $stmtMems->execute([':tid' => $team['team_id']]);
        $members = $stmtMems->fetchAll();
    }

} catch (\Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log("Team management error: " . $e->getMessage());
    // Do not leak internal exception details to the browser
    $error = 'Service interruption: Unable to complete the team operation. Please try again.';
}

// Derived display values
$maxTeamSize = (int)($activeCycle['max_team_size'] ?? 4);
$minTeamSize = (int)($activeCycle['min_team_size'] ?? 2);
$memberCount = count($members);
$capacityPct = $maxTeamSize > 0 ? min(100, (int)round(($memberCount / $maxTeamSize) * 100)) : 0;
?>
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#f0f9ff">

<style>
    /* Team Workspace: Light Glass, Mobile-first */
    .team-workspace-wrap,
    .team-workspace-wrap *,
    .team-workspace-wrap *::before,
    .team-workspace-wrap *::after {
        box-sizing: border-box;
    }

    .team-workspace-wrap {
        max-width: 1240px;
        width: 100%;
        margin: 0 auto;
        position: relative;
        padding-bottom: calc(2.5rem + env(safe-area-inset-bottom, 0px));
        overflow-wrap: anywhere;
        -webkit-text-size-adjust: 100%;
        text-size-adjust: 100%;
        -webkit-tap-highlight-color: transparent;
    }

    .team-workspace-wrap button,
    .team-workspace-wrap a,
    .team-workspace-wrap input {
        touch-action: manipulation;
    }

    /* Alerts */
    .tw-alert {
        display: flex;
        align-items: flex-start;
        gap: 12px;
        margin-bottom: 20px;
        padding: 14px 18px;
        border-radius: 16px;
        background: var(--surface-glass, rgba(255,255,255,0.82));
        border: 1px solid var(--border-glass, rgba(255,255,255,0.9));
        box-shadow: var(--shadow-subtle, 0 4px 16px -2px rgba(14,165,233,0.08));
        font-size: 0.92rem;
        line-height: 1.45;
    }
    .tw-alert svg { flex-shrink: 0; margin-top: 1px; }
    .tw-alert-error { border-left: 5px solid var(--danger, #e11d48); color: var(--danger, #e11d48); font-weight: 500; }
    .tw-alert-success { border-left: 5px solid var(--success, #059669); color: var(--success, #059669); font-weight: 600; }

    /* Hero */
    .team-hero-card {
        background: var(--surface-glass);
        backdrop-filter: blur(28px);
        -webkit-backdrop-filter: blur(28px);
        border: 1px solid var(--border-glass);
        border-radius: var(--radius-lg);
        padding: 32px 36px;
        box-shadow: var(--shadow-card);
        margin-bottom: 28px;
        position: relative;
        overflow: hidden;
    }

    .team-hero-card::before,
    .team-create-shell::before {
        content: '';
        position: absolute;
        top: 0; left: 0; right: 0;
        height: 3px;
        background: linear-gradient(90deg, #EA580C, #38bdf8, #6366f1);
    }

    .team-hero-header {
        display: flex;
        justify-content: space-between;
        align-items: center;
        flex-wrap: wrap;
        gap: 20px;
    }

    .team-title-group { flex: 1 1 320px; min-width: 0; }

    .team-badges-flex {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 8px;
        margin-bottom: 10px;
    }

    .team-name-row {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 10px 12px;
        margin-bottom: 6px;
    }

    .team-title-group h1 {
        font-family: var(--font-app);
        font-size: clamp(1.45rem, 6vw, 2rem);
        font-weight: 800;
        color: var(--text-heading);
        letter-spacing: -0.03em;
        line-height: 1.2;
        margin: 0;
        min-width: 0;
    }

    .team-title-group p {
        font-size: 0.94rem;
        color: var(--text-muted);
        margin: 0;
    }

    .btn-edit-title {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 6px;
        min-height: 38px;
        padding: 6px 14px;
        background: rgba(234, 88, 12, 0.08);
        border: 1px solid rgba(234, 88, 12, 0.25);
        border-radius: 10px;
        color: var(--primary);
        font-family: var(--font-app);
        font-size: 0.82rem;
        font-weight: 700;
        cursor: pointer;
        transition: all 0.2s ease;
    }
    .btn-edit-title:active { transform: scale(0.97); }
    @media (hover: hover) {
        .btn-edit-title:hover {
            background: var(--primary);
            color: #ffffff;
            border-color: var(--primary);
            transform: translateY(-1px);
        }
    }
    .btn-edit-title:focus-visible,
    .team-workspace-wrap .btn:focus-visible {
        outline: 3px solid rgba(56, 189, 248, 0.6);
        outline-offset: 2px;
    }

    /* Capacity */
    .capacity-counter-pill {
        background: rgba(255, 255, 255, 0.85);
        border: 1px solid var(--border-subtle);
        padding: 14px 20px;
        border-radius: var(--radius-md);
        box-shadow: var(--shadow-subtle);
        text-align: right;
        min-width: 190px;
    }
    .capacity-counter-pill .label {
        font-family: var(--font-app);
        font-size: 0.72rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.08em;
        color: var(--text-muted);
    }
    .capacity-counter-pill .value {
        font-family: var(--font-app);
        font-size: 1.45rem;
        font-weight: 800;
        color: var(--primary-dark);
        line-height: 1.2;
    }
    .capacity-counter-pill .value small {
        font-size: 1rem;
        color: var(--text-muted);
        font-weight: 500;
    }
    .capacity-track {
        height: 7px;
        border-radius: 100px;
        background: rgba(186, 230, 253, 0.5);
        overflow: hidden;
        margin-top: 8px;
    }
    .capacity-fill {
        height: 100%;
        border-radius: 100px;
        background: linear-gradient(90deg, #EA580C, #38bdf8);
        transition: width 0.6s cubic-bezier(0.16, 1, 0.3, 1);
    }
    .capacity-fill.full { background: linear-gradient(90deg, #059669, #34d399); }

    /* Add peer */
    .add-peer-panel {
        background: rgba(255, 255, 255, 0.7);
        border: 1px solid var(--border-subtle);
        border-radius: var(--radius-md);
        padding: 22px 24px;
        margin-bottom: 28px;
        box-shadow: var(--shadow-subtle);
        display: flex;
        gap: 16px;
        align-items: flex-end;
        flex-wrap: wrap;
        transition: var(--transition);
    }
    .add-peer-panel:focus-within {
        background: #ffffff;
        border-color: rgba(234, 88, 12, 0.35);
        box-shadow: var(--shadow-hover);
    }
    .add-peer-panel .form-group { margin: 0; flex: 1 1 280px; min-width: 0; }
    .add-peer-panel .btn { min-height: 46px; padding: 0 24px; }

    .team-workspace-wrap .form-control {
        font-size: 16px; /* prevents Android zoom on focus */
        min-height: 46px;
        width: 100%;
    }

    /* Create team */
    .team-create-shell {
        max-width: 620px;
        margin: 40px auto;
        background: var(--surface-glass);
        backdrop-filter: blur(28px);
        -webkit-backdrop-filter: blur(28px);
        border: 1px solid var(--border-glass);
        border-radius: var(--radius-xl);
        padding: 44px 38px;
        box-shadow: var(--shadow-card);
        text-align: center;
        position: relative;
        overflow: hidden;
    }
    .create-icon-badge {
        width: 60px; height: 60px;
        border-radius: 18px;
        background: rgba(234, 88, 12, 0.08);
        border: 1px solid rgba(234, 88, 12, 0.2);
        display: flex; align-items: center; justify-content: center;
        font-size: 1.8rem;
        margin: 0 auto 20px;
        box-shadow: 0 8px 20px rgba(234, 88, 12, 0.15);
    }
    .team-create-shell h2 {
        font-family: var(--font-app);
        font-size: clamp(1.35rem, 5.6vw, 1.8rem);
        font-weight: 800;
        color: var(--text-heading);
        letter-spacing: -0.02em;
        line-height: 1.25;
        margin: 0 0 8px;
    }
    .team-create-shell p {
        font-size: 0.92rem;
        color: var(--text-body);
        line-height: 1.55;
        margin: 0 0 28px;
    }
    .create-form { text-align: left; }
    .cycle-bounds {
        background: rgba(234, 88, 12, 0.06);
        border: 1px solid var(--border-subtle);
        padding: 14px 18px;
        border-radius: var(--radius-sm);
        margin-bottom: 24px;
        font-size: 0.84rem;
        line-height: 1.5;
        color: var(--text-body);
    }
    .cycle-bounds strong { color: var(--primary); font-weight: 600; }
    .create-submit {
        width: 100%;
        min-height: 50px;
        padding: 14px;
        font-size: 1rem;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 10px;
    }

    /* Roster card */
    .roster-card {
        background: var(--surface-glass);
        backdrop-filter: blur(24px);
        -webkit-backdrop-filter: blur(24px);
        border: 1px solid var(--border-glass);
        border-radius: var(--radius-lg);
        padding: 30px;
        box-shadow: var(--shadow-card);
    }
    .roster-header {
        display: flex;
        justify-content: space-between;
        align-items: center;
        flex-wrap: wrap;
        gap: 8px 16px;
        margin-bottom: 22px;
        padding-bottom: 14px;
        border-bottom: 1px solid var(--border-subtle);
    }
    .roster-header h3 {
        font-family: var(--font-app);
        font-size: clamp(1.05rem, 4.4vw, 1.25rem);
        font-weight: 800;
        color: var(--text-heading);
        margin: 0;
    }
    .roster-count {
        font-family: var(--font-app);
        font-size: 0.84rem;
        font-weight: 700;
        color: var(--text-muted);
    }

    .roster-table-wrapper {
        width: 100%;
        overflow-x: auto;
        -webkit-overflow-scrolling: touch;
    }
    .roster-table {
        width: 100%;
        border-collapse: collapse;
        text-align: left;
    }
    .roster-table th {
        font-family: var(--font-app);
        font-size: 0.74rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.06em;
        color: var(--text-muted);
        padding: 12px 14px;
        border-bottom: 1px solid var(--border-subtle);
        white-space: nowrap;
    }
    .roster-table td {
        padding: 14px;
        border-bottom: 1px solid var(--border-subtle);
        vertical-align: middle;
        color: var(--text-body);
    }
    .roster-table tbody tr:last-child td { border-bottom: none; }
    @media (hover: hover) {
        .roster-table tbody tr:hover td { background: rgba(234, 88, 12, 0.03); }
    }

    .student-identity { display: flex; align-items: center; gap: 12px; min-width: 0; }
    .student-avatar-circle {
        width: 40px; height: 40px;
        border-radius: 50%;
        background: linear-gradient(135deg, #EA580C 0%, #38bdf8 100%);
        display: flex; align-items: center; justify-content: center;
        font-family: var(--font-app);
        font-weight: 800;
        color: #ffffff;
        font-size: 0.92rem;
        box-shadow: 0 4px 10px rgba(234, 88, 12, 0.25);
        border: 1px solid rgba(255, 255, 255, 0.8);
        flex-shrink: 0;
    }
    .student-name {
        font-family: var(--font-app);
        font-weight: 700;
        color: var(--text-heading);
        font-size: 0.94rem;
        line-height: 1.25;
    }
    .student-roll {
        font-family: 'Inter', monospace;
        font-size: 0.76rem;
        color: var(--primary);
        font-weight: 600;
        margin-top: 2px;
    }

    .contact-email {
        font-size: 0.88rem;
        color: var(--text-heading);
        font-weight: 500;
        text-decoration: none;
        word-break: break-word;
    }
    .contact-phone {
        display: inline-block;
        font-size: 0.78rem;
        color: var(--text-muted);
        text-decoration: none;
        margin-top: 2px;
    }
    .batch-cell { font-family: var(--font-app); font-weight: 600; }
    .cgpa-cell { font-family: 'Inter', monospace; font-weight: 700; color: var(--primary-dark); }
    .joined-cell { font-size: 0.82rem; color: var(--text-muted); white-space: nowrap; }

    .role-badge-leader,
    .role-badge-member {
        display: inline-block;
        font-family: var(--font-app);
        font-weight: 700;
        padding: 6px 12px;
        border-radius: 100px;
        font-size: 0.74rem;
        text-transform: uppercase;
        letter-spacing: 0.04em;
        line-height: 1;
        white-space: nowrap;
    }
    .role-badge-leader { background: rgba(234, 88, 12, 0.1); color: var(--primary); border: 1px solid rgba(234, 88, 12, 0.3); }
    .role-badge-member { background: rgba(100, 116, 139, 0.1); color: var(--text-muted); border: 1px solid rgba(100, 116, 139, 0.22); }

    .empty-roster-msg {
        text-align: center;
        padding: 38px 20px;
        color: var(--text-muted);
        font-size: 0.92rem;
    }

    /* Edit-name modal: safe sizing on small screens */
    #editTeamModalOverlay .nexus-modal {
        width: calc(100% - 32px);
        max-width: 460px;
        max-height: calc(100dvh - 32px);
        overflow-y: auto;
        -webkit-overflow-scrolling: touch;
    }
    #editTeamModalOverlay .modal-actions { display: flex; gap: 10px; }
    #editTeamModalOverlay .modal-actions .btn { min-height: 46px; }

    /* =============================================================
       Responsive breakpoints
       ============================================================= */

    /* Tablet */
    @media (max-width: 900px) {
        .team-hero-card { padding: 26px 26px; margin-bottom: 22px; }
        .roster-card { padding: 24px 22px; }
        .roster-table th, .roster-table td { padding: 12px 10px; }
    }

    /* Phones: stacked layout + roster cards */
    @media (max-width: 720px) {
        .team-workspace-wrap { padding-bottom: calc(2rem + env(safe-area-inset-bottom, 0px)); }

        /* Lighter blur = smoother scrolling on mid-range Android */
        .team-hero-card, .roster-card, .team-create-shell {
            backdrop-filter: blur(14px);
            -webkit-backdrop-filter: blur(14px);
        }

        .team-hero-card { padding: 22px 18px; margin-bottom: 18px; border-radius: 20px; }
        .team-hero-header { flex-direction: column; align-items: stretch; gap: 16px; }
        .team-title-group { flex: 1 1 auto; }
        .capacity-counter-pill { text-align: left; min-width: 0; width: 100%; padding: 14px 16px; }
        .capacity-counter-pill .head { display: flex; justify-content: space-between; align-items: baseline; gap: 10px; }

        .btn-edit-title { min-height: 40px; }

        .add-peer-panel { flex-direction: column; align-items: stretch; padding: 18px 16px; gap: 14px; margin-bottom: 18px; border-radius: 18px; }
        .add-peer-panel .form-group { flex: 1 1 auto; }
        .add-peer-panel .btn { width: 100%; min-height: 50px; justify-content: center; }

        .team-create-shell { margin: 18px auto; padding: 30px 18px; border-radius: 22px; }
        .team-create-shell p { margin-bottom: 22px; }

        .roster-card { padding: 18px 14px; border-radius: 20px; }
        .roster-header { margin-bottom: 14px; padding-bottom: 12px; }

        /* Table -> member cards */
        .roster-table-wrapper { overflow: visible; }
        .roster-table, .roster-table tbody, .roster-table tr, .roster-table td { display: block; width: 100%; }
        .roster-table thead { display: none; }
        .roster-table tbody { display: flex; flex-direction: column; gap: 12px; }

        .roster-table tr {
            display: grid;
            grid-template-columns: 1fr auto;
            align-items: center;
            column-gap: 10px;
            background: #ffffff;
            border: 1px solid var(--border-subtle);
            border-radius: 16px;
            padding: 14px 16px 6px;
            box-shadow: var(--shadow-subtle);
        }
        .roster-table tr.is-leader { border-color: rgba(234, 88, 12, 0.35); }

        .roster-table td { padding: 0; border-bottom: none; }

        /* Row 1: identity (left) + role badge (right) */
        .roster-table td.cell-identity { grid-column: 1; grid-row: 1; padding-bottom: 12px; min-width: 0; }
        .roster-table td.cell-role { grid-column: 2; grid-row: 1; width: auto; padding-bottom: 12px; align-self: start; }

        /* Detail rows: label left, value right */
        .roster-table td.cell-detail {
            grid-column: 1 / -1;
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            gap: 16px;
            padding: 10px 0;
            border-top: 1px dashed var(--border-subtle);
            text-align: right;
        }
        .roster-table td.cell-detail::before {
            content: attr(data-label);
            flex: 0 0 auto;
            font-family: var(--font-app);
            font-size: 0.7rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.06em;
            color: var(--text-muted);
            text-align: left;
            padding-top: 2px;
        }
        .roster-table td.cell-detail .detail-value { min-width: 0; }

        .contact-email { font-size: 0.86rem; display: block; }
        .contact-phone { font-size: 0.84rem; padding: 4px 0; }

        .roster-table td.empty-cell { grid-column: 1 / -1; }
    }

    /* Small Android phones */
    @media (max-width: 400px) {
        .team-title-group h1 { font-size: 1.35rem; }
        .student-avatar-circle { width: 36px; height: 36px; font-size: 0.84rem; }
        .roster-table tr { padding: 12px 12px 4px; }
        #editTeamModalOverlay .modal-actions { flex-direction: column-reverse; }
    }

    @media (prefers-reduced-motion: reduce) {
        .btn-edit-title, .capacity-fill, .add-peer-panel { transition: none; }
    }
</style>

<div class="team-workspace-wrap">
    <?php if ($error): ?>
        <div class="tw-alert tw-alert-error" role="alert">
            <svg width="22" height="22" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
            <span><?= htmlspecialchars($error) ?></span>
        </div>
    <?php endif; ?>

    <?php if ($success): ?>
        <div class="tw-alert tw-alert-success" role="status">
            <svg width="22" height="22" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M5 13l4 4L19 7"/></svg>
            <span><?= htmlspecialchars($success) ?></span>
        </div>
    <?php endif; ?>

    <?php if (!$team): ?>
        <!-- Team Registration / Provisioning Card -->
        <div class="team-create-shell">
            <div class="create-icon-badge" aria-hidden="true">&#128640;</div>
            <h2>Form a Capstone Squad</h2>
            <p>
                Initiate your collaborative engineering team for the <strong><?= htmlspecialchars($activeCycle['code'] ?? 'Current') ?></strong> academic cycle. As the squad founder, you will assume the Lead designation and direct peer enrollment.
            </p>

            <form method="POST" action="team.php" class="create-form">
                <?= Csrf::input() ?>
                <input type="hidden" name="action" value="create_team">

                <div class="form-group">
                    <label for="team_name">Official Squad Designation *</label>
                    <input type="text" id="team_name" name="team_name" class="form-control" placeholder="e.g. Autonomous Vision Robotics Lab" required minlength="3" maxlength="150" autocomplete="off">
                </div>

                <div class="cycle-bounds">
                    <strong>Institutional Cycle Bounds:</strong>
                    Minimum <?= $minTeamSize ?> and maximum <?= $maxTeamSize ?> students per team.
                </div>

                <button type="submit" class="btn btn-primary create-submit">
                    <span>Provision Squad &amp; Assume Leadership</span>
                    <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M14 5l7 7m0 0l-7 7m7-7H3"/></svg>
                </button>
            </form>
        </div>
    <?php else: ?>
        <!-- Team Hero Details Card -->
        <div class="team-hero-card">
            <div class="team-hero-header">
                <div class="team-title-group">
                    <div class="team-badges-flex">
                        <span class="badge badge-info"><?= htmlspecialchars($team['team_code']) ?></span>
                        <span class="badge badge-success"><?= htmlspecialchars(ucfirst($team['status'])) ?></span>
                        <span class="badge badge-secondary"><?= htmlspecialchars($activeCycle['code'] ?? 'Cycle Active') ?></span>
                    </div>
                    <div class="team-name-row">
                        <h1><?= htmlspecialchars($team['team_name']) ?></h1>
                        <?php if ($team['role_in_team'] === 'leader'): ?>
                            <button type="button" class="btn-edit-title" id="openEditTeamBtn" title="Edit team designation">
                                <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z"/></svg>
                                <span>Edit Name</span>
                            </button>
                        <?php endif; ?>
                    </div>
                    <p>Multidisciplinary Capstone Team &bull; Department Roster</p>
                </div>

                <div class="capacity-counter-pill">
                    <div class="head">
                        <div class="label">Roster Capacity</div>
                        <div class="value"><?= $memberCount ?> <small>/ <?= $maxTeamSize ?></small></div>
                    </div>
                    <div class="capacity-track" role="progressbar" aria-label="Roster capacity" aria-valuemin="0" aria-valuemax="<?= $maxTeamSize ?>" aria-valuenow="<?= $memberCount ?>">
                        <div class="capacity-fill <?= $memberCount >= $maxTeamSize ? 'full' : '' ?>" style="width:<?= $capacityPct ?>%;"></div>
                    </div>
                </div>
            </div>
        </div>

        <?php if ($team['role_in_team'] === 'leader'): ?>
            <!-- Edit Team Name Modal -->
            <div class="nexus-modal-overlay" id="editTeamModalOverlay" role="dialog" aria-modal="true" aria-labelledby="editTeamModalTitle" style="display:none;">
                <div class="nexus-modal">
                    <div class="modal-icon-wrap" style="color:var(--primary); background:rgba(234, 88, 12,0.08); border-color:rgba(234, 88, 12,0.25);">
                        <svg width="28" height="28" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z"/></svg>
                    </div>
                    <h3 class="modal-title" id="editTeamModalTitle">Modify Squad Designation</h3>
                    <p class="modal-desc">
                        As the designated squad leader, you can update the official registered name of your Capstone team.
                    </p>

                    <form method="POST" action="team.php" style="text-align:left;">
                        <?= Csrf::input() ?>
                        <input type="hidden" name="action" value="update_team_name">

                        <div class="form-group" style="margin-bottom:20px;">
                            <label for="edit_team_name">Official Squad Designation *</label>
                            <input type="text" id="edit_team_name" name="team_name" class="form-control" value="<?= htmlspecialchars($team['team_name']) ?>" required minlength="3" maxlength="150" autocomplete="off">
                        </div>

                        <div class="modal-actions">
                            <button type="button" class="btn btn-modal-cancel" id="cancelEditTeamBtn">Cancel</button>
                            <button type="submit" class="btn btn-primary" style="flex:1;">Save Changes</button>
                        </div>
                    </form>
                </div>
            </div>
        <?php endif; ?>

        <?php if ($team['role_in_team'] === 'leader' && $memberCount < $maxTeamSize): ?>
            <!-- Add Colleague Form -->
            <form method="POST" action="team.php" class="add-peer-panel">
                <?= Csrf::input() ?>
                <input type="hidden" name="action" value="add_member">

                <div class="form-group">
                    <label for="student_identifier">Enroll Peer by Roll Number or Institution Email *</label>
                    <input type="text" id="student_identifier" name="student_identifier" class="form-control" placeholder="e.g. 2022-CSE-089 or student@university.edu" required autocomplete="off" autocapitalize="none" autocorrect="off" spellcheck="false" inputmode="email" enterkeyhint="send">
                </div>

                <button type="submit" class="btn btn-primary" style="display:inline-flex; align-items:center; justify-content:center; gap:8px;">
                    <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M12 4v16m8-8H4"/></svg>
                    <span>Induct Colleague</span>
                </button>
            </form>
        <?php endif; ?>

        <!-- Member Roster -->
        <div class="roster-card">
            <div class="roster-header">
                <h3>Squad Membership Roster</h3>
                <span class="roster-count"><?= $memberCount ?> Verified Student<?= $memberCount === 1 ? '' : 's' ?></span>
            </div>

            <div class="roster-table-wrapper">
                <table class="roster-table">
                    <thead>
                        <tr>
                            <th>Student &amp; Identifier</th>
                            <th>Contact Coordinates</th>
                            <th>Academic Batch</th>
                            <th>CGPA</th>
                            <th>Responsibility</th>
                            <th>Induction Date</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($members)): ?>
                            <tr>
                                <td colspan="6" class="empty-roster-msg empty-cell">No peers enrolled in this squad yet.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($members as $m): ?>
                                <?php $isLeader = $m['role_in_team'] === 'leader'; ?>
                                <tr class="<?= $isLeader ? 'is-leader' : '' ?>">
                                    <td class="cell-identity">
                                        <div class="student-identity">
                                            <div class="student-avatar-circle" aria-hidden="true">
                                                <?= htmlspecialchars(strtoupper(mb_substr($m['full_name'], 0, 1))) ?>
                                            </div>
                                            <div style="min-width:0;">
                                                <div class="student-name"><?= htmlspecialchars($m['full_name']) ?></div>
                                                <div class="student-roll"><?= htmlspecialchars($m['roll_number'] ?? '—') ?></div>
                                            </div>
                                        </div>
                                    </td>
                                    <td class="cell-detail" data-label="Contact">
                                        <div class="detail-value">
                                            <a class="contact-email" href="mailto:<?= htmlspecialchars($m['email']) ?>"><?= htmlspecialchars($m['email']) ?></a>
                                            <?php if (!empty($m['phone'])): ?>
                                                <?php if ((int)$m['user_id'] === (int)Auth::id()): ?>
                                                    <br><a class="contact-phone" href="tel:<?= htmlspecialchars(preg_replace('/[^\d+]/', '', (string)$m['phone'])) ?>"><?= htmlspecialchars((string)$m['phone']) ?></a>
                                                <?php else: ?>
                                                    <?php $maskedPhone = preg_replace('/\d/', 'X', (string)$m['phone'], 6); ?>
                                                    <br><span class="contact-phone" title="Masked for privacy"><?= htmlspecialchars((string)$maskedPhone) ?></span>
                                                <?php endif; ?>
                                            <?php else: ?>
                                                <br><span class="contact-phone">—</span>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                    <td class="cell-detail batch-cell" data-label="Batch">
                                        <span class="detail-value"><?= htmlspecialchars((string)($m['batch_year'] ?? '—')) ?></span>
                                    </td>
                                    <td class="cell-detail" data-label="CGPA">
                                        <span class="cgpa-cell detail-value"><?= $m['cgpa'] ? number_format((float)$m['cgpa'], 2) : '—' ?></span>
                                    </td>
                                    <td class="cell-role">
                                        <span class="<?= $isLeader ? 'role-badge-leader' : 'role-badge-member' ?>">
                                            <?= htmlspecialchars(ucfirst($m['role_in_team'])) ?>
                                        </span>
                                    </td>
                                    <td class="cell-detail joined-cell" data-label="Inducted">
                                        <span class="detail-value"><?= date('M d, Y', strtotime($m['joined_at'])) ?></span>
                                        <?php if ($team['role_in_team'] === 'leader' && !$isLeader): ?>
                                            <button type="button"
                                                title="Remove Teammate"
                                                onclick="openRemoveMemberModal(<?= (int)$m['user_id'] ?>, <?= htmlspecialchars(json_encode((string)$m['full_name']), ENT_QUOTES) ?>)"
                                                style="display:inline-flex;align-items:center;gap:4px;margin-left:10px;padding:4px 10px;border-radius:8px;border:1px solid rgba(220,38,38,0.28);background:rgba(220,38,38,0.08);color:#DC2626;font-size:0.75rem;font-weight:600;cursor:pointer;">
                                                Remove
                                            </button>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php endif; ?>
</div>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const urlParams = new URLSearchParams(window.location.search);
    if (urlParams.get('msg') === 'created') {
        if (typeof showToast === 'function') {
            showToast('Squad provisioning complete. You are designated as team leader.', 'success', 'Squad Initialized');
        }
    }

    // Edit Team Name Modal Handler
    const openBtn = document.getElementById('openEditTeamBtn');
    const modal = document.getElementById('editTeamModalOverlay');
    const cancelBtn = document.getElementById('cancelEditTeamBtn');
    const input = document.getElementById('edit_team_name');

    if (openBtn && modal) {
        openBtn.addEventListener('click', () => {
            modal.style.display = 'flex';
            requestAnimationFrame(() => {
                modal.classList.add('active');
                if (input) {
                    input.focus();
                    input.select();
                }
            });
        });

        const closeModal = () => {
            modal.classList.remove('active');
            setTimeout(() => {
                modal.style.display = 'none';
            }, 250);
        };

        if (cancelBtn) {
            cancelBtn.addEventListener('click', closeModal);
        }

        modal.addEventListener('click', (e) => {
            if (e.target === modal) {
                closeModal();
            }
        });

        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape' && modal.classList.contains('active')) {
                closeModal();
            }
        });
    }
});
</script>

<!-- Remove Teammate Confirmation Modal -->
<div id="removeMemberModal" role="dialog" aria-modal="true" aria-labelledby="removeModalTitle" style="display:none;position:fixed;inset:0;z-index:1200;background:rgba(24,24,27,0.55);backdrop-filter:blur(6px);-webkit-backdrop-filter:blur(6px);align-items:center;justify-content:center;padding:16px;">
    <div style="width:100%;max-width:420px;background:#FFFFFF;border-radius:20px;padding:24px;box-shadow:0 24px 48px rgba(15,23,42,0.22);border:1px solid #E4E4E7;animation:modalPop 0.18s ease-out;">
        <div style="width:48px;height:48px;border-radius:14px;background:rgba(220,38,38,0.1);color:#DC2626;display:flex;align-items:center;justify-content:center;margin-bottom:14px;">
            <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="8.5" cy="7" r="4"/><line x1="18" y1="8" x2="23" y2="13"/><line x1="23" y1="8" x2="18" y2="13"/></svg>
        </div>
        <h3 id="removeModalTitle" style="margin:0 0 8px;font-size:1.15rem;font-weight:800;color:#18181B;">Remove Teammate?</h3>
        <p style="margin:0 0 18px;font-size:0.9rem;line-height:1.5;color:#52525B;">
            Are you sure you want to remove <strong id="removeModalName" style="color:#18181B;"></strong> from your squad? All their assigned tasks on this project will be unassigned so they can join or create another team.
        </p>
        <form method="POST" action="team.php" style="display:flex;gap:10px;justify-content:flex-end;flex-wrap:wrap;">
            <?= Csrf::input() ?>
            <input type="hidden" name="action" value="remove_member">
            <input type="hidden" name="target_student_id" id="removeModalUserId" value="">
            <button type="button" onclick="closeRemoveMemberModal()" style="flex:1;min-height:42px;padding:10px 16px;border-radius:12px;border:1px solid #E4E4E7;background:#F4F4F5;color:#27272A;font-weight:600;font-size:0.88rem;cursor:pointer;">
                Cancel
            </button>
            <button type="submit" style="flex:1;min-height:42px;padding:10px 16px;border-radius:12px;border:none;background:#DC2626;color:#FFFFFF;font-weight:700;font-size:0.88rem;cursor:pointer;box-shadow:0 6px 16px rgba(220,38,38,0.28);">
                Yes, Remove
            </button>
        </form>
    </div>
</div>
<style>
@keyframes modalPop {
    from { opacity: 0; transform: scale(0.95) translateY(6px); }
    to { opacity: 1; transform: scale(1) translateY(0); }
}
</style>
<script>
function openRemoveMemberModal(userId, fullName) {
    document.getElementById('removeModalUserId').value = userId;
    document.getElementById('removeModalName').textContent = fullName;
    document.getElementById('removeMemberModal').style.display = 'flex';
}
function closeRemoveMemberModal() {
    document.getElementById('removeMemberModal').style.display = 'none';
}
document.getElementById('removeMemberModal')?.addEventListener('click', function(e) {
    if (e.target === this) closeRemoveMemberModal();
});
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>