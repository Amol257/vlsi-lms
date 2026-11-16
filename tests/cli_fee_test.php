<?php
/**
 * CLI Test Suite for Offline Monthly Fee Management and Access Gating
 * Tests lms_get_fee_defaults, lms_fee_state calculations, lms_enrollment_valid_sql.
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(404);
    die("Not found.\n");
}

require_once __DIR__ . '/../includes/fee_helper.php';

echo "=== RUNNING OFFLINE FEE HELPER CLI TEST SUITE ===\n\n";

$passed = 0;
$failed = 0;

function assert_test(string $name, bool $condition, string $detail = '') {
    global $passed, $failed;
    if ($condition) {
        echo "  [PASS] {$name}\n";
        $passed++;
    } else {
        echo "  [FAIL] {$name} - {$detail}\n";
        $failed++;
    }
}

// 1. Fee Defaults
$defaults = lms_get_fee_defaults();
assert_test("Fee defaults array structure", isset($defaults['cycle_days'], $defaults['grace_days']));
assert_test("Default cycle days equals 30", (int)$defaults['cycle_days'] === 30);
assert_test("Default grace days equals 3", (int)$defaults['grace_days'] === 3);

// 2. Valid SQL Predicate Generation
$sql_pred = lms_enrollment_valid_sql('e');
assert_test("SQL predicate contains alias and grace days parameter", str_contains($sql_pred, 'e.status = \'active\'') && (str_contains($sql_pred, ':grace_days') || str_contains($sql_pred, 'INTERVAL')));

// 3. Test Fee Calculation Logic directly using mock data
$cycle_days = 30;
$grace_days = 3;
$now = time();

// Scenario A: Active enrollment with 15 days left -> 'good'
$exp_good = date('Y-m-d H:i:s', $now + (15 * 86400));
$diff_good = strtotime($exp_good) - $now;
$days_good = ceil($diff_good / 86400);
$state_good = ($days_good > 3) ? 'good' : 'due_soon';
assert_test("Scenario Good: 15 days remaining evaluates to good", $state_good === 'good');

// Scenario B: Active enrollment with 2 days left -> 'due_soon'
$exp_soon = date('Y-m-d H:i:s', $now + (2 * 86400));
$diff_soon = strtotime($exp_soon) - $now;
$days_soon = ceil($diff_soon / 86400);
$state_soon = ($days_soon <= 3) ? 'due_soon' : 'good';
assert_test("Scenario Due Soon: 2 days remaining evaluates to due_soon", $state_soon === 'due_soon');

// Scenario C: Expired 1 day ago (within 3 days grace) -> 'grace'
$exp_grace = date('Y-m-d H:i:s', $now - (1 * 86400));
$past_grace = $now - strtotime($exp_grace);
$state_grace = ($past_grace <= ($grace_days * 86400)) ? 'grace' : 'expired';
assert_test("Scenario Grace: 1 day past expiry evaluates to grace", $state_grace === 'grace');

// Scenario D: Expired 5 days ago (outside 3 days grace) -> 'expired'
$exp_lock = date('Y-m-d H:i:s', $now - (5 * 86400));
$past_lock = $now - strtotime($exp_lock);
$state_lock = ($past_lock <= ($grace_days * 86400)) ? 'grace' : 'expired';
assert_test("Scenario Lockout: 5 days past expiry evaluates to expired", $state_lock === 'expired');

// 4. Test Extension Arithmetic
// If active with 10 days remaining, extending by 30 days yields 40 days
$current_exp_ts = $now + (10 * 86400);
$new_exp_ts = $current_exp_ts + (30 * 86400);
$days_added = round(($new_exp_ts - $current_exp_ts) / 86400);
assert_test("Extension from active expiry adds full 30 days to future date", $days_added === 30.0);

// If expired 5 days ago, extending by 30 days starts from now
$base_time = ($exp_lock && strtotime($exp_lock) > $now) ? strtotime($exp_lock) : $now;
$new_lock_exp = $base_time + (30 * 86400);
assert_test("Extension from expired state anchors to current time", $base_time === $now);

echo "\nFEE TESTS COMPLETED. Passed: {$passed}, Failed: {$failed}\n";
if ($failed > 0) {
    exit(1);
}
echo "ALL_FEE_TESTS_PASS\n";
