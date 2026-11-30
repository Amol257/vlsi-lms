<?php
require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../includes/fee_helper.php';

$admin = require_role(['admin']);
$pdo = get_db();

if (!$pdo) {
    http_response_code(500);
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Database Error</title><link rel="stylesheet" href="/assets/style.css"></head><body style="padding:40px;text-align:center;"><h2>Database Connection Unavailable</h2><p class="muted">The LMS database is temporarily unreachable. Please contact the system administrator.</p></body></html>';
    exit;
}

$notice = '';
$error = '';

// Handle CSV export
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=lms_payments_' . date('Ymd_His') . '.csv');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['ID', 'Student Name', 'Email', 'Program', 'Amount INR', 'Method', 'Reference', 'Paid On', 'Days Granted', 'Status', 'Recorded At']);

    $q = $pdo->query("SELECT p.*, u.name as student_name, u.email as student_email, pr.title as program_title 
        FROM payments p
        JOIN lms_users u ON p.user_id = u.id
        JOIN programs pr ON p.program_id = pr.id
        ORDER BY p.id DESC");
    while ($row = $q->fetch()) {
        fputcsv($out, [
            $row['id'],
            $row['student_name'],
            $row['student_email'],
            $row['program_title'],
            $row['amount_inr'],
            strtoupper($row['method']),
            $row['reference'] ?? '',
            $row['paid_on'] ?? '',
            $row['days_granted'],
            $row['status'],
            $row['created_at']
        ]);
    }
    fclose($out);
    exit;
}

