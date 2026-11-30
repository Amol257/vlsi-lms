<?php
/**
 * Secure File Download Endpoint for VLSI LMS
 * Serves assignment resources and student submissions with role and enrollment authorization.
 */
require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../includes/fee_helper.php';

$user = auth_user();
if (!$user) {
    http_response_code(401);
    header('X-Content-Type-Options: nosniff');
    die("Unauthorized.");
}

$type = trim($_GET['type'] ?? '');
$id = (int)($_GET['id'] ?? 0);

if ($id <= 0 || !in_array($type, ['resource', 'submission'], true)) {
    http_response_code(400);
    header('X-Content-Type-Options: nosniff');
    die("Bad request: Missing or invalid download parameters.");
}

$pdo = get_db();
if (!$pdo) {
    http_response_code(500);
    die("Database connection error.");
}

$file_record = null;
$download_name = 'download';
$storage_subdir = '';

try {
    if ($type === 'resource') {
        $stmt = $pdo->prepare("SELECT r.*, p.id as prog_id, p.title as prog_title 
            FROM resources r 
            LEFT JOIN programs p ON r.program_id = p.id 
            WHERE r.id = ? LIMIT 1");
        $stmt->execute([$id]);
        $res = $stmt->fetch();

        if (!$res) {
            http_response_code(404);
            die("Requested resource file was not found.");
        }

        // Authorization check: Admin/Teacher allowed; Students require approved + (is_free OR valid enrollment + matching batch)
        if ($user['role'] === 'student') {
            if (($res['status'] ?? 'approved') !== 'approved') {
                http_response_code(403);
                die("Access denied: This resource is not published yet.");
            }
            if (empty($res['is_free']) && !empty($res['prog_id'])) {
                if (!lms_user_has_valid_enrollment((int)$user['id'], (int)$res['prog_id'], $pdo)) {
                    http_response_code(403);
                    die("Access denied: An active subscription is required to download this resource.");
                }
                if (!empty($res['batch_id']) && !empty($user['batch_id']) && (int)$res['batch_id'] !== (int)$user['batch_id']) {
                    http_response_code(403);
                    die("Access denied: This resource belongs to a different batch.");
                }
            }
        }

        $file_record = $res['file_path'];
        $download_name = $res['title'] . (pathinfo($res['file_path'], PATHINFO_EXTENSION) ? '.' . pathinfo($res['file_path'], PATHINFO_EXTENSION) : '');
        $storage_subdir = 'resources';

    } elseif ($type === 'submission') {
        $stmt = $pdo->prepare("SELECT s.*, r.title as resource_title 
            FROM submissions s 
            JOIN resources r ON s.resource_id = r.id 
            WHERE s.id = ? LIMIT 1");
        $stmt->execute([$id]);
        $sub = $stmt->fetch();

        if (!$sub) {
            http_response_code(404);
            die("Requested submission was not found.");
        }

        // Authorization check: Admin/Teacher allowed; Student may only download their own submission
        if ($user['role'] === 'student' && (int)$sub['user_id'] !== (int)$user['id']) {
            http_response_code(403);
            die("Access denied: You can only download your own submissions.");
        }

        $file_record = $sub['file_path'];
        $download_name = 'submission_' . $sub['id'] . '_' . basename($sub['file_path']);
        $storage_subdir = 'submissions';
    }
} catch (PDOException $e) {
    error_log("Download lookup error: " . $e->getMessage());
    http_response_code(500);
    die("Server error resolving file download.");
}

if (empty($file_record)) {
    http_response_code(404);
    die("File not registered.");
}

// Locate file on disk with path traversal guard
$candidate_dirs = [
    dirname(__DIR__, 3) . "/lms_storage/{$storage_subdir}",
    dirname(__DIR__, 2) . "/lms_storage/{$storage_subdir}",
    dirname(__DIR__) . "/lms_storage/{$storage_subdir}"
];

$clean_filename = basename($file_record);
$resolved_path = null;

foreach ($candidate_dirs as $cand) {
    $full = $cand . '/' . $clean_filename;
    if (file_exists($full) && is_readable($full)) {
        $resolved_path = $full;
        break;
    }
}

if (!$resolved_path) {
    http_response_code(404);
    die("File not found on storage disk.");
}

// Release session lock before streaming file
session_write_close();

$filesize = filesize($resolved_path);
$finfo = finfo_open(FILEINFO_MIME_TYPE);
$mime = finfo_file($finfo, $resolved_path) ?: 'application/octet-stream';
finfo_close($finfo);

header('Content-Type: ' . $mime);
header('Content-Length: ' . $filesize);
header('Content-Disposition: attachment; filename="' . addslashes(basename($download_name)) . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-transform, no-store, must-revalidate');
header('Pragma: no-cache');

readfile($resolved_path);
exit;
