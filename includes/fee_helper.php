<?php
/**
 * VLSI LMS : Fee and Enrollment Helper
 * Offline monthly fee management, grace period tracking, and access gating.
 */

require_once __DIR__ . '/bootstrap.php';

function lms_get_fee_defaults(?PDO $pdo = null): array {
    $defaults = [
        'cycle_days' => (int)lms_config('fees.cycle_days', 30),
        'grace_days' => (int)lms_config('fees.grace_days', 3),
        'payment_instructions' => (string)lms_config('fees.payment_instructions', ''),
        'upi_id' => (string)lms_config('fees.upi_id', ''),
        'support_whatsapp' => (string)lms_config('fees.support_whatsapp', ''),
        'support_email' => (string)lms_config('fees.support_email', '')
    ];

    $db = $pdo ?? get_db();
    if ($db) {
        try {
            $rows = $db->query("SELECT setting_key, setting_value FROM lms_settings WHERE setting_key LIKE 'fee_%'")->fetchAll(PDO::FETCH_KEY_PAIR);
            if (!empty($rows)) {
                if (isset($rows['fee_cycle_days']) && (int)$rows['fee_cycle_days'] > 0) $defaults['cycle_days'] = (int)$rows['fee_cycle_days'];
                if (isset($rows['fee_grace_days']) && (int)$rows['fee_grace_days'] >= 0) $defaults['grace_days'] = (int)$rows['fee_grace_days'];
                if (isset($rows['fee_payment_instructions'])) $defaults['payment_instructions'] = (string)$rows['fee_payment_instructions'];
                if (isset($rows['fee_upi_id'])) $defaults['upi_id'] = (string)$rows['fee_upi_id'];
                if (isset($rows['fee_support_whatsapp'])) $defaults['support_whatsapp'] = (string)$rows['fee_support_whatsapp'];
                if (isset($rows['fee_support_email'])) $defaults['support_email'] = (string)$rows['fee_support_email'];
            }
        } catch (PDOException $e) {
            // Table may not exist before migration 007; silently use config defaults
        }
    }

    return $defaults;
}

/**
 * SQL predicate snippet checking if an enrollment is valid (active and not past grace days).
 */
function lms_enrollment_valid_sql(string $table_alias = 'e'): string {
    return "({$table_alias}.status = 'active' AND ({$table_alias}.expires_at IS NULL OR DATE_ADD({$table_alias}.expires_at, INTERVAL :grace_days DAY) > NOW()))";
}

/**
 * Check if a student has an active, valid enrollment in a program (grace-period aware).
 */
