<?php
require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../includes/fee_helper.php';
$admin = require_role(['admin']);
$pdo = get_db();

$notice = '';
$error = '';

$defaults = lms_get_fee_defaults();
$cycle_days = (int)$defaults['cycle_days'];
$grace_days = (int)$defaults['grace_days'];

// CSV Export Handler
if (isset($_GET['export']) && $_GET['export'] === 'csv' && $pdo) {
    $stmt = $pdo->query("SELECT e.id, u.name as student_name, u.email as student_email, 
        p.title as program_title, e.source, e.starts_at, e.expires_at, e.status
        FROM enrollments e 
        JOIN lms_users u ON e.user_id = u.id 
        JOIN programs p ON e.program_id = p.id 
        ORDER BY e.id DESC");
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="enrollments_' . date('Y-m-d') . '.csv"');
    header('Pragma: no-cache');
    header('Expires: 0');

    $out = fopen('php://output', 'w');
    fputcsv($out, ['ID', 'Student Name', 'Student Email', 'Program', 'Source', 'Starts At', 'Expires At', 'Status', 'Fee State']);

    $now = time();
    $grace_seconds = $grace_days * 86400;

    foreach ($rows as $r) {
        $state = 'Active';
        if ($r['status'] !== 'active') {
            $state = ucfirst($r['status']);
        } elseif (!empty($r['expires_at'])) {
            $exp_ts = strtotime($r['expires_at']);
            if ($exp_ts < $now) {
                if (($now - $exp_ts) <= $grace_seconds) {
                    $state = 'Grace';
                } else {
                    $state = 'Expired';
                }
            }
        }

        fputcsv($out, [
            $r['id'],
            $r['student_name'],
            $r['student_email'],
            $r['program_title'],
            $r['source'],
            $r['starts_at'],
            $r['expires_at'] ?? 'Lifetime',
            $r['status'],
            $state
        ]);
    }
    fclose($out);
    exit;
}

// Handle manual enrollment actions: Grant, Extend, or Revoke
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $pdo) {
    require_csrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'grant') {
        $user_id = (int)($_POST['user_id'] ?? 0);
        $program_id = (int)($_POST['program_id'] ?? 0);
        $days = (int)($_POST['duration_days'] ?? $cycle_days);

        if ($user_id > 0 && $program_id > 0) {
            $ok = lms_extend_enrollment($pdo, $user_id, $program_id, $days, 'admin');
            if ($ok) {
                $exp_stmt = $pdo->prepare("SELECT expires_at FROM enrollments WHERE user_id = ? AND program_id = ? LIMIT 1");
                $exp_stmt->execute([$user_id, $program_id]);
                $new_exp = $exp_stmt->fetchColumn() ?: 'N/A';
                lms_audit_log($admin['id'], 'grant_enrollment', 'enrollments', null, [
                    'user_id' => $user_id,
                    'program_id' => $program_id,
                    'duration_days' => $days,
                    'expires_at' => $new_exp
                ]);
                $notice = "Program access granted successfully until " . $new_exp . ".";
            } else {
                $error = 'Failed to grant access.';
            }
        } else {
            $error = 'Please select both a student and a program.';
        }
    } elseif ($action === 'extend') {
        $user_id = (int)($_POST['user_id'] ?? 0);
        $program_id = (int)($_POST['program_id'] ?? 0);
        $days = (int)($_POST['extend_days'] ?? $cycle_days);

        if ($user_id > 0 && $program_id > 0) {
            $ok = lms_extend_enrollment($pdo, $user_id, $program_id, $days, 'admin');
            if ($ok) {
                $exp_stmt = $pdo->prepare("SELECT expires_at FROM enrollments WHERE user_id = ? AND program_id = ? LIMIT 1");
                $exp_stmt->execute([$user_id, $program_id]);
                $new_exp = $exp_stmt->fetchColumn() ?: 'N/A';
                lms_audit_log($admin['id'], 'extend_enrollment', 'enrollments', null, [
                    'user_id' => $user_id,
                    'program_id' => $program_id,
                    'days_added' => $days,
                    'new_expires_at' => $new_exp
                ]);
                $notice = "Enrollment successfully extended until " . $new_exp . ".";
            } else {
                $error = 'Failed to extend access.';
            }
        } else {
            $error = 'Invalid enrollment parameters.';
        }
    } elseif ($action === 'revoke') {
        $enroll_id = (int)($_POST['enrollment_id'] ?? 0);
        if ($enroll_id > 0) {
            $pdo->prepare("UPDATE enrollments SET status = 'revoked' WHERE id = ?")->execute([$enroll_id]);
            lms_audit_log($admin['id'], 'revoke_enrollment', 'enrollments', $enroll_id, []);
            $notice = 'Enrollment status revoked.';
        }
    } elseif ($action === 'expire_now') {
        $enroll_id = (int)($_POST['enrollment_id'] ?? 0);
        if ($enroll_id > 0) {
            $pdo->prepare("UPDATE enrollments SET status = 'active', expires_at = DATE_SUB(NOW(), INTERVAL 10 DAY) WHERE id = ?")->execute([$enroll_id]);
            lms_audit_log($admin['id'], 'expire_enrollment_now', 'enrollments', $enroll_id, []);
            $notice = 'Enrollment marked expired immediately (student will see renewal prompt).';
        }
    } elseif ($action === 'reactivate') {
        $enroll_id = (int)($_POST['enrollment_id'] ?? 0);
        if ($enroll_id > 0) {
            $pdo->prepare("UPDATE enrollments SET status = 'active', expires_at = DATE_ADD(NOW(), INTERVAL ? DAY) WHERE id = ?")->execute([$cycle_days, $enroll_id]);
            lms_audit_log($admin['id'], 'reactivate_enrollment', 'enrollments', $enroll_id, ['days' => $cycle_days]);
            $notice = "Enrollment reactivated for {$cycle_days} days.";
        }
    } elseif ($action === 'delete_enrollment') {
        $enroll_id = (int)($_POST['enrollment_id'] ?? 0);
        if ($enroll_id > 0) {
            $pdo->prepare("DELETE FROM enrollments WHERE id = ?")->execute([$enroll_id]);
            lms_audit_log($admin['id'], 'delete_enrollment', 'enrollments', $enroll_id, []);
            $notice = 'Enrollment record deleted.';
        }
    }
}

