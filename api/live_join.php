<?php
require_once __DIR__ . '/../db.php';

header('Content-Type: application/json; charset=utf-8');

$user = auth_user();
if (!$user) {
    json_res(['error' => 'Please sign in to join the webinar.'], 401);
}

// 1. Rate Limiting: 10 calls per minute
$client_ip = get_client_ip();
$rate_key = $user['id'] . '_' . $client_ip;
if (!check_rate_limit('live_join', $rate_key, 10, 60)) {
    json_res(['error' => 'Too many join requests. Please wait a minute.'], 429);
}

// 2. Validate Session ID parameter
$session_id = !empty($_GET['id']) ? (int)$_GET['id'] : (!empty($_POST['id']) ? (int)$_POST['id'] : 0);
if ($session_id <= 0) {
    json_res(['error' => 'Invalid webinar session ID.'], 400);
}

$pdo = get_db();
if (!$pdo) {
    json_res(['error' => 'Database connection failed.'], 500);
}

try {
    $stmt = $pdo->prepare("SELECT * FROM live_sessions WHERE id = ? LIMIT 1");
    $stmt->execute([$session_id]);
    $live = $stmt->fetch();

    if (!$live) {
        json_res(['error' => 'Session not found.'], 404);
    }

    // Students must pass enrollment check for class sessions or sessions tied to a program
    if ($user['role'] === 'student') {
        if (!empty($live['program_id']) || ($live['type'] ?? '') === 'class') {
            $prog_id = (int)($live['program_id'] ?? 0);
            if (file_exists(__DIR__ . '/../includes/fee_helper.php')) {
                require_once __DIR__ . '/../includes/fee_helper.php';
                $has_valid = lms_user_has_valid_enrollment((int)$user['id'], $prog_id);
            } else {
                $enr_stmt = $pdo->prepare("SELECT id FROM enrollments WHERE user_id = ? AND program_id = ? AND status = 'active' AND (expires_at IS NULL OR expires_at > NOW()) LIMIT 1");
                $enr_stmt->execute([$user['id'], $prog_id]);
                $has_valid = (bool)$enr_stmt->fetch();
            }
            if (!$has_valid) {
                json_res(['error' => 'Your fees are pending or you are not enrolled in this program. Pay the fees to join live classes.'], 403);
            }
            if (!empty($live['batch_id']) && !empty($user['batch_id']) && (int)$live['batch_id'] !== (int)$user['batch_id']) {
                json_res(['error' => 'This live session is scheduled for a different cohort batch.'], 403);
            }
        }
    }

    // Compute live join window strictly in Asia/Kolkata timezone (10 min prior, start + duration + 30 min)
    $duration_min = !empty($live['duration_min']) ? (int)$live['duration_min'] : 180;
    $tz = new DateTimeZone('Asia/Kolkata');
    $start_dt = new DateTime($live['starts_at'], $tz);
    $starts_at_ts = $start_dt->getTimestamp();
    $now_ts = (new DateTime('now', $tz))->getTimestamp();

    $window_start = $starts_at_ts - (10 * 60);                          // 10 minutes prior
    $window_end = $starts_at_ts + ($duration_min * 60) + (30 * 60);     // duration + 30 min after

    // Students must be within live window; Admins/Teachers may preview anytime
    if ($user['role'] === 'student') {
        if ($now_ts < $window_start) {
            $mins_left = ceil(($starts_at_ts - $now_ts) / 60);
            json_res([
                'error' => "Session is not currently live. It starts in {$mins_left} minutes (access opens 10 minutes prior)."
            ], 403);
        }

        if ($now_ts > $window_end) {
            json_res([
                'error' => 'This live session has concluded.'
            ], 403);
        }
    }

    // Log join event
    lms_audit_log($user['id'], 'join_webinar', 'live_sessions', $session_id, [
        'user_name' => $user['name'],
        'user_email' => $user['email'],
        'role' => $user['role'],
        'ip' => $client_ip
    ]);

    json_res([
        'success' => true,
        'meet_url' => $live['meet_url'],
        'title' => $live['title']
    ]);

} catch (PDOException $e) {
    error_log("Live join error: " . $e->getMessage());
    json_res(['error' => 'Server error retrieving webinar session.'], 500);
}
