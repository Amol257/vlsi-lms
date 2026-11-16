<?php
/**
 * Notifications API Endpoint for VLSI LMS
 * Fetches unread notifications and marks notifications as read.
 */
require_once __DIR__ . '/../db.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

$user = auth_user();
if (!$user) {
    http_response_code(401);
    echo json_encode(['error' => 'Unauthorized'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
    exit;
}

$pdo = get_db();
if (!$pdo) {
    http_response_code(500);
    echo json_encode(['error' => 'Database connection unavailable'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
    exit;
}

$uid = (int)$user['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = trim($_POST['action'] ?? '');

    try {
        if ($action === 'mark_read') {
            $notif_id = (int)($_POST['notification_id'] ?? 0);
            if ($notif_id > 0) {
                $stmt = $pdo->prepare("INSERT INTO notification_reads (notification_id, user_id, read_at) 
                    VALUES (?, ?, NOW()) 
                    ON DUPLICATE KEY UPDATE read_at = NOW()");
                $stmt->execute([$notif_id, $uid]);
            }
            echo json_encode(['success' => true], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
            exit;
        } elseif ($action === 'mark_all_read') {
            $stmt = $pdo->prepare("INSERT INTO notification_reads (notification_id, user_id, read_at) 
                SELECT n.id, ?, NOW() 
                FROM notifications n 
                WHERE (n.user_id = ? OR n.user_id IS NULL) 
                ON DUPLICATE KEY UPDATE read_at = NOW()");
            $stmt->execute([$uid, $uid]);
            echo json_encode(['success' => true], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
            exit;
        } else {
            http_response_code(400);
            echo json_encode(['error' => 'Invalid action'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
            exit;
        }
    } catch (PDOException $e) {
        error_log("Notification update error: " . $e->getMessage());
        http_response_code(500);
        echo json_encode(['error' => 'Failed to update notification state'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
        exit;
    }
}

// GET request: Fetch notifications
try {
    $stmt = $pdo->prepare("SELECT n.id, n.title, n.body, n.link, n.created_at, 
        CASE WHEN r.read_at IS NOT NULL THEN 1 ELSE 0 END as is_read 
        FROM notifications n 
        LEFT JOIN notification_reads r ON n.id = r.notification_id AND r.user_id = ? 
        WHERE (n.user_id = ? OR n.user_id IS NULL) 
        ORDER BY n.id DESC LIMIT 15");
    $stmt->execute([$uid, $uid]);
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $unread_count = 0;
    foreach ($items as $item) {
        if (empty($item['is_read'])) {
            $unread_count++;
        }
    }

    echo json_encode([
        'success' => true,
        'unread_count' => $unread_count,
        'notifications' => $items
    ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
    exit;

} catch (PDOException $e) {
    error_log("Notifications fetch error: " . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Failed to fetch notifications'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
    exit;
}
