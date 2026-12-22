<?php
/**
 * Capstone Nexus - Document Repository & Version History (student/documents.php)
 * Module 7: Protected file uploads, extension and MIME verification, randomized storage names,
 * version retention history, and secure downloads with permission checks.
 *
 * Mobile-first, Android-optimised UI: the revision trail is a real table on desktop
 * that turns into clean labelled cards on phones.
 *
 * v2: View + Delete now sit together as a split action control, and deleting opens a
 * polished confirmation dialog (bottom sheet on phones) instead of the native confirm().
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/validation.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../config/database.php';

use CapstoneNexus\Auth\Auth;
use CapstoneNexus\Config\Database;
use CapstoneNexus\Security\Csrf;
use CapstoneNexus\Security\Validator;
use CapstoneNexus\Utils\Functions;

Auth::requireRole(['student', 'faculty', 'coordinator', 'admin', 'evaluator']);

$user = Auth::user();
$userId = (int)$user['id'];
$role = $user['role_name'];

// Handle Document Download or Inline View (Module 7: Protected download/view with record-level permission check)
if (isset($_GET['download_version_id']) || isset($_GET['view_version_id'])) {
    $isInlineView = isset($_GET['view_version_id']);
    $versionId = (int)($isInlineView ? $_GET['view_version_id'] : $_GET['download_version_id']);
    $pdo = Database::getConnection();

    $stmtVer = $pdo->prepare("
        SELECT dv.*, d.project_id
        FROM document_versions dv
        JOIN documents d ON dv.document_id = d.id
        WHERE dv.id = :vid
    ");
    $stmtVer->execute([':vid' => $versionId]);
    $version = $stmtVer->fetch();

    if (!$version) {
        http_response_code(404);
        die("File version not found.");
    }

    $projectId = (int)$version['project_id'];

    // Enforce record-level authorization:
    $hasAccess = false;
    if (in_array($role, ['admin', 'coordinator'], true)) {
        $hasAccess = true;
    } elseif ($role === 'faculty') {
        $stmtChk = $pdo->prepare("SELECT 1 FROM guide_allocations WHERE project_id = :pid AND faculty_id = :uid AND status = 'active'");
        $stmtChk->execute([':pid' => $projectId, ':uid' => $userId]);
        $hasAccess = (bool)$stmtChk->fetch();
    } elseif ($role === 'student') {
        $stmtChk = $pdo->prepare("
            SELECT 1 FROM team_members tm
            JOIN projects p ON tm.team_id = p.team_id
            WHERE p.id = :pid AND tm.student_id = :uid
        ");
        $stmtChk->execute([':pid' => $projectId, ':uid' => $userId]);
        $hasAccess = (bool)$stmtChk->fetch();
    } elseif ($role === 'evaluator') {
        $stmtChk = $pdo->prepare("SELECT 1 FROM review_assignments WHERE project_id = :pid AND evaluator_user_id = :uid");
        $stmtChk->execute([':pid' => $projectId, ':uid' => $userId]);
        $hasAccess = (bool)$stmtChk->fetch();
    }

    if (!$hasAccess) {
        http_response_code(403);
        die("Access Denied: You do not have permission to download this project deliverable.");
    }

    $filePath = dirname(__DIR__) . '/' . ltrim($version['file_path'], '/\\');
    if (!file_exists($filePath) || !is_readable($filePath)) {
        http_response_code(404);
        die("File does not exist on disk storage.");
    }

    // Safe download/inline-view headers (filename sanitised to prevent header injection)
    $origName = basename((string)$version['original_filename']);
    $safeName = preg_replace('/[^A-Za-z0-9._\- ]+/', '_', $origName) ?: 'download';
    $mimeType = (string)($version['mime_type'] ?? '');
    if ($mimeType === '' || $mimeType === 'application/octet-stream') {
        $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
        $extMap = [
            'pdf'  => 'application/pdf',
            'png'  => 'image/png',
            'jpg'  => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'gif'  => 'image/gif',
            'webp' => 'image/webp',
            'txt'  => 'text/plain; charset=UTF-8',
            'csv'  => 'text/csv; charset=UTF-8',
            'md'   => 'text/plain; charset=UTF-8',
        ];
        if (isset($extMap[$ext])) {
            $mimeType = $extMap[$ext];
        } elseif (function_exists('mime_content_type')) {
            $detected = @mime_content_type($filePath);
            if ($detected && $detected !== 'application/octet-stream') {
                $mimeType = $detected;
            }
        }
    }
    if ($mimeType === '') {
        $mimeType = 'application/octet-stream';
    }
    $baseMime = strtolower(trim(explode(';', $mimeType)[0]));
    $passiveInlineMimes = ['application/pdf', 'image/png', 'image/jpeg', 'image/gif', 'image/webp', 'text/plain', 'text/csv'];
    $canInline = $isInlineView && in_array($baseMime, $passiveInlineMimes, true);
    $disposition = $canInline ? 'inline' : 'attachment';
    if (!$canInline) {
        header('Content-Description: File Transfer');
    }
    header('Content-Type: ' . $mimeType);
    header('Content-Disposition: ' . $disposition . '; filename="' . $safeName . '"; filename*=UTF-8\'\'' . rawurlencode($origName));
    header('X-Content-Type-Options: nosniff');
    header('Expires: 0');
    header('Cache-Control: must-revalidate');
    header('Pragma: public');
    header('Content-Length: ' . filesize($filePath));
    readfile($filePath);
    Auth::logAudit($isInlineView ? 'DOCUMENT_VIEWED' : 'DOCUMENT_DOWNLOADED', 'document_versions', $versionId, ['original_name' => $version['original_filename']]);
    exit;
}

$pageTitle = 'Document Repository';

$error = $_SESSION['flash_error'] ?? null;
$success = $_SESSION['flash_success'] ?? null;
unset($_SESSION['flash_error'], $_SESSION['flash_success']);
$project = null;
$documents = [];
$versionsByDoc = [];
$totalVersions = 0;
$savedPath = null;

$allowedCategories = ['srs', 'design_doc', 'interim_report', 'final_thesis', 'presentation', 'source_code_archive', 'other'];

try {
    $pdo = Database::getConnection();

    // Fetch student's project
    $stmtPrj = $pdo->prepare("
        SELECT p.id, p.project_code, p.title, tm.role_in_team
        FROM team_members tm
        JOIN teams t ON tm.team_id = t.id
        JOIN projects p ON t.id = p.team_id
        WHERE tm.student_id = :sid
        LIMIT 1
    ");
    $stmtPrj->execute([':sid' => $userId]);
    $project = $stmtPrj->fetch();
    $isLeader = $project && (($project['role_in_team'] ?? '') === 'leader');

    if ($project) {
        $projectId = (int)$project['id'];

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            Csrf::enforce();
            $action = $_POST['action'] ?? '';

            if ($action === 'upload_document') {
                if (!$isLeader) {
                    $error = 'Authorization Denied: Only the team leader can upload documents or new revisions.';
                } else {
                $docTitle = trim((string)($_POST['document_title'] ?? ''));
                $category = (string)($_POST['category'] ?? 'other');
                if (!in_array($category, $allowedCategories, true)) {
                    $category = 'other';
                }
                $existingDocId = (int)($_POST['existing_document_id'] ?? 0);
                $changeSummary = trim((string)($_POST['change_summary'] ?? ''));

                $uploadErr = $_FILES['deliverable_file']['error'] ?? UPLOAD_ERR_NO_FILE;

                if (!isset($_FILES['deliverable_file']) || $uploadErr !== UPLOAD_ERR_OK) {
                    if ($uploadErr === UPLOAD_ERR_INI_SIZE || $uploadErr === UPLOAD_ERR_FORM_SIZE) {
                        $error = 'The file is larger than the allowed upload size. Please choose a file under 15MB.';
                    } elseif ($uploadErr === UPLOAD_ERR_NO_FILE) {
                        $error = 'Please choose a file to upload.';
                    } else {
                        $errMessages = [
                            UPLOAD_ERR_PARTIAL    => 'The file was only partially uploaded.',
                            UPLOAD_ERR_NO_TMP_DIR => 'Missing a temporary folder on the server.',
                            UPLOAD_ERR_CANT_WRITE => 'Failed to write uploaded file to disk.',
                            UPLOAD_ERR_EXTENSION  => 'A PHP extension stopped the file upload.',
                        ];
                        $error = 'File upload failed (' . ($errMessages[$uploadErr] ?? ('Error code ' . (int)$uploadErr)) . '). Please try again.';
                    }
                } else {
                    $file = $_FILES['deliverable_file'];
                    $origName = basename((string)$file['name']);
                    $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
                    $fileSize = (int)$file['size'];
                    $tmpPath = $file['tmp_name'];

                    // Strict Extension Allowlists & MIME verification
                    $allowedExts = ['pdf', 'docx', 'pptx', 'zip', 'tar', 'gz', 'png', 'jpg', 'jpeg'];
                    $maxSize = 15 * 1024 * 1024; // 15MB

                    if (!in_array($ext, $allowedExts, true)) {
                        $error = "Disallowed file type (.{$ext}). Allowed: PDF, DOCX, PPTX, ZIP, PNG, JPG.";
                    } elseif ($fileSize > $maxSize) {
                        $error = "File exceeds the 15MB maximum size limit.";
                    } else {
                        // New version of an existing document: it must belong to THIS project
                        $docOk = true;
                        $resolvedDocTitle = $docTitle;
                        if ($existingDocId > 0) {
                            $stmtOwn = $pdo->prepare("SELECT title FROM documents WHERE id = :id AND project_id = :pid");
                            $stmtOwn->execute([':id' => $existingDocId, ':pid' => $projectId]);
                            $existingTitle = $stmtOwn->fetchColumn();
                            if ($existingTitle === false) {
                                $docOk = false;
                                $error = 'That document does not belong to your project.';
                            } elseif ($resolvedDocTitle === '') {
                                $resolvedDocTitle = (string)$existingTitle;
                            }
                        }

                        if ($docOk) {
                            // Detect true MIME type via finfo; fail securely if fileinfo is unavailable
                            if (!function_exists('finfo_open')) {
                                $docOk = false;
                                $error = 'Server fileinfo extension is required for secure upload validation.';
                                $mimeType = 'application/octet-stream';
                            } else {
                                $finfo = finfo_open(FILEINFO_MIME_TYPE);
                                $mimeType = ($finfo ? finfo_file($finfo, $tmpPath) : false) ?: 'application/octet-stream';
                                if ($finfo) {
                                    finfo_close($finfo);
                                }
                            }

                            $approvedMimeByExt = [
                                'pdf'  => ['application/pdf'],
                                'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/octet-stream'],
                                'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip', 'application/octet-stream'],
                                'zip'  => ['application/zip', 'application/x-zip-compressed', 'application/octet-stream'],
                                'tar'  => ['application/x-tar', 'application/octet-stream'],
                                'gz'   => ['application/gzip', 'application/x-gzip', 'application/octet-stream'],
                                'png'  => ['image/png'],
                                'jpg'  => ['image/jpeg'],
                                'jpeg' => ['image/jpeg'],
                            ];
                            $allowedMimes = $approvedMimeByExt[$ext] ?? [];
                            if ($docOk && !in_array(strtolower($mimeType), $allowedMimes, true)) {
                                $docOk = false;
                                $error = "File content does not match the .{$ext} extension (detected: " . htmlspecialchars($mimeType) . ").";
                            }

                            // Safe ZIP archive inspection (fail securely if ZipArchive is unavailable)
                            if ($docOk && $ext === 'zip') {
                                if (!class_exists('ZipArchive')) {
                                    $docOk = false;
                                    $error = 'Server ZipArchive extension is required for secure ZIP validation.';
                                } else {
                                    $zip = new \ZipArchive();
                                if ($zip->open($tmpPath) === true) {
                                    if ($zip->numFiles > 100) {
                                        $docOk = false;
                                        $error = 'ZIP archive exceeds maximum allowed entry count (100).';
                                    } else {
                                        $totalUncompressed = 0;
                                        $blockedArchiveExts = ['php', 'phtml', 'phar', 'exe', 'bat', 'cmd', 'sh', 'js', 'vbs', 'ps1', 'dll', 'so'];
                                        for ($zi = 0; $zi < $zip->numFiles; $zi++) {
                                            $stat = $zip->statIndex($zi);
                                            $entryName = (string)($stat['name'] ?? '');
                                            if (str_contains($entryName, '..') || str_starts_with($entryName, '/') || str_starts_with($entryName, '\\')) {
                                                $docOk = false;
                                                $error = 'ZIP archive contains unsafe path traversal entry.';
                                                break;
                                            }
                                            $entryExt = strtolower(pathinfo($entryName, PATHINFO_EXTENSION));
                                            if ($entryExt !== '' && in_array($entryExt, $blockedArchiveExts, true)) {
                                                $docOk = false;
                                                $error = 'ZIP archive contains disallowed executable file type.';
                                                break;
                                            }
                                            $totalUncompressed += (int)($stat['size'] ?? 0);
                                            if ($totalUncompressed > 50 * 1024 * 1024) {
                                                $docOk = false;
                                                $error = 'ZIP archive uncompressed size exceeds 50MB limit.';
                                                break;
                                            }
                                        }
                                    }
                                    $zip->close();
                                }
                                }
                            }
                        }

                        if ($docOk) {

                            $sanitizePathPart = static function (string $value, string $fallback = 'item'): string {
                                $clean = preg_replace('/[\\\\\/:\*\?"<>\|]+/', '_', $value);
                                $clean = trim((string)preg_replace('/\s+/', ' ', (string)$clean));
                                $clean = trim($clean, '. ');
                                return $clean !== '' ? $clean : $fallback;
                            };

                            // Protected Uploads directory: storage/protected-uploads/project name(projectcode)
                            $projectFolder = $sanitizePathPart((string)($project['title'] ?? ''), 'Project')
                                . '(' . $sanitizePathPart((string)($project['project_code'] ?? ''), 'CODE') . ')';
                            $uploadDir = dirname(__DIR__) . '/storage/protected-uploads/' . $projectFolder;
                            if (!is_dir($uploadDir)) {
                                mkdir($uploadDir, 0755, true);
                            }

                            // Stored filename format: document title(initial version summary).ext
                            $safeDocTitle = $sanitizePathPart($resolvedDocTitle !== '' ? $resolvedDocTitle : pathinfo($origName, PATHINFO_FILENAME), 'document');
                            if ($changeSummary !== '') {
                                $baseStoredName = $safeDocTitle . '(' . $sanitizePathPart($changeSummary, 'summary') . ')';
                            } else {
                                $baseStoredName = $safeDocTitle;
                            }

                            $storedName = $baseStoredName . '.' . $ext;
                            $suffix = 1;
                            while (file_exists($uploadDir . '/' . $storedName)) {
                                $storedName = $baseStoredName . '_' . $suffix . '.' . $ext;
                                $suffix++;
                            }

                            $destination = $uploadDir . '/' . $storedName;
                            $relativeDbPath = 'storage/protected-uploads/' . $projectFolder . '/' . $storedName;

                            if (move_uploaded_file($tmpPath, $destination)) {
                                $savedPath = $destination;
                                $pdo->beginTransaction();

                                if ($existingDocId > 0) {
                                    // Uploading a new version
                                    $docId = $existingDocId;
                                    $stmtVerNum = $pdo->prepare("SELECT MAX(version_number) FROM document_versions WHERE document_id = :did");
                                    $stmtVerNum->execute([':did' => $docId]);
                                    $newVer = (int)$stmtVerNum->fetchColumn() + 1;

                                    $stmtUpdDoc = $pdo->prepare("UPDATE documents SET current_version = :ver, updated_at = CURRENT_TIMESTAMP WHERE id = :id AND project_id = :pid");
                                    $stmtUpdDoc->execute([':ver' => $newVer, ':id' => $docId, ':pid' => $projectId]);
                                } else {
                                    // Creating new Document
                                    $stmtInsDoc = $pdo->prepare("
                                        INSERT INTO documents (project_id, title, category, current_version)
                                        VALUES (:pid, :title, :cat, 1)
                                        RETURNING id
                                    ");
                                    $stmtInsDoc->execute([
                                        ':pid'   => $projectId,
                                        ':title' => $docTitle ?: $origName,
                                        ':cat'   => $category
                                    ]);
                                    $docId = (int)$stmtInsDoc->fetchColumn();
                                    $newVer = 1;
                                }

                                // Insert document version
                                $stmtInsVer = $pdo->prepare("
                                    INSERT INTO document_versions (document_id, version_number, original_filename, stored_filename, file_path, file_size_bytes, mime_type, change_summary, uploaded_by_user_id)
                                    VALUES (:did, :ver, :orig, :stored, :path, :size, :mime, :summary, :uid)
                                    RETURNING id
                                ");
                                $stmtInsVer->execute([
                                    ':did'     => $docId,
                                    ':ver'     => $newVer,
                                    ':orig'    => $origName,
                                    ':stored'  => $storedName,
                                    ':path'    => $relativeDbPath,
                                    ':size'    => $fileSize,
                                    ':mime'    => $mimeType,
                                    ':summary' => $changeSummary ?: null,
                                    ':uid'     => $userId
                                ]);
                                $newVersionId = (int)$stmtInsVer->fetchColumn();

                                Auth::logAudit('DOCUMENT_UPLOADED', 'document_versions', $newVersionId, [
                                    'doc_id'   => $docId,
                                    'version'  => $newVer,
                                    'filename' => $origName
                                ]);

                                $pdo->commit();
                                $savedPath = null; // committed: keep the file
                                $success = "Deliverable '{$origName}' (v{$newVer}) uploaded and version-tracked successfully.";
                            } else {
                                $error = "System IO failure: Failed to write deliverable to protected storage directory.";
                            }
                        }
                    }
                }
                }
            } elseif ($action === 'delete_document') {
                if (!$isLeader) {
                    $error = 'Authorization Denied: Only the team leader can delete documents.';
                } else {
                    $delVerId = (int)($_POST['version_id'] ?? 0);
                    if ($delVerId <= 0) {
                        $error = 'Invalid document version selected for deletion.';
                    } else {
                        $stmtChkVer = $pdo->prepare("
                            SELECT dv.id, dv.document_id, dv.version_number, dv.file_path, d.title, d.current_version
                            FROM document_versions dv
                            JOIN documents d ON dv.document_id = d.id
                            WHERE dv.id = :vid AND d.project_id = :pid
                            LIMIT 1
                        ");
                        $stmtChkVer->execute([':vid' => $delVerId, ':pid' => $projectId]);
                        $verRow = $stmtChkVer->fetch();

                        if (!$verRow) {
                            $error = 'Document version not found or you do not have permission to delete it.';
                        } else {
                            $parentDocId = (int)$verRow['document_id'];
                            $pdo->beginTransaction();

                            // Find the previous version before deleting
                            $stmtPrev = $pdo->prepare("
                                SELECT id, version_number
                                FROM document_versions
                                WHERE document_id = :did AND id != :vid
                                ORDER BY version_number DESC
                                LIMIT 1
                            ");
                            $stmtPrev->execute([':did' => $parentDocId, ':vid' => $delVerId]);
                            $prevVer = $stmtPrev->fetch();

                            $pdo->prepare("DELETE FROM document_versions WHERE id = :vid")->execute([':vid' => $delVerId]);

                            if (!$prevVer) {
                                // That was the only version: remove the whole document record
                                $pdo->prepare("DELETE FROM documents WHERE id = :did AND project_id = :pid")
                                    ->execute([':did' => $parentDocId, ':pid' => $projectId]);
                            } elseif ((int)$verRow['version_number'] === (int)$verRow['current_version']) {
                                // The current version was deleted: promote the previous one so the document stays listed
                                $pdo->prepare("UPDATE documents SET current_version = :v, updated_at = CURRENT_TIMESTAMP WHERE id = :did AND project_id = :pid")
                                    ->execute([':v' => (int)$prevVer['version_number'], ':did' => $parentDocId, ':pid' => $projectId]);
                            }

                            Auth::logAudit('DOCUMENT_VERSION_DELETED', 'document_versions', $delVerId, [
                                'document_id' => $parentDocId,
                                'version'     => $verRow['version_number'],
                                'title'       => $verRow['title']
                            ]);
                            $pdo->commit();

                            $fullPath = __DIR__ . '/../' . ltrim((string)$verRow['file_path'], '/\\');
                            if (is_file($fullPath)) {
                                @unlink($fullPath);
                            }
                            $success = 'Version v' . (int)$verRow['version_number'] . ' of "' . $verRow['title'] . '" was deleted.'
                                . ($prevVer ? ' v' . (int)$prevVer['version_number'] . ' is now the current version.' : '');
                        }
                    }
                }
            }
        
            if ($success !== null) { $_SESSION['flash_success'] = $success; }
            if ($error !== null) { $_SESSION['flash_error'] = $error; }
            header('Location: ' . ($_SERVER['REQUEST_URI'] ?? basename(__FILE__)));
            exit;
        }

        // Fetch documents (latest version info)
        $stmtDocs = $pdo->prepare("
            SELECT d.*,
                   dv.id as latest_version_id, dv.original_filename, dv.file_size_bytes, dv.uploaded_at,
                   u.full_name as uploaded_by_name
            FROM documents d
            JOIN document_versions dv ON d.id = dv.document_id AND dv.version_number = d.current_version
            JOIN users u ON dv.uploaded_by_user_id = u.id
            WHERE d.project_id = :pid
            ORDER BY d.updated_at DESC
        ");
        $stmtDocs->execute([':pid' => $projectId]);
        $documents = $stmtDocs->fetchAll();

        // Fetch every version history in ONE query (instead of one query per document)
        if (!empty($documents)) {
            $docIds = array_map(static fn($d) => (int)$d['id'], $documents);
            $placeholders = implode(',', array_fill(0, count($docIds), '?'));
            $stmtHist = $pdo->prepare("
                SELECT dv.*, u.full_name as uploader_name
                FROM document_versions dv
                JOIN users u ON dv.uploaded_by_user_id = u.id
                WHERE dv.document_id IN ($placeholders)
                ORDER BY dv.document_id, dv.version_number DESC
            ");
            $stmtHist->execute($docIds);
            foreach ($stmtHist->fetchAll() as $row) {
                $versionsByDoc[(int)$row['document_id']][] = $row;
                $totalVersions++;
            }
        }
    }

} catch (\Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if ($savedPath && file_exists($savedPath)) {
        @unlink($savedPath); // don't leave orphaned files after a failed transaction
    }
    error_log("Documents error: " . $e->getMessage());
    if ($e instanceof \PDOException && $e->getCode() === '23503') {
        $error = 'Cannot delete this document version because it is referenced by another record (such as a final submission or review).';
    } else {
        $error = 'Database operation error. Please verify PostgreSQL connection.';
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $_SESSION['flash_error'] = $error;
        header('Location: ' . ($_SERVER['REQUEST_URI'] ?? 'documents.php'));
        exit;
    }
}

$e = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$lastUpdated = !empty($documents) ? date('M d, Y', strtotime((string)$documents[0]['updated_at'])) : '—';
require_once __DIR__ . '/../includes/header.php';
?>
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">

<style>
    /* -------------------------------------------------------------
       Light-Mode Glassmorphic Design System (Module 7) - Orange/Charcoal
       ------------------------------------------------------------- */
    :root {
        --doc-surface-glass: rgba(255, 255, 255, 0.84);
        --doc-border: rgba(255, 255, 255, 0.95);
        --doc-border-subtle: #E4E4E7;
        --doc-text-heading: #18181B;
        --doc-text-body: #52525B;
        --doc-text-muted: #71717A;
        --doc-primary: #EA580C;
        --doc-primary-dark: #C2410C;
        --doc-orange-bg: #FFF7ED;
        --doc-indigo: #6366f1;
        --doc-emerald: #16A34A;
        --doc-amber: #D97706;
        --doc-rose: #DC2626;
        --doc-shadow-card: 0 20px 45px -14px rgba(24, 24, 27, 0.14), 0 0 0 1px rgba(255, 255, 255, 0.95);
        --doc-shadow-hover: 0 24px 50px -10px rgba(234, 88, 12, 0.18), 0 6px 14px -3px rgba(24, 24, 27, 0.05);
        --doc-shadow-subtle: 0 4px 16px -4px rgba(24, 24, 27, 0.08);
    }

    .doc-container {
        max-width: 1240px;
        margin: 0 auto;
        position: relative;
        z-index: 1;
        color: var(--doc-text-body);
        padding-bottom: calc(1.5rem + env(safe-area-inset-bottom, 0px));
    }
    .doc-container * { min-width: 0; }

    /* ---------- Hero ---------- */
    .doc-hero {
        background: var(--doc-surface-glass);
        -webkit-backdrop-filter: blur(24px); backdrop-filter: blur(24px);
        border: 1px solid var(--doc-border);
        border-radius: 24px;
        padding: 30px 34px;
        box-shadow: var(--doc-shadow-card);
        margin-bottom: 24px;
        position: relative;
        overflow: hidden;
    }
    .doc-hero::before { content: ''; position: absolute; top: 0; left: 0; right: 0; height: 3px; background: linear-gradient(90deg, #EA580C, #F59E0B, #38bdf8); }
    .hero-row { display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 18px; }
    .hero-badges { display: flex; align-items: center; flex-wrap: wrap; gap: 8px; margin-bottom: 10px; }
    .doc-hero-title { font-family: var(--font-app); font-size: 2rem; font-weight: 800; color: var(--doc-text-heading); letter-spacing: -0.03em; line-height: 1.2; margin-bottom: 6px; }
    .doc-hero-desc { font-size: 0.95rem; color: var(--doc-text-muted); line-height: 1.55; }
    .secure-chip {
        font-size: 0.8rem; font-weight: 700; color: var(--doc-primary);
        background: var(--doc-orange-bg); padding: 8px 16px; border-radius: 100px;
        border: 1px solid rgba(234, 88, 12, 0.25); display: inline-flex; align-items: center; gap: 6px;
    }

    .stat-row { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 14px; margin-top: 22px; }
    .stat-tile {
        background: rgba(255, 255, 255, 0.75); border: 1px solid var(--doc-border-subtle);
        border-radius: 16px; padding: 14px 16px; position: relative; overflow: hidden;
    }
    .stat-tile::before { content: ''; position: absolute; left: 0; top: 0; bottom: 0; width: 3px; background: var(--doc-primary); }
    .stat-tile:nth-child(2)::before { background: var(--doc-indigo); }
    .stat-tile:nth-child(3)::before { background: var(--doc-emerald); }
    .stat-label { font-size: 0.7rem; font-weight: 800; text-transform: uppercase; letter-spacing: 0.07em; color: var(--doc-text-muted); }
    .stat-value { font-size: 1.35rem; font-weight: 800; color: var(--doc-text-heading); letter-spacing: -0.02em; line-height: 1.25; margin-top: 2px; }

    /* ---------- Alerts ---------- */
    .doc-alert {
        display: flex; align-items: flex-start; gap: 12px;
        background: rgba(255, 255, 255, 0.92); border: 1px solid var(--doc-border-subtle);
        border-radius: 14px; padding: 14px 18px; margin-bottom: 20px;
        font-size: 0.9rem; font-weight: 600; line-height: 1.45;
        box-shadow: var(--doc-shadow-subtle);
    }
    .doc-alert svg { flex-shrink: 0; margin-top: 1px; }
    .doc-alert.error { border-left: 5px solid var(--doc-rose); color: #B91C1C; }
    .doc-alert.success { border-left: 5px solid var(--doc-emerald); color: #15803D; }
    .doc-alert span { overflow-wrap: anywhere; }

    /* ---------- Panels ---------- */
    .glass-panel {
        background: var(--doc-surface-glass);
        -webkit-backdrop-filter: blur(24px); backdrop-filter: blur(24px);
        border: 1px solid var(--doc-border);
        border-radius: 22px;
        padding: 28px 30px;
        box-shadow: var(--doc-shadow-card);
        transition: box-shadow .28s cubic-bezier(.16,1,.3,1), border-color .28s;
    }
    .panel-head {
        display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px;
        margin-bottom: 22px; padding-bottom: 14px; border-bottom: 1px solid var(--doc-border-subtle);
    }
    .glass-panel-title { font-family: var(--font-app); font-size: 1.2rem; font-weight: 800; color: var(--doc-text-heading); letter-spacing: -0.01em; display: flex; align-items: center; gap: 10px; margin: 0; line-height: 1.3; }
    .panel-count { font-size: 0.84rem; font-weight: 700; color: var(--doc-text-muted); }

    /* ---------- Form ---------- */
    .upload-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 260px), 1fr)); gap: 18px; margin-bottom: 20px; }
    .field-label { display: block; font-size: 0.84rem; font-weight: 700; color: var(--doc-text-heading); margin-bottom: 6px; }
    .form-control-glass {
        width: 100%; min-height: 46px; padding: 11px 15px;
        font-size: 0.94rem; font-family: var(--font-app);
        background-color: rgba(255, 255, 255, 0.95);
        border: 1px solid var(--doc-border-subtle); border-radius: 12px;
        color: var(--doc-text-heading);
        transition: border-color .25s, box-shadow .25s, background-color .25s;
        box-shadow: inset 0 2px 4px rgba(0, 0, 0, 0.02);
        -webkit-appearance: none; appearance: none;
    }
    .form-control-glass:focus { outline: none; background-color: #fff; border-color: var(--doc-primary); box-shadow: 0 0 0 4px rgba(234, 88, 12, 0.2); }
    select.form-control-glass {
        cursor: pointer;
        background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' fill='none' viewBox='0 0 24 24' stroke='%23EA580C'%3E%3Cpath stroke-linecap='round' stroke-linejoin='round' stroke-width='2.2' d='M19 9l-7 7-7-7'%3E%3C/path%3E%3C/svg%3E");
        background-repeat: no-repeat; background-position: right 14px center; background-size: 16px; padding-right: 40px;
    }
    input[type="file"].form-control-glass { padding: 8px 10px; font-size: 0.86rem; }
    input[type="file"].form-control-glass::file-selector-button {
        margin-right: 12px; padding: 8px 14px; border: none; border-radius: 9px;
        background: var(--doc-orange-bg); color: var(--doc-primary-dark); font-weight: 700; font-family: var(--font-app); cursor: pointer;
    }

    .upload-zone-panel {
        background: rgba(250, 250, 249, 0.8);
        border: 2px dashed rgba(234, 88, 12, 0.32);
        border-radius: 16px; padding: 26px 20px; text-align: center;
        position: relative; cursor: pointer; transition: background .25s, border-color .25s, box-shadow .25s;
    }
    .upload-zone-panel.dragover, .upload-zone-panel.has-file { background: #fff; border-color: var(--doc-primary); box-shadow: 0 8px 24px rgba(234, 88, 12, 0.12); }
    .upload-zone-panel input[type="file"] { position: absolute; inset: 0; width: 100%; height: 100%; opacity: 0; cursor: pointer; font-size: 16px; }
    .dz-icon { margin: 0 auto 8px; display: block; }
    .dz-title { font-weight: 700; font-size: 0.95rem; color: var(--doc-text-heading); }
    .dz-title u { color: var(--doc-primary); }
    .dz-touch { display: none; }
    .dz-hint { font-size: 0.78rem; color: var(--doc-text-muted); margin-top: 4px; line-height: 1.5; }
    .file-name-preview {
        display: none; margin: 12px auto 0; max-width: 100%;
        font-weight: 700; font-size: 0.86rem; color: var(--doc-primary-dark);
        background: var(--doc-orange-bg); border: 1px solid rgba(234, 88, 12, 0.25);
        padding: 8px 14px; border-radius: 10px; overflow-wrap: anywhere; text-align: left;
    }
    .file-name-preview.show { display: block; }
    .file-name-preview.warn { color: #B91C1C; background: rgba(220, 38, 38, 0.08); border-color: rgba(220, 38, 38, 0.3); }

    .form-actions { margin-top: 20px; display: flex; justify-content: flex-end; }

    /* ---------- Buttons ---------- */
    .btn-gradient {
        display: inline-flex; align-items: center; justify-content: center; gap: 8px;
        min-height: 46px; padding: 12px 22px;
        background: linear-gradient(135deg, #F97316 0%, #EA580C 55%, #C2410C 100%);
        color: #fff; font-family: var(--font-app); font-size: 0.94rem; font-weight: 700; line-height: 1.2;
        border-radius: 12px; border: 1px solid rgba(255, 255, 255, 0.3);
        box-shadow: 0 6px 18px rgba(234, 88, 12, 0.35);
        cursor: pointer; text-decoration: none; white-space: nowrap;
        transition: transform .25s ease, box-shadow .25s ease, background .25s ease, opacity .2s;
    }
    .btn-gradient:active { transform: scale(0.97); color: #fff; }
    .btn-gradient[disabled] { opacity: 0.8; cursor: progress; }
    .btn-glass-subtle {
        display: inline-flex; align-items: center; justify-content: center; gap: 6px;
        min-height: 44px; padding: 8px 16px;
        background: rgba(255, 255, 255, 0.92); border: 1px solid var(--doc-border-subtle); border-radius: 12px;
        font-family: var(--font-app); font-size: 0.86rem; font-weight: 700; color: var(--doc-text-body);
        cursor: pointer; text-decoration: none; white-space: nowrap;
        box-shadow: var(--doc-shadow-subtle);
        transition: transform .2s, color .2s, border-color .2s, background .2s;
    }
    .btn-glass-subtle:active { transform: scale(0.97); }
    .btn-sm { min-height: 38px; padding: 6px 14px; font-size: 0.8rem; border-radius: 10px; }
    .spinner { display: none; width: 16px; height: 16px; border: 2.5px solid rgba(255,255,255,.4); border-top-color: #fff; border-radius: 50%; animation: spin .7s linear infinite; }
    .is-loading .spinner { display: inline-block; }
    .is-loading .btn-arrow { display: none; }
    @keyframes spin { to { transform: rotate(360deg); } }

    /* ---------- Split action: View + Delete side by side ---------- */
    .act-split { display: inline-flex; align-items: stretch; border-radius: 12px; box-shadow: var(--doc-shadow-subtle); }
    .act-split .act-view {
        min-height: 46px; padding: 8px 18px; border-radius: 12px 0 0 12px; border-right: none; box-shadow: none; font-size: 0.88rem;
    }
    .act-split .act-del {
        width: 48px; min-height: 46px; padding: 0; flex: 0 0 auto;
        border-radius: 0 12px 12px 0; box-shadow: none; cursor: pointer;
        color: var(--doc-rose); background: rgba(254, 242, 242, 0.95); border: 1px solid rgba(220, 38, 38, 0.3);
        display: inline-flex; align-items: center; justify-content: center;
        transition: background .2s, color .2s, transform .2s, border-color .2s;
    }
    .act-split .act-del:active { background: var(--doc-rose); color: #fff; transform: scale(0.96); }
    .act-split .act-view svg { color: var(--doc-primary); }
    .act-split:only-child .act-view { border-radius: 12px; border-right: 1px solid var(--doc-border-subtle); }
    .act-split .act-view:focus-visible, .act-split .act-del:focus-visible,
    .btn-gradient:focus-visible, .btn-glass-subtle:focus-visible, .dl-btn:focus-visible { outline: 3px solid rgba(56, 189, 248, 0.65); outline-offset: 2px; }

    /* ---------- Document tiles ---------- */
    .doc-list { display: flex; flex-direction: column; gap: 20px; }
    .document-tile {
        background: rgba(255, 255, 255, 0.78); border: 1px solid var(--doc-border-subtle);
        border-radius: 18px; padding: 22px 24px; box-shadow: var(--doc-shadow-subtle);
        transition: transform .28s cubic-bezier(.16,1,.3,1), box-shadow .28s, border-color .28s, background .28s;
    }
    .tile-top { display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 16px; }
    .tile-main { flex: 1 1 320px; }
    .tile-title-row { display: flex; align-items: center; gap: 8px 10px; margin-bottom: 8px; flex-wrap: wrap; }
    .tile-title { font-family: var(--font-app); font-size: 1.15rem; font-weight: 800; color: var(--doc-text-heading); margin: 0; line-height: 1.3; overflow-wrap: anywhere; }
    .doc-meta { display: flex; flex-wrap: wrap; gap: 6px 14px; font-size: 0.82rem; color: var(--doc-text-muted); }
    .doc-meta b { color: var(--doc-text-body); font-weight: 600; overflow-wrap: anywhere; }
    .tile-actions { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }

    .file-category-badge { font-size: 0.7rem; font-weight: 800; text-transform: uppercase; letter-spacing: 0.05em; padding: 4px 10px; border-radius: 100px; white-space: nowrap; }
    .cat-srs { background: rgba(99,102,241,.1); color: var(--doc-indigo); border: 1px solid rgba(99,102,241,.25); }
    .cat-design_doc { background: rgba(234,88,12,.1); color: var(--doc-primary); border: 1px solid rgba(234,88,12,.25); }
    .cat-final_thesis { background: rgba(22,163,74,.1); color: var(--doc-emerald); border: 1px solid rgba(22,163,74,.25); }
    .cat-source_code_archive { background: rgba(217,119,6,.1); color: var(--doc-amber); border: 1px solid rgba(217,119,6,.25); }
    .cat-interim_report { background: rgba(14,165,233,.1); color: #0284c7; border: 1px solid rgba(14,165,233,.25); }
    .cat-presentation { background: rgba(219,39,119,.08); color: #BE185D; border: 1px solid rgba(219,39,119,.22); }
    .cat-other { background: rgba(113,113,122,.1); color: var(--doc-text-muted); border: 1px solid rgba(113,113,122,.2); }

    /* New revision drawer */
    details.version-upload-drawer summary { list-style: none; outline: none; }
    details.version-upload-drawer summary::-webkit-details-marker { display: none; }
    details.version-upload-drawer[open] > summary { color: var(--doc-primary); border-color: rgba(234, 88, 12, 0.4); background: var(--doc-orange-bg); }
    .drawer-animated-box {
        margin-top: 14px; background: #fff; border: 1px solid var(--doc-border-subtle);
        border-radius: 16px; padding: 18px; box-shadow: var(--doc-shadow-hover);
        animation: dropOpen .24s cubic-bezier(.16,1,.3,1);
    }
    details.version-upload-drawer[open] { flex-basis: 100%; }
    @keyframes dropOpen { from { opacity: 0; transform: translateY(-8px); } to { opacity: 1; transform: translateY(0); } }
    .drawer-field { margin-bottom: 14px; }
    .drawer-field .field-label { font-size: 0.8rem; }

    /* ---------- Version trail: real table on desktop ---------- */
    .version-trail-container { margin-top: 18px; padding-top: 16px; border-top: 1px solid var(--doc-border-subtle); }
    .trail-heading { font-size: 0.74rem; font-weight: 800; text-transform: uppercase; letter-spacing: 0.08em; color: var(--doc-text-muted); margin-bottom: 10px; }
    .ver-wrap { border: 1px solid var(--doc-border-subtle); border-radius: 14px; overflow: hidden; background: rgba(255,255,255,.9); }
    .ver-table { width: 100%; border-collapse: collapse; font-size: 0.84rem; table-layout: fixed; }
    .ver-table th {
        background: #FAFAF9; color: var(--doc-text-muted); text-align: left;
        padding: 11px 14px; font-size: 0.7rem; font-weight: 800; text-transform: uppercase; letter-spacing: 0.06em;
        border-bottom: 1px solid var(--doc-border-subtle); white-space: nowrap;
    }
    .ver-table td { padding: 12px 14px; border-bottom: 1px solid var(--doc-border-subtle); vertical-align: middle; color: var(--doc-text-body); overflow-wrap: anywhere; }
    .ver-table tbody tr:last-child td { border-bottom: none; }
    .ver-table tr.is-current td { background: rgba(255, 247, 237, 0.6); }
    .ver-table col.c-ver { width: 112px; }
    .ver-table col.c-size { width: 90px; }
    .ver-table col.c-date { width: 170px; }
    .ver-table col.c-act { width: 118px; }
    .ver-table .file-cell { font-weight: 600; color: var(--doc-text-heading); font-family: ui-monospace, 'SFMono-Regular', Menlo, Consolas, monospace; font-size: 0.8rem; }
    .ver-table .notes-cell { font-style: italic; }
    .ver-table .by { display: block; font-size: 0.72rem; color: var(--doc-text-muted); }
    .ver-table .act-cell { text-align: right; }
    .cur-tag { display: inline-block; margin-left: 6px; font-size: 0.64rem; font-weight: 800; text-transform: uppercase; letter-spacing: .05em; color: var(--doc-emerald); background: rgba(22,163,74,.1); border: 1px solid rgba(22,163,74,.25); padding: 2px 7px; border-radius: 100px; }

    .empty-docs { text-align: center; padding: 44px 20px; color: var(--doc-text-muted); font-size: 0.92rem; line-height: 1.6; }

    /* ---------- No project state ---------- */
    .noproj { text-align: center; padding: 56px 24px; }
    .noproj-icon { width: 68px; height: 68px; border-radius: 50%; background: var(--doc-orange-bg); border: 1px solid rgba(234,88,12,.22); display: flex; align-items: center; justify-content: center; margin: 0 auto 18px; color: var(--doc-primary); }

    /* =============================================================
       Delete confirmation dialog (centered on desktop, bottom sheet on phones)
       ============================================================= */
    .dl-backdrop {
        position: fixed; inset: 0; z-index: 1100; display: none; align-items: center; justify-content: center; padding: 16px;
        background: rgba(24, 24, 27, 0.55); -webkit-backdrop-filter: blur(6px); backdrop-filter: blur(6px);
    }
    .dl-backdrop.open { display: flex; animation: dlFade .2s ease; }
    .dl-sheet {
        width: 100%; max-width: 440px; max-height: calc(100dvh - 32px); overflow-y: auto; overscroll-behavior: contain;
        background: #fff; border: 1px solid rgba(255, 255, 255, 0.95); border-radius: 26px; padding: 30px 26px 24px;
        box-shadow: 0 40px 90px -20px rgba(24, 24, 27, 0.45), 0 0 0 1px rgba(228, 228, 231, 0.8);
        text-align: center; position: relative; overflow-x: hidden;
        animation: dlPop .3s cubic-bezier(.16, 1, .3, 1);
    }
    .dl-sheet::before { content: ''; position: absolute; top: 0; left: 0; right: 0; height: 4px; background: linear-gradient(90deg, #F97316, #DC2626, #BE123C); }
    @keyframes dlFade { from { opacity: 0; } to { opacity: 1; } }
    @keyframes dlPop { from { opacity: 0; transform: translateY(16px) scale(.96); } to { opacity: 1; transform: none; } }
    @keyframes dlUp { from { transform: translateY(100%); } to { transform: none; } }
    .dl-icon-wrap { position: relative; width: 78px; height: 78px; margin: 0 auto 16px; display: flex; align-items: center; justify-content: center; }
    .dl-icon-wrap::before, .dl-icon-wrap::after { content: ''; position: absolute; inset: 0; border-radius: 50%; background: rgba(220, 38, 38, 0.1); }
    .dl-icon-wrap::after { inset: 10px; background: rgba(220, 38, 38, 0.14); animation: dlPulse 2s ease-in-out infinite; }
    @keyframes dlPulse { 0%, 100% { transform: scale(1); } 50% { transform: scale(1.1); } }
    .dl-icon { position: relative; z-index: 1; width: 52px; height: 52px; border-radius: 50%; display: flex; align-items: center; justify-content: center; color: #fff; background: linear-gradient(135deg, #EF4444, #B91C1C); box-shadow: 0 8px 20px rgba(220, 38, 38, 0.4); }
    .dl-title { font-family: var(--font-app); font-size: 1.3rem; font-weight: 800; color: var(--doc-text-heading); letter-spacing: -0.02em; margin: 0 0 8px; line-height: 1.25; }
    .dl-lead { font-size: 0.92rem; line-height: 1.55; color: var(--doc-text-body); margin: 0 0 16px; overflow-wrap: anywhere; }
    .dl-lead strong { color: var(--doc-text-heading); }
    .dl-card {
        display: flex; align-items: center; gap: 12px; text-align: left; margin-bottom: 14px; padding: 12px 14px;
        border-radius: 14px; background: #FAFAF9; border: 1px solid var(--doc-border-subtle);
    }
    .dl-card-ico { flex: 0 0 auto; width: 40px; height: 40px; border-radius: 12px; display: flex; align-items: center; justify-content: center; color: var(--doc-primary); background: var(--doc-orange-bg); border: 1px solid rgba(234, 88, 12, 0.22); }
    .dl-card-body { flex: 1 1 auto; min-width: 0; }
    .dl-card-file { font-family: ui-monospace, 'SFMono-Regular', Menlo, Consolas, monospace; font-size: 0.8rem; font-weight: 700; color: var(--doc-text-heading); overflow-wrap: anywhere; line-height: 1.35; }
    .dl-card-sub { font-size: 0.74rem; color: var(--doc-text-muted); margin-top: 2px; }
    .dl-ver { flex: 0 0 auto; font-size: 0.74rem; font-weight: 800; padding: 5px 10px; border-radius: 100px; color: var(--doc-rose); background: rgba(220, 38, 38, 0.08); border: 1px solid rgba(220, 38, 38, 0.25); }
    .dl-note {
        display: flex; align-items: flex-start; gap: 10px; text-align: left; margin-bottom: 20px; padding: 12px 14px;
        border-radius: 14px; font-size: 0.84rem; line-height: 1.5; font-weight: 500;
        background: rgba(255, 247, 237, 0.95); border: 1px solid rgba(234, 88, 12, 0.28); color: #9A3412;
    }
    .dl-note svg { flex-shrink: 0; margin-top: 2px; }
    .dl-actions { display: flex; gap: 10px; }
    .dl-btn {
        flex: 1; min-height: 52px; padding: 0 16px; border-radius: 14px; cursor: pointer; border: 1px solid transparent;
        display: inline-flex; align-items: center; justify-content: center; gap: 8px;
        font-family: var(--font-app); font-size: 0.95rem; font-weight: 700; line-height: 1.2;
        transition: transform .2s, box-shadow .2s, background .2s;
    }
    .dl-btn:active { transform: scale(0.97); }
    .dl-btn.ghost { background: #fff; color: var(--doc-text-body); border-color: rgba(113, 113, 122, 0.4); }
    .dl-btn.danger { color: #fff; background: linear-gradient(135deg, #EF4444, #B91C1C); box-shadow: 0 8px 20px rgba(220, 38, 38, 0.38); }
    .dl-btn[disabled] { opacity: .8; cursor: progress; }
    .dl-btn .spinner { display: none; }
    .dl-btn.is-loading .spinner { display: inline-block; }
    body.dl-lock { overflow: hidden; }

    /* ---------- Hover (real hover devices only) ---------- */
    @media (hover: hover) and (pointer: fine) {
        .glass-panel:hover { border-color: rgba(234, 88, 12, 0.3); box-shadow: var(--doc-shadow-hover); }
        .upload-zone-panel:hover { background: #fff; border-color: var(--doc-primary); box-shadow: 0 8px 24px rgba(234, 88, 12, 0.12); }
        .btn-gradient:hover:not([disabled]) { background: linear-gradient(135deg, #EA580C 0%, #9A3412 100%); box-shadow: 0 10px 24px rgba(234, 88, 12, 0.5); transform: translateY(-1.5px); color: #fff; }
        .btn-glass-subtle:hover { background: #fff; color: var(--doc-primary); border-color: rgba(234, 88, 12, 0.4); transform: translateY(-1px); }
        .act-split .act-del:hover { background: var(--doc-rose); color: #fff; border-color: var(--doc-rose); transform: none; }
        .document-tile:hover { background: #fff; border-color: rgba(234, 88, 12, 0.35); transform: translateY(-2px); box-shadow: var(--doc-shadow-hover); }
        .ver-table tbody tr:hover td { background: var(--doc-orange-bg); }
        .dl-btn.ghost:hover { background: #FAFAF9; }
        .dl-btn.danger:hover { transform: translateY(-1px); box-shadow: 0 12px 26px rgba(220, 38, 38, 0.5); }
    }

    /* ---------- Tablet ---------- */
    @media (max-width: 900px) {
        .ver-table col.c-date { width: 140px; }
        .ver-table col.c-size { width: 80px; }
        .ver-table th, .ver-table td { padding: 10px 10px; }
    }

    /* ---------- Phones: table becomes labelled cards ---------- */
    @media (max-width: 720px) {
        .glass-panel, .doc-hero { -webkit-backdrop-filter: blur(10px); backdrop-filter: blur(10px); }

        .doc-hero { padding: 20px 16px; border-radius: 20px; margin-bottom: 16px; }
        .doc-hero-title { font-size: 1.4rem; }
        .doc-hero-desc { font-size: 0.86rem; }
        .secure-chip { font-size: 0.74rem; padding: 6px 12px; }
        .stat-row { gap: 8px; margin-top: 16px; }
        .stat-tile { padding: 10px 11px 10px 13px; border-radius: 13px; }
        .stat-label { font-size: 0.6rem; letter-spacing: 0.05em; }
        .stat-value { font-size: 1rem; }

        .glass-panel { padding: 18px 14px; border-radius: 20px; }
        .glass-panel-title { font-size: 1.05rem; }
        .panel-head { margin-bottom: 16px; padding-bottom: 12px; }

        .upload-grid { gap: 14px; margin-bottom: 16px; }
        .form-control-glass { font-size: 16px; min-height: 48px; } /* no zoom on focus */
        .upload-zone-panel { padding: 22px 14px; }
        .dz-desktop { display: none; }
        .dz-touch { display: inline; }
        .form-actions { margin-top: 16px; }
        .form-actions .btn-gradient { width: 100%; min-height: 52px; white-space: normal; }

        .doc-list { gap: 14px; }
        .document-tile { padding: 16px 14px; border-radius: 16px; }
        .tile-title { font-size: 1.05rem; }
        .tile-main { flex-basis: 100%; }
        .doc-meta { flex-direction: column; gap: 3px; }
        .tile-actions { width: 100%; flex-direction: column; align-items: stretch; gap: 10px; }
        .tile-actions .btn-gradient, .tile-actions .btn-glass-subtle, .tile-actions details { width: 100%; }
        .tile-actions .btn-gradient { min-height: 50px; }

        /* View (wide) + Delete (square) side by side, full width */
        .tile-actions .act-split { width: 100%; }
        .tile-actions .act-split .act-view { flex: 1 1 auto; width: auto; min-height: 50px; font-size: 0.92rem; }
        .tile-actions .act-split .act-del { width: 58px; min-height: 50px; }

        details.version-upload-drawer summary { width: 100%; min-height: 48px; }
        .drawer-animated-box { padding: 14px 12px; }
        .drawer-animated-box .btn-gradient { width: 100%; min-height: 48px; }

        .version-trail-container { margin-top: 14px; padding-top: 12px; }
        .ver-wrap { border: none; background: transparent; border-radius: 0; overflow: visible; }
        .ver-table, .ver-table tbody, .ver-table tr, .ver-table td { display: block; width: 100%; }
        .ver-table colgroup, .ver-table thead { display: none; }
        .ver-table tbody { display: flex; flex-direction: column; gap: 10px; }
        .ver-table tr {
            background: #fff; border: 1px solid var(--doc-border-subtle); border-radius: 14px;
            padding: 10px 12px; box-shadow: var(--doc-shadow-subtle);
        }
        .ver-table tr.is-current { border-color: rgba(234, 88, 12, 0.4); background: #FFFBF7; }
        .ver-table td, .ver-table tr.is-current td { background: transparent; }
        .ver-table td {
            display: flex; justify-content: space-between; align-items: flex-start; gap: 14px;
            padding: 7px 0; border-bottom: 1px dashed rgba(228, 228, 231, 0.9); text-align: right;
        }
        .ver-table td::before {
            content: attr(data-label); flex-shrink: 0; min-width: 76px; text-align: left;
            font-size: 0.66rem; font-weight: 800; text-transform: uppercase; letter-spacing: 0.06em; color: var(--doc-text-muted);
            padding-top: 2px;
        }
        .ver-table td.ver-cell { align-items: center; }
        .ver-table td.act-cell { border-bottom: none; padding: 10px 0 2px; display: block; }
        .ver-table td.act-cell::before { display: none; }
        .ver-table td.act-cell .btn-glass-subtle { width: 100%; min-height: 44px; color: var(--doc-primary); border-color: rgba(234, 88, 12, 0.3); background: var(--doc-orange-bg); }
        .ver-table .file-cell { text-align: right; }
        .ver-table .by { display: inline; margin-left: 4px; }

        .noproj { padding: 36px 8px; }

        /* Delete dialog becomes a bottom sheet */
        .dl-backdrop { align-items: flex-end; padding: 0; }
        .dl-sheet {
            max-width: 100%; border-radius: 28px 28px 0 0; border-bottom: none;
            padding: 24px 18px calc(20px + env(safe-area-inset-bottom, 0px));
            animation: dlUp .32s cubic-bezier(.16, 1, .3, 1);
        }
        .dl-sheet::after { content: ''; position: absolute; top: 10px; left: 50%; width: 42px; height: 4px; margin-left: -21px; border-radius: 4px; background: #D4D4D8; }
        .dl-icon-wrap { margin-top: 8px; }
        .dl-actions { flex-direction: column-reverse; }
        .dl-btn { min-height: 54px; }
    }

    @media (max-width: 380px) {
        .stat-row { grid-template-columns: minmax(0, 1fr); }
        .dl-title { font-size: 1.18rem; }
    }

    @media (prefers-reduced-motion: reduce) {
        .drawer-animated-box, .dl-sheet, .dl-backdrop.open, .dl-icon-wrap::after { animation: none; }
        * { transition-duration: 0.01ms !important; }
    }
</style>

<div class="doc-container">
    <?php if ($error): ?>
        <div class="doc-alert error" role="alert">
            <svg width="22" height="22" fill="none" stroke="var(--doc-rose)" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
            <span><?= $e($error) ?></span>
        </div>
    <?php endif; ?>

    <?php if ($success): ?>
        <div class="doc-alert success" role="status">
            <svg width="22" height="22" fill="none" stroke="var(--doc-emerald)" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M5 13l4 4L19 7"/></svg>
            <span><?= $e($success) ?></span>
        </div>
    <?php endif; ?>

    <?php if (!$project): ?>
        <div class="doc-hero noproj">
            <div class="noproj-icon">
                <svg width="32" height="32" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 21h10a2 2 0 002-2V9.414a1 1 0 00-.293-.707l-5.414-5.414A1 1 0 0012.586 3H7a2 2 0 00-2 2v14a2 2 0 002 2z"/></svg>
            </div>
            <h3 class="doc-hero-title" style="font-size:1.5rem;">No Project Assigned</h3>
            <p class="doc-hero-desc" style="max-width:440px; margin:0 auto 20px;">
                You must be enrolled in an active Capstone squad with an approved project proposal to upload documentation deliverables.
            </p>
            <a href="proposal.php" class="btn-gradient">Submit Project Proposal &rarr;</a>
        </div>
    <?php else: ?>
        <!-- Hero Header -->
        <div class="doc-hero">
            <div class="hero-row">
                <div style="flex:1 1 320px;">
                    <div class="hero-badges">
                        <span class="badge badge-info"><?= $e($project['project_code']) ?></span>
                        <span class="badge badge-secondary"><?= count($documents) ?> Document Deliverables</span>
                    </div>
                    <h1 class="doc-hero-title">Protected Document Repository</h1>
                    <p class="doc-hero-desc">
                        Archive version-controlled deliverables (SRS, SDD, Source Code Archives, Final Thesis) with SHA-256 storage validation.
                    </p>
                </div>
                <div>
                    <span class="secure-chip">
                        <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
                        MIME &amp; Extension Verified Storage
                    </span>
                </div>
            </div>

            <div class="stat-row">
                <div class="stat-tile">
                    <div class="stat-label">Documents</div>
                    <div class="stat-value"><?= count($documents) ?></div>
                </div>
                <div class="stat-tile">
                    <div class="stat-label">Total Versions</div>
                    <div class="stat-value"><?= (int)$totalVersions ?></div>
                </div>
                <div class="stat-tile">
                    <div class="stat-label">Last Updated</div>
                    <div class="stat-value"><?= $e($lastUpdated) ?></div>
                </div>
            </div>
        </div>

        <?php if ($isLeader): ?>
        <!-- Upload Deliverable Form Card -->
        <div class="glass-panel" style="margin-bottom: 24px;">
            <div class="panel-head">
                <h3 class="glass-panel-title">
                    <svg width="22" height="22" fill="none" stroke="var(--doc-primary)" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12"/></svg>
                    Upload Project Document
                </h3>
            </div>

            <form method="POST" action="documents.php" enctype="multipart/form-data" id="mainUploadForm" class="js-upload-form">
                <?= Csrf::input() ?>
                <input type="hidden" name="action" value="upload_document">

                <div class="upload-grid">
                    <div>
                        <label for="docTitleInput" class="field-label">Document Title *</label>
                        <input type="text" id="docTitleInput" name="document_title" class="form-control-glass" placeholder="e.g. System Requirements Specification" required enterkeyhint="next">
                    </div>

                    <div>
                        <label for="categoryInput" class="field-label">Category Classification *</label>
                        <select id="categoryInput" name="category" class="form-control-glass" required>
                            <option value="srs">SRS Specification</option>
                            <option value="design_doc">Design &amp; Architecture Document (SDD)</option>
                            <option value="interim_report">Interim Progress Report</option>
                            <option value="final_thesis">Final Thesis / Dissertation</option>
                            <option value="presentation">Defense Presentation (PPTX)</option>
                            <option value="source_code_archive">Source Code Archive (ZIP)</option>
                            <option value="other">Other Academic Deliverable</option>
                        </select>
                    </div>

                    <div>
                        <label for="summaryInput" class="field-label">Initial Version Summary</label>
                        <input type="text" id="summaryInput" name="change_summary" class="form-control-glass" placeholder="e.g. Initial coordinator draft..." enterkeyhint="done">
                    </div>
                </div>

                <!-- Drag & Drop / Tap-to-choose Zone -->
                <div class="upload-zone-panel" id="dropZone">
                    <input type="file" name="deliverable_file" id="deliverableFileInput" class="js-file-input" data-max-mb="15"
                           accept=".pdf,.docx,.pptx,.zip,.tar,.gz,.png,.jpg,.jpeg" required aria-label="Choose deliverable file">
                    <svg class="dz-icon" width="36" height="36" fill="none" stroke="var(--doc-primary)" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 16a4 4 0 01-.88-7.903A5 5 0 1115.9 6L16 6a5 5 0 011 9.9M15 13l-3-3m0 0l-3 3m3-3v12"/></svg>
                    <div class="dz-title">
                        <span class="dz-desktop">Drop your deliverable here, or <u>browse device</u></span>
                        <span class="dz-touch">Tap to <u>choose a file</u></span>
                    </div>
                    <div class="dz-hint">PDF, DOCX, PPTX, ZIP, TAR, GZ, PNG, JPG &bull; Max 15MB</div>
                    <div class="file-name-preview" id="fileNamePreview" aria-live="polite"></div>
                </div>

                <div class="form-actions">
                    <button type="submit" class="btn-gradient js-submit-btn">
                        <span class="spinner" aria-hidden="true"></span>
                        <span class="js-submit-label">Archive &amp; Upload Deliverable</span>
                        <svg class="btn-arrow" width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M14 5l7 7m0 0l-7 7m7-7H3"/></svg>
                    </button>
                </div>
            </form>
        </div>
        <?php endif; ?>

        <!-- Document Archive & Version Histories List -->
        <div class="glass-panel">
            <div class="panel-head">
                <h3 class="glass-panel-title">
                    <svg width="22" height="22" fill="none" stroke="var(--doc-indigo)" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.747 0 3.332.477 4.5 1.253v13C19.832 18.477 18.247 18 16.5 18c-1.746 0-3.332.477-4.5 1.253"/></svg>
                    Deliverables &amp; Revision Log
                </h3>
                <span class="panel-count"><?= count($documents) ?> Active Archives</span>
            </div>

            <div class="doc-list">
                <?php if (empty($documents)): ?>
                    <div class="empty-docs">
                        No deliverables uploaded yet for this project.<br>Use the form above to archive your first specification document.
                    </div>
                <?php else: ?>
                    <?php foreach ($documents as $doc): ?>
                        <?php
                            $docId = (int)$doc['id'];
                            $versions = $versionsByDoc[$docId] ?? [];
                            $curVer = (int)$doc['current_version'];
                            $nextVer = $curVer + 1;

                            // Highest version below the current one: it becomes current if this version is deleted
                            $prevVerNum = 0;
                            foreach ($versions as $vv) {
                                $vn = (int)$vv['version_number'];
                                if ($vn < $curVer && $vn > $prevVerNum) {
                                    $prevVerNum = $vn;
                                }
                            }

                            $catClass = match($doc['category']) {
                                'srs' => 'cat-srs',
                                'design_doc' => 'cat-design_doc',
                                'final_thesis' => 'cat-final_thesis',
                                'source_code_archive' => 'cat-source_code_archive',
                                'interim_report' => 'cat-interim_report',
                                'presentation' => 'cat-presentation',
                                default => 'cat-other'
                            };
                        ?>
                        <div class="document-tile">
                            <div class="tile-top">
                                <div class="tile-main">
                                    <div class="tile-title-row">
                                        <h4 class="tile-title"><?= $e($doc['title']) ?></h4>
                                        <span class="file-category-badge <?= $catClass ?>"><?= $e(ucwords(str_replace('_', ' ', (string)$doc['category']))) ?></span>
                                        <span class="badge badge-info" style="font-size:0.74rem;">Active v<?= $curVer ?></span>
                                    </div>
                                    <div class="doc-meta">
                                        <span>File: <b style="font-family:ui-monospace,Menlo,Consolas,monospace;"><?= $e($doc['original_filename']) ?></b></span>
                                        <span>Size: <b><?= $e(Functions::formatBytes((int)$doc['file_size_bytes'])) ?></b></span>
                                        <span>Logged by <b><?= $e($doc['uploaded_by_name']) ?></b></span>
                                    </div>
                                </div>

                                <div class="tile-actions">
                                    <!-- View + Delete as one split control -->
                                    <div class="act-split">
                                        <a href="documents.php?view_version_id=<?= (int)$doc['latest_version_id'] ?>" target="_blank" rel="noopener noreferrer" class="btn-glass-subtle act-view">
                                            <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
                                            <span>View</span>
                                        </a>
                                        <?php if ($isLeader): ?>
                                            <button type="button" class="btn-glass-subtle act-del js-delete-btn"
                                                    data-version-id="<?= (int)$doc['latest_version_id'] ?>"
                                                    data-doc-title="<?= $e($doc['title']) ?>"
                                                    data-version="<?= $curVer ?>"
                                                    data-filename="<?= $e($doc['original_filename']) ?>"
                                                    data-size="<?= $e(Functions::formatBytes((int)$doc['file_size_bytes'])) ?>"
                                                    data-prev="<?= $prevVerNum ?>"
                                                    title="Delete v<?= $curVer ?>" aria-label="Delete version <?= $curVer ?> of <?= $e($doc['title']) ?>">
                                                <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
                                            </button>
                                        <?php endif; ?>
                                    </div>

                                    <a href="documents.php?download_version_id=<?= (int)$doc['latest_version_id'] ?>" class="btn-gradient">
                                        <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/></svg>
                                        <span>Download v<?= $curVer ?></span>
                                    </a>

                                    <?php if ($isLeader): ?>
                                    <!-- Upload Next Version Sub-form -->
                                    <details class="version-upload-drawer">
                                        <summary class="btn-glass-subtle">
                                            <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M12 4v16m8-8H4"/></svg>
                                            <span>New Revision</span>
                                        </summary>
                                        <div class="drawer-animated-box">
                                            <form method="POST" action="documents.php" enctype="multipart/form-data" class="js-upload-form">
                                                <?= Csrf::input() ?>
                                                <input type="hidden" name="action" value="upload_document">
                                                <input type="hidden" name="existing_document_id" value="<?= $docId ?>">

                                                <div class="drawer-field">
                                                    <label class="field-label" for="revFile<?= $docId ?>">Upload New Version (v<?= $nextVer ?>) *</label>
                                                    <input type="file" id="revFile<?= $docId ?>" name="deliverable_file" class="form-control-glass js-file-input" data-max-mb="15"
                                                           accept=".pdf,.docx,.pptx,.zip,.tar,.gz,.png,.jpg,.jpeg" required>
                                                </div>

                                                <div class="drawer-field">
                                                    <label class="field-label" for="revNote<?= $docId ?>">Revision Notes / Change Summary *</label>
                                                    <input type="text" id="revNote<?= $docId ?>" name="change_summary" class="form-control-glass" placeholder="e.g. Implemented mentor feedback on ER diagrams" required enterkeyhint="done">
                                                </div>

                                                <button type="submit" class="btn-gradient js-submit-btn" style="width:100%;">
                                                    <span class="spinner" aria-hidden="true"></span>
                                                    <span class="js-submit-label">Publish Revision v<?= $nextVer ?></span>
                                                </button>
                                            </form>
                                        </div>
                                    </details>
                                    <?php endif; ?>
                                </div>
                            </div>

                            <!-- Version History Trail (table on desktop, cards on phones) -->
                            <div class="version-trail-container">
                                <div class="trail-heading">Historical Revision Trail (<?= count($versions) ?> version<?= count($versions) === 1 ? '' : 's' ?>)</div>
                                <div class="ver-wrap">
                                    <table class="ver-table">
                                        <colgroup>
                                            <col class="c-ver"><col class="c-file"><col class="c-size"><col class="c-notes"><col class="c-date"><col class="c-act">
                                        </colgroup>
                                        <thead>
                                            <tr>
                                                <th scope="col">Version</th>
                                                <th scope="col">File</th>
                                                <th scope="col">Size</th>
                                                <th scope="col">Change Summary</th>
                                                <th scope="col">Uploaded</th>
                                                <th scope="col" style="text-align:right;">Action</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($versions as $v): ?>
                                                <?php $isCur = (int)$v['version_number'] === $curVer; ?>
                                                <tr class="<?= $isCur ? 'is-current' : '' ?>">
                                                    <td class="ver-cell" data-label="Version">
                                                        <span>
                                                            <span class="badge badge-info" style="font-size:0.72rem; padding:3px 8px;">v<?= (int)$v['version_number'] ?></span><?php if ($isCur): ?><span class="cur-tag">Current</span><?php endif; ?>
                                                        </span>
                                                    </td>
                                                    <td class="file-cell" data-label="File"><?= $e($v['original_filename']) ?></td>
                                                    <td data-label="Size"><?= $e(Functions::formatBytes((int)$v['file_size_bytes'])) ?></td>
                                                    <td class="notes-cell" data-label="Summary">
                                                        <?php if (!empty($v['change_summary'])): ?>
                                                            &ldquo;<?= $e($v['change_summary']) ?>&rdquo;
                                                        <?php else: ?>
                                                            <span style="color:var(--doc-text-muted);">&mdash;</span>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td data-label="Uploaded">
                                                        <span><?= $e(date('M d, Y', strtotime((string)$v['uploaded_at']))) ?> &bull; <?= $e(date('h:i A', strtotime((string)$v['uploaded_at']))) ?>
                                                        <span class="by">by <?= $e($v['uploader_name']) ?></span></span>
                                                    </td>
                                                    <td class="act-cell">
                                                        <a href="documents.php?download_version_id=<?= (int)$v['id'] ?>" class="btn-glass-subtle btn-sm" style="color:var(--doc-primary);" aria-label="Download version <?= (int)$v['version_number'] ?>">
                                                            <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/></svg>
                                                            Download
                                                        </a>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>
</div>

<?php if ($project && $isLeader && !empty($documents)): ?>
<!-- Delete confirmation dialog -->
<div class="dl-backdrop" id="delModal" role="alertdialog" aria-modal="true" aria-labelledby="delTitle" aria-describedby="delDesc">
    <div class="dl-sheet">
        <div class="dl-icon-wrap" aria-hidden="true">
            <div class="dl-icon">
                <svg width="26" height="26" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
            </div>
        </div>
        <h3 class="dl-title" id="delTitle">Delete this version?</h3>
        <p class="dl-lead" id="delDesc">You're about to permanently delete a version of <strong id="delDocTitle"></strong>.</p>

        <div class="dl-card">
            <span class="dl-card-ico" aria-hidden="true">
                <svg width="20" height="20" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 21h10a2 2 0 002-2V9.414a1 1 0 00-.293-.707l-5.414-5.414A1 1 0 0012.586 3H7a2 2 0 00-2 2v14a2 2 0 002 2z"/></svg>
            </span>
            <div class="dl-card-body">
                <div class="dl-card-file" id="delFile"></div>
                <div class="dl-card-sub" id="delSize"></div>
            </div>
            <span class="dl-ver" id="delVer">v1</span>
        </div>

        <div class="dl-note" id="delNote">
            <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
            <span id="delNoteText"></span>
        </div>

        <form method="POST" action="documents.php" id="delForm">
            <?= Csrf::input() ?>
            <input type="hidden" name="action" value="delete_document">
            <input type="hidden" name="version_id" id="delVersionId" value="">
            <div class="dl-actions">
                <button type="button" class="dl-btn ghost" id="delCancel">Keep it</button>
                <button type="submit" class="dl-btn danger" id="delConfirm">
                    <span class="spinner" aria-hidden="true"></span>
                    <span id="delConfirmLabel">Yes, delete</span>
                </button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<script>
document.addEventListener('DOMContentLoaded', function () {
    'use strict';

    function formatMB(bytes) { return (bytes / (1024 * 1024)).toFixed(2) + ' MB'; }

    /* ---------- File picker feedback + client-side size guard ---------- */
    var dropZone = document.getElementById('dropZone');
    var namePreview = document.getElementById('fileNamePreview');

    document.querySelectorAll('.js-file-input').forEach(function (input) {
        var maxMb = parseFloat(input.getAttribute('data-max-mb') || '15');
        var isMain = input.id === 'deliverableFileInput';

        input.addEventListener('change', function () {
            var file = input.files && input.files[0];
            if (!file) {
                if (isMain && namePreview) { namePreview.classList.remove('show', 'warn'); if (dropZone) { dropZone.classList.remove('has-file'); } }
                return;
            }
            if (file.size > maxMb * 1024 * 1024) {
                input.value = '';
                var msg = 'That file is ' + formatMB(file.size) + ' — the limit is ' + maxMb + ' MB. Please choose a smaller file.';
                if (isMain && namePreview) {
                    namePreview.textContent = msg;
                    namePreview.classList.add('show', 'warn');
                    if (dropZone) { dropZone.classList.remove('has-file'); }
                } else {
                    alert(msg);
                }
                return;
            }
            if (isMain && namePreview) {
                namePreview.textContent = 'Selected: ' + file.name + ' (' + formatMB(file.size) + ')';
                namePreview.classList.remove('warn');
                namePreview.classList.add('show');
                if (dropZone) { dropZone.classList.add('has-file'); }
            }
        });
    });

    if (dropZone) {
        ['dragenter', 'dragover'].forEach(function (t) {
            dropZone.addEventListener(t, function (e) { e.preventDefault(); dropZone.classList.add('dragover'); });
        });
        ['dragleave', 'drop'].forEach(function (t) {
            dropZone.addEventListener(t, function () { dropZone.classList.remove('dragover'); });
        });
    }

    /* ---------- Upload loading state (prevents duplicate uploads on slow mobile networks) ---------- */
    var forms = document.querySelectorAll('.js-upload-form');
    function resetForms() {
        forms.forEach(function (f) {
            var btn = f.querySelector('.js-submit-btn');
            var label = f.querySelector('.js-submit-label');
            if (btn) { btn.disabled = false; btn.classList.remove('is-loading'); }
            if (label && label.dataset.original) { label.textContent = label.dataset.original; }
        });
        var dc = document.getElementById('delConfirm');
        var dl = document.getElementById('delConfirmLabel');
        if (dc) { dc.disabled = false; dc.classList.remove('is-loading'); }
        if (dl) { dl.textContent = 'Yes, delete'; }
    }
    forms.forEach(function (f) {
        f.addEventListener('submit', function () {
            if (!f.checkValidity()) { return; }
            var btn = f.querySelector('.js-submit-btn');
            var label = f.querySelector('.js-submit-label');
            if (btn) {
                if (label) { label.dataset.original = label.textContent; label.textContent = 'Uploading…'; }
                btn.classList.add('is-loading');
                // disable after the submit event has been dispatched
                setTimeout(function () { btn.disabled = true; }, 0);
            }
        });
    });
    window.addEventListener('pageshow', function (e) { if (e.persisted) { resetForms(); } });

    /* ---------- Accordion: only one revision drawer open at a time ---------- */
    var drawers = document.querySelectorAll('details.version-upload-drawer');
    drawers.forEach(function (d) {
        d.addEventListener('toggle', function () {
            if (d.open) {
                drawers.forEach(function (o) { if (o !== d) { o.open = false; } });
                setTimeout(function () { d.scrollIntoView({ behavior: 'smooth', block: 'nearest' }); }, 60);
            }
        });
    });

    /* ---------- Delete confirmation dialog ---------- */
    var modal = document.getElementById('delModal');
    if (modal) {
        var lastTrigger = null;
        var elTitle = document.getElementById('delDocTitle');
        var elFile = document.getElementById('delFile');
        var elSize = document.getElementById('delSize');
        var elVer = document.getElementById('delVer');
        var elNote = document.getElementById('delNoteText');
        var elId = document.getElementById('delVersionId');
        var elForm = document.getElementById('delForm');
        var elConfirm = document.getElementById('delConfirm');
        var elConfirmLabel = document.getElementById('delConfirmLabel');
        var elCancel = document.getElementById('delCancel');

        function openModal(btn) {
            lastTrigger = btn;
            var ver = btn.getAttribute('data-version');
            var prev = parseInt(btn.getAttribute('data-prev') || '0', 10);

            elTitle.textContent = btn.getAttribute('data-doc-title');
            elFile.textContent = btn.getAttribute('data-filename');
            elSize.textContent = btn.getAttribute('data-size');
            elVer.textContent = 'v' + ver;
            elId.value = btn.getAttribute('data-version-id');

            if (prev > 0) {
                elNote.textContent = 'This cannot be undone. Version v' + prev + ' will become the current version of this document.';
            } else {
                elNote.textContent = 'This cannot be undone. v' + ver + ' is the only version, so the whole document will be removed from the repository.';
            }

            elConfirm.disabled = false;
            elConfirm.classList.remove('is-loading');
            elConfirmLabel.textContent = 'Yes, delete v' + ver;

            modal.classList.add('open');
            document.body.classList.add('dl-lock');
            // Focus the safe option first
            setTimeout(function () { elCancel.focus(); }, 60);
        }

        function closeModal() {
            modal.classList.remove('open');
            document.body.classList.remove('dl-lock');
            if (lastTrigger) { lastTrigger.focus(); }
        }

        document.querySelectorAll('.js-delete-btn').forEach(function (btn) {
            btn.addEventListener('click', function () { openModal(btn); });
        });
        elCancel.addEventListener('click', closeModal);
        modal.addEventListener('click', function (e) { if (e.target === modal) { closeModal(); } });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && modal.classList.contains('open')) { closeModal(); }
        });

        // Loading state to prevent double-submits
        elForm.addEventListener('submit', function () {
            elConfirmLabel.textContent = 'Deleting…';
            elConfirm.classList.add('is-loading');
            setTimeout(function () { elConfirm.disabled = true; }, 0);
        });
    }
});
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
