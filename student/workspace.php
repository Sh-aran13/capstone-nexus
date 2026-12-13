<?php
/**
 * Capstone Nexus - Student Project Workspace (student/workspace.php)
 * Module 5: Comprehensive project overview, approved abstract, guide allocation details,
 * academic cycle timeline, and project workspace deliverables.
 *
 * Mobile-first, Android-optimised UI. The squad roster is a real table on desktop that
 * turns into clean member cards on phones, so every detail stays readable.
 * The Evaluator Scores & Review Details section has been redesigned (score ring,
 * info tiles, criteria bars, feedback cards) and is fully responsive.
 */

declare(strict_types=1);

$pageTitle = 'Project Workspace';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../config/database.php';

use CapstoneNexus\Auth\Auth;
use CapstoneNexus\Config\Database;
use CapstoneNexus\Utils\Functions;

Auth::requireRole('student');
require_once __DIR__ . '/../includes/header.php';

$studentId = Auth::id();
$project = null;
$health = ['status' => 'Insufficient Data', 'badge' => 'badge-secondary', 'reason' => ''];
$members = [];
$guide = null;
$evaluations = [];
$scoresByEval = [];

try {
    $pdo = Database::getConnection();

    // Fetch student project
    $stmtPrj = $pdo->prepare("
        SELECT p.*, t.team_name, t.team_code, t.id as team_id,
               ac.name as cycle_name, ac.start_date as cycle_start, ac.end_date as cycle_end,
               d.name as dept_name
        FROM team_members tm
        JOIN teams t ON tm.team_id = t.id
        JOIN projects p ON t.id = p.team_id
        JOIN academic_cycles ac ON p.academic_cycle_id = ac.id
        JOIN departments d ON p.department_id = d.id
        WHERE tm.student_id = :sid
        LIMIT 1
    ");
    $stmtPrj->execute([':sid' => $studentId]);
    $project = $stmtPrj->fetch();

    if ($project) {
        $health = Functions::calculateProjectHealth((int)$project['id']);

        // Team members
        $stmtM = $pdo->prepare("
            SELECT u.id AS user_id, u.full_name, u.email, tm.role_in_team, sp.roll_number
            FROM team_members tm
            JOIN users u ON tm.student_id = u.id
            LEFT JOIN student_profiles sp ON u.id = sp.user_id
            WHERE tm.team_id = :tid
            ORDER BY
                CASE WHEN tm.role_in_team = 'leader' THEN 0 ELSE 1 END ASC,
                u.full_name ASC
        ");
        $stmtM->execute([':tid' => $project['team_id']]);
        $members = $stmtM->fetchAll();

        // Guide info
        $stmtG = $pdo->prepare("
            SELECT u.full_name, u.email, u.phone, fp.designation, fp.specialization, ga.allocation_type, ga.allocated_at
            FROM guide_allocations ga
            JOIN users u ON ga.faculty_id = u.id
            LEFT JOIN faculty_profiles fp ON u.id = fp.user_id
            WHERE ga.project_id = :pid AND ga.status = 'active'
            LIMIT 1
        ");
        $stmtG->execute([':pid' => $project['id']]);
        $guide = $stmtG->fetch();

        // Fetch evaluator review assignments & submitted evaluation scores
        $stmtEv = $pdo->prepare("
            SELECT ra.id AS assignment_id, ra.scheduled_datetime, ra.venue, ra.status AS assignment_status,
                   rr.round_name, rr.max_total_marks,
                   u.full_name AS evaluator_name,
                   ev.id AS evaluation_id, ev.total_score, ev.strengths, ev.weaknesses, ev.recommendations, ev.submitted_at
            FROM review_assignments ra
            JOIN review_rounds rr ON ra.review_round_id = rr.id
            JOIN users u ON ra.evaluator_user_id = u.id
            LEFT JOIN evaluations ev ON ev.review_assignment_id = ra.id
            WHERE ra.project_id = :pid
            ORDER BY rr.id ASC, ra.id ASC
        ");
        $stmtEv->execute([':pid' => $project['id']]);
        $evaluations = $stmtEv->fetchAll();

        $evalIds = array_values(array_filter(array_map(static fn($r) => (int)($r['evaluation_id'] ?? 0), $evaluations)));
        if (!empty($evalIds)) {
            $placeholders = implode(',', array_fill(0, count($evalIds), '?'));
            $stmtSc = $pdo->prepare("
                SELECT es.evaluation_id, es.awarded_marks, es.remarks,
                       er.criterion_name, er.max_marks
                FROM evaluation_scores es
                JOIN evaluation_rubrics er ON es.rubric_id = er.id
                WHERE es.evaluation_id IN ({$placeholders})
                ORDER BY er.id ASC
            ");
            $stmtSc->execute($evalIds);
            foreach ($stmtSc->fetchAll() as $sc) {
                $scoresByEval[(int)$sc['evaluation_id']][] = $sc;
            }
        }
    }

} catch (\Throwable $e) {
    error_log("Student workspace error: " . $e->getMessage());
}

/* ---------- View helpers ---------- */
$e = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$initial = static function (string $name): string {
    $name = trim($name) !== '' ? trim($name) : 'U';
    return function_exists('mb_substr') ? mb_strtoupper(mb_substr($name, 0, 1)) : strtoupper(substr($name, 0, 1));
};
// 12.50 -> 12.5, 40.00 -> 40
$num = static function ($v): string {
    return rtrim(rtrim(number_format((float)$v, 2, '.', ''), '0'), '.');
};
// Score tier for colours
$tier = static function (int $pct): string {
    return $pct >= 75 ? 'tier-high' : ($pct >= 50 ? 'tier-mid' : 'tier-low');
};

$healthStatus = (string)($health['status'] ?? 'Insufficient Data');
$healthClass = match (true) {
    stripos($healthStatus, 'track') !== false     => 'badge-soft-emerald',
    stripos($healthStatus, 'attention') !== false => 'badge-soft-amber',
    stripos($healthStatus, 'delay') !== false     => 'badge-soft-rose',
    default                                        => 'badge-soft-slate',
};

// Academic cycle timeline
$cycleStartTs = $project ? strtotime((string)$project['cycle_start']) : false;
$cycleEndTs   = $project ? strtotime((string)$project['cycle_end']) : false;
$cyclePct = 0;
$cycleDaysLeft = null;
if ($cycleStartTs && $cycleEndTs && $cycleEndTs > $cycleStartTs) {
    $cyclePct = (int)max(0, min(100, round((time() - $cycleStartTs) / ($cycleEndTs - $cycleStartTs) * 100)));
    $cycleDaysLeft = (int)max(0, ceil(($cycleEndTs - time()) / 86400));
}

// Evaluation summary figures
$evTotal = count($evaluations);
$evDone = 0;
$evPctSum = 0.0;
foreach ($evaluations as $evx) {
    if (!empty($evx['evaluation_id']) && $evx['total_score'] !== null) {
        $evDone++;
        $evPctSum += ((float)$evx['total_score'] / max(1.0, (float)($evx['max_total_marks'] ?? 100))) * 100;
    }
}
$evAvg = $evDone > 0 ? (int)round($evPctSum / $evDone) : null;
?>

<style>
    /* -------------------------------------------------------------
       Light-Mode Institutional Glassmorphism - Orange / Charcoal
       ------------------------------------------------------------- */
    :root {
        --glass-surface: rgba(255, 255, 255, 0.84);
        --glass-border: rgba(255, 255, 255, 0.95);
        --glass-subtle-border: #E4E4E7;
        --glass-shadow: 0 10px 30px -8px rgba(24, 24, 27, 0.10), 0 4px 6px -2px rgba(24, 24, 27, 0.03);
        --glass-shadow-hover: 0 22px 40px -8px rgba(234, 88, 12, 0.18), 0 10px 10px -5px rgba(24, 24, 27, 0.04);
        --ws-heading: #18181B;
        --ws-body: #52525B;
        --ws-muted: #71717A;
        --ws-orange: #EA580C;
        --ws-orange-dark: #C2410C;
        --ws-orange-bg: #FFF7ED;
        --ws-indigo: #4f46e5;
        --ws-emerald: #16A34A;
        --ws-amber: #D97706;
        --ws-rose: #DC2626;
    }

    .workspace-container {
        position: relative; z-index: 1;
        max-width: 1240px; margin: 0 auto;
        color: var(--ws-body);
        padding-bottom: 1rem;
    }
    .workspace-container * { min-width: 0; }

    .workspace-header-title {
        font-family: var(--font-app);
        font-weight: 800; letter-spacing: -0.03em; line-height: 1.2;
        color: var(--ws-heading); margin: 0;
    }

    /* ---------- Glass cards ---------- */
    .glass-card {
        background: var(--glass-surface);
        -webkit-backdrop-filter: blur(16px); backdrop-filter: blur(16px);
        border: 1px solid var(--glass-border);
        border-radius: 20px;
        box-shadow: var(--glass-shadow);
        transition: transform .28s cubic-bezier(.4,0,.2,1), box-shadow .28s, border-color .28s, background-color .28s;
        position: relative; overflow: hidden;
    }

    /* ---------- Buttons ---------- */
    .btn-action-primary, .btn-action-secondary {
        display: inline-flex; align-items: center; justify-content: center; gap: 8px;
        min-height: 46px; padding: 10px 20px;
        font-family: var(--font-app); font-weight: 700; font-size: 0.9rem; line-height: 1.2;
        border-radius: 12px; text-decoration: none; text-align: center;
        transition: transform .2s cubic-bezier(.4,0,.2,1), box-shadow .2s, background .2s, color .2s, border-color .2s;
    }
    .btn-action-primary {
        background: linear-gradient(135deg, #F97316 0%, #EA580C 55%, #C2410C 100%);
        color: #fff !important; border: 1px solid rgba(255, 255, 255, 0.3);
        box-shadow: 0 6px 18px rgba(234, 88, 12, 0.32);
    }
    .btn-action-secondary {
        background: rgba(255, 255, 255, 0.92); color: var(--ws-heading) !important;
        border: 1px solid var(--glass-subtle-border); box-shadow: 0 2px 6px rgba(24, 24, 27, 0.05);
    }
    .btn-action-primary:active, .btn-action-secondary:active { transform: scale(0.97); }
    .btn-action-secondary.is-accent { color: var(--ws-orange-dark) !important; background: var(--ws-orange-bg); border-color: rgba(234, 88, 12, 0.28); }

    /* ---------- Badges ---------- */
    [class^="badge-soft-"] {
        display: inline-flex; align-items: center; gap: 5px;
        font-weight: 700; padding: 4px 12px; border-radius: 100px;
        font-size: 0.76rem; letter-spacing: 0.02em; line-height: 1.3; white-space: nowrap;
    }
    .badge-soft-cyan    { background: rgba(234,88,12,.08);  color: var(--ws-orange);  border: 1px solid rgba(234,88,12,.22); }
    .badge-soft-indigo  { background: rgba(79,70,229,.08);  color: var(--ws-indigo);  border: 1px solid rgba(79,70,229,.2); }
    .badge-soft-emerald { background: rgba(22,163,74,.08);  color: var(--ws-emerald); border: 1px solid rgba(22,163,74,.22); }
    .badge-soft-amber   { background: rgba(217,119,6,.09);  color: var(--ws-amber);   border: 1px solid rgba(217,119,6,.25); }
    .badge-soft-rose    { background: rgba(220,38,38,.08);  color: var(--ws-rose);    border: 1px solid rgba(220,38,38,.22); }
    .badge-soft-slate   { background: rgba(113,113,122,.09);color: #52525B;           border: 1px solid rgba(113,113,122,.2); font-weight: 600; }

    /* ---------- Hero ---------- */
    .ws-hero { margin-bottom: 24px; padding: 32px 36px; }
    .ws-hero::before { content: ''; position: absolute; top: 0; left: 0; right: 0; height: 3px; background: linear-gradient(90deg, #EA580C, #F59E0B, #38bdf8); }
    .hero-grid { display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 22px; }
    .hero-main { flex: 1 1 520px; }
    .hero-badges { display: flex; align-items: center; gap: 8px; margin-bottom: 14px; flex-wrap: wrap; }
    .hero-title { font-size: 2.05rem; margin-bottom: 12px; overflow-wrap: anywhere; }
    .hero-meta { font-size: 0.92rem; color: var(--ws-muted); display: flex; align-items: center; gap: 8px 18px; flex-wrap: wrap; }
    .hero-meta strong { color: var(--ws-heading); font-weight: 600; }
    .hero-meta .sep { width: 4px; height: 4px; border-radius: 50%; background: #D4D4D8; }
    .hero-actions { display: flex; gap: 12px; flex-wrap: wrap; align-items: center; }

    /* Cycle timeline */
    .cycle-box {
        margin-top: 22px; padding: 16px 18px; border-radius: 16px;
        background: rgba(250, 250, 249, 0.85); border: 1px solid var(--glass-subtle-border);
    }
    .cycle-top { display: flex; justify-content: space-between; align-items: baseline; gap: 12px; flex-wrap: wrap; margin-bottom: 10px; }
    .cycle-label { font-size: 0.72rem; font-weight: 800; text-transform: uppercase; letter-spacing: 0.08em; color: var(--ws-muted); }
    .cycle-left { font-size: 0.82rem; font-weight: 700; color: var(--ws-orange-dark); }
    .cycle-track { position: relative; height: 8px; border-radius: 100px; background: rgba(113, 113, 122, 0.15); overflow: visible; }
    .cycle-fill { height: 100%; border-radius: 100px; background: linear-gradient(90deg, #F59E0B, #EA580C); position: relative; transition: width .8s cubic-bezier(.16,1,.3,1); }
    .cycle-fill::after {
        content: ''; position: absolute; right: -6px; top: 50%; width: 14px; height: 14px; margin-top: -7px;
        border-radius: 50%; background: #fff; border: 3px solid var(--ws-orange); box-shadow: 0 2px 8px rgba(234, 88, 12, 0.4);
    }
    .cycle-dates { display: flex; justify-content: space-between; gap: 12px; margin-top: 10px; font-size: 0.78rem; color: var(--ws-muted); }
    .cycle-dates strong { color: var(--ws-heading); font-weight: 600; }

    /* ---------- Two column details ---------- */
    .detail-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 420px), 1fr)); gap: 24px; margin-bottom: 24px; }
    .detail-card { padding: 28px; }
    .card-head {
        display: flex; align-items: center; justify-content: space-between; gap: 10px; flex-wrap: wrap;
        margin-bottom: 18px; padding-bottom: 12px; border-bottom: 1px solid var(--glass-subtle-border);
    }
    .card-head h3 { font-size: 1.15rem; display: flex; align-items: center; gap: 8px; }
    .card-head .hint { font-size: 0.78rem; color: var(--ws-muted); font-weight: 500; }

    .inset-box {
        background: rgba(250, 250, 249, 0.85); border: 1px solid var(--glass-subtle-border);
        border-radius: 14px; padding: 18px 20px;
    }
    .abstract-text { font-size: 0.94rem; color: var(--ws-body); line-height: 1.7; overflow-wrap: anywhere; }
    .abstract-toggle {
        display: none; width: 100%; margin-top: 10px; min-height: 44px;
        background: var(--ws-orange-bg); color: var(--ws-orange-dark);
        border: 1px solid rgba(234, 88, 12, 0.28); border-radius: 12px;
        font-family: var(--font-app); font-size: 0.86rem; font-weight: 700; cursor: pointer;
    }

    /* Mentor */
    .mentor-row { display: flex; gap: 16px; align-items: center; margin-bottom: 18px; }
    .mentor-avatar {
        width: 58px; height: 58px; flex-shrink: 0; border-radius: 16px;
        background: linear-gradient(135deg, #F97316 0%, #4f46e5 100%);
        display: flex; align-items: center; justify-content: center;
        font-size: 1.5rem; font-weight: 800; color: #fff; box-shadow: 0 8px 16px rgba(79, 70, 229, 0.2);
    }
    .mentor-name { font-family: var(--font-app); font-size: 1.15rem; color: var(--ws-heading); font-weight: 700; margin-bottom: 3px; line-height: 1.3; overflow-wrap: anywhere; }
    .mentor-role { font-size: 0.85rem; color: var(--ws-orange); font-weight: 600; margin-bottom: 3px; }
    .mentor-contact { font-size: 0.82rem; color: var(--ws-muted); overflow-wrap: anywhere; }
    .mentor-contact a { color: inherit; text-decoration: none; }
    .info-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; font-size: 0.86rem; }
    .info-label { color: var(--ws-muted); display: block; font-size: 0.7rem; text-transform: uppercase; font-weight: 800; letter-spacing: 0.06em; margin-bottom: 2px; }
    .info-val { color: var(--ws-heading); font-weight: 600; overflow-wrap: anywhere; }
    .mentor-actions { display: none; gap: 10px; margin-top: 14px; }
    .mentor-actions a { flex: 1; }
    .empty-box { text-align: center; padding: 36px 16px; color: var(--ws-muted); }
    .empty-box p { font-size: 0.94rem; margin: 0; line-height: 1.55; }

    /* ---------- Roster ---------- */
    .roster-card { padding: 28px; }
    .roster-head { display: flex; align-items: center; justify-content: space-between; gap: 10px 14px; flex-wrap: wrap; margin-bottom: 20px; padding-bottom: 14px; border-bottom: 1px solid var(--glass-subtle-border); }
    .roster-head h3 { font-size: 1.25rem; margin-bottom: 2px; }
    .roster-head .hint { font-size: 0.85rem; color: var(--ws-muted); }

    .roster-wrap { border-radius: 14px; overflow: hidden; border: 1px solid var(--glass-subtle-border); background: rgba(255, 255, 255, 0.55); }
    .glass-table { width: 100%; border-collapse: separate; border-spacing: 0; table-layout: fixed; }
    .glass-table th {
        background: #FAFAF9; color: var(--ws-muted); text-align: left;
        font-size: 0.72rem; font-weight: 800; text-transform: uppercase; letter-spacing: 0.06em;
        padding: 13px 18px; border-bottom: 1px solid var(--glass-subtle-border);
    }
    .glass-table td { padding: 15px 18px; border-bottom: 1px solid rgba(228, 228, 231, 0.7); color: var(--ws-body); font-size: 0.9rem; vertical-align: middle; overflow-wrap: anywhere; }
    .glass-table tbody tr:last-child td { border-bottom: none; }
    .glass-table col.c-student { width: 29%; }
    .glass-table col.c-roll { width: 16%; }
    .glass-table col.c-email { width: 33%; }
    .glass-table col.c-role { width: 22%; }

    .member-cell { display: flex; align-items: center; gap: 12px; }
    .member-avatar {
        width: 38px; height: 38px; flex-shrink: 0; border-radius: 11px;
        background: var(--ws-orange-bg); color: var(--ws-orange); font-weight: 800; font-size: 0.88rem;
        display: flex; align-items: center; justify-content: center; border: 1px solid rgba(234, 88, 12, 0.2);
    }
    .member-avatar.leader { background: linear-gradient(135deg, #F97316, #EA580C); color: #fff; border-color: transparent; box-shadow: 0 4px 10px rgba(234, 88, 12, 0.3); }
    .member-name { font-weight: 700; color: var(--ws-heading); line-height: 1.3; }
    .you-tag { margin-left: 6px; font-size: 0.62rem; font-weight: 800; text-transform: uppercase; letter-spacing: 0.05em; color: var(--ws-emerald); background: rgba(22,163,74,.1); border: 1px solid rgba(22,163,74,.25); padding: 2px 7px; border-radius: 100px; vertical-align: middle; }
    .roll-chip { display: inline-block; font-weight: 700; color: var(--ws-orange-dark); background: rgba(234, 88, 12, 0.06); padding: 3px 9px; border-radius: 7px; border: 1px solid rgba(234, 88, 12, 0.18); font-size: 0.8rem; font-family: ui-monospace, 'SFMono-Regular', Menlo, Consolas, monospace; overflow-wrap: anywhere; }
    .email-link { color: var(--ws-body); text-decoration: none; }

    .no-project { text-align: center; padding: 64px 24px; max-width: 640px; margin: 40px auto; }
    .no-project-icon { width: 72px; height: 72px; margin: 0 auto 20px; background: var(--ws-orange-bg); border-radius: 50%; display: flex; align-items: center; justify-content: center; border: 1px solid rgba(234, 88, 12, 0.2); }

    /* =============================================================
       EVALUATOR SCORES & REVIEW DETAILS (redesigned)
       ============================================================= */
    .ev-section { margin-top: 24px; padding: 28px; }
    .tier-high { --tc: #16A34A; --tc-soft: rgba(22,163,74,.10); }
    .tier-mid  { --tc: #EA580C; --tc-soft: rgba(234,88,12,.10); }
    .tier-low  { --tc: #DC2626; --tc-soft: rgba(220,38,38,.10); }

    /* Summary strip */
    .ev-summary { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 12px; margin-bottom: 20px; }
    .ev-stat {
        display: flex; align-items: center; gap: 12px; padding: 14px 16px;
        background: rgba(250, 250, 249, 0.9); border: 1px solid var(--glass-subtle-border); border-radius: 16px;
    }
    .ev-stat-ico { width: 40px; height: 40px; flex: none; border-radius: 12px; display: grid; place-items: center; }
    .ev-stat-ico svg { width: 20px; height: 20px; }
    .ev-ico-orange { background: rgba(234,88,12,.1); color: var(--ws-orange); }
    .ev-ico-green  { background: rgba(22,163,74,.1);  color: var(--ws-emerald); }
    .ev-ico-indigo { background: rgba(79,70,229,.1);  color: var(--ws-indigo); }
    .ev-stat b { display: block; font-size: 1.35rem; font-weight: 800; color: var(--ws-heading); line-height: 1.1; }
    .ev-stat span { display: block; font-size: 0.78rem; color: var(--ws-muted); margin-top: 3px; line-height: 1.3; }

    .ev-list { display: flex; flex-direction: column; gap: 18px; }

    /* Review card */
    .ev-card {
        position: relative; background: #fff; border: 1px solid var(--glass-subtle-border);
        border-radius: 18px; padding: 20px 22px 22px 26px; overflow: hidden;
        box-shadow: 0 8px 22px -14px rgba(24, 24, 27, 0.25);
    }
    .ev-card::before { content: ''; position: absolute; left: 0; top: 0; bottom: 0; width: 5px; background: var(--tc, #D97706); }
    .ev-card.is-pending { --tc: #D97706; }

    .ev-head { display: flex; justify-content: space-between; align-items: center; gap: 18px; flex-wrap: wrap; }
    .ev-head-main { flex: 1 1 280px; }
    .ev-title-row { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
    .ev-title { margin: 0; font-family: var(--font-app); font-size: 1.2rem; font-weight: 800; letter-spacing: -0.01em; color: var(--ws-heading); line-height: 1.25; overflow-wrap: anywhere; }
    .ev-submitted { margin-top: 6px; font-size: 0.8rem; color: var(--ws-muted); }

    /* Score panel with ring */
    .ev-score {
        display: flex; align-items: center; gap: 16px; flex: none;
        padding: 12px 18px 12px 14px; border-radius: 18px;
        background: var(--tc-soft); border: 1px solid var(--tc-soft);
    }
    .ev-ring {
        --size: 76px; position: relative; flex: none;
        width: var(--size); height: var(--size); border-radius: 50%;
        background: conic-gradient(var(--tc) calc(var(--p) * 1%), rgba(113, 113, 122, 0.16) 0);
        display: grid; place-items: center;
    }
    .ev-ring::before { content: ''; position: absolute; inset: 8px; border-radius: 50%; background: #fff; }
    .ev-ring span { position: relative; font-size: 0.95rem; font-weight: 800; color: var(--ws-heading); }
    .ev-score-txt small { display: block; font-size: 0.68rem; font-weight: 800; text-transform: uppercase; letter-spacing: 0.07em; color: var(--tc); }
    .ev-score-txt b { display: block; font-size: 1.6rem; font-weight: 800; color: var(--ws-heading); line-height: 1.15; margin-top: 2px; }
    .ev-score-txt b em { font-style: normal; font-size: 0.95rem; font-weight: 600; color: var(--ws-muted); }

    .ev-pendingbox {
        display: flex; align-items: center; gap: 10px; flex: none;
        padding: 12px 16px; border-radius: 14px; background: rgba(217, 119, 6, 0.09);
        border: 1px solid rgba(217, 119, 6, 0.25); color: #92400E; font-size: 0.86rem; font-weight: 700;
    }
    .ev-pendingbox svg { width: 18px; height: 18px; flex: none; }

    /* Info tiles */
    .ev-info { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 12px; margin-top: 18px; }
    .ev-tile { display: flex; gap: 12px; align-items: flex-start; padding: 12px 14px; border-radius: 14px; background: #FAFAF9; border: 1px solid var(--glass-subtle-border); }
    .ev-tile-ico { width: 36px; height: 36px; flex: none; border-radius: 11px; display: grid; place-items: center; background: #fff; border: 1px solid var(--glass-subtle-border); color: var(--ws-orange); font-weight: 800; font-size: 0.92rem; }
    .ev-tile-ico svg { width: 18px; height: 18px; }
    .ev-tile-lbl { display: block; font-size: 0.66rem; font-weight: 800; text-transform: uppercase; letter-spacing: 0.07em; color: var(--ws-muted); margin-bottom: 3px; }
    .ev-tile-val { display: block; font-size: 0.9rem; font-weight: 600; color: var(--ws-heading); line-height: 1.4; overflow-wrap: anywhere; word-break: break-word; }
    .ev-tile-val small { display: block; font-size: 0.8rem; font-weight: 500; color: var(--ws-muted); margin-top: 1px; }
    .ev-link {
        display: inline-flex; align-items: center; gap: 6px; margin-top: 6px; min-height: 36px; padding: 0 12px;
        border-radius: 10px; background: var(--ws-orange-bg); color: var(--ws-orange-dark) !important;
        border: 1px solid rgba(234, 88, 12, 0.28); font-size: 0.8rem; font-weight: 700; text-decoration: none;
    }
    .ev-link:active { transform: scale(0.97); }
    .ev-url { display: block; margin-top: 5px; font-size: 0.74rem; font-weight: 500; color: var(--ws-muted); overflow-wrap: anywhere; word-break: break-all; }

    /* Section labels */
    .ev-sub { display: flex; align-items: center; gap: 10px; margin: 22px 0 12px; font-size: 0.72rem; font-weight: 800; text-transform: uppercase; letter-spacing: 0.08em; color: var(--ws-muted); }
    .ev-sub::after { content: ''; flex: 1; height: 1px; background: var(--glass-subtle-border); }

    /* Criteria */
    .ev-criteria { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 240px), 1fr)); gap: 12px; }
    .ev-crit { background: #FAFAF9; border: 1px solid var(--glass-subtle-border); border-radius: 14px; padding: 14px; }
    .ev-crit-top { display: flex; justify-content: space-between; align-items: flex-start; gap: 10px; }
    .ev-crit-name { font-size: 0.9rem; font-weight: 700; color: var(--ws-heading); line-height: 1.35; overflow-wrap: anywhere; }
    .ev-crit-marks { flex: none; font-size: 0.9rem; font-weight: 800; color: var(--tc); white-space: nowrap; }
    .ev-crit-marks em { font-style: normal; font-weight: 600; color: var(--ws-muted); }
    .ev-bar { height: 7px; border-radius: 100px; background: rgba(113, 113, 122, 0.16); margin-top: 10px; overflow: hidden; }
    .ev-bar span { display: block; height: 100%; border-radius: 100px; background: var(--tc); }
    .ev-remark { margin-top: 10px; padding-top: 10px; border-top: 1px dashed var(--glass-subtle-border); font-size: 0.82rem; line-height: 1.55; color: var(--ws-body); overflow-wrap: anywhere; }

    /* Feedback */
    .ev-feedback { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 240px), 1fr)); gap: 12px; }
    .ev-fb { border-radius: 14px; padding: 14px 16px; border: 1px solid transparent; }
    .ev-fb h5 { display: flex; align-items: center; gap: 8px; margin: 0 0 6px; font-size: 0.86rem; font-weight: 800; }
    .ev-fb h5 svg { width: 16px; height: 16px; flex: none; }
    .ev-fb p { margin: 0; font-size: 0.86rem; line-height: 1.6; color: var(--ws-body); overflow-wrap: anywhere; }
    .ev-fb.good { background: rgba(22,163,74,.08);  border-color: rgba(22,163,74,.22);  } .ev-fb.good h5 { color: #166534; }
    .ev-fb.warn { background: rgba(217,119,6,.09);  border-color: rgba(217,119,6,.25);  } .ev-fb.warn h5 { color: #92400E; }
    .ev-fb.info { background: rgba(79,70,229,.07);  border-color: rgba(79,70,229,.2);   } .ev-fb.info h5 { color: #3730A3; }

    /* ---------- Hover (real hover devices only) ---------- */
    @media (hover: hover) and (pointer: fine) {
        .glass-card:hover { background: rgba(255, 255, 255, 0.94); box-shadow: var(--glass-shadow-hover); transform: translateY(-2px); border-color: rgba(234, 88, 12, 0.22); }
        .btn-action-primary:hover { background: linear-gradient(135deg, #EA580C 0%, #9A3412 100%); box-shadow: 0 10px 22px rgba(234, 88, 12, 0.42); transform: translateY(-1.5px); }
        .btn-action-secondary:hover { background: #fff; color: var(--ws-orange) !important; border-color: rgba(234, 88, 12, 0.35); box-shadow: 0 6px 16px rgba(234, 88, 12, 0.14); transform: translateY(-1.5px); }
        .glass-table tbody tr:hover td { background: var(--ws-orange-bg); }
        .email-link:hover, .mentor-contact a:hover { color: var(--ws-orange); }
        .ev-card { transition: box-shadow .25s, transform .25s; }
        .ev-card:hover { box-shadow: 0 16px 30px -14px rgba(234, 88, 12, 0.28); transform: translateY(-1px); }
        .ev-link:hover { background: #fff; }
    }

    /* ---------- Tablet ---------- */
    @media (max-width: 1000px) {
        .glass-table th, .glass-table td { padding: 12px 12px; }
        .glass-table col.c-student { width: 30%; }
        .glass-table col.c-roll { width: 18%; }
        .glass-table col.c-email { width: 31%; }
        .glass-table col.c-role { width: 21%; }
        .ev-info { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        .ev-info .ev-tile:last-child { grid-column: 1 / -1; }
    }

    /* ---------- Phones ---------- */
    @media (max-width: 720px) {
        .glass-card { -webkit-backdrop-filter: blur(10px); backdrop-filter: blur(10px); border-radius: 18px; }

        .ws-hero { padding: 20px 16px; margin-bottom: 16px; }
        .hero-grid { gap: 16px; }
        .hero-main { flex-basis: 100%; }
        .hero-badges { gap: 6px; margin-bottom: 12px; }
        [class^="badge-soft-"] { font-size: 0.7rem; padding: 4px 10px; white-space: normal; }
        .hero-title { font-size: 1.4rem; margin-bottom: 10px; }
        .hero-meta { flex-direction: column; align-items: flex-start; gap: 4px; font-size: 0.86rem; }
        .hero-meta .sep { display: none; }

        /* primary action full width, two secondary side by side */
        .hero-actions { width: 100%; display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; }
        .hero-actions .btn-action-primary { grid-column: 1 / -1; min-height: 50px; }
        .hero-actions .btn-action-secondary { min-height: 48px; padding: 8px 10px; font-size: 0.8rem; flex-direction: column; gap: 4px; }

        .cycle-box { margin-top: 16px; padding: 14px; }
        .cycle-dates { font-size: 0.72rem; }

        .detail-grid { grid-template-columns: minmax(0, 1fr); gap: 14px; margin-bottom: 14px; }
        .detail-card, .roster-card { padding: 18px 14px; }
        .card-head { margin-bottom: 14px; padding-bottom: 10px; }
        .card-head h3 { font-size: 1.05rem; }
        .inset-box { padding: 14px; }
        .abstract-text { font-size: 0.9rem; line-height: 1.65; }
        .abstract-text.is-clamped { max-height: 11.5em; overflow: hidden; -webkit-mask-image: linear-gradient(#000 70%, transparent); mask-image: linear-gradient(#000 70%, transparent); }
        .abstract-toggle.show { display: block; }

        .mentor-row { gap: 12px; }
        .mentor-avatar { width: 52px; height: 52px; font-size: 1.3rem; border-radius: 14px; }
        .mentor-name { font-size: 1.05rem; }
        .info-grid { gap: 10px; }
        .mentor-actions { display: flex; }

        .roster-head h3 { font-size: 1.1rem; }
        .roster-head .hint { font-size: 0.8rem; }

        /* ---- Squad roster: table -> member cards ---- */
        .roster-wrap { border: none; background: transparent; border-radius: 0; overflow: visible; }
        .glass-table, .glass-table tbody, .glass-table tr, .glass-table td { display: block; width: 100%; }
        .glass-table colgroup, .glass-table thead { display: none; }
        .glass-table tbody { display: flex; flex-direction: column; gap: 10px; }
        .glass-table tr {
            display: grid; grid-template-columns: minmax(0, 1fr) auto; grid-template-areas: "student role" "roll roll" "email email";
            gap: 0 10px; align-items: center;
            background: #fff; border: 1px solid var(--glass-subtle-border); border-radius: 16px;
            padding: 12px 14px; box-shadow: 0 4px 14px -6px rgba(24, 24, 27, 0.1);
        }
        .glass-table tr.is-leader { border-color: rgba(234, 88, 12, 0.4); background: #FFFBF7; }
        .glass-table td { padding: 0; border: none; font-size: 0.88rem; }
        .glass-table td.c-student { grid-area: student; padding-bottom: 10px; }
        .glass-table td.c-role { grid-area: role; padding-bottom: 10px; justify-self: end; align-self: start; }
        .glass-table td.c-roll { grid-area: roll; }
        .glass-table td.c-email { grid-area: email; }
        .glass-table td.c-roll, .glass-table td.c-email {
            display: flex; justify-content: space-between; align-items: center; gap: 12px;
            padding: 9px 0; border-top: 1px dashed rgba(228, 228, 231, 0.95); text-align: right;
        }
        .glass-table td.c-roll::before, .glass-table td.c-email::before {
            content: attr(data-label); flex-shrink: 0; text-align: left;
            font-size: 0.66rem; font-weight: 800; text-transform: uppercase; letter-spacing: 0.06em; color: var(--ws-muted);
        }
        .glass-table td.c-email .email-link { overflow-wrap: anywhere; word-break: break-word; color: var(--ws-orange-dark); font-weight: 600; }
        .member-avatar { width: 40px; height: 40px; }

        .no-project { padding: 40px 12px; margin: 16px auto; }

        /* ---- Evaluator section on phones ---- */
        .ev-section { margin-top: 14px; padding: 18px 14px; }
        .ev-summary { grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 8px; margin-bottom: 16px; }
        .ev-stat { flex-direction: column; align-items: flex-start; gap: 8px; padding: 12px 10px; border-radius: 14px; }
        .ev-stat-ico { width: 34px; height: 34px; border-radius: 10px; }
        .ev-stat-ico svg { width: 17px; height: 17px; }
        .ev-stat b { font-size: 1.15rem; }
        .ev-stat span { font-size: 0.7rem; }
        .ev-list { gap: 14px; }
        .ev-card { padding: 16px 14px 18px 18px; border-radius: 16px; }
        .ev-head { flex-direction: column; align-items: stretch; gap: 14px; }
        .ev-head-main { flex-basis: auto; }
        .ev-title { font-size: 1.1rem; }
        .ev-score { width: 100%; padding: 12px 14px; gap: 14px; }
        .ev-ring { --size: 70px; }
        .ev-ring::before { inset: 7px; }
        .ev-score-txt { flex: 1; }
        .ev-score-txt b { font-size: 1.45rem; }
        .ev-pendingbox { width: 100%; }
        .ev-info { grid-template-columns: minmax(0, 1fr); gap: 10px; margin-top: 14px; }
        .ev-info .ev-tile:last-child { grid-column: auto; }
        .ev-sub { margin: 18px 0 10px; }
        .ev-criteria, .ev-feedback { grid-template-columns: minmax(0, 1fr); gap: 10px; }
        .ev-crit { padding: 13px; }
        .ev-link { width: 100%; justify-content: center; min-height: 44px; }
    }

    @media (max-width: 400px) {
        .info-grid { grid-template-columns: minmax(0, 1fr); }
        .hero-actions { grid-template-columns: minmax(0, 1fr); }
        .hero-actions .btn-action-secondary { flex-direction: row; font-size: 0.86rem; }
        .glass-table tr { grid-template-columns: minmax(0, 1fr); grid-template-areas: "student" "role" "roll" "email"; }
        .glass-table td.c-role { justify-self: start; padding-bottom: 10px; margin-top: -4px; }
        .glass-table td.c-student { padding-bottom: 8px; }

        .ev-summary { grid-template-columns: minmax(0, 1fr); }
        .ev-stat { flex-direction: row; align-items: center; gap: 12px; }
        .ev-stat span { font-size: 0.78rem; margin-top: 2px; }
        .ev-score { flex-direction: column; align-items: flex-start; }
        .ev-ring { --size: 84px; }
    }

    @media (prefers-reduced-motion: reduce) {
        * { transition-duration: 0.01ms !important; }
    }
</style>

<div class="workspace-container">
    <?php if (!$project): ?>
        <div class="glass-card no-project">
            <div class="no-project-icon">
                <svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="#EA580C" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
                    <polyline points="14 2 14 8 20 8"></polyline>
                    <line x1="16" y1="13" x2="8" y2="13"></line>
                    <line x1="16" y1="17" x2="8" y2="17"></line>
                </svg>
            </div>
            <h3 class="workspace-header-title" style="font-size: 1.5rem; margin-bottom: 10px;">No Active Project Workspace</h3>
            <p style="color: var(--ws-muted); font-size: 0.96rem; max-width: 440px; margin: 0 auto 24px; line-height: 1.55;">
                You haven't initiated an approved capstone proposal for this cycle. Complete your team submission to unlock workspace analytics and deliverables.
            </p>
            <a href="proposal.php" class="btn-action-primary">
                <span>Submit Project Proposal</span>
                <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M14 5l7 7m0 0l-7 7m7-7H3"/></svg>
            </a>
        </div>
    <?php else: ?>
        <!-- Top Project Showcase Banner -->
        <div class="glass-card ws-hero">
            <div class="hero-grid">
                <div class="hero-main">
                    <div class="hero-badges">
                        <span class="badge-soft-cyan"><?= $e($project['project_code']) ?></span>
                        <span class="<?= $healthClass ?>"><?= $e($healthStatus) ?></span>
                        <span class="badge-soft-indigo"><?= $e($project['dept_name']) ?></span>
                        <span class="badge-soft-slate">Team: <?= $e($project['team_name']) ?></span>
                    </div>

                    <h2 class="workspace-header-title hero-title"><?= $e($project['title']) ?></h2>

                    <div class="hero-meta">
                        <div>Academic Cycle: <strong><?= $e($project['cycle_name']) ?></strong></div>
                        <div class="sep"></div>
                        <div>Specialization Domain: <strong><?= $e($project['domain'] ?? 'General Engineering') ?></strong></div>
                    </div>
                </div>

                <!-- Navigation Portal Triggers -->
                <div class="hero-actions">
                    <a href="milestones.php" class="btn-action-primary">
                        <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4"/></svg>
                        <span>Milestones &amp; Tasks</span>
                    </a>
                    <a href="documents.php" class="btn-action-secondary">
                        <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12"/></svg>
                        <span>Upload Deliverables</span>
                    </a>
                    <a href="final_submission.php" class="btn-action-secondary is-accent">
                        <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                        <span>Defense Submission</span>
                    </a>
                </div>
            </div>

            <?php if ($cycleStartTs && $cycleEndTs): ?>
                <div class="cycle-box">
                    <div class="cycle-top">
                        <span class="cycle-label">Academic Cycle Timeline</span>
                        <?php if ($cycleDaysLeft !== null): ?>
                            <span class="cycle-left"><?= $cyclePct ?>% elapsed &bull; <?= $cycleDaysLeft ?> day<?= $cycleDaysLeft === 1 ? '' : 's' ?> left</span>
                        <?php endif; ?>
                    </div>
                    <div class="cycle-track" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= $cyclePct ?>" aria-label="Academic cycle progress">
                        <div class="cycle-fill" style="width: <?= $cyclePct ?>%;"></div>
                    </div>
                    <div class="cycle-dates">
                        <span>Start: <strong><?= $e(date('M d, Y', $cycleStartTs)) ?></strong></span>
                        <span style="text-align:right;">End: <strong><?= $e(date('M d, Y', $cycleEndTs)) ?></strong></span>
                    </div>
                </div>
            <?php endif; ?>
        </div>

        <!-- Details Grid: Abstract & Guide Breakdown -->
        <div class="detail-grid">
            <!-- Abstract Card -->
            <div class="glass-card detail-card">
                <div class="card-head">
                    <h3 class="workspace-header-title">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#EA580C" stroke-width="2" aria-hidden="true"><path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"></path><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"></path></svg>
                        Executive Abstract
                    </h3>
                    <span class="hint">Approved Specification</span>
                </div>
                <div class="inset-box">
                    <div class="abstract-text" id="abstractText"><?= nl2br($e($project['abstract'] ?? '')) ?></div>
                </div>
                <button type="button" class="abstract-toggle" id="abstractToggle" aria-expanded="false" aria-controls="abstractText">Read full abstract</button>
            </div>

            <!-- Mentor Card -->
            <div class="glass-card detail-card">
                <div class="card-head">
                    <h3 class="workspace-header-title">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#4f46e5" stroke-width="2" aria-hidden="true"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path><circle cx="12" cy="7" r="4"></circle></svg>
                        Faculty Mentor Guidance
                    </h3>
                    <span class="hint">Institutional Oversight</span>
                </div>

                <?php if ($guide): ?>
                    <div class="mentor-row">
                        <div class="mentor-avatar"><?= $e($initial((string)$guide['full_name'])) ?></div>
                        <div style="flex:1;">
                            <h4 class="mentor-name"><?= $e($guide['full_name']) ?></h4>
                            <div class="mentor-role"><?= $e($guide['designation'] ?? 'Project Guide') ?></div>
                            <div class="mentor-contact">
                                <a href="mailto:<?= $e($guide['email']) ?>"><?= $e($guide['email']) ?></a>
                                <?php if (!empty($guide['phone'])): ?>
                                    <?php
                                        $maskedPhoneCount = 0;
                                        $maskedPhone = (string)preg_replace_callback('/\d/', static function (array $m) use (&$maskedPhoneCount): string {
                                            return (++$maskedPhoneCount <= 6) ? 'X' : $m[0];
                                        }, (string)$guide['phone']);
                                    ?>
                                    &bull; <a href="tel:<?= $e(preg_replace('/[^0-9+]/', '', (string)$guide['phone'])) ?>"><?= $e($maskedPhone) ?></a>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>

                    <div class="inset-box info-grid">
                        <div>
                            <span class="info-label">Domain Focus</span>
                            <span class="info-val"><?= $e($guide['specialization'] ?? 'Computer Systems') ?></span>
                        </div>
                        <div>
                            <span class="info-label">Allocated Date</span>
                            <span class="info-val"><?= $e(date('M d, Y', strtotime((string)$guide['allocated_at']))) ?></span>
                        </div>
                    </div>

                    <!-- Quick contact (phones) -->
                    <div class="mentor-actions">
                        <a href="mailto:<?= $e($guide['email']) ?>" class="btn-action-secondary is-accent">
                            <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/></svg>
                            <span>Email</span>
                        </a>
                        <?php if (!empty($guide['phone'])): ?>
                            <a href="tel:<?= $e(preg_replace('/[^0-9+]/', '', (string)$guide['phone'])) ?>" class="btn-action-secondary">
                                <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 5a2 2 0 012-2h3.28a1 1 0 01.95.68l1.5 4.49a1 1 0 01-.5 1.21l-2.26 1.13a11.04 11.04 0 005.52 5.52l1.13-2.26a1 1 0 011.21-.5l4.49 1.5a1 1 0 01.68.95V19a2 2 0 01-2 2h-1C9.72 21 3 14.28 3 6V5z"/></svg>
                                <span>Call</span>
                            </a>
                        <?php endif; ?>
                    </div>
                <?php else: ?>
                    <div class="empty-box">
                        <svg width="36" height="36" viewBox="0 0 24 24" fill="none" stroke="#A1A1AA" stroke-width="1.5" style="margin: 0 auto 10px; display: block;" aria-hidden="true"><circle cx="12" cy="12" r="10"></circle><polyline points="12 6 12 12 14 14"></polyline></svg>
                        <p>Faculty mentor allocation is currently being finalized by the department coordinator.</p>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- Team Roster Section -->
        <div class="glass-card roster-card">
            <div class="roster-head">
                <div style="flex:1 1 260px;">
                    <h3 class="workspace-header-title">Engineering Squad Roster</h3>
                    <span class="hint">Active collaborators on project <?= $e($project['project_code']) ?></span>
                </div>
                <span class="badge-soft-cyan"><?= count($members) ?> Enrolled Student<?= count($members) === 1 ? '' : 's' ?></span>
            </div>

            <div class="roster-wrap">
                <table class="glass-table">
                    <colgroup>
                        <col class="c-student"><col class="c-roll"><col class="c-email"><col class="c-role">
                    </colgroup>
                    <thead>
                        <tr>
                            <th scope="col">Student Collaborator</th>
                            <th scope="col">Roll Number</th>
                            <th scope="col">University Email</th>
                            <th scope="col">Project Responsibility</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($members as $m): ?>
                            <?php
                                $isLeader = ($m['role_in_team'] ?? '') === 'leader';
                                $isMe = (int)($m['user_id'] ?? 0) === (int)$studentId;
                            ?>
                            <tr class="<?= $isLeader ? 'is-leader' : '' ?>">
                                <td class="c-student">
                                    <div class="member-cell">
                                        <div class="member-avatar <?= $isLeader ? 'leader' : '' ?>"><?= $e($initial((string)$m['full_name'])) ?></div>
                                        <span class="member-name"><?= $e($m['full_name']) ?><?php if ($isMe): ?><span class="you-tag">You</span><?php endif; ?></span>
                                    </div>
                                </td>
                                <td class="c-roll" data-label="Roll No.">
                                    <span class="roll-chip"><?= $e($m['roll_number'] ?? 'N/A') ?></span>
                                </td>
                                <td class="c-email" data-label="Email">
                                    <a class="email-link" href="mailto:<?= $e($m['email']) ?>"><?= $e($m['email']) ?></a>
                                </td>
                                <td class="c-role">
                                    <?php if ($isLeader): ?>
                                        <span class="badge-soft-indigo">
                                            <svg width="12" height="12" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 2l3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01L12 2z"/></svg>
                                            Team Leader
                                        </span>
                                    <?php else: ?>
                                        <span class="badge-soft-slate">Core Member</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Evaluation Scores & Feedback Section (redesigned) -->
        <?php if (!empty($evaluations)): ?>
            <div class="glass-card ev-section">
                <div class="card-head">
                    <h3 class="workspace-header-title">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#EA580C" stroke-width="2" aria-hidden="true"><path d="M9 11l3 3L22 4"></path><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"></path></svg>
                        Evaluator Scores &amp; Review Details
                    </h3>
                    <span class="hint"><?= $evTotal ?> Review<?= $evTotal === 1 ? '' : 's' ?></span>
                </div>

                <!-- Summary strip -->
                <div class="ev-summary">
                    <div class="ev-stat">
                        <div class="ev-stat-ico ev-ico-orange" aria-hidden="true">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 11h18"/></svg>
                        </div>
                        <div><b><?= $evTotal ?></b><span>Review rounds</span></div>
                    </div>
                    <div class="ev-stat">
                        <div class="ev-stat-ico ev-ico-green" aria-hidden="true">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12l5 5 9-10"/></svg>
                        </div>
                        <div><b><?= $evDone ?> / <?= $evTotal ?></b><span>Evaluated</span></div>
                    </div>
                    <div class="ev-stat">
                        <div class="ev-stat-ico ev-ico-indigo" aria-hidden="true">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 17l6-6 4 4 8-8"/><path d="M14 7h7v7"/></svg>
                        </div>
                        <div><b><?= $evAvg !== null ? $evAvg . '%' : '-' ?></b><span>Average score</span></div>
                    </div>
                </div>

                <div class="ev-list">
                    <?php foreach ($evaluations as $ev): ?>
                        <?php
                            $evalId = (int)($ev['evaluation_id'] ?? 0);
                            $criteriaScores = $evalId > 0 ? ($scoresByEval[$evalId] ?? []) : [];
                            $isScored = $evalId > 0 && $ev['total_score'] !== null;
                            $maxTotal = max(1.0, (float)($ev['max_total_marks'] ?? 100));
                            $totalScoreVal = (float)($ev['total_score'] ?? 0);
                            $scorePct = $isScored ? (int)max(0, min(100, round(($totalScoreVal / $maxTotal) * 100))) : 0;
                            $cardTier = $isScored ? $tier($scorePct) : '';
                            $schedTs = !empty($ev['scheduled_datetime']) ? strtotime((string)$ev['scheduled_datetime']) : false;
                            $subTs = !empty($ev['submitted_at']) ? strtotime((string)$ev['submitted_at']) : false;
                            $venueRaw = trim((string)($ev['venue'] ?? ''));
                            $isVenueUrl = $venueRaw !== '' && (bool)preg_match('/^https?:\/\/\S+$/i', $venueRaw);
                        ?>
                        <article class="ev-card <?= $isScored ? $cardTier : 'is-pending' ?>">
                            <div class="ev-head">
                                <div class="ev-head-main">
                                    <div class="ev-title-row">
                                        <h4 class="ev-title"><?= $e($ev['round_name']) ?></h4>
                                        <?php if ($isScored): ?>
                                            <span class="badge-soft-emerald">Evaluated</span>
                                        <?php else: ?>
                                            <span class="badge-soft-amber">Scheduled</span>
                                        <?php endif; ?>
                                    </div>
                                    <?php if ($isScored && $subTs): ?>
                                        <div class="ev-submitted">Submitted on <?= $e(date('M d, Y', $subTs)) ?></div>
                                    <?php endif; ?>
                                </div>

                                <?php if ($isScored): ?>
                                    <div class="ev-score">
                                        <div class="ev-ring" style="--p: <?= $scorePct ?>;" role="img" aria-label="Scored <?= $scorePct ?> percent"><span><?= $scorePct ?>%</span></div>
                                        <div class="ev-score-txt">
                                            <small>Total Score</small>
                                            <b><?= $e($num($ev['total_score'])) ?> <em>/ <?= $e($num($ev['max_total_marks'])) ?></em></b>
                                        </div>
                                    </div>
                                <?php else: ?>
                                    <div class="ev-pendingbox">
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>
                                        Pending Evaluation
                                    </div>
                                <?php endif; ?>
                            </div>

                            <!-- Info tiles -->
                            <div class="ev-info">
                                <div class="ev-tile">
                                    <div class="ev-tile-ico" aria-hidden="true"><?= $e($initial((string)$ev['evaluator_name'])) ?></div>
                                    <div>
                                        <span class="ev-tile-lbl">Evaluator</span>
                                        <span class="ev-tile-val"><?= $e($ev['evaluator_name']) ?></span>
                                    </div>
                                </div>

                                <?php if ($schedTs): ?>
                                    <div class="ev-tile">
                                        <div class="ev-tile-ico" aria-hidden="true">
                                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 11h18"/></svg>
                                        </div>
                                        <div>
                                            <span class="ev-tile-lbl">Date &amp; Time</span>
                                            <span class="ev-tile-val"><?= $e(date('D, M d, Y', $schedTs)) ?><small><?= $e(date('h:i A', $schedTs)) ?></small></span>
                                        </div>
                                    </div>
                                <?php endif; ?>

                                <?php if ($venueRaw !== ''): ?>
                                    <div class="ev-tile">
                                        <div class="ev-tile-ico" aria-hidden="true">
                                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 21s-7-6.2-7-11.5A7 7 0 0 1 19 9.5C19 14.8 12 21 12 21z"/><circle cx="12" cy="9.5" r="2.5"/></svg>
                                        </div>
                                        <div>
                                            <span class="ev-tile-lbl">Venue</span>
                                            <?php if ($isVenueUrl): ?>
                                                <a class="ev-link" href="<?= $e($venueRaw) ?>" target="_blank" rel="noopener noreferrer">
                                                    Open meeting link
                                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M7 17L17 7M8 7h9v9"/></svg>
                                                </a>
                                                <span class="ev-url"><?= $e($venueRaw) ?></span>
                                            <?php else: ?>
                                                <span class="ev-tile-val"><?= $e($venueRaw) ?></span>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                <?php endif; ?>
                            </div>

                            <?php if ($isScored): ?>
                                <?php if (!empty($criteriaScores)): ?>
                                    <div class="ev-sub">Criteria breakdown</div>
                                    <div class="ev-criteria">
                                        <?php foreach ($criteriaScores as $cs): ?>
                                            <?php
                                                $cMax = max(1.0, (float)($cs['max_marks'] ?? 10));
                                                $cPct = (int)max(0, min(100, round(((float)$cs['awarded_marks'] / $cMax) * 100)));
                                            ?>
                                            <div class="ev-crit <?= $tier($cPct) ?>">
                                                <div class="ev-crit-top">
                                                    <span class="ev-crit-name"><?= $e($cs['criterion_name']) ?></span>
                                                    <span class="ev-crit-marks"><?= $e($num($cs['awarded_marks'])) ?> <em>/ <?= $e($num($cs['max_marks'])) ?></em></span>
                                                </div>
                                                <div class="ev-bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= $cPct ?>"><span style="width: <?= $cPct ?>%;"></span></div>
                                                <?php if (!empty($cs['remarks'])): ?>
                                                    <div class="ev-remark"><?= $e($cs['remarks']) ?></div>
                                                <?php endif; ?>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                <?php endif; ?>

                                <?php if (!empty($ev['strengths']) || !empty($ev['weaknesses']) || !empty($ev['recommendations'])): ?>
                                    <div class="ev-sub">Evaluator feedback</div>
                                    <div class="ev-feedback">
                                        <?php if (!empty($ev['strengths'])): ?>
                                            <div class="ev-fb good">
                                                <h5>
                                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12l5 5 9-10"/></svg>
                                                    Strengths
                                                </h5>
                                                <p><?= $e($ev['strengths']) ?></p>
                                            </div>
                                        <?php endif; ?>
                                        <?php if (!empty($ev['weaknesses'])): ?>
                                            <div class="ev-fb warn">
                                                <h5>
                                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 4l9 16H3z"/><path d="M12 10v4M12 17h.01"/></svg>
                                                    Areas to Improve
                                                </h5>
                                                <p><?= $e($ev['weaknesses']) ?></p>
                                            </div>
                                        <?php endif; ?>
                                        <?php if (!empty($ev['recommendations'])): ?>
                                            <div class="ev-fb info">
                                                <h5>
                                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 18h6M10 21h4"/><path d="M12 3a6 6 0 0 0-4 10.5c.7.7 1 1.4 1 2.5h6c0-1.1.3-1.8 1-2.5A6 6 0 0 0 12 3z"/></svg>
                                                    Recommendations
                                                </h5>
                                                <p><?= $e($ev['recommendations']) ?></p>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                <?php endif; ?>
                            <?php endif; ?>
                        </article>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    'use strict';

    /* Collapse long abstracts on phones with a "Read full abstract" toggle */
    var text = document.getElementById('abstractText');
    var btn = document.getElementById('abstractToggle');
    if (!text || !btn) { return; }
    var mq = window.matchMedia('(max-width: 720px)');

    function setup() {
        text.classList.remove('is-clamped');
        btn.classList.remove('show');
        btn.setAttribute('aria-expanded', 'false');
        btn.textContent = 'Read full abstract';
        if (!mq.matches) { return; }
        text.classList.add('is-clamped');
        if (text.scrollHeight > text.clientHeight + 4) {
            btn.classList.add('show');
        } else {
            text.classList.remove('is-clamped');
        }
    }

    btn.addEventListener('click', function () {
        var open = text.classList.toggle('is-clamped') === false;
        btn.setAttribute('aria-expanded', open ? 'true' : 'false');
        btn.textContent = open ? 'Show less' : 'Read full abstract';
    });

    if (mq.addEventListener) { mq.addEventListener('change', setup); } else if (mq.addListener) { mq.addListener(setup); }
    setup();
});
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>