// Handle POST actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'record_payment') {
        $user_id = (int)($_POST['user_id'] ?? 0);
        $program_id = (int)($_POST['program_id'] ?? 0);
        $amount_inr = (int)($_POST['amount_inr'] ?? 0);
        $method = $_POST['method'] ?? 'upi';
        $reference = trim($_POST['reference'] ?? '');
        $paid_on = !empty($_POST['paid_on']) ? trim($_POST['paid_on']) : date('Y-m-d');
        $days_granted = (int)($_POST['days_granted'] ?? 30);
        $note = trim($_POST['note'] ?? '');

        if ($user_id <= 0 || $program_id <= 0 || $amount_inr <= 0) {
            $error = 'Valid student, program, and payment amount are required.';
        } elseif (!in_array($method, ['cash', 'upi', 'bank', 'other'], true)) {
            $error = 'Invalid payment method selected.';
        } elseif ($days_granted <= 0) {
            $error = 'Days granted must be at least 1.';
        } else {
            try {
                $pdo->beginTransaction();

                $stmt = $pdo->prepare("INSERT INTO payments (user_id, program_id, amount_inr, method, reference, paid_on, days_granted, received_by, note, status, created_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'confirmed', NOW())");
                $stmt->execute([
                    $user_id,
                    $program_id,
                    $amount_inr,
                    $method,
                    !empty($reference) ? $reference : null,
                    $paid_on,
                    $days_granted,
                    $admin['id'],
                    !empty($note) ? $note : null
                ]);
                $payment_id = (int)$pdo->lastInsertId();

                // Extend enrollment access
                lms_extend_enrollment($pdo, $user_id, $program_id, $days_granted, 'offline');

                // Audit log
                lms_audit_log($admin['id'], 'record_offline_payment', 'payments', $payment_id, [
                    'user_id' => $user_id,
                    'program_id' => $program_id,
                    'amount_inr' => $amount_inr,
                    'method' => $method,
                    'days_granted' => $days_granted
                ]);

                $pdo->commit();
                $notice = "Payment #{$payment_id} recorded successfully. Student access extended by {$days_granted} days.";
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $error = 'Failed to record payment: ' . $e->getMessage();
            }
        }
    } elseif ($action === 'review_claim') {
        $claim_id = (int)($_POST['claim_id'] ?? 0);
        $decision = $_POST['decision'] ?? '';

        if ($claim_id <= 0 || !in_array($decision, ['approve', 'reject'], true)) {
            $error = 'Invalid claim review parameters.';
        } else {
            try {
                $stmt = $pdo->prepare("SELECT * FROM payment_claims WHERE id = ? LIMIT 1");
                $stmt->execute([$claim_id]);
                $claim = $stmt->fetch();

                if (!$claim) {
                    $error = 'Payment claim not found.';
                } elseif ($claim['status'] !== 'pending') {
                    $error = 'This claim has already been reviewed.';
                } else {
                    $pdo->beginTransaction();

                    if ($decision === 'approve') {
                        $days_to_grant = max(1, (int)($_POST['days_granted'] ?? lms_get_fee_defaults($pdo)['cycle_days']));

                        $ins_pay = $pdo->prepare("INSERT INTO payments (user_id, program_id, amount_inr, method, reference, paid_on, days_granted, received_by, note, status, created_at)
                            VALUES (?, ?, ?, ?, ?, CURDATE(), ?, ?, ?, 'confirmed', NOW())");
                        $ins_pay->execute([
                            $claim['user_id'],
                            $claim['program_id'],
                            $claim['amount_inr'],
                            $claim['method'],
                            $claim['reference'],
                            $days_to_grant,
                            $admin['id'],
                            'Approved student self-reported payment claim #' . $claim_id
                        ]);
                        $new_pay_id = (int)$pdo->lastInsertId();

                        lms_extend_enrollment($pdo, (int)$claim['user_id'], (int)$claim['program_id'], $days_to_grant, 'offline');

                        $upd_claim = $pdo->prepare("UPDATE payment_claims SET status = 'approved', reviewed_by = ?, reviewed_at = NOW() WHERE id = ?");
                        $upd_claim->execute([$admin['id'], $claim_id]);

                        lms_audit_log($admin['id'], 'approve_payment_claim', 'payment_claims', $claim_id, [
                            'payment_id' => $new_pay_id,
                            'amount_inr' => $claim['amount_inr']
                        ]);

                        $notice = "Claim #{$claim_id} approved. Generated Payment #{$new_pay_id}.";
                    } else {
                        $upd_claim = $pdo->prepare("UPDATE payment_claims SET status = 'rejected', reviewed_by = ?, reviewed_at = NOW() WHERE id = ?");
                        $upd_claim->execute([$admin['id'], $claim_id]);

                        lms_audit_log($admin['id'], 'reject_payment_claim', 'payment_claims', $claim_id, []);
                        $notice = "Claim #{$claim_id} rejected.";
                    }

                    $pdo->commit();
                }
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $error = 'Failed to process claim review: ' . $e->getMessage();
            }
        }
    } elseif ($action === 'save_fee_settings') {
        $pairs = [
            'fee_cycle_days' => (string)max(1, (int)($_POST['cycle_days'] ?? 30)),
            'fee_grace_days' => (string)max(0, (int)($_POST['grace_days'] ?? 3)),
            'fee_upi_id' => trim($_POST['upi_id'] ?? ''),
            'fee_support_whatsapp' => trim($_POST['support_whatsapp'] ?? ''),
            'fee_support_email' => trim($_POST['support_email'] ?? ''),
            'fee_payment_instructions' => trim($_POST['payment_instructions'] ?? '')
        ];
        try {
            $up = $pdo->prepare("INSERT INTO lms_settings (setting_key, setting_value, updated_by, updated_at) VALUES (?, ?, ?, NOW()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by), updated_at = NOW()");
            foreach ($pairs as $k => $v) {
                $up->execute([$k, $v, $admin['id']]);
            }
            lms_audit_log($admin['id'], 'update_fee_settings', 'lms_settings', null, ['upi_id' => $pairs['fee_upi_id'], 'cycle_days' => $pairs['fee_cycle_days']]);
            $notice = 'Fee & payment settings saved to database. All students will see these immediately.';
        } catch (PDOException $e) {
            $error = 'Failed to save settings: ' . $e->getMessage();
        }
    }
}
$fee_defaults = lms_get_fee_defaults($pdo);

// Fetch filter options
$students = [];
$programs = [];
try {
    $students = $pdo->query("SELECT id, name, email FROM lms_users WHERE role = 'student' ORDER BY name ASC")->fetchAll();
    $programs = $pdo->query("SELECT id, title, price_inr FROM programs ORDER BY id ASC")->fetchAll();
} catch (PDOException $e) {}

