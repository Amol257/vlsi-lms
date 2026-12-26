<?php
require_once __DIR__ . '/../db.php';
$user = require_role(['admin', 'student', 'teacher']);
$pdo = get_db();

if (!$pdo) {
    http_response_code(500);
    die("Database connection error.");
}

$payment_id = (int)($_GET['id'] ?? 0);
if ($payment_id <= 0) {
    http_response_code(400);
    die("Invalid receipt ID.");
}

$stmt = $pdo->prepare("SELECT p.*, u.name as student_name, u.email as student_email, pr.title as program_title, a.name as receiver_name
    FROM payments p
    JOIN lms_users u ON p.user_id = u.id
    JOIN programs pr ON p.program_id = pr.id
    LEFT JOIN lms_users a ON p.received_by = a.id
    WHERE p.id = ? LIMIT 1");
$stmt->execute([$payment_id]);
$pay = $stmt->fetch();

if (!$pay) {
    http_response_code(404);
    die("Receipt not found.");
}

// Students can only view their own receipts
if ($user['role'] === 'student' && (int)$user['id'] !== (int)$pay['user_id']) {
    http_response_code(403);
    die("Forbidden: You cannot access this receipt.");
}

$receipt_no = 'REC-' . date('Ym', strtotime($pay['created_at'])) . '-' . str_pad($pay['id'], 5, '0', STR_PAD_LEFT);
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Receipt #<?= h($receipt_no) ?> - VLSI Insights</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap">
<style>
body {
  font-family: 'Inter', -apple-system, BlinkMacSystemFont, sans-serif;
  background: #f1f5f9;
  color: #0f172a;
  margin: 0;
  padding: 30px 16px;
}
.receipt-card {
  max-width: 680px;
  margin: 0 auto;
  background: #ffffff;
  border-radius: 12px;
  box-shadow: 0 4px 6px -1px rgba(0,0,0,0.05), 0 2px 4px -1px rgba(0,0,0,0.03);
  padding: 40px;
  border: 1px solid #e2e8f0;
}
.receipt-header {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  border-bottom: 2px solid #0f172a;
  padding-bottom: 20px;
  margin-bottom: 24px;
}
.brand-title {
  font-size: 22px;
  font-weight: 700;
  color: #0f172a;
  margin: 0 0 4px 0;
}
.receipt-meta {
  text-align: right;
}
.receipt-title {
  font-size: 20px;
  font-weight: 700;
  color: #007a61;
  margin: 0 0 6px 0;
}
.grid-meta {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 20px;
  margin-bottom: 28px;
}
.meta-box h4 {
  margin: 0 0 6px 0;
  font-size: 12px;
  text-transform: uppercase;
  color: #64748b;
  letter-spacing: 0.05em;
}
.meta-box p {
  margin: 0;
  font-size: 14px;
  line-height: 1.5;
}
table.line-items {
  width: 100%;
  border-collapse: collapse;
  margin-bottom: 28px;
}
table.line-items th {
  background: #f8fafc;
  text-align: left;
  padding: 10px 14px;
  font-size: 13px;
  font-weight: 600;
  border-top: 1px solid #e2e8f0;
  border-bottom: 1px solid #e2e8f0;
}
table.line-items td {
  padding: 14px;
  font-size: 14px;
  border-bottom: 1px solid #e2e8f0;
}
.text-right {
  text-align: right;
}
.total-row {
  font-size: 16px;
  font-weight: 700;
}
.receipt-footer {
  text-align: center;
  color: #64748b;
  font-size: 12px;
  border-top: 1px solid #e2e8f0;
  padding-top: 20px;
}
.actions-bar {
  max-width: 680px;
  margin: 0 auto 16px auto;
  display: flex;
  justify-content: flex-end;
  gap: 10px;
}
.btn {
  padding: 8px 16px;
  border-radius: 8px;
  font-size: 13px;
  font-weight: 600;
  cursor: pointer;
  border: 1px solid #007a61;
  background: #007a61;
  color: #fbfbfd;
}
.btn-outline {
  background: #ffffff;
  color: #0f172a;
  border-color: #cbd5e1;
}
.table-scroll {
  width: 100%;
  overflow-x: auto;
  -webkit-overflow-scrolling: touch;
}
@media (max-width: 600px) {
  body {
    padding: 16px 10px;
  }
  .receipt-card {
    padding: 20px 16px;
  }
  .receipt-header {
    flex-direction: column;
    gap: 14px;
  }
  .receipt-meta {
    text-align: left;
  }
  .grid-meta {
    grid-template-columns: 1fr;
    gap: 14px;
  }
  .actions-bar {
    justify-content: stretch;
  }
  .actions-bar .btn {
    flex: 1;
    text-align: center;
  }
  table.line-items th,
  table.line-items td {
    padding: 10px 8px;
    font-size: 13px;
  }
}
@media print {
  body {
    background: #ffffff;
    padding: 0;
  }
  .receipt-card {
    border: none;
    box-shadow: none;
    padding: 0;
    max-width: 100%;
  }
  .actions-bar {
    display: none;
  }
}
</style>
</head>
<body>

<div class="actions-bar">
  <button type="button" class="btn btn-outline" onclick="window.close()">Close</button>
  <button type="button" class="btn" onclick="window.print()">Print Receipt</button>
</div>

<div class="receipt-card">
  <div class="receipt-header">
    <div>
      <h1 class="brand-title">VLSI Insights</h1>
      <p style="margin: 0; font-size: 13px; color: #64748b;">Advanced Physical Design &amp; Verification Academy</p>
      <p style="margin: 2px 0 0 0; font-size: 12px; color: #64748b;">learn.vlsiinsights.com | offline admissions</p>
    </div>
    <div class="receipt-meta">
      <div class="receipt-title">PAYMENT RECEIPT</div>
      <div style="font-size: 14px; font-weight: 600; font-family: monospace;"><?= h($receipt_no) ?></div>
      <div style="font-size: 12px; color: #64748b; margin-top: 4px;">Issued: <?= h(substr($pay['created_at'], 0, 10)) ?></div>
    </div>
  </div>

  <div class="grid-meta">
    <div class="meta-box">
      <h4>Received From</h4>
      <p><b><?= h($pay['student_name']) ?></b></p>
      <p style="color: #64748b;"><?= h($pay['student_email']) ?></p>
    </div>
    <div class="meta-box">
      <h4>Payment Details</h4>
      <p>Method: <b><?= strtoupper($pay['method']) ?></b></p>
      <?php if (!empty($pay['reference'])): ?>
        <p>Reference: <code style="background:#f1f5f9; padding:2px 4px; border-radius:3px;"><?= h($pay['reference']) ?></code></p>
      <?php endif; ?>
      <?php if (!empty($pay['paid_on'])): ?>
        <p>Payment Date: <?= h($pay['paid_on']) ?></p>
      <?php endif; ?>
    </div>
  </div>

  <div class="table-scroll">
  <table class="line-items">
    <thead>
      <tr>
        <th>Program Description</th>
        <th>Cycle Granted</th>
        <th class="text-right">Amount (INR)</th>
      </tr>
    </thead>
    <tbody>
      <tr>
        <td>
          <b><?= h($pay['program_title']) ?></b>
          <?php if (!empty($pay['note'])): ?>
            <div style="font-size: 12px; color: #64748b; margin-top: 4px;"><?= h($pay['note']) ?></div>
          <?php endif; ?>
        </td>
        <td><?= (int)$pay['days_granted'] ?> Days Monthly Access</td>
        <td class="text-right">INR <?= number_format($pay['amount_inr'], 2) ?></td>
      </tr>
      <tr class="total-row">
        <td colspan="2" class="text-right">Total Paid:</td>
        <td class="text-right" style="color: #007a61;">INR <?= number_format($pay['amount_inr'], 2) ?></td>
      </tr>
    </tbody>
  </table>
  </div>

  <div class="receipt-footer">
    <p style="margin: 0 0 4px 0;">This is an officially recorded computer generated offline payment receipt.</p>
    <p style="margin: 0;">For inquiries or billing queries, contact admissions@vlsiinsights.com</p>
  </div>
</div>

</body>
</html>
