<?php
/**
 * VLSI LMS : Gated Direct Video Streaming Endpoint (HTTP Range / 206 Partial Content)
 * Streams MP4/MKV/WebM videos stored in lms_storage/videos/ after verifying
 * active session concurrency and enrollment/trial access via lms_check_video_access().
 */
require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../includes/video_helper.php';

$user = auth_user();
if (!$user) {
    http_response_code(401);
    die('Unauthorized');
}

$current_sid = session_id();
session_write_close();

$video_id = (int)($_GET['id'] ?? 0);
if ($video_id <= 0) {
    http_response_code(400);
    die('Invalid video ID');
}

$pdo = get_db();
if (!$pdo) {
    http_response_code(500);
    die('Database unavailable');
}

// Single active session check for students
if ($user['role'] === 'student') {
    $s_stmt = $pdo->prepare("SELECT session_id FROM lms_active_session WHERE user_id = ? LIMIT 1");
    $s_stmt->execute([$user['id']]);
    $active_sid = $s_stmt->fetchColumn();
    if (!$active_sid || $active_sid !== $current_sid) {
        http_response_code(401);
        die('Session displaced');
    }
}

$access = lms_check_video_access($user, $video_id, $pdo);
if (!$access['allowed'] || empty($access['video'])) {
    http_response_code(403);
    die('Access denied');
}

$video = $access['video'];
if (($video['video_format'] ?? 'hls') !== 'mp4' || empty($video['file_path'])) {
    http_response_code(404);
    die('Direct video file not available');
}

$full_path = lms_get_mp4_storage_dir() . '/' . basename($video['file_path']);
if (!is_file($full_path)) {
    http_response_code(404);
    die('Video file missing from storage');
}

$ext = strtolower(pathinfo($full_path, PATHINFO_EXTENSION));
$mime_map = [
    'mp4'  => 'video/mp4',
    'webm' => 'video/webm',
    'mkv'  => 'video/x-matroska',
    'mov'  => 'video/quicktime'
];
$mime = $mime_map[$ext] ?? 'video/mp4';

$size = filesize($full_path);
$start = 0;
$end = $size - 1;

header('Content-Type: ' . $mime);
header('Accept-Ranges: bytes');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store, max-age=0');

if (!empty($_SERVER['HTTP_RANGE'])) {
    if (preg_match('/bytes=(\d*)-(\d*)/i', $_SERVER['HTTP_RANGE'], $m)) {
        if ($m[1] !== '') $start = (int)$m[1];
        if ($m[2] !== '') $end = min($end, (int)$m[2]);
    }
    if ($start > $end || $start >= $size) {
        http_response_code(416);
        header("Content-Range: bytes */{$size}");
        exit;
    }
    http_response_code(206);
    header("Content-Range: bytes {$start}-{$end}/{$size}");
} else {
    http_response_code(200);
}

$length = $end - $start + 1;
header("Content-Length: {$length}");

$fp = fopen($full_path, 'rb');
fseek($fp, $start);
$buf = 8192 * 8;
$sent = 0;
while (!feof($fp) && $sent < $length && connection_status() === 0) {
    $read = min($buf, $length - $sent);
    echo fread($fp, $read);
    flush();
    $sent += $read;
}
fclose($fp);