function lms_user_has_valid_enrollment(int $user_id, int $program_id, ?PDO $pdo = null): bool {
    $pdo = $pdo ?? get_db();
    if (!$pdo || $user_id <= 0 || $program_id <= 0) {
        return false;
    }
    $grace_days = (int)lms_get_fee_defaults($pdo)['grace_days'];
    try {
        $stmt = $pdo->prepare("SELECT id FROM enrollments 
            WHERE user_id = :user_id 
              AND program_id = :program_id 
              AND status = 'active' 
              AND (expires_at IS NULL OR DATE_ADD(expires_at, INTERVAL :grace_days DAY) > NOW()) 
            LIMIT 1");
        $stmt->execute([
            ':user_id' => $user_id,
            ':program_id' => $program_id,
            ':grace_days' => $grace_days
        ]);
        return (bool)$stmt->fetchColumn();
    } catch (PDOException $e) {
        error_log("Enrollment valid check error: " . $e->getMessage());
        return false;
    }
}

/**
 * Determine the user fee status across their enrolled programs.
 *
 * @return array{state: 'none'|'ok'|'due_soon'|'grace'|'expired', days_left: int, due_date: string, programs: array}
 */
function lms_fee_state(int $user_id, ?PDO $pdo = null): array {
    $pdo = $pdo ?? get_db();
    if (!$pdo || $user_id <= 0) {
        return ['state' => 'none', 'days_left' => 0, 'due_date' => '', 'programs' => []];
    }
    $grace_days = (int)lms_get_fee_defaults($pdo)['grace_days'];
    try {
        $stmt = $pdo->prepare("SELECT e.*, p.title as program_title, p.slug as program_slug
            FROM enrollments e
            JOIN programs p ON e.program_id = p.id
            WHERE e.user_id = ? AND e.status = 'active'
            ORDER BY e.expires_at ASC");
        $stmt->execute([$user_id]);
        $rows = $stmt->fetchAll();

        if (empty($rows)) {
            return ['state' => 'none', 'days_left' => 0, 'due_date' => '', 'programs' => []];
        }

        $now = time();
        $worst_state = 'ok';
        $min_days_left = 999999;
        $primary_due_date = '';

        // Severity: expired > grace > due_soon > ok
        $severity = ['none' => 0, 'ok' => 1, 'due_soon' => 2, 'grace' => 3, 'expired' => 4];

        foreach ($rows as &$r) {
            if ($r['expires_at'] === null) {
                $r['state'] = 'ok';
                $r['days_left'] = 9999;
                continue;
            }

            $exp_time = strtotime($r['expires_at']);
            $grace_end = $exp_time + ($grace_days * 86400);

            if ($now >= $grace_end) {
                $r['state'] = 'expired';
                $r['days_left'] = 0;
            } elseif ($now > $exp_time) {
                $r['state'] = 'grace';
                $r['days_left'] = (int)ceil(($grace_end - $now) / 86400);
            } elseif ($exp_time - $now <= (3 * 86400)) {
                $r['state'] = 'due_soon';
                $r['days_left'] = (int)ceil(($exp_time - $now) / 86400);
            } else {
                $r['state'] = 'ok';
                $r['days_left'] = (int)ceil(($exp_time - $now) / 86400);
            }

            if ($severity[$r['state']] > $severity[$worst_state]) {
                $worst_state = $r['state'];
                $min_days_left = $r['days_left'];
                $primary_due_date = substr($r['expires_at'], 0, 10);
            }
        }
        unset($r);

        if ($primary_due_date === '' && !empty($rows[0]['expires_at'])) {
            $primary_due_date = substr($rows[0]['expires_at'], 0, 10);
            $min_days_left = $rows[0]['days_left'] ?? 30;
        }

        return [
            'state' => $worst_state,
            'days_left' => $min_days_left === 999999 ? 30 : $min_days_left,
            'due_date' => $primary_due_date,
            'programs' => $rows
        ];
    } catch (PDOException $e) {
        error_log("lms_fee_state error: " . $e->getMessage());
        return ['state' => 'none', 'days_left' => 0, 'due_date' => '', 'programs' => []];
    }
}

/**
 * Extend or create an active monthly enrollment for a student.
 * Advances expires_at from GREATEST(expires_at, NOW()) + INTERVAL days DAY.
 */
function lms_extend_enrollment(PDO $pdo, int $user_id, int $program_id, int $days = 30, string $source = 'offline'): bool {
    if ($user_id <= 0 || $program_id <= 0 || $days <= 0) {
        return false;
    }
    try {
        $chk = $pdo->prepare("SELECT id, expires_at FROM enrollments WHERE user_id = ? AND program_id = ? LIMIT 1");
        $chk->execute([$user_id, $program_id]);
        $existing = $chk->fetch();

        if ($existing) {
            $upd = $pdo->prepare("UPDATE enrollments 
                SET status = 'active',
                    source = ?,
                    reminder_stage = 0,
                    expires_at = DATE_ADD(GREATEST(COALESCE(expires_at, NOW()), NOW()), INTERVAL ? DAY)
                WHERE id = ?");
            $upd->execute([$source, $days, $existing['id']]);
        } else {
            $ins = $pdo->prepare("INSERT INTO enrollments (user_id, program_id, status, fee_model, reminder_stage, source, starts_at, expires_at, created_at)
                VALUES (?, ?, 'active', 'monthly', 0, ?, NOW(), DATE_ADD(NOW(), INTERVAL ? DAY), NOW())");
            $ins->execute([$user_id, $program_id, $source, $days]);
        }
        return true;
    } catch (PDOException $e) {
        error_log("lms_extend_enrollment error: " . $e->getMessage());
        return false;
    }
}