// Fetch pending claims
$pending_claims = [];
try {
    $c_stmt = $pdo->query("SELECT pc.*, u.name as student_name, u.email as student_email, p.title as program_title
        FROM payment_claims pc
        JOIN lms_users u ON pc.user_id = u.id
        JOIN programs p ON pc.program_id = p.id
        WHERE pc.status = 'pending'
        ORDER BY pc.id ASC");
    $pending_claims = $c_stmt->fetchAll();
} catch (PDOException $e) {}

// Filter parameters
$search = trim($_GET['search'] ?? '');
$filter_program = (int)($_GET['program'] ?? 0);
$filter_method = trim($_GET['method'] ?? '');

$payments_query = "SELECT p.*, u.name as student_name, u.email as student_email, pr.title as program_title
    FROM payments p
    JOIN lms_users u ON p.user_id = u.id
    JOIN programs pr ON p.program_id = pr.id
    WHERE 1=1";
$params = [];

if ($search !== '') {
    $payments_query .= " AND (u.name LIKE ? OR u.email LIKE ? OR p.reference LIKE ?)";
    $like = '%' . $search . '%';
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
}
if ($filter_program > 0) {
    $payments_query .= " AND p.program_id = ?";
    $params[] = $filter_program;
}
if ($filter_method !== '' && in_array($filter_method, ['cash', 'upi', 'bank', 'other'], true)) {
    $payments_query .= " AND p.method = ?";
    $params[] = $filter_method;
}

$payments_query .= " ORDER BY p.id DESC LIMIT 100";
$stmt = $pdo->prepare($payments_query);
$stmt->execute($params);
$payments = $stmt->fetchAll();
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Offline Payments &amp; Fee Management - VLSI LMS</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap">
<link rel="stylesheet" href="/assets/style.css">
<style>
.modal-overlay {
  display: none;
  position: fixed;
  inset: 0;
  background: rgba(15, 23, 42, 0.55);
  backdrop-filter: blur(2px);
  z-index: 1000;
  align-items: center;
  justify-content: center;
  padding: 16px;
}
.modal-overlay.open {
  display: flex;
}
.modal-dialog {
  background: #ffffff;
  border-radius: 12px;
  width: 100%;
  max-width: 520px;
  box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.15);
}
.modal-head {
  display: flex;
  justify-content: space-between;
  align-items: center;
  padding: 16px 20px;
  border-bottom: 1px solid var(--line);
}
.modal-head h3 {
  margin: 0;
  font-size: 17px;
  color: var(--ink);
}
.modal-close {
  background: none;
  border: none;
  font-size: 22px;
  line-height: 1;
  color: var(--muted);
  cursor: pointer;
}
.modal-body {
  padding: 20px;
}
.modal-foot {
  display: flex;
  justify-content: flex-end;
  gap: 10px;
  padding: 14px 20px;
  background: #f8fafc;
  border-top: 1px solid var(--line);
  border-radius: 0 0 12px 12px;
}
.form-row {
  margin-bottom: 14px;
}
.form-row label {
  display: block;
  font-size: 13px;
  font-weight: 600;
  color: var(--ink);
  margin-bottom: 6px;
}
.form-row input,
.form-row select,
.form-row textarea {
  width: 100%;
  padding: 8px 12px;
  font-size: 14px;
  border: 1px solid var(--line);
  border-radius: 6px;
  background: #ffffff;
  color: var(--ink);
  box-sizing: border-box;
}
</style>
</head>
<body class="role-admin">
<div class="shell">
  <?php 
  $active_tab = 'payments';
  include __DIR__ . '/../includes/sidebar_admin.php'; 
  ?>

  <div class="main">
    <header class="topbar">
      <button class="icon-btn menu-btn"><svg class="ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="18" x2="21" y2="18"/></svg></button>
      <h1>Offline Payments &amp; Fee Management</h1>
      <div class="top-user">
        <button type="button" class="btn btn-primary btn-sm" id="btnOpenRecordModal">+ Record Payment</button>
      </div>
    </header>

    <main class="content">
      <?php if (!empty($notice)): ?>
        <div style="background: #ecfdf5; color: #047857; padding: 12px 14px; border-radius: 8px; margin-bottom: 16px; font-weight: 500;">
          <?= h($notice) ?>
        </div>
      <?php endif; ?>

      <?php if (!empty($error)): ?>
        <div style="background: var(--red-soft); color: var(--red); padding: 12px 14px; border-radius: 8px; margin-bottom: 16px; font-weight: 500;">
          <?= h($error) ?>
        </div>
      <?php endif; ?>

      <!-- ADMIN-EDITABLE FEE & UPI SETTINGS -->
      <section class="card" style="margin-bottom: 24px;">
        <div class="card-head">
          <div>
            <h2 style="margin:0;">Subscription Cycle &amp; Payment Instructions</h2>
            <span class="small muted">Shown to students on their Fees &amp; Renewal page (stored in MySQL)</span>
          </div>
        </div>
        <form method="post" class="form">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="save_fee_settings">
          <div class="grid-3">
            <label>Default Cycle (Days)<input type="number" name="cycle_days" min="1" value="<?= (int)$fee_defaults['cycle_days'] ?>"></label>
            <label>Grace Period (Days)<input type="number" name="grace_days" min="0" value="<?= (int)$fee_defaults['grace_days'] ?>"></label>
            <label>UPI ID<input type="text" name="upi_id" value="<?= h($fee_defaults['upi_id']) ?>" placeholder="e.g. vlsiinsights@upi"></label>
          </div>
          <div class="grid-2">
            <label>Support WhatsApp<input type="text" name="support_whatsapp" value="<?= h($fee_defaults['support_whatsapp']) ?>" placeholder="+91 9XXXXXXXXX"></label>
            <label>Support Email<input type="email" name="support_email" value="<?= h($fee_defaults['support_email']) ?>" placeholder="admissions@vlsiinsights.com"></label>
          </div>
          <label>Bank Transfer / Payment Instructions
            <textarea name="payment_instructions" rows="2" placeholder="Account Name, Bank, IFSC, or UPI steps..."><?= h($fee_defaults['payment_instructions']) ?></textarea>
          </label>
          <button type="submit" class="btn btn-primary btn-sm">Save Payment Settings</button>
        </form>
      </section>

      <!-- PENDING CLAIMS CARD -->
      <?php if (!empty($pending_claims)): ?>
        <section class="card" style="margin-bottom: 24px; border-left: 4px solid #f59e0b;">
          <div class="card-head">
            <div>
              <h2 style="font-size: 17px; margin: 0 0 4px 0;">Student Payment Claims Awaiting Review</h2>
              <span class="small muted">Students reported offline fee payments via UPI or bank transfer.</span>
            </div>
            <span class="badge badge-amber"><?= count($pending_claims) ?> Pending Claims</span>
          </div>
          <div class="table-wrap">
            <table>
              <thead>
                <tr>
                  <th>Student</th>
                  <th>Program</th>
                  <th>Amount</th>
                  <th>Method</th>
                  <th>Reference</th>
                  <th>Notes</th>
                  <th>Claim Date</th>
                  <th class="right">Action</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($pending_claims as $claim): ?>
                  <tr>
                    <td><b><?= h($claim['student_name']) ?></b><div class="small muted"><?= h($claim['student_email']) ?></div></td>
                    <td><?= h($claim['program_title']) ?></td>
                    <td><b>INR <?= number_format($claim['amount_inr']) ?></b></td>
                    <td><span class="badge badge-grey"><?= strtoupper($claim['method']) ?></span></td>
                    <td><code><?= h($claim['reference']) ?></code></td>
                    <td class="small" style="max-width: 200px;"><?= h($claim['notes'] ?? '') ?></td>
                    <td class="small muted"><?= h(substr($claim['created_at'], 0, 16)) ?></td>
                    <td class="right" style="white-space: nowrap;">
                      <form method="post" style="display: inline-block; margin-right: 4px;">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="review_claim">
                        <input type="hidden" name="claim_id" value="<?= (int)$claim['id'] ?>">
                        <input type="hidden" name="decision" value="approve">
                        <button type="submit" class="btn btn-sm btn-primary" onclick="return confirm('Approve payment claim and grant monthly access?')">Approve</button>
                      </form>
                      <form method="post" style="display: inline-block;">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="review_claim">
                        <input type="hidden" name="claim_id" value="<?= (int)$claim['id'] ?>">
                        <input type="hidden" name="decision" value="reject">
                        <button type="submit" class="btn btn-sm btn-outline" style="color: #b91c1c; border-color: #fca5a5;" onclick="return confirm('Reject this claim?')">Reject</button>
                      </form>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </section>
      <?php endif; ?>

      <!-- PAYMENTS LOG SECTION -->
      <section class="card flush">
        <div class="card-head pad">
          <div>
            <h2 style="margin: 0; font-size: 18px;">Recorded Payment Receipts (<?= count($payments) ?>)</h2>
            <span class="small muted">Official offline fees, UPI transfers, and manual enrollments</span>
          </div>
          <div style="display: flex; gap: 10px;">
            <a href="payments.php?export=csv" class="btn btn-sm btn-outline">Export to CSV</a>
          </div>
        </div>

        <div class="filters pad" style="padding-top: 0;">
          <form method="get" style="display: flex; gap: 10px; flex-wrap: wrap;">
            <input type="text" name="search" value="<?= h($search) ?>" placeholder="Search student or reference..." style="padding: 6px 10px; font-size: 13px; border-radius: 6px; border: 1px solid var(--line);">
            <select name="program" onchange="this.form.submit()" style="padding: 6px 10px; font-size: 13px; border-radius: 6px; border: 1px solid var(--line);">
              <option value="0">All Programs</option>
              <?php foreach ($programs as $p): ?>
                <option value="<?= (int)$p['id'] ?>" <?= $filter_program === (int)$p['id'] ? 'selected' : '' ?>><?= h($p['title']) ?></option>
              <?php endforeach; ?>
            </select>
            <select name="method" onchange="this.form.submit()" style="padding: 6px 10px; font-size: 13px; border-radius: 6px; border: 1px solid var(--line);">
              <option value="">All Payment Methods</option>
              <option value="upi" <?= $filter_method === 'upi' ? 'selected' : '' ?>>UPI</option>
              <option value="bank" <?= $filter_method === 'bank' ? 'selected' : '' ?>>Bank Transfer</option>
              <option value="cash" <?= $filter_method === 'cash' ? 'selected' : '' ?>>Cash</option>
              <option value="other" <?= $filter_method === 'other' ? 'selected' : '' ?>>Other</option>
            </select>
            <?php if (!empty($search) || $filter_program > 0 || !empty($filter_method)): ?>
              <a href="payments.php" class="btn btn-sm" style="display: inline-flex; align-items: center;">Clear Filters</a>
            <?php endif; ?>
          </form>
        </div>

        <div class="table-wrap">
          <table>
            <thead>
              <tr>
                <th style="width: 70px;">ID</th>
                <th>Student</th>
                <th>Program</th>
                <th>Amount</th>
                <th>Method &amp; Ref</th>
                <th>Paid Date</th>
                <th>Days Granted</th>
                <th>Status</th>
                <th class="right">Receipt</th>
              </tr>
            </thead>
            <tbody>
              <?php if (empty($payments)): ?>
                <tr><td colspan="9" style="text-align: center; color: var(--muted); padding: 32px;">No payment records found matching the filters.</td></tr>
              <?php else: ?>
                <?php foreach ($payments as $pay): ?>
                  <tr>
                    <td class="font-mono">#<?= (int)$pay['id'] ?></td>
                    <td><b><?= h($pay['student_name']) ?></b><div class="small muted"><?= h($pay['student_email']) ?></div></td>
                    <td><?= h($pay['program_title']) ?></td>
                    <td><b>INR <?= number_format($pay['amount_inr']) ?></b></td>
                    <td>
                      <span class="badge badge-grey"><?= strtoupper($pay['method']) ?></span>
                      <?php if (!empty($pay['reference'])): ?>
                        <div class="small font-mono muted" style="margin-top: 2px;"><?= h($pay['reference']) ?></div>
                      <?php endif; ?>
                    </td>
                    <td class="small muted"><?= h($pay['paid_on'] ?? substr($pay['created_at'], 0, 10)) ?></td>
                    <td><?= (int)$pay['days_granted'] ?> days</td>
                    <td>
                      <span class="badge <?= $pay['status'] === 'confirmed' ? 'badge-green' : 'badge-blue' ?>">
                        <?= strtoupper($pay['status']) ?>
                      </span>
                    </td>
                    <td class="right">
                      <a href="receipt.php?id=<?= (int)$pay['id'] ?>" target="_blank" class="btn btn-sm btn-outline">Print Receipt</a>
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

