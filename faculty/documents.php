<?php
/**
 * Capstone Nexus - Faculty Document Inspection & Download (faculty/documents.php)
 * Module 7: Review version-controlled documentation, SRS, architecture charts, and reports.
 *
 * Mobile-first responsive build (Android Chrome tuned):
 * - Summary tiles, live search, category filter chips
 * - Document table collapses into cards on phones (file-type badge, labelled rows)
 * - View (opens in a new tab) + Download actions side by side, 48px touch targets
 * - Light-theme colours, 16px search input, safe-area aware
 */

declare(strict_types=1);

$pageTitle = 'Project Documents';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../config/database.php';

use CapstoneNexus\Auth\Auth;
use CapstoneNexus\Config\Database;
use CapstoneNexus\Utils\Functions;

Auth::requireRole('faculty');
require_once __DIR__ . '/../includes/header.php';

$guideId = Auth::id();
$documents = [];
$error = null;

try {
    $pdo = Database::getConnection();

    // NOTE: dv.id (the VERSION id) is required by the download/view handler,
    // not d.id (the document id).
    $stmt = $pdo->prepare("
        SELECT d.id, d.title, d.category, d.current_version, d.updated_at,
               p.project_code, p.title as project_title, t.team_name,
               dv.id as version_id, dv.original_filename, dv.file_size_bytes, dv.mime_type, dv.uploaded_at,
               u.full_name as uploaded_by_name
        FROM documents d
        JOIN projects p ON d.project_id = p.id
        JOIN teams t ON p.team_id = t.id
        JOIN guide_allocations ga ON p.id = ga.project_id
        JOIN document_versions dv ON d.id = dv.document_id AND dv.version_number = d.current_version
        JOIN users u ON dv.uploaded_by_user_id = u.id
        WHERE ga.faculty_id = :fid AND ga.status = 'active'
        ORDER BY d.updated_at DESC
    ");
    $stmt->execute([':fid' => $guideId]);
    $documents = $stmt->fetchAll();

} catch (\Throwable $e) {
    error_log("Faculty documents error: " . $e->getMessage());
    $error = 'Service unavailable: Unable to load project documents right now. Please try again.';
}

// Derived values
$e = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$prettyCat = static fn(string $c): string => ucwords(str_replace('_', ' ', $c));

$totalDocs = count($documents);
$teamSet = [];
$catCounts = [];
foreach ($documents as $d) {
    $teamSet[$d['project_code']] = true;
    $catCounts[$d['category']] = ($catCounts[$d['category']] ?? 0) + 1;
}
arsort($catCounts);
$teamCount = count($teamSet);
$latest = $totalDocs > 0 ? date('M d, Y', strtotime((string)$documents[0]['updated_at'])) : '—';
?>
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#f0f9ff">

<style>
    /* Faculty Documents: Light Glass, Mobile-first (scoped under .fd-page) */
    .fd-page {
        --fd-glass: rgba(255, 255, 255, 0.86);
        --fd-border: rgba(255, 255, 255, 0.95);
        --fd-line: rgba(186, 230, 253, 0.7);
        --fd-heading: #0f172a;
        --fd-body: #475569;
        --fd-muted: #64748b;
        --fd-primary: #EA580C;
        --fd-primary-dark: #C2410C;
        --fd-sky: #38bdf8;
        --fd-indigo: #6366f1;
        --fd-emerald: #059669;
        --fd-amber: #d97706;
        --fd-rose: #e11d48;
        --fd-shadow: 0 20px 45px -12px rgba(14, 165, 233, 0.14), 0 0 0 1px rgba(255, 255, 255, 0.95);
        --fd-shadow-sm: 0 4px 16px -2px rgba(14, 165, 233, 0.1);

        max-width: 1240px;
        width: 100%;
        margin: 0 auto;
        font-family: 'Inter', -apple-system, BlinkMacSystemFont, 'Roboto', sans-serif;
        color: var(--fd-body);
        padding-bottom: calc(2.5rem + env(safe-area-inset-bottom, 0px));
        overflow-wrap: anywhere;
        -webkit-text-size-adjust: 100%;
        text-size-adjust: 100%;
        -webkit-tap-highlight-color: transparent;
    }
    .fd-page, .fd-page *, .fd-page *::before, .fd-page *::after { box-sizing: border-box; }
    .fd-page a, .fd-page button, .fd-page input { touch-action: manipulation; }

    .fd-alert {
        display: flex; align-items: flex-start; gap: 12px; margin-bottom: 18px; padding: 14px 16px;
        border-radius: 16px; background: var(--fd-glass); border: 1px solid var(--fd-border);
        border-left: 5px solid var(--fd-rose); color: var(--fd-rose);
        box-shadow: var(--fd-shadow-sm); font-size: 0.92rem; font-weight: 600; line-height: 1.45;
    }
    .fd-alert svg { flex-shrink: 0; margin-top: 1px; }

    /* Hero */
    .fd-hero {
        position: relative; overflow: hidden;
        background: var(--fd-glass); backdrop-filter: blur(26px); -webkit-backdrop-filter: blur(26px);
        border: 1px solid var(--fd-border); border-radius: 24px;
        padding: 28px 32px; box-shadow: var(--fd-shadow); margin-bottom: 20px;
    }
    .fd-hero::before, .fd-card::before {
        content: ''; position: absolute; top: 0; left: 0; right: 0; height: 3px;
        background: linear-gradient(90deg, #EA580C, #38bdf8, #6366f1);
    }
    .fd-title {
        font-family: var(--font-app, 'Outfit', 'Inter', sans-serif);
        font-size: clamp(1.35rem, 5.6vw, 1.9rem); font-weight: 800; letter-spacing: -0.03em;
        line-height: 1.2; color: var(--fd-heading); margin: 0 0 6px;
    }
    .fd-desc { margin: 0; font-size: clamp(0.88rem, 3.5vw, 0.95rem); line-height: 1.55; color: var(--fd-muted); }

    .fd-stats { display: grid; grid-template-columns: repeat(3, 1fr); gap: 14px; margin-top: 20px; }
    .fd-stat { background: #fff; border: 1px solid var(--fd-line); border-top: 3px solid var(--fd-sky); border-radius: 18px; padding: 14px 16px; box-shadow: var(--fd-shadow-sm); min-width: 0; }
    .fd-stat.teams { border-top-color: var(--fd-indigo); }
    .fd-stat.latest { border-top-color: var(--fd-emerald); }
    .fd-stat-label { display: block; font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: 0.68rem; font-weight: 700; letter-spacing: 0.07em; text-transform: uppercase; color: var(--fd-muted); }
    .fd-stat-value { display: block; margin-top: 4px; font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: clamp(1.15rem, 5vw, 1.7rem); font-weight: 800; line-height: 1.15; color: var(--fd-heading); }
    .fd-stat.teams .fd-stat-value { color: var(--fd-indigo); }
    .fd-stat.latest .fd-stat-value { color: var(--fd-emerald); }

    /* Card */
    .fd-card {
        position: relative; overflow: hidden;
        background: var(--fd-glass); backdrop-filter: blur(24px); -webkit-backdrop-filter: blur(24px);
        border: 1px solid var(--fd-border); border-radius: 24px;
        padding: 26px 28px; box-shadow: var(--fd-shadow);
    }
    .fd-card-head { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 12px 16px; margin-bottom: 14px; }
    .fd-card-title {
        margin: 0; min-width: 0; font-family: var(--font-app, 'Outfit', 'Inter', sans-serif);
        font-size: clamp(1.05rem, 4.6vw, 1.3rem); font-weight: 800; letter-spacing: -0.01em; color: var(--fd-heading);
    }

    /* Search + filters */
    .fd-search { position: relative; flex: 0 1 340px; min-width: 0; }
    .fd-search svg { position: absolute; left: 14px; top: 50%; transform: translateY(-50%); color: var(--fd-muted); pointer-events: none; }
    .fd-search input {
        width: 100%; min-height: 46px; padding: 0 14px 0 42px; font-size: 16px; font-family: 'Inter', sans-serif; color: var(--fd-heading);
        background: rgba(248, 250, 252, 0.95); border: 1px solid rgba(186, 230, 253, 0.9); border-radius: 14px;
        transition: border-color 0.2s ease, box-shadow 0.2s ease, background 0.2s ease;
    }
    .fd-search input:focus { outline: none; background: #fff; border-color: var(--fd-primary); box-shadow: 0 0 0 3px rgba(234, 88, 12, 0.16); }

    .fd-filters { display: flex; gap: 8px; margin-bottom: 18px; overflow-x: auto; -webkit-overflow-scrolling: touch; scrollbar-width: none; padding-bottom: 2px; }
    .fd-filters::-webkit-scrollbar { display: none; }
    .fd-filter {
        flex: 0 0 auto; display: inline-flex; align-items: center; gap: 8px; min-height: 42px; padding: 0 15px;
        border-radius: 100px; cursor: pointer; font-family: var(--font-app, 'Outfit', 'Inter', sans-serif);
        font-size: 0.82rem; font-weight: 700; color: var(--fd-muted); background: #fff; border: 1px solid var(--fd-line);
        transition: all 0.2s ease; user-select: none; -webkit-user-select: none; white-space: nowrap;
    }
    .fd-filter .n { font-size: 0.72rem; padding: 3px 8px; border-radius: 100px; background: rgba(100, 116, 139, 0.12); color: var(--fd-muted); line-height: 1; }
    .fd-filter.active { color: #fff; border-color: transparent; background: linear-gradient(135deg, #EA580C, #C2410C); box-shadow: 0 4px 12px rgba(234, 88, 12, 0.3); }
    .fd-filter.active .n { background: rgba(255, 255, 255, 0.25); color: #fff; }
    .fd-filter:focus-visible, .fd-btn:focus-visible { outline: 3px solid rgba(56, 189, 248, 0.65); outline-offset: 2px; }

    /* Table (tablet / desktop) */
    .fd-table-wrap { width: 100%; overflow-x: auto; -webkit-overflow-scrolling: touch; border-radius: 16px; border: 1px solid var(--fd-line); background: #fff; }
    .fd-table { width: 100%; border-collapse: collapse; text-align: left; }
    .fd-table th {
        background: rgba(240, 246, 255, 0.75); font-family: var(--font-app, 'Outfit', 'Inter', sans-serif);
        font-size: 0.72rem; font-weight: 700; letter-spacing: 0.06em; text-transform: uppercase; color: var(--fd-muted);
        padding: 13px 16px; border-bottom: 1px solid var(--fd-line); white-space: nowrap;
    }
    .fd-table td { padding: 15px 16px; border-bottom: 1px solid var(--fd-line); vertical-align: middle; font-size: 0.9rem; color: var(--fd-body); }
    .fd-table tbody tr:last-child td { border-bottom: none; }
    @media (hover: hover) { .fd-table tbody tr:hover td { background: rgba(234, 88, 12, 0.03); } }

    .fd-doc { display: flex; align-items: center; gap: 12px; min-width: 0; }
    .fd-ext {
        flex: 0 0 auto; width: 44px; height: 44px; border-radius: 13px; display: flex; align-items: center; justify-content: center;
        font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: 0.68rem; font-weight: 800; letter-spacing: 0.03em;
        color: var(--fd-primary); background: rgba(234, 88, 12, 0.1); border: 1px solid rgba(234, 88, 12, 0.25);
    }
    .fd-ext.pdf { color: #dc2626; background: rgba(220, 38, 38, 0.08); border-color: rgba(220, 38, 38, 0.25); }
    .fd-ext.docx, .fd-ext.doc { color: #2563eb; background: rgba(37, 99, 235, 0.08); border-color: rgba(37, 99, 235, 0.25); }
    .fd-ext.pptx { color: #ea580c; }
    .fd-ext.zip, .fd-ext.tar, .fd-ext.gz { color: #7c3aed; background: rgba(124, 58, 237, 0.08); border-color: rgba(124, 58, 237, 0.25); }
    .fd-ext.png, .fd-ext.jpg, .fd-ext.jpeg { color: #059669; background: rgba(5, 150, 105, 0.08); border-color: rgba(5, 150, 105, 0.25); }
    .fd-doc-title { font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-weight: 800; color: var(--fd-heading); font-size: 0.96rem; line-height: 1.3; }
    .fd-doc-file { font-size: 0.76rem; color: var(--fd-muted); margin-top: 2px; font-family: ui-monospace, 'SFMono-Regular', Menlo, Consolas, monospace; }
    .fd-team { font-weight: 700; color: var(--fd-heading); line-height: 1.35; }
    .fd-code { font-size: 0.76rem; color: var(--fd-primary); font-weight: 700; margin-top: 2px; }
    .fd-size { font-weight: 600; color: var(--fd-heading); }
    .fd-date { font-size: 0.76rem; color: var(--fd-muted); margin-top: 2px; }

    .fd-badge {
        display: inline-flex; align-items: center; white-space: nowrap; line-height: 1; border-radius: 100px;
        font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-weight: 700; padding: 6px 11px;
    }
    .fd-badge.ver { font-size: 0.78rem; background: rgba(234, 88, 12, 0.1); color: var(--fd-primary); border: 1px solid rgba(234, 88, 12, 0.28); }
    .fd-badge.cat { font-size: 0.68rem; letter-spacing: 0.05em; text-transform: uppercase; }
    .cat-srs { background: rgba(99, 102, 241, 0.1); color: #4f46e5; border: 1px solid rgba(99, 102, 241, 0.28); }
    .cat-design_doc { background: rgba(234, 88, 12, 0.1); color: var(--fd-primary); border: 1px solid rgba(234, 88, 12, 0.28); }
    .cat-final_thesis { background: rgba(5, 150, 105, 0.1); color: var(--fd-emerald); border: 1px solid rgba(5, 150, 105, 0.28); }
    .cat-source_code_archive { background: rgba(217, 119, 6, 0.1); color: var(--fd-amber); border: 1px solid rgba(217, 119, 6, 0.28); }
    .cat-interim_report { background: rgba(14, 165, 233, 0.1); color: #0284c7; border: 1px solid rgba(14, 165, 233, 0.28); }
    .cat-presentation { background: rgba(219, 39, 119, 0.08); color: #be185d; border: 1px solid rgba(219, 39, 119, 0.25); }
    .cat-other { background: rgba(100, 116, 139, 0.1); color: var(--fd-muted); border: 1px solid rgba(100, 116, 139, 0.22); }

    /* Actions */
    .fd-actions { display: flex; align-items: center; justify-content: flex-end; gap: 8px; }
    .fd-btn {
        display: inline-flex; align-items: center; justify-content: center; gap: 7px; white-space: nowrap;
        min-height: 42px; padding: 0 16px; border-radius: 12px; text-decoration: none; border: 1px solid transparent;
        font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: 0.84rem; font-weight: 700;
        transition: transform 0.2s ease, box-shadow 0.2s ease, background 0.2s ease;
    }
    .fd-btn.view { color: var(--fd-primary); background: rgba(234, 88, 12, 0.08); border-color: rgba(234, 88, 12, 0.3); }
    .fd-btn.dl { color: #fff; background: linear-gradient(135deg, #EA580C, #C2410C); box-shadow: 0 4px 12px rgba(234, 88, 12, 0.3); }
    .fd-btn:active { transform: scale(0.97); }
    @media (hover: hover) {
        .fd-btn.view:hover { background: rgba(234, 88, 12, 0.16); color: var(--fd-primary-dark); }
        .fd-btn.dl:hover { transform: translateY(-1px); box-shadow: 0 8px 18px rgba(234, 88, 12, 0.42); color: #fff; }
    }

    .fd-empty { text-align: center; padding: 42px 18px; color: var(--fd-muted); font-size: 0.92rem; line-height: 1.55; }
    .fd-empty strong { display: block; color: var(--fd-heading); font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: 1.05rem; margin-bottom: 4px; }
    .fd-no-match { display: none; text-align: center; padding: 30px 16px; color: var(--fd-muted); font-size: 0.9rem; }
    .fd-hint { margin: 14px 4px 0; font-size: 0.78rem; line-height: 1.5; color: var(--fd-muted); }

    /* ============================================================
       Responsive
       ============================================================ */
    @media (max-width: 900px) {
        .fd-hero { padding: 24px 24px; }
        .fd-card { padding: 22px 20px; }
        .fd-table th, .fd-table td { padding: 12px 12px; }
    }

    @media (max-width: 720px) {
        .fd-hero, .fd-card { backdrop-filter: none; -webkit-backdrop-filter: none; background: rgba(255, 255, 255, 0.95); }
        .fd-hero { padding: 22px 16px; border-radius: 22px; margin-bottom: 14px; }
        .fd-stats { gap: 10px; margin-top: 16px; }
        .fd-stat { padding: 12px 10px; border-radius: 16px; }
        .fd-stat-label { font-size: 0.62rem; letter-spacing: 0.05em; }
        .fd-card { padding: 18px 14px; border-radius: 22px; }
        .fd-search { flex: 1 1 100%; }
        .fd-filters { margin: 0 -14px 16px; padding: 0 14px 2px; }

        /* Table -> document cards */
        .fd-table-wrap { border: none; background: transparent; overflow: visible; border-radius: 0; }
        .fd-table, .fd-table tbody, .fd-table tr, .fd-table td { display: block; width: 100%; }
        .fd-table thead { display: none; }
        .fd-table tbody { display: flex; flex-direction: column; gap: 14px; }

        .fd-table tr.fd-row {
            display: grid; grid-template-columns: 1fr auto; column-gap: 10px; align-items: start;
            background: #fff; border: 1px solid var(--fd-line); border-left: 5px solid var(--fd-sky);
            border-radius: 18px; padding: 16px 16px 14px; box-shadow: var(--fd-shadow-sm);
        }
        .fd-table td { padding: 0; border-bottom: none; }
        .fd-table td.c-doc { grid-column: 1 / -1; padding-bottom: 12px; }
        .fd-doc-title { font-size: 1rem; }

        .fd-table td.c-detail {
            grid-column: 1 / -1; display: flex; justify-content: space-between; align-items: flex-start; gap: 16px;
            padding: 10px 0; border-top: 1px dashed var(--fd-line); text-align: right;
        }
        .fd-table td.c-detail::before {
            content: attr(data-label); flex: 0 0 auto; padding-top: 3px; text-align: left;
            font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: 0.7rem; font-weight: 700;
            letter-spacing: 0.06em; text-transform: uppercase; color: var(--fd-muted);
        }
        .fd-table td.c-detail > div { min-width: 0; }
        .fd-date, .fd-code { margin-top: 1px; }

        .fd-table td.c-action { grid-column: 1 / -1; padding-top: 12px; border-top: 1px dashed var(--fd-line); }
        .fd-actions { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
        .fd-btn { width: 100%; min-height: 50px; font-size: 0.92rem; }
        .fd-table tr.fd-empty-row, .fd-table tr.fd-empty-row td { display: block; }
    }

    @media (max-width: 380px) {
        .fd-card { padding: 16px 12px; }
        .fd-stat-value { font-size: 1.05rem; }
        .fd-actions { grid-template-columns: 1fr; }
    }

    @media (prefers-reduced-motion: reduce) {
        .fd-btn, .fd-filter { transition: none; }
    }
</style>

<div class="fd-page">

    <?php if ($error): ?>
        <div class="fd-alert" role="alert">
            <svg width="22" height="22" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
            <span><?= $e($error) ?></span>
        </div>
    <?php endif; ?>

    <!-- Hero -->
    <div class="fd-hero">
        <h1 class="fd-title">Supervised Project Deliverables</h1>
        <p class="fd-desc">Inspect technical documentation and milestone deliverables uploaded by your supervised teams.</p>

        <div class="fd-stats">
            <div class="fd-stat">
                <span class="fd-stat-label">Documents</span>
                <span class="fd-stat-value"><?= $totalDocs ?></span>
            </div>
            <div class="fd-stat teams">
                <span class="fd-stat-label">Projects</span>
                <span class="fd-stat-value"><?= $teamCount ?></span>
            </div>
            <div class="fd-stat latest">
                <span class="fd-stat-label">Last Update</span>
                <span class="fd-stat-value"><?= $e($latest) ?></span>
            </div>
        </div>
    </div>

    <!-- Documents -->
    <div class="fd-card">
        <div class="fd-card-head">
            <h3 class="fd-card-title">Deliverables &amp; Versions (<?= $totalDocs ?>)</h3>
            <?php if ($totalDocs > 0): ?>
                <div class="fd-search">
                    <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M21 21l-4.35-4.35M17 11a6 6 0 11-12 0 6 6 0 0112 0z"/></svg>
                    <input type="search" id="fdSearch" placeholder="Search document, team or project" aria-label="Search documents" autocomplete="off" enterkeyhint="search">
                </div>
            <?php endif; ?>
        </div>

        <?php if ($totalDocs > 0 && count($catCounts) > 0): ?>
            <div class="fd-filters" role="tablist" aria-label="Filter by category">
                <button type="button" class="fd-filter active" data-cat="all" role="tab" aria-selected="true">All <span class="n"><?= $totalDocs ?></span></button>
                <?php foreach ($catCounts as $cat => $n): ?>
                    <button type="button" class="fd-filter" data-cat="<?= $e($cat) ?>" role="tab" aria-selected="false"><?= $e($prettyCat((string)$cat)) ?> <span class="n"><?= (int)$n ?></span></button>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <div class="fd-table-wrap">
            <table class="fd-table">
                <thead>
                    <tr>
                        <th>Document</th>
                        <th>Project &amp; Team</th>
                        <th>Category</th>
                        <th>Version</th>
                        <th>File Details</th>
                        <th>Uploaded By</th>
                        <th style="text-align:right;">Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($documents)): ?>
                        <tr class="fd-empty-row"><td colspan="7" class="fd-empty"><strong>No Documents Yet</strong>No documents have been uploaded yet by your supervised teams.</td></tr>
                    <?php else: ?>
                        <?php foreach ($documents as $doc): ?>
                            <?php
                                $ext = strtolower(pathinfo((string)$doc['original_filename'], PATHINFO_EXTENSION));
                                $extLabel = $ext !== '' ? strtoupper($ext) : 'FILE';
                                $catKey = (string)$doc['category'];
                                $catClass = 'cat-' . (in_array($catKey, ['srs', 'design_doc', 'final_thesis', 'source_code_archive', 'interim_report', 'presentation'], true) ? $catKey : 'other');
                                $vid = (int)$doc['version_id'];
                                $search = strtolower($doc['title'] . ' ' . $doc['original_filename'] . ' ' . $doc['team_name'] . ' ' . $doc['project_code'] . ' ' . $doc['uploaded_by_name']);
                            ?>
                            <tr class="fd-row" data-cat="<?= $e($catKey) ?>" data-search="<?= $e($search) ?>">
                                <td class="c-doc">
                                    <div class="fd-doc">
                                        <span class="fd-ext <?= $e($ext) ?>" aria-hidden="true"><?= $e($extLabel) ?></span>
                                        <div style="min-width:0;">
                                            <div class="fd-doc-title"><?= $e($doc['title']) ?></div>
                                            <div class="fd-doc-file"><?= $e($doc['original_filename']) ?></div>
                                        </div>
                                    </div>
                                </td>
                                <td class="c-detail" data-label="Team">
                                    <div>
                                        <div class="fd-team"><?= $e($doc['team_name']) ?></div>
                                        <div class="fd-code"><?= $e($doc['project_code']) ?></div>
                                    </div>
                                </td>
                                <td class="c-detail" data-label="Category">
                                    <span class="fd-badge cat <?= $catClass ?>"><?= $e($prettyCat($catKey)) ?></span>
                                </td>
                                <td class="c-detail" data-label="Version">
                                    <span class="fd-badge ver">v<?= (int)$doc['current_version'] ?></span>
                                </td>
                                <td class="c-detail" data-label="File">
                                    <div>
                                        <div class="fd-size"><?= $e(Functions::formatBytes((int)$doc['file_size_bytes'])) ?></div>
                                        <div class="fd-date"><?= $e(date('M d, Y', strtotime((string)$doc['uploaded_at']))) ?></div>
                                    </div>
                                </td>
                                <td class="c-detail" data-label="Uploaded by"><div><?= $e($doc['uploaded_by_name']) ?></div></td>
                                <td class="c-action">
                                    <div class="fd-actions">
                                        <a href="../student/documents.php?view_version_id=<?= $vid ?>" target="_blank" rel="noopener noreferrer" class="fd-btn view" aria-label="View <?= $e($doc['title']) ?> in a new tab">
                                            <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
                                            <span>View</span>
                                        </a>
                                        <a href="../student/documents.php?download_version_id=<?= $vid ?>" class="fd-btn dl" aria-label="Download <?= $e($doc['title']) ?>">
                                            <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/></svg>
                                            <span>Download</span>
                                        </a>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
        <div class="fd-no-match" id="fdNoMatch">No documents match your search.</div>
        <?php if ($totalDocs > 0): ?>
            <p class="fd-hint">View opens PDFs and images in a new tab. Other file types (DOCX, PPTX, ZIP) are downloaded by your browser.</p>
        <?php endif; ?>
    </div>
</div>

<script>
(function () {
    var rows = document.querySelectorAll('.fd-row');
    if (!rows.length) return;
    var input = document.getElementById('fdSearch');
    var chips = document.querySelectorAll('.fd-filter');
    var none = document.getElementById('fdNoMatch');
    var activeCat = 'all';

    function apply() {
        var q = input ? input.value.trim().toLowerCase() : '';
        var shown = 0;
        rows.forEach(function (row) {
            var okCat = activeCat === 'all' || row.getAttribute('data-cat') === activeCat;
            var okQ = q === '' || (row.getAttribute('data-search') || '').indexOf(q) !== -1;
            var show = okCat && okQ;
            row.style.display = show ? '' : 'none';
            if (show) shown++;
        });
        if (none) none.style.display = shown === 0 ? 'block' : 'none';
    }

    if (input) input.addEventListener('input', apply);
    chips.forEach(function (chip) {
        chip.addEventListener('click', function () {
            activeCat = chip.getAttribute('data-cat');
            chips.forEach(function (c) {
                var on = c === chip;
                c.classList.toggle('active', on);
                c.setAttribute('aria-selected', on ? 'true' : 'false');
            });
            apply();
        });
    });
})();
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
