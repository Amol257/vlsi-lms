<?php
require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../includes/fee_helper.php';

header('Content-Type: application/json; charset=utf-8');

$client_ip = get_client_ip();
$raw_body = file_get_contents('php://input');
$signature = $_SERVER['HTTP_X_SIGNATURE'] ?? '';
$timestamp = $_SERVER['HTTP_X_TIMESTAMP'] ?? ($_SERVER['HTTP_X_SIGNATURE_TIMESTAMP'] ?? '');
$secret = lms_config('enrollment.webhook_secret', '');

if (empty($secret)) {
    http_response_code(500);
    echo json_encode(['error' => 'Webhook service is not configured.']);
    exit;
}

// 1. Validate Timestamp Presence and Formatting
if (empty($timestamp) || !is_numeric($timestamp)) {
    lms_audit_log(0, 'enroll_webhook_rejected', 'webhook', null, [
        'reason' => 'missing_or_invalid_timestamp',
        'ip' => $client_ip
    ]);
    http_response_code(401);
    echo json_encode(['error' => 'Unauthorized: Missing or invalid timestamp header.']);
    exit;
}

// 2. Reject Timestamps older than 5 minutes (300 seconds) or excessive future skew
$now = time();
$ts = (int)$timestamp;
if (abs($now - $ts) > 300) {
    lms_audit_log(0, 'enroll_webhook_rejected', 'webhook', null, [
        'reason' => 'timestamp_expired',
        'time_skew' => abs($now - $ts),
        'ip' => $client_ip
    ]);
    http_response_code(401);
    echo json_encode(['error' => 'Unauthorized: Webhook timestamp expired or skew exceeded 5 minutes.']);
    exit;
}

// 3. Validate Body and Signature Presence
if (empty($signature) || empty($raw_body)) {
    lms_audit_log(0, 'enroll_webhook_rejected', 'webhook', null, [
        'reason' => 'missing_signature_or_body',
        'ip' => $client_ip
    ]);
    http_response_code(401);
    echo json_encode(['error' => 'Unauthorized: Missing signature or payload body.']);
    exit;
}

// 4. Verify Cryptographic HMAC Signature (Format: timestamp . "." . raw_body)
$signed_payload = $timestamp . '.' . $raw_body;
$expected = hash_hmac('sha256', $signed_payload, $secret);

if (!hash_equals($expected, $signature)) {
    lms_audit_log(0, 'enroll_webhook_rejected', 'webhook', null, [
        'reason' => 'signature_mismatch',
        'ip' => $client_ip
    ]);
    http_response_code(401);
    echo json_encode(['error' => 'Unauthorized: Invalid webhook signature.']);
    exit;
}

$data = json_decode($raw_body, true);
$email = strtolower(trim($data['user_email'] ?? ''));
$program_slug = trim($data['program_slug'] ?? '');
$source = trim($data['source'] ?? 'import');
$duration_days = (int)($data['duration_days'] ?? 180);

if (empty($email) || empty($program_slug)) {
    http_response_code(400);
    echo json_encode(['error' => 'user_email and program_slug are required.']);
    exit;
}

$pdo = get_db();
if (!$pdo) {
    http_response_code(500);
    echo json_encode(['error' => 'Database connection failed.']);
    exit;
}

try {
    // 5. Locate Program
    $prog_stmt = $pdo->prepare("SELECT id, title FROM programs WHERE slug = ? LIMIT 1");
    $prog_stmt->execute([$program_slug]);
    $program = $prog_stmt->fetch();

    if (!$program) {
        http_response_code(404);
        echo json_encode(['error' => "Program '{$program_slug}' not found."]);
        exit;
    }

    // 6. Locate or create Student User
    $user_stmt = $pdo->prepare("SELECT id, name FROM lms_users WHERE email = ? LIMIT 1");
    $user_stmt->execute([$email]);
    $user = $user_stmt->fetch();

    $user_id = null;
    if ($user) {
        $user_id = (int)$user['id'];
    } else {
        $name_fallback = ucwords(explode('@', $email)[0]);
        $ins_user = $pdo->prepare("INSERT INTO lms_users (name, email, role, status, created_at) VALUES (?, ?, 'student', 'active', NOW())");
        $ins_user->execute([$name_fallback, $email]);
        $user_id = (int)$pdo->lastInsertId();
    }

    // 7. Check if already enrolled to provide explicit idempotent feedback
    $check_stmt = $pdo->prepare("SELECT id, status FROM enrollments WHERE user_id = ? AND program_id = ? LIMIT 1");
    $check_stmt->execute([$user_id, $program['id']]);
    $existing_enr = $check_stmt->fetch();
    $already_enrolled = ($existing_enr && $existing_enr['status'] === 'active');

    // 8. Idempotent Grant or Extend Enrollment using fee_helper
    $ext_ok = lms_extend_enrollment($pdo, $user_id, (int)$program['id'], $duration_days, $source);
    if (!$ext_ok) {
        throw new Exception('Enrollment extension failed');
    }
    $exp_stmt = $pdo->prepare("SELECT expires_at FROM enrollments WHERE user_id = ? AND program_id = ? LIMIT 1");
    $exp_stmt->execute([$user_id, (int)$program['id']]);
    $expires_at = $exp_stmt->fetchColumn() ?: null;

    // Update source if provided
    if ($source !== 'import') {
        $upd_src = $pdo->prepare("UPDATE enrollments SET source = ? WHERE user_id = ? AND program_id = ?");
        $upd_src->execute([$source, $user_id, $program['id']]);
    }

    lms_audit_log($user_id, 'external_enroll_webhook', 'enrollments', $program['id'], [
        'email' => $email,
        'program' => $program['title'],
        'already_enrolled' => $already_enrolled,
        'source' => $source,
        'duration_days' => $duration_days,
        'expires_at' => $expires_at
    ]);

    echo json_encode([
        'success' => true,
        'already_enrolled' => $already_enrolled,
        'user_id' => $user_id,
        'program_id' => $program['id'],
        'expires_at' => $expires_at
    ]);
    exit;

} catch (Exception $e) {
    error_log("Enrollment webhook error: " . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Internal server error processing enrollment grant.']);
    exit;
}
