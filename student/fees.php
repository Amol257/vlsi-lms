<?php
require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../includes/fee_helper.php';

$student = require_role(['student', 'admin', 'teacher']);
$pdo = get_db();

if (!$pdo) {
    http_response_code(500);
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Database Error</title><link rel="stylesheet" href="/assets/style.css"></head><body style="padding:40px;text-align:center;"><h2>Database Connection Unavailable</h2><p class="muted">The LMS database is temporarily unreachable. Please contact the system administrator.</p></body></html>';
    exit;
}

$notice = '';
$error = '';

$defaults = lms_get_fee_defaults();
$fee_state = lms_fee_state((int)$student['id'], $pdo);

// Handle Student Payment Claim Submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'submit_claim') {
        $program_id = (int)($_POST['program_id'] ?? 0);
        $amount_inr = (int)($_POST['amount_inr'] ?? 0);
        $method = $_POST['method'] ?? 'upi';
        $reference = trim($_POST['reference'] ?? '');
        $notes = trim($_POST['notes'] ?? '');

        if ($program_id <= 0 || $amount_inr <= 0 || empty($reference)) {
            $error = 'Program, amount, and payment reference (UTR / Transaction ID) are required.';
        } elseif (!in_array($method, ['cash', 'upi', 'bank', 'other'], true)) {
            $error = 'Invalid payment method selected.';
        } else {
            try {
                // Check for duplicate claim with same reference
                $dup = $pdo->prepare("SELECT id, status FROM payment_claims WHERE user_id = ? AND reference = ? LIMIT 1");
                $dup->execute([$student['id'], $reference]);
                $existing_claim = $dup->fetch();

                if ($existing_claim) {
                    $error = "A claim with reference '{$reference}' has already been submitted (Status: " . strtoupper($existing_claim['status']) . ").";
                } else {
                    $stmt = $pdo->prepare("INSERT INTO payment_claims (user_id, program_id, amount_inr, method, reference, notes, status, created_at)
                        VALUES (?, ?, ?, ?, ?, ?, 'pending', NOW())");
                    $stmt->execute([
                        $student['id'],
                        $program_id,
                        $amount_inr,
                        $method,
                        $reference,
                        !empty($notes) ? $notes : null
                    ]);
                    $claim_id = (int)$pdo->lastInsertId();

                    lms_audit_log($student['id'], 'submit_payment_claim', 'payment_claims', $claim_id, [
                        'program_id' => $program_id,
                        'amount_inr' => $amount_inr,
                        'reference' => $reference
                    ]);

                    $notice = "Your payment claim has been submitted successfully! An administrator will verify the transaction and extend your access shortly.";
                }
            } catch (PDOException $e) {
                $error = 'Failed to submit payment claim: ' . $e->getMessage();
            }
        }
    }
}

// Fetch programs for dropdown
$programs = [];
try {
    $programs = $pdo->query("SELECT id, title, price_inr FROM programs WHERE is_active = 1 ORDER BY id ASC")->fetchAll();
} catch (PDOException $e) {}