// Fetch all students and programs for enrollment form
$all_students = [];
$all_programs = [];
$enrollments_list = [];

if ($pdo) {
    try {
        $all_students = $pdo->query("SELECT id, name, email FROM lms_users WHERE role = 'student' ORDER BY name ASC")->fetchAll();
        $all_programs = $pdo->query("SELECT id, title, price_inr FROM programs ORDER BY id ASC")->fetchAll();

        $stmt = $pdo->query("SELECT e.*, u.name as user_name, u.email as user_email, p.title as program_title 
            FROM enrollments e 
            JOIN lms_users u ON e.user_id = u.id 
            JOIN programs p ON e.program_id = p.id 
            ORDER BY e.id DESC");
        $enrollments_list = $stmt->fetchAll();
    } catch (PDOException $e) {
        error_log("Enrollments fetch error: " . $e->getMessage());
    }
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Program Enrolments - VLSI LMS</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap">
<link rel="stylesheet" href="/assets/style.css">
<style>
.modal-overlay {
  display: none;
  position: fixed;
  inset: 0;
  background: rgba(15, 23, 42, 0.65);
  backdrop-filter: blur(4px);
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
  max-width: 480px;
  box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.15);
  border: 1px solid var(--line, #e2e8f0);
  overflow: hidden;
}
.modal-head {
  display: flex;
  justify-content: space-between;
  align-items: center;
  padding: 16px 20px;
  border-bottom: 1px solid var(--line, #e2e8f0);
  background: #f8fafc;
}
.modal-head h3 { margin: 0; font-size: 17px; }
.modal-close { background: transparent; border: none; font-size: 20px; cursor: pointer; }
.modal-body { padding: 20px; }
.modal-foot { display: flex; justify-content: flex-end; gap: 10px; padding: 14px 20px; border-top: 1px solid var(--line, #e2e8f0); background: #f8fafc; }
</style>
</head>
<body class="role-admin">
<div class="shell">
  <?php 
  $active_tab = 'enrolments';
  include __DIR__ . '/../includes/sidebar_admin.php'; 
  ?>

  <div class="main">
    <header class="topbar">
      <button class="icon-btn menu-btn"><svg class="ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="18" x2="21" y2="18"/></svg></button>
      <h1>Student Program Enrolments</h1>
      <div class="top-user">
        <a href="enrolments.php?export=csv" class="btn btn-sm btn-outline">Export CSV</a>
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

      <!-- GRANT NEW ENROLLMENT -->
      <section class="card" style="margin-bottom: 24px;">
        <h2 style="margin-top: 0; font-size: 18px;">Grant Student Program Access</h2>
        <form method="post" class="form" style="display: grid; grid-template-columns: 2fr 2fr 1fr auto; gap: 14px; align-items: flex-end;">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="grant">

          <label>Select Student
            <select name="user_id" required>
              <option value="">Choose student...</option>
              <?php foreach ($all_students as $s): ?>
                <option value="<?= (int)$s['id'] ?>"><?= h($s['name']) ?> (<?= h($s['email']) ?>)</option>
              <?php endforeach; ?>
            </select>
          </label>

          <label>Select Program
            <select name="program_id" required>
              <option value="">Choose program...</option>
              <?php foreach ($all_programs as $p): ?>
                <option value="<?= (int)$p['id'] ?>"><?= h($p['title']) ?> (INR <?= number_format((int)$p['price_inr']) ?>)</option>
              <?php endforeach; ?>
            </select>
          </label>

          <label>Duration
            <select name="duration_days">
              <option value="30" selected>30 Days (1 Month)</option>
              <option value="60">60 Days (2 Months)</option>
              <option value="90">90 Days (1 Quarter)</option>
              <option value="180">180 Days (6 Months)</option>
              <option value="365">365 Days (1 Year)</option>
            </select>
          </label>

          <div>
            <button type="submit" class="btn btn-primary" style="padding: 10px 18px;">Grant Access</button>
          </div>
        </form>
      </section>

      <!-- ACTIVE ENROLLMENTS TABLE -->
      <section class="card flush">
        <div class="card-head pad" style="display:flex; justify-content:space-between; align-items:center;">
          <h2 style="margin: 0; font-size: 18px;">Active &amp; Historical Enrolments (<?= count($enrollments_list) ?>)</h2>
        </div>
        <div class="table-wrap">
          <table>
            <thead>
              <tr>
                <th>Student</th>
                <th>Program Enrolled</th>
                <th>Source</th>
                <th>Enrolled Date</th>
                <th>Expiry</th>
                <th>Fee Access Status</th>
                <th class="right">Action</th>
              </tr>
            </thead>
            <tbody>
              <?php if (empty($enrollments_list)): ?>
                <tr><td colspan="7" style="text-align: center; color: var(--muted); padding: 24px;">No active enrolments found.</td></tr>
              <?php else: ?>
                <?php 
                $now_ts = time();
                $grace_sec = $grace_days * 86400;
                foreach ($enrollments_list as $e): 
                  $status_badge = 'badge-green';
                  $status_label = 'ACTIVE';

                  if ($e['status'] !== 'active') {
                      $status_badge = 'badge-red';
                      $status_label = strtoupper($e['status']);
                  } elseif (!empty($e['expires_at'])) {
                      $exp = strtotime($e['expires_at']);
                      if ($exp < $now_ts) {
                          if (($now_ts - $exp) <= $grace_sec) {
                              $status_badge = 'badge-amber';
                              $status_label = 'GRACE PERIOD';
                          } else {
                              $status_badge = 'badge-red';
                              $status_label = 'EXPIRED';
                          }
                      }
                  }
                ?>
                  <tr>
                    <td>
                      <b><?= h($e['user_name']) ?></b>
                      <div class="small muted"><?= h($e['user_email']) ?></div>
                    </td>
                    <td><b><?= h($e['program_title']) ?></b></td>
                    <td><span class="badge badge-gray"><?= strtoupper($e['source']) ?></span></td>
                    <td><?= date('M j, Y', strtotime($e['starts_at'])) ?></td>
                    <td>
                      <?php if ($e['expires_at']): ?>
                        <?= date('M j, Y', strtotime($e['expires_at'])) ?>
                      <?php else: ?>
                        <span class="small muted">Lifetime</span>
                      <?php endif; ?>
                    </td>
                    <td>
                      <span class="badge <?= $status_badge ?>">
                        <?= $status_label ?>
                      </span>
                    </td>
                    <td class="right" style="white-space:nowrap;">
                      <?php if ($e['status'] === 'active'): ?>
                        <button type="button" class="btn btn-sm btn-outline btn-extend" 
                          data-uid="<?= (int)$e['user_id'] ?>" 
                          data-pid="<?= (int)$e['program_id'] ?>" 
                          data-sname="<?= h($e['user_name']) ?>" 
                          data-pname="<?= h($e['program_title']) ?>" 
                          data-expiry="<?= h($e['expires_at'] ?? 'Lifetime') ?>">
                          Extend
                        </button>
                        <form method="post" onsubmit="return confirm('Mark this subscription expired immediately?');" style="display: inline; margin-left: 4px;">
                          <?= csrf_field() ?>
                          <input type="hidden" name="action" value="expire_now">
                          <input type="hidden" name="enrollment_id" value="<?= (int)$e['id'] ?>">
                          <button type="submit" class="btn btn-sm btn-outline">Expire</button>
                        </form>
                        <form method="post" onsubmit="return confirm('Revoke program access for this student?');" style="display: inline; margin-left: 4px;">
                          <?= csrf_field() ?>
                          <input type="hidden" name="action" value="revoke">
                          <input type="hidden" name="enrollment_id" value="<?= (int)$e['id'] ?>">
                          <button type="submit" class="btn btn-sm btn-outline" style="color: var(--red);">Revoke</button>
                        </form>
                      <?php else: ?>
                        <form method="post" style="display: inline;">
                          <?= csrf_field() ?>
                          <input type="hidden" name="action" value="reactivate">
                          <input type="hidden" name="enrollment_id" value="<?= (int)$e['id'] ?>">
                          <button type="submit" class="btn btn-sm btn-primary">Reactivate</button>
                        </form>
                      <?php endif; ?>
                      <form method="post" onsubmit="return confirm('Permanently delete this enrollment record?');" style="display: inline; margin-left: 4px;">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="delete_enrollment">
                        <input type="hidden" name="enrollment_id" value="<?= (int)$e['id'] ?>">
                        <button type="submit" class="btn btn-sm btn-danger">Delete</button>
                      </form>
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

<!-- EXTEND ENROLLMENT MODAL -->
<div class="modal-overlay" id="extendModal">
  <div class="modal-dialog">
    <div class="modal-head">
      <h3>Extend Program Access</h3>
      <button type="button" class="modal-close" id="closeExtendModal">&times;</button>
    </div>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="extend">
      <input type="hidden" name="user_id" id="modalUserId" value="">
      <input type="hidden" name="program_id" id="modalProgramId" value="">

      <div class="modal-body">
        <p style="margin-top:0; font-size:14px; color:var(--text);">
          Extending access for <strong id="modalStudentName"></strong> in <strong id="modalProgramName"></strong>.
        </p>
        <p class="small muted" style="margin-bottom:16px;">
          Current Expiry: <span id="modalCurrentExpiry"></span>
        </p>

        <label style="display:block; font-weight:600; font-size:13px; margin-bottom:6px;">Add Duration
          <select name="extend_days" class="input" style="width:100%; margin-top:4px;">
            <option value="30" selected>30 Days (1 Month)</option>
            <option value="60">60 Days (2 Months)</option>
            <option value="90">90 Days (1 Quarter)</option>
            <option value="180">180 Days (6 Months)</option>
            <option value="365">365 Days (1 Year)</option>
          </select>
        </label>
      </div>
      <div class="modal-foot">
        <button type="button" class="btn btn-outline" id="cancelExtendModal">Cancel</button>
        <button type="submit" class="btn btn-primary">Confirm Extension</button>
      </div>
    </form>
  </div>
</div>

<script src="/assets/app.js"></script>
<script>
document.querySelectorAll('.btn-extend').forEach(btn => {
  btn.addEventListener('click', () => {
    document.getElementById('modalUserId').value = btn.dataset.uid;
    document.getElementById('modalProgramId').value = btn.dataset.pid;
    document.getElementById('modalStudentName').textContent = btn.dataset.sname;
    document.getElementById('modalProgramName').textContent = btn.dataset.pname;
    document.getElementById('modalCurrentExpiry').textContent = btn.dataset.expiry;
    document.getElementById('extendModal').classList.add('open');
  });
});

document.getElementById('closeExtendModal')?.addEventListener('click', () => {
  document.getElementById('extendModal').classList.remove('open');
});
document.getElementById('cancelExtendModal')?.addEventListener('click', () => {
  document.getElementById('extendModal').classList.remove('open');
});
</script>
</body>
</html>
