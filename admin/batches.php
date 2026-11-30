<?php
require_once __DIR__ . '/../db.php';
$admin = require_role(['admin']);
$pdo = get_db();

if (!$pdo) {
    http_response_code(500);
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Database Error</title><link rel="stylesheet" href="/assets/style.css"></head><body style="padding:40px;text-align:center;"><h2>Database Connection Unavailable</h2><p class="muted">The LMS database is temporarily unreachable.</p></body></html>';
    exit;
}

$notice = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = $_POST['action'] ?? 'create_batch';

    try {
        if ($action === 'create_batch') {
            $cid = (int)($_POST['course_id'] ?? 0);
            $code = strtoupper(trim($_POST['code'] ?? ''));
            $name = trim($_POST['name'] ?? '');
            $sched = trim($_POST['schedule'] ?? 'Sat/Sun 10 AM - 1 PM IST');
            $status = in_array($_POST['status'] ?? 'active', ['active', 'upcoming', 'completed'], true) ? $_POST['status'] : 'active';

            if ($cid > 0 && $code !== '' && $name !== '') {
                $stmt = $pdo->prepare("INSERT INTO lms_batches (course_id, code, name, schedule, status) VALUES (?, ?, ?, ?, ?)");
                $stmt->execute([$cid, $code, $name, $sched, $status]);
                lms_audit_log($admin['id'], 'create_batch', 'lms_batches', (int)$pdo->lastInsertId(), ['code' => $code, 'name' => $name]);
                $notice = "Batch '{$name}' created successfully.";
            } else {
                $error = 'Course track, batch code, and batch name are required.';
            }
        } elseif ($action === 'edit_batch') {
            $bid = (int)($_POST['batch_id'] ?? 0);
            $cid = (int)($_POST['course_id'] ?? 0);
            $code = strtoupper(trim($_POST['code'] ?? ''));
            $name = trim($_POST['name'] ?? '');
            $sched = trim($_POST['schedule'] ?? '');
            $status = in_array($_POST['status'] ?? 'active', ['active', 'upcoming', 'completed'], true) ? $_POST['status'] : 'active';

            if ($bid > 0 && $cid > 0 && $code !== '' && $name !== '') {
                $stmt = $pdo->prepare("UPDATE lms_batches SET course_id = ?, code = ?, name = ?, schedule = ?, status = ? WHERE id = ?");
                $stmt->execute([$cid, $code, $name, $sched, $status, $bid]);
                lms_audit_log($admin['id'], 'edit_batch', 'lms_batches', $bid, ['code' => $code, 'name' => $name, 'status' => $status]);
                $notice = "Batch '{$name}' updated successfully.";
            } else {
                $error = 'All batch fields are required.';
            }
        } elseif ($action === 'delete_batch') {
            $bid = (int)($_POST['batch_id'] ?? 0);
            if ($bid > 0) {
                $pdo->prepare("DELETE FROM lms_batches WHERE id = ?")->execute([$bid]);
                lms_audit_log($admin['id'], 'delete_batch', 'lms_batches', $bid, []);
                $notice = 'Batch deleted successfully.';
            }
        }
    } catch (PDOException $e) {
        $error = 'Batch operation failed: ' . $e->getMessage();
    }
}