// Fetch student payment history
$receipts = [];
try {
    $r_stmt = $pdo->prepare("SELECT p.*, pr.title as program_title 
        FROM payments p
        JOIN programs pr ON p.program_id = pr.id
        WHERE p.user_id = ? AND p.status = 'confirmed'
        ORDER BY p.id DESC");
    $r_stmt->execute([$student['id']]);
    $receipts = $r_stmt->fetchAll();
} catch (PDOException $e) {}

// Preselected program from GET parameter
$preselected_program = (int)($_GET['program'] ?? 0);
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="<?= h(csrf_token()) ?>">
<title>Fee Status &amp; Receipts - VLSI LMS</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap">
<link rel="stylesheet" href="<?= h(lms_asset('/assets/style.css')) ?>">
</head>
<body class="role-student">
<div class="shell">
  <?php 
  $active_tab = 'fees';
  include __DIR__ . '/../includes/sidebar_student.php'; 
  ?>

  <div class="main">
    <header class="topbar">
      <button class="icon-btn menu-btn"><svg class="ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="18" x2="21" y2="18"/></svg></button>
      <h1>Monthly Fees &amp; Payment Receipts</h1>
      <div class="top-user">
        <?php include __DIR__ . '/../includes/topbar_student_bell.php'; ?>
        <a href="/student/index.php" class="btn btn-sm">Return to Dashboard</a>
      </div>
    </header>

    <main class="content">
      <?php if (!empty($_GET['expired'])): ?>
        <div class="alert alert-danger">
          <span>Subscription required: Please renew or submit your fee payment below to unlock paid lectures and live classes. Free preview lectures remain available on your <a href="/student/index.php" style="color:inherit;text-decoration:underline;">Dashboard</a>.</span>
        </div>
      <?php endif; ?>
      <?php if (!empty($notice)): ?>
        <div class="alert alert-success"><?= h($notice) ?></div>
      <?php endif; ?>

      <?php if (!empty($error)): ?>
        <div class="alert alert-danger"><?= h($error) ?></div>
      <?php endif; ?>

      <!-- 1. FEE STATE BANNER -->
      <?php if ($fee_state['state'] === 'expired'): ?>
        <div class="state-banner state-banner-expired row-gap" style="align-items:flex-start;">
          <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" style="flex:none;color:var(--red);margin-top:2px;"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
          <div>
            <div class="state-banner-title" style="color:var(--red);">Monthly Access Expired</div>
            <p class="state-banner-sub" style="margin:0;">
              Your fee cycle has expired and the grace window has elapsed. Paid lecture recordings and live class access are temporarily locked. Free preview lectures remain accessible. Please transfer your monthly fee below to restore full access.
            </p>
          </div>
        </div>
      <?php elseif ($fee_state['state'] === 'grace'): ?>
        <div class="state-banner state-banner-grace row-gap" style="align-items:flex-start;">
          <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" style="flex:none;color:var(--amber);margin-top:2px;"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
          <div>
            <div class="state-banner-title" style="color:var(--amber);">Grace Period Active (<?= $fee_state['days_left'] ?> Day<?= $fee_state['days_left'] == 1 ? '' : 's' ?> Remaining)</div>
            <p class="state-banner-sub" style="margin:0;">
              Your fee cycle ended on <?= h($fee_state['due_date']) ?>. You are currently in the <?= (int)$defaults['grace_days'] ?>-day grace period. Access will be locked once grace days expire. Please clear your fee today.
            </p>
          </div>
        </div>
      <?php elseif ($fee_state['state'] === 'due_soon'): ?>
        <div class="state-banner state-banner-due row-gap" style="align-items:flex-start;">
          <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" style="flex:none;color:var(--amber);margin-top:2px;"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
          <div>
            <div class="state-banner-title" style="color:var(--amber);">Next Fee Due Soon (<?= $fee_state['days_left'] ?> Day<?= $fee_state['days_left'] == 1 ? '' : 's' ?> Left)</div>
            <p class="state-banner-sub" style="margin:0;">
              Your next cycle fee is due on <b><?= h($fee_state['due_date']) ?></b>. Transfer offline and submit your claim to ensure uninterrupted classroom streaming.
            </p>
          </div>
        </div>
      <?php elseif ($fee_state['state'] === 'ok'): ?>
        <div class="state-banner state-banner-good row-gap" style="align-items:flex-start;">
          <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" style="flex:none;color:var(--green);margin-top:2px;"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
          <div>
            <div class="state-banner-title" style="color:var(--green);">Enrollment Access Active</div>
            <p class="state-banner-sub" style="margin:0;">
              Your monthly enrollment is active and fully verified. Next cycle renewal is due on <b><?= h($fee_state['due_date']) ?></b> (<?= $fee_state['days_left'] ?> days remaining).
            </p>
          </div>
        </div>
      <?php else: ?>
        <div class="state-banner row-gap" style="align-items:flex-start;background:var(--surface);">
          <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" style="flex:none;color:var(--muted);margin-top:2px;"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
          <div>
            <div class="state-banner-title">No Active Monthly Subscription</div>
            <p class="state-banner-sub" style="margin:0;">
              You do not have an active paid program enrollment. You may watch our free preview lectures or enroll in one of our flagship programs below.
            </p>
          </div>
        </div>
      <?php endif; ?>

      <!-- 2. PAYMENT INSTRUCTIONS -->
      <section class="card">
        <h2>Offline Payment Instructions</h2>
        <p class="muted">
          All program admissions and monthly fee extensions are processed offline (Cash, UPI, or Direct Bank Transfer). No online payment gateway charges apply.
        </p>

        <?php if (!empty($defaults['payment_instructions'])): ?>
          <div class="alert alert-info" style="white-space: pre-line;">
            <?= h($defaults['payment_instructions']) ?>
          </div>
        <?php endif; ?>

        <div class="upi-box">
          <div class="row-between">
            <div>
              <div class="small muted">UPI Payment ID</div>
              <div class="upi-id-row">
                <code><?= !empty($defaults['upi_id']) ? h($defaults['upi_id']) : 'payments@vlsiinsights' ?></code>
              </div>
            </div>
            <div class="btn-group">
              <?php if (!empty($defaults['support_whatsapp'])): ?>
                <a href="https://wa.me/<?= preg_replace('/\D/', '', $defaults['support_whatsapp']) ?>" target="_blank" class="btn btn-sm btn-outline">
                  WhatsApp: <?= h($defaults['support_whatsapp']) ?>
                </a>
              <?php endif; ?>
              <?php if (!empty($defaults['support_email'])): ?>
                <a href="mailto:<?= h($defaults['support_email']) ?>" class="btn btn-sm btn-outline">
                  <?= h($defaults['support_email']) ?>
                </a>
              <?php endif; ?>
            </div>
          </div>
        </div>
      </section>

      <!-- 3. CLAIM PAYMENT FORM -->
      <section class="card" style="margin-bottom: 24px;">
        <div class="card-head">
          <div>
            <h2 style="font-size: 18px; margin: 0 0 4px 0;">Claim / Report Offline Payment</h2>
            <p class="small muted" style="margin: 0;">Already completed your transfer? Enter your transaction reference below to verify access.</p>
          </div>
        </div>

        <form method="post" action="fees.php" class="form">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="submit_claim">

          <div class="grid-2">
            <label>Program *
              <select name="program_id" id="claimProgSelect" required onchange="setClaimPrice()">
                <option value="">Select Enrolled Program</option>
                <?php foreach ($programs as $p): ?>
                  <option value="<?= (int)$p['id'] ?>" data-price="<?= (int)$p['price_inr'] ?>" <?= ($preselected_program === (int)$p['id']) ? 'selected' : '' ?>>
                    <?= h($p['title']) ?> (INR <?= number_format($p['price_inr']) ?>)
                  </option>
                <?php endforeach; ?>
              </select>
            </label>

            <label>Amount Transferred (INR) *
              <input type="number" name="amount_inr" id="claimAmountInput" required min="1" placeholder="e.g. 5000">
            </label>
          </div>

          <div class="grid-2">
            <label>Payment Method *
              <select name="method" required>
                <option value="upi">UPI / GPay / PhonePe / Paytm</option>
                <option value="bank">Bank Transfer (NEFT / IMPS / RTGS)</option>
                <option value="cash">Direct Cash</option>
                <option value="other">Other</option>
              </select>
            </label>

            <label>UTR / Transaction ID / Reference Number *
              <input type="text" name="reference" required placeholder="12-digit UTR or bank reference code">
            </label>
          </div>

          <label>Additional Notes (Optional)
            <textarea name="notes" rows="2" placeholder="Account holder name, timestamp, or any additional payment details..."></textarea>
          </label>

          <button type="submit" class="btn btn-primary" style="margin-top: 10px;">Submit Payment Claim</button>
        </form>
      </section>

      <!-- 4. PAST RECEIPTS LIST -->
      <section class="card flush">
        <div class="card-head pad">
          <h2 style="font-size: 18px; margin: 0;">Payment History &amp; Official Receipts (<?= count($receipts) ?>)</h2>
        </div>
        <div class="table-wrap">
          <table>
            <thead>
              <tr>
                <th>Receipt #</th>
                <th>Program</th>
                <th>Amount</th>
                <th>Method</th>
                <th>Reference</th>
                <th>Paid Date</th>
                <th>Access Days</th>
                <th class="right">Print</th>
              </tr>
            </thead>
            <tbody>
              <?php if (empty($receipts)): ?>
                <tr><td colspan="8" style="text-align: center; color: var(--muted); padding: 32px;">No payment receipts recorded for your account yet.</td></tr>
              <?php else: ?>
                <?php foreach ($receipts as $r): ?>
                  <tr>
                    <td class="font-mono">REC-<?= date('Ym', strtotime($r['created_at'])) ?>-<?= str_pad($r['id'], 5, '0', STR_PAD_LEFT) ?></td>
                    <td><b><?= h($r['program_title']) ?></b></td>
                    <td><b>INR <?= number_format($r['amount_inr']) ?></b></td>
                    <td><span class="badge badge-grey"><?= strtoupper($r['method']) ?></span></td>
                    <td><code class="small"><?= h($r['reference'] ?? 'Confirmed') ?></code></td>
                    <td class="small muted"><?= h($r['paid_on'] ?? substr($r['created_at'], 0, 10)) ?></td>
                    <td><?= (int)$r['days_granted'] ?> days</td>
                    <td class="right">
                      <a href="/admin/receipt.php?id=<?= (int)$r['id'] ?>" target="_blank" class="btn btn-sm btn-outline">Receipt &rarr;</a>
                    </td>
                  </tr>
                <?php endforeach; ?>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </section>
    </main>
  </div>
</div>

<script src="<?= h(lms_asset('/assets/app.js')) ?>"></script>
<script src="/assets/heartbeat.js"></script>
<script>
function setClaimPrice() {
  const sel = document.getElementById('claimProgSelect');
  const opt = sel.options[sel.selectedIndex];
  if (opt && opt.dataset.price) {
    document.getElementById('claimAmountInput').value = opt.dataset.price;
  }
}
document.addEventListener('DOMContentLoaded', setClaimPrice);
</script>
</body>
</html>
