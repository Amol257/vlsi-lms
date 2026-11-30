<?php
/**
 * VLSI LMS : Chunked Video Upload Endpoint (200-300 MB+ MP4/MKV/WebM)
 * Accepts 5 MB chunks from Admin or Teacher panel, verifies CSRF & role,
 * reassembles into lms_storage/videos/, and inserts DB record:
 *   - Admin upload -> status = 'approved' (live immediately)
 *   - Teacher upload -> status = 'pending' (requires Admin approval)
 */
require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../includes/video_helper.php';

header('Content-Type: application/json; charset=utf-8');

$user = require_role(['admin', 'teacher']);
require_csrf();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_res(['success' => false, 'error' => 'Method not allowed'], 405);
}

$pdo = get_db();
if (!$pdo) {
    json_res(['success' => false, 'error' => 'Database unavailable'], 500);
}

if (empty($_FILES['chunk']) || $_FILES['chunk']['error'] !== UPLOAD_ERR_OK) {
    json_res(['success' => false, 'error' => 'Missing or invalid file chunk'], 400);
}

$upload_id    = preg_replace('/[^a-zA-Z0-9_-]/', '', $_POST['upload_id'] ?? '');
$file_name    = basename($_POST['file_name'] ?? 'lecture.mp4');
$chunk_index  = (int)($_POST['chunk_index'] ?? 0);
$total_chunks = (int)($_POST['total_chunks'] ?? 1);

if (!$upload_id || $total_chunks < 1 || $chunk_index < 0 || $chunk_index >= $total_chunks) {
    json_res(['success' => false, 'error' => 'Invalid chunk parameters'], 400);
}

$ext = strtolower(pathinfo($file_name, PATHINFO_EXTENSION));
$allowed_exts = ['mp4', 'mkv', 'webm', 'mov'];
if (!in_array($ext, $allowed_exts, true)) {
    json_res(['success' => false, 'error' => 'Unsupported video format. Allowed: MP4, MKV, WebM, MOV'], 400);
}

$storage_dir = lms_get_mp4_storage_dir();
$tmp_dir = $storage_dir . '/_chunks/' . $upload_id;
if (!is_dir($tmp_dir)) {
    @mkdir($tmp_dir, 0755, true);
}

$part_path = $tmp_dir . '/' . sprintf('%06d.part', $chunk_index);
if (!move_uploaded_file($_FILES['chunk']['tmp_name'], $part_path)) {
    json_res(['success' => false, 'error' => 'Failed to write chunk ' . $chunk_index], 500);
}

// More chunks remaining
if ($chunk_index + 1 < $total_chunks) {
    json_res([
        'success' => true,
        'completed' => false,
        'chunk_index' => $chunk_index
    ]);
}

// All chunks received — assemble final video file
$title        = trim($_POST['title'] ?? '');
$program_id   = (int)($_POST['program_id'] ?? 1);
$batch_id     = !empty($_POST['batch_id']) ? (int)$_POST['batch_id'] : null;
$is_trial     = !empty($_POST['is_trial']) ? 1 : 0;
$duration_sec = max(60, (int)($_POST['duration_min'] ?? 60) * 60);
$description  = trim($_POST['description'] ?? '');

if ($title === '') {
    $title = pathinfo($file_name, PATHINFO_FILENAME);
}

$safe_base = preg_replace('/[^a-zA-Z0-9_-]/', '_', pathinfo($file_name, PATHINFO_FILENAME));
$final_filename = date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '_' . substr($safe_base, 0, 40) . '.' . $ext;
$dest_path = $storage_dir . '/' . $final_filename;

$out = @fopen($dest_path, 'wb');
if (!$out) {
    json_res(['success' => false, 'error' => 'Cannot create destination video file on server'], 500);
}

for ($i = 0; $i < $total_chunks; $i++) {
    $part = $tmp_dir . '/' . sprintf('%06d.part', $i);
    if (!file_exists($part)) {
        fclose($out);
        @unlink($dest_path);
        json_res(['success' => false, 'error' => 'Missing chunk ' . $i . ' during assembly'], 500);
    }
    $in = fopen($part, 'rb');
    stream_copy_to_stream($in, $out);
    fclose($in);
    @unlink($part);
}
fclose($out);
@rmdir($tmp_dir);

$size_bytes = (int)filesize($dest_path);
$status = ($user['role'] === 'admin') ? 'approved' : 'pending';

try {
    $ins = $pdo->prepare("INSERT INTO videos 
        (program_id, batch_id, title, sort_order, description, is_trial, status, uploaded_by, video_format, hls_dir, key_enc, file_path, duration_sec, size_bytes, created_at) 
        VALUES (?, ?, ?, 0, ?, ?, ?, ?, 'mp4', '', '', ?, ?, ?, NOW())");
    $ins->execute([
        $program_id,
        $batch_id,
        $title,
        $description,
        $is_trial,
        $status,
        $user['id'],
        $final_filename,
        $duration_sec,
        $size_bytes
    ]);
    $video_id = (int)$pdo->lastInsertId();

    lms_audit_log($user['id'], 'upload_mp4_video', 'videos', $video_id, [
        'title' => $title,
        'program_id' => $program_id,
        'batch_id' => $batch_id,
        'is_trial' => $is_trial,
        'status' => $status,
        'size_bytes' => $size_bytes
    ]);

    json_res([
        'success' => true,
        'completed' => true,
        'video_id' => $video_id,
        'status' => $status,
        'size_bytes' => $size_bytes
    ]);
} catch (PDOException $e) {
    @unlink($dest_path);
    error_log("Chunked video DB insert error: " . $e->getMessage());
    json_res(['success' => false, 'error' => 'Database error saving video record'], 500);
}