<!-- RECORD PAYMENT MODAL -->
<div id="recordModal" class="modal-overlay">
  <div class="modal-dialog">
    <div class="modal-head">
      <h3>Record Offline Payment</h3>
      <button type="button" class="modal-close" data-close-modal="recordModal">&times;</button>
    </div>
    <form method="post" action="payments.php">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="record_payment">
      <div class="modal-body">
        <div class="form-row">
          <label>Student *</label>
          <select name="user_id" required>
            <option value="">Select Student</option>
            <?php foreach ($students as $s): ?>
              <option value="<?= (int)$s['id'] ?>"><?= h($s['name']) ?> (<?= h($s['email']) ?>)</option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="form-row">
          <label>Program *</label>
          <select name="program_id" id="progSelect" required onchange="updateDefaultAmount()">
            <option value="">Select Program</option>
            <?php foreach ($programs as $p): ?>
              <option value="<?= (int)$p['id'] ?>" data-price="<?= (int)$p['price_inr'] ?>"><?= h($p['title']) ?> (INR <?= number_format($p['price_inr']) ?>)</option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="grid-2">
          <div class="form-row">
            <label>Amount (INR) *</label>
            <input type="number" name="amount_inr" id="amountInput" min="1" required placeholder="e.g. 5000">
          </div>
          <div class="form-row">
            <label>Payment Method *</label>
            <select name="method">
              <option value="upi">UPI / GPay / PhonePe</option>
              <option value="bank">Bank Transfer (NEFT/IMPS)</option>
              <option value="cash">Cash</option>
              <option value="other">Other</option>
            </select>
          </div>
        </div>
        <div class="grid-2">
          <div class="form-row">
            <label>Reference / UTR / Transaction ID</label>
            <input type="text" name="reference" placeholder="e.g. 331294829102">
          </div>
          <div class="form-row">
            <label>Payment Date</label>
            <input type="date" name="paid_on" value="<?= date('Y-m-d') ?>">
          </div>
        </div>
        <div class="form-row">
          <label>Days Access Granted *</label>
          <input type="number" name="days_granted" value="30" min="1" required>
          <span class="small muted" style="margin-top: 4px; display: block;">Default is 30 days per monthly cycle.</span>
        </div>
        <div class="form-row">
          <label>Administrative Note</label>
          <textarea name="note" rows="2" placeholder="Optional notes (e.g. payment received via Amol HDFC bank account)"></textarea>
        </div>
      </div>
      <div class="modal-foot">
        <button type="button" class="btn btn-sm" data-close-modal="recordModal">Cancel</button>
        <button type="submit" class="btn btn-sm btn-primary">Save &amp; Grant Access</button>
      </div>
    </form>
  </div>
</div>

<script src="/assets/app.js"></script>
<script>
function closeModal(id) {
  const el = document.getElementById(id);
  if (el) el.classList.remove('open');
}
function openModal(id) {
  const el = document.getElementById(id);
  if (el) el.classList.add('open');
}

document.querySelectorAll('[data-close-modal]').forEach(btn => {
  btn.addEventListener('click', () => closeModal(btn.getAttribute('data-close-modal')));
});

document.getElementById('btnOpenRecordModal')?.addEventListener('click', () => {
  openModal('recordModal');
});

function updateDefaultAmount() {
  const select = document.getElementById('progSelect');
  const opt = select.options[select.selectedIndex];
  if (opt && opt.dataset.price) {
    document.getElementById('amountInput').value = opt.dataset.price;
  }
}
</script>
</body>
</html>
