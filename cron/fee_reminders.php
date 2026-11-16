<?php
/**
 * CLI Scheduled Task: Monthly Fee Reminders and Lockout Notifications
 * Usage: php cron/fee_reminders.php
 * Evaluates active and expiring enrollments, dispatches email reminders, creates in-portal notifications.
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    die("Forbidden: CLI execution only.\n");
}

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../includes/fee_helper.php';
require_once __DIR__ . '/../includes/mailer.php';

$pdo = get_db();
if (!$pdo) {
    die("Database connection failed.\n");
}

$now = time();
$defaults = lms_get_fee_defaults();
$grace_days = (int)$defaults['grace_days'];
$grace_seconds = $grace_days * 86400;

echo "[" . date('Y-m-d H:i:s') . "] Starting fee reminders scan...\n";

try {
    // Select enrollments that have an expiration date
    $stmt = $pdo->query("SELECT e.id, e.user_id, e.program_id, e.expires_at, e.reminder_stage,
        u.name as student_name, u.email as student_email,
        p.title as program_title
        FROM enrollments e
        JOIN lms_users u ON e.user_id = u.id
        JOIN programs p ON e.program_id = p.id
        WHERE e.expires_at IS NOT NULL
        ORDER BY e.id ASC");
    $enrollments = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $sent_count = 0;

    foreach ($enrollments as $enr) {
        $enr_id = (int)$enr['id'];
        $uid = (int)$enr['user_id'];
        $email = $enr['student_email'];
        $name = $enr['student_name'];
        $prog_title = $enr['program_title'];
        $expiry_ts = strtotime($enr['expires_at']);
        $stage = (int)$enr['reminder_stage'];

        $diff = $expiry_ts - $now; // Positive: days remaining until expiry; Negative: expired

        $new_stage = null;
        $subject = '';
        $body = '';
        $notif_title = '';
        $notif_body = '';

        if ($diff > 0) {
            // Future expiry
            $days_left = ceil($diff / 86400);

            if ($days_left <= 1 && $stage < 2) {
                // 1 day before
                $new_stage = 2;
                $notif_title = "Monthly Fee Due Tomorrow: {$prog_title}";
                $notif_body = "Your monthly cycle for {$prog_title} expires tomorrow. Please submit your offline payment to maintain uninterrupted access.";
                $subject = "Action Required: Your VLSI LMS access renewal is due tomorrow";
                $body = "<p>Dear {$name},</p><p>This is a reminder that your monthly fee for <strong>{$prog_title}</strong> is due on <strong>" . date('Y-m-d', $expiry_ts) . "</strong>.</p><p>Please submit your offline payment claim via the student portal to keep your lecture stream and live class access active.</p><p><a href=\"https://learn.vlsiinsights.com/student/fees.php\">Submit Payment Claim &rarr;</a></p>";
            } elseif ($days_left <= 3 && $stage < 1) {
                // 3 days before
                $new_stage = 1;
                $notif_title = "Upcoming Monthly Fee Renewal: {$prog_title}";
                $notif_body = "Your monthly cycle for {$prog_title} expires in 3 days (" . date('Y-m-d', $expiry_ts) . "). Please plan your renewal.";
                $subject = "Notice: Your VLSI LMS access renewal is due in 3 days";
                $body = "<p>Dear {$name},</p><p>Your monthly cycle for <strong>{$prog_title}</strong> is scheduled for renewal on <strong>" . date('Y-m-d', $expiry_ts) . "</strong>.</p><p>To avoid any disruption to your classes and lecture recordings, please renew your monthly fee.</p><p><a href=\"https://learn.vlsiinsights.com/student/fees.php\">View Payment Details &rarr;</a></p>";
            }
        } else {
            // Already past expiry
            $seconds_past = abs($diff);

            if ($seconds_past <= $grace_seconds) {
                // In Grace period
                if ($stage < 3) {
                    $new_stage = 3;
                    $grace_left = ceil(($grace_seconds - $seconds_past) / 86400);
                    $notif_title = "Grace Period Active: {$prog_title}";
                    $notif_body = "Your access expired on " . date('Y-m-d', $expiry_ts) . ". You have {$grace_left} day(s) in grace period before access is suspended.";
                    $subject = "Urgent: Grace period active for your VLSI LMS account";
                    $body = "<p>Dear {$name},</p><p>Your monthly access for <strong>{$prog_title}</strong> expired on " . date('Y-m-d', $expiry_ts) . ".</p><p>You are currently in the {$grace_days}-day grace period with {$grace_left} day(s) remaining. Please settle your fee immediately to prevent lockout.</p><p><a href=\"https://learn.vlsiinsights.com/student/fees.php\">Submit Payment Now &rarr;</a></p>";
                }
            } else {
                // Lockout / Grace period expired
                if ($stage < 4) {
                    $new_stage = 4;
                    $notif_title = "Access Suspended: {$prog_title}";
                    $notif_body = "The grace period for {$prog_title} has ended. Live classes and paid lecture streams are locked until payment is recorded.";
                    $subject = "Notice: Paid access suspended on VLSI LMS";
                    $body = "<p>Dear {$name},</p><p>The grace period for your enrollment in <strong>{$prog_title}</strong> has expired. Your access to paid lectures and live class sessions has been suspended.</p><p>Free preview lectures remain accessible. To restore full access, please record your offline payment claim.</p><p><a href=\"https://learn.vlsiinsights.com/student/fees.php\">Renew and Restore Access &rarr;</a></p>";
                }
            }
        }

        // If a new reminder stage triggered
        if ($new_stage !== null) {
            // 1. Create in-portal notification
            $notif_stmt = $pdo->prepare("INSERT INTO notifications (user_id, title, body, link, created_at) VALUES (?, ?, ?, '/student/fees.php', NOW())");
            $notif_stmt->execute([$uid, $notif_title, $notif_body]);

            // 2. Dispatch email
            lms_send_email($email, $subject, $body, strip_tags($body));

            // 3. Update reminder stage
            $upd = $pdo->prepare("UPDATE enrollments SET reminder_stage = ? WHERE id = ?");
            $upd->execute([$new_stage, $enr_id]);

            $sent_count++;
            echo "Notified user {$uid} ({$email}) for stage {$new_stage}.\n";
        }
    }

    echo "[" . date('Y-m-d H:i:s') . "] Fee scan finished. Total notifications dispatched: {$sent_count}\n";

} catch (PDOException $e) {
    die("Database error during cron execution: " . $e->getMessage() . "\n");
}