$batches = [];
$courses = [];
try {
    $batches = $pdo->query("SELECT b.*, c.title as course_title, c.code as course_code,
        (SELECT COUNT(*) FROM lms_users WHERE batch_id = b.id AND role = 'student') as student_count
        FROM lms_batches b 
        JOIN lms_courses c ON b.course_id = c.id 
        ORDER BY b.id DESC")->fetchAll();
    $courses = $pdo->query("SELECT id, code, title FROM lms_courses ORDER BY id ASC")->fetchAll();
} catch (PDOException $e) {
    error_log("Batches query error: " . $e->getMessage());
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Batches - VLSI LMS</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap">
<link rel="stylesheet" href="/assets/style.css">
<style>
.modal-overlay { display: none; position: fixed; inset: 0; background: rgba(15,23,42,0.55); z-index: 1000; align-items: center; justify-content: center; padding: 16px; }
.modal-overlay.open { display: flex; }
.modal-dialog { background: var(--surface-elevated); border-radius: 14px; width: 100%; max-width: 500px; border: 1px solid var(--line); box-shadow: var(--shadow-md); overflow: hidden; }
.modal-head { display: flex; justify-content: space-between; align-items: center; padding: 16px 20px; border-bottom: 1px solid var(--line); }
.modal-close { background: none; border: none; font-size: 22px; cursor: pointer; color: var(--muted); }
.modal-body { padding: 20px; }
.modal-foot { display: flex; justify-content: flex-end; gap: 10px; padding: 14px 20px; background: var(--surface); border-top: 1px solid var(--line); }
</style>
</head>
<body class="role-admin">
<div class="shell">
  <?php $active_tab = 'batches'; include __DIR__ . '/../includes/sidebar_admin.php'; ?>

  <div class="main">
    <header class="topbar">
      <button class="icon-btn menu-btn"><svg class="ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="18" x2="21" y2="18"/></svg></button>
      <h1>Student Cohort Batches</h1>
    </header>

    <main class="content">
      <?php if ($notice): ?>
        <div style="background: var(--green-soft); color: var(--green); padding: 12px 16px; border-radius: 8px; margin-bottom: 16px; font-weight: 500;"><?= h($notice) ?></div>
      <?php endif; ?>
      <?php if ($error): ?>
        <div style="background: var(--red-soft); color: var(--red); padding: 12px 16px; border-radius: 8px; margin-bottom: 16px; font-weight: 500;"><?= h($error) ?></div>
      <?php endif; ?>

      <div class="grid-side align-start">
        <section class="card flush">
          <div class="table-wrap">
            <table>
              <thead>
                <tr>
                  <th>Batch Code</th>
                  <th>Cohort Name</th>
                  <th>Course Track</th>
                  <th>Schedule</th>
                  <th class="num">Students</th>
                  <th>Status</th>
                  <th class="right">Actions</th>
                </tr>
              </thead>
              <tbody>
                <?php if (empty($batches)): ?>
                  <tr><td colspan="7" class="muted" style="text-align:center;padding:24px;">No batches created yet.</td></tr>
                <?php else: ?>
                  <?php foreach ($batches as $b): ?>
                    <?php $sCls = $b['status'] === 'active' ? 'badge-green' : ($b['status'] === 'upcoming' ? 'badge-blue' : 'badge-grey'); ?>
                    <tr>
                      <td><code><?= h($b['code']) ?></code></td>
                      <td><b><?= h($b['name']) ?></b></td>
                      <td><?= h($b['course_title']) ?></td>
                      <td class="small muted"><?= h($b['schedule']) ?></td>
                      <td class="num"><b><?= (int)$b['student_count'] ?></b></td>
                      <td><span class="badge <?= $sCls ?>"><?= ucfirst($b['status']) ?></span></td>
                      <td class="right nowrap">
                        <button type="button" class="btn btn-sm btn-outline btn-edit-batch"
                          data-id="<?= (int)$b['id'] ?>"
                          data-course="<?= (int)$b['course_id'] ?>"
                          data-code="<?= h($b['code']) ?>"
                          data-name="<?= h($b['name']) ?>"
                          data-schedule="<?= h($b['schedule']) ?>"
                          data-status="<?= h($b['status']) ?>">Edit</button>
                        <form method="post" class="inline" onsubmit="return confirm('Delete batch <?= h($b['code']) ?>? Students will remain active as unassigned.')">
                          <?= csrf_field() ?>
                          <input type="hidden" name="action" value="delete_batch">
                          <input type="hidden" name="batch_id" value="<?= (int)$b['id'] ?>">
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

        <!-- CREATE BATCH FORM -->
        <div class="card">
          <h2>+ Create New Batch</h2>
          <form method="post" class="form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="create_batch">
            <label>Associated Course Track
              <select name="course_id" required>
                <?php foreach ($courses as $c): ?>
                  <option value="<?= (int)$c['id'] ?>"><?= h($c['code']) ?> — <?= h($c['title']) ?></option>
                <?php endforeach; ?>
              </select>
            </label>
            <label>Batch Code<input type="text" name="code" placeholder="e.g. JUNE-PGVLSI-26" required></label>
            <label>Batch Name<input type="text" name="name" placeholder="e.g. JUNE PGVLSI 26J26" required></label>
            <label>Class Timings<input type="text" name="schedule" value="Sat/Sun 10 AM - 1 PM IST" required></label>
            <label>Status
              <select name="status">
                <option value="active">Active</option>
                <option value="upcoming">Upcoming</option>
                <option value="completed">Completed</option>
              </select>
            </label>
            <button class="btn btn-primary btn-block" type="submit">Create Batch</button>
          </form>
        </div>
      </div>
    </main>
  </div>
</div>

<!-- EDIT BATCH MODAL -->
<div id="editBatchModal" class="modal-overlay">
  <div class="modal-dialog">
    <div class="modal-head"><h3>Edit Batch</h3><button type="button" class="modal-close" onclick="closeModal('editBatchModal')">&times;</button></div>
    <form method="post" class="form">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="edit_batch">
      <input type="hidden" name="batch_id" id="ebId">
      <div class="modal-body">
        <label>Course Track
          <select name="course_id" id="ebCourse">
            <?php foreach ($courses as $c): ?><option value="<?= (int)$c['id'] ?>"><?= h($c['code']) ?> — <?= h($c['title']) ?></option><?php endforeach; ?>
          </select>
        </label>
        <label>Batch Code *<input type="text" name="code" id="ebCode" required></label>
        <label>Batch Name *<input type="text" name="name" id="ebName" required></label>
        <label>Schedule<input type="text" name="schedule" id="ebSchedule" required></label>
        <label>Status
          <select name="status" id="ebStatus">
            <option value="active">Active</option>
            <option value="upcoming">Upcoming</option>
            <option value="completed">Completed</option>
          </select>
        </label>
      </div>
      <div class="modal-foot">
        <button type="button" class="btn btn-sm" onclick="closeModal('editBatchModal')">Cancel</button>
        <button type="submit" class="btn btn-sm btn-primary">Save Batch</button>
      </div>
    </form>
  </div>
</div>

<script src="/assets/app.js"></script>
<script>
function openModal(id) { document.getElementById(id)?.classList.add('open'); }
function closeModal(id) { document.getElementById(id)?.classList.remove('open'); }
document.querySelectorAll('.btn-edit-batch').forEach(btn => {
  btn.addEventListener('click', () => {
    document.getElementById('ebId').value = btn.dataset.id;
    document.getElementById('ebCourse').value = btn.dataset.course;
    document.getElementById('ebCode').value = btn.dataset.code;
    document.getElementById('ebName').value = btn.dataset.name;
    document.getElementById('ebSchedule').value = btn.dataset.schedule;
    document.getElementById('ebStatus').value = btn.dataset.status;
    openModal('editBatchModal');
  });
});
</script>
</body>
</html>
