<?php
/**
 * Student Monthly Fee Notification Banner Component
 * Displays contextual status banners (due_soon, grace, expired) across student portal pages.
 */
require_once __DIR__ . '/fee_helper.php';

$curr_uid = 0;
if (isset($student) && is_array($student) && !empty($student['id'])) {
    $curr_uid = (int)$student['id'];
} elseif (function_exists('auth_user')) {
    $u = auth_user();
    if ($u) {
        $curr_uid = (int)$u['id'];
    }
}

if ($curr_uid > 0) {
    $fee_pdo = isset($pdo) && $pdo instanceof PDO ? $pdo : get_db();
    if ($fee_pdo) {
        $f_state = lms_fee_state($curr_uid, $fee_pdo);
        $st = $f_state['state'] ?? 'good';

        if ($st === 'due_soon') {
            ?>
            <div class="fee-banner fee-banner-amber">
              <div class="fee-banner-body">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                <span><strong>Monthly Fee Due Soon:</strong> Your access renewal is due in <?= (int)$f_state['days_left'] ?> day(s) (due <?= h($f_state['due_date'] ?? '') ?>). Please complete your payment to avoid interruption.</span>
              </div>
              <a href="/student/fees.php" class="btn btn-sm btn-primary nowrap">Pay / Submit Claim &rarr;</a>
            </div>
            <?php
        } elseif ($st === 'grace') {
            ?>
            <div class="fee-banner fee-banner-red">
              <div class="fee-banner-body">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><polygon points="7.86 2 16.14 2 22 7.86 22 16.14 16.14 22 7.86 22 2 16.14 2 7.86 7.86 2"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                <span><strong>Grace Period Active:</strong> Your monthly fee expired on <?= h($f_state['due_date'] ?? '') ?>. You have <?= (int)$f_state['days_left'] ?> day(s) remaining in your grace window before paid lectures and live classes are locked.</span>
              </div>
              <a href="/student/fees.php" class="btn btn-sm btn-danger nowrap">Pay Now / Submit Claim &rarr;</a>
            </div>
            <?php
        } elseif ($st === 'expired') {
            ?>
            <div class="fee-banner fee-banner-locked">
              <div class="fee-banner-body">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                <span><strong>Subscription Renewal Required:</strong> Your access cycle ended on <?= h($f_state['due_date'] ?? '') ?> and the grace period has expired. Renew your subscription to access paid materials and live sessions. Free lectures remain open.</span>
              </div>
              <a href="/student/fees.php" class="btn btn-sm btn-danger nowrap">Renew Access Now &rarr;</a>
            </div>
            <?php
        }
    }
}
?>
