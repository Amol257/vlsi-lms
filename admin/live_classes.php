<?php
require_once __DIR__ . '/../db.php';
$admin = require_role(['admin']);
$pdo = get_db();

$error = '';
$notice = '';

$meet_regex = '/^https:\/\/meet\.google\.com\/[a-z]{3}-[a-z]{4}-[a-z]{3}(\?[\w=&%-]*)?$/';

// Handle Actions: create, edit, duplicate, delete
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $pdo) {
    require_csrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'create' || $action === 'duplicate') {
        $title = trim($_POST['title'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $program_id = (int)($_POST['program_id'] ?? 0);
        $batch_id = !empty($_POST['batch_id']) ? (int)$_POST['batch_id'] : null;
        $starts_at = trim($_POST['starts_at'] ?? '');
        $duration_min = (int)($_POST['duration_min'] ?? 180);
        $meet_url = trim($_POST['meet_url'] ?? '');
        $classroom_url = trim($_POST['classroom_url'] ?? '');

        if (empty($title) || empty($starts_at) || empty($meet_url) || $program_id <= 0) {
            $error = 'Title, training program, scheduled start time, and Google Meet URL are required.';
        } elseif (!preg_match($meet_regex, $meet_url)) {
            $error = 'Invalid Google Meet URL format. Must match https://meet.google.com/xxx-yyyy-zzz';
        } elseif (!empty($classroom_url) && !filter_var($classroom_url, FILTER_VALIDATE_URL)) {
            $error = 'Invalid Google Classroom URL format. Must be a valid web address starting with https://';
        } else {
            try {
                $stmt = $pdo->prepare("INSERT INTO live_sessions 
                    (type, title, description, program_id, batch_id, starts_at, duration_min, meet_url, classroom_url, created_by, created_at) 
                    VALUES ('class', ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())");
                $stmt->execute([
                    $title,
                    $description ?: null,
                    $program_id,
                    $batch_id,
                    $starts_at,
                    $duration_min,
                    $meet_url,
                    $classroom_url ?: null,
                    $admin['id']
                ]);
                $new_id = (int)$pdo->lastInsertId();

                lms_audit_log($admin['id'], 'create_live_class', 'live_sessions', $new_id, [
                    'title' => $title,
                    'program_id' => $program_id,
                    'starts_at' => $starts_at,
                    'duration_min' => $duration_min
                ]);
                $notice = ($action === 'duplicate') ? 'Live class duplicated successfully.' : 'Live class scheduled successfully.';
            } catch (PDOException $e) {
                $error = 'Failed to create live class: ' . $e->getMessage();
            }
        }
    } elseif ($action === 'edit') {
        $class_id = (int)($_POST['class_id'] ?? 0);
        $title = trim($_POST['title'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $program_id = (int)($_POST['program_id'] ?? 0);
        $starts_at = trim($_POST['starts_at'] ?? '');
        $duration_min = (int)($_POST['duration_min'] ?? 180);
        $meet_url = trim($_POST['meet_url'] ?? '');
        $classroom_url = trim($_POST['classroom_url'] ?? '');

        if ($class_id <= 0 || empty($title) || empty($starts_at) || empty($meet_url) || $program_id <= 0) {
            $error = 'All fields marked with an asterisk are required to update the class.';
        } elseif (!preg_match($meet_regex, $meet_url)) {
            $error = 'Invalid Google Meet URL format. Must match https://meet.google.com/xxx-yyyy-zzz';
        } elseif (!empty($classroom_url) && !filter_var($classroom_url, FILTER_VALIDATE_URL)) {
            $error = 'Invalid Google Classroom URL format. Must be a valid web address starting with https://';
        } else {
            try {
                $stmt = $pdo->prepare("UPDATE live_sessions 
                    SET title = ?, description = ?, program_id = ?, starts_at = ?, duration_min = ?, meet_url = ?, classroom_url = ? 
                    WHERE id = ? AND type = 'class'");
                $stmt->execute([
                    $title,
                    $description ?: null,
                    $program_id,
                    $starts_at,
                    $duration_min,
                    $meet_url,
                    $classroom_url ?: null,
                    $class_id
                ]);

                lms_audit_log($admin['id'], 'edit_live_class', 'live_sessions', $class_id, [
                    'title' => $title,
                    'program_id' => $program_id,
                    'starts_at' => $starts_at
                ]);
                $notice = 'Live class session updated successfully.';
            } catch (PDOException $e) {
                $error = 'Failed to update live class: ' . $e->getMessage();
            }
        }
    } elseif ($action === 'delete') {
        $class_id = (int)($_POST['class_id'] ?? 0);
        if ($class_id > 0) {
            try {
                $stmt = $pdo->prepare("DELETE FROM live_sessions WHERE id = ? AND type = 'class'");
                $stmt->execute([$class_id]);

                lms_audit_log($admin['id'], 'delete_live_class', 'live_sessions', $class_id, []);
                $notice = 'Live class session deleted successfully.';
            } catch (PDOException $e) {
                $error = 'Failed to delete live class: ' . $e->getMessage();
            }
        }
    }
}

// Fetch programs and batches for dropdown
$programs = [];
$batches = [];
$classes = [];
if ($pdo) {
    try {
        $programs = $pdo->query("SELECT id, title FROM programs ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
        $batches = $pdo->query("SELECT id, code, name FROM lms_batches ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);

        $stmt = $pdo->query("SELECT ls.*, p.title as program_title, b.code as batch_code 
            FROM live_sessions ls 
            LEFT JOIN programs p ON ls.program_id = p.id 
            LEFT JOIN lms_batches b ON ls.batch_id = b.id
            WHERE ls.type = 'class' 
            ORDER BY ls.starts_at DESC");
        $classes = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("Failed to load live classes: " . $e->getMessage());
    }
}

$tz = new DateTimeZone('Asia/Kolkata');
$now_ts = (new DateTime('now', $tz))->getTimestamp();
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="<?= h(csrf_token()) ?>">
<title>Manage Live Classes - VLSI LMS</title>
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
.modal-overlay.open { display: flex; }
.modal-dialog {
  background: #ffffff;
  border-radius: 12px;
  width: 100%;
  max-width: 540px;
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
  $active_tab = 'live_classes';
  include __DIR__ . '/../includes/sidebar_admin.php'; 
  ?>

  <div class="main">
    <header class="topbar">
      <button class="icon-btn menu-btn"><svg class="ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="18" x2="21" y2="18"/></svg></button>
      <h1>Manage Live Class Sessions</h1>
      <div class="top-user">
        <button type="button" class="btn btn-sm btn-primary" id="btnOpenAddModal">+ Schedule Class</button>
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

      <!-- CLASSES TABLE -->
      <section class="card flush">
        <div class="card-head pad" style="display:flex; justify-content:space-between; align-items:center;">
          <h2 style="margin: 0; font-size: 18px;">Scheduled Live Classes (<?= count($classes) ?>)</h2>
        </div>
        <div class="table-wrap">
          <table>
            <thead>
              <tr>
                <th>Class Title &amp; Topic</th>
                <th>Program</th>
                <th>Scheduled Start (IST)</th>
                <th>Duration</th>
                <th>Links</th>
                <th>Status</th>
                <th class="right">Actions</th>
              </tr>
            </thead>
            <tbody>
              <?php if (empty($classes)): ?>
                <tr><td colspan="7" style="text-align: center; color: var(--muted); padding: 24px;">No live classes scheduled yet. Click "+ Schedule Class" to add one.</td></tr>
              <?php else: ?>
                <?php foreach ($classes as $c): ?>
                  <?php
                    $start_dt = new DateTime($c['starts_at'], $tz);
                    $starts_at_ts = $start_dt->getTimestamp();
                    $dur_min = !empty($c['duration_min']) ? (int)$c['duration_min'] : 180;
                    $diff = $now_ts - $starts_at_ts;

                    $is_live = ($diff >= -600 && $diff <= ($dur_min * 60 + 1800));
                    $is_upcoming = ($diff < -600);
                  ?>
                  <tr>
                    <td>
                      <b><?= h($c['title']) ?></b>
                      <?php if (!empty($c['description'])): ?>
                        <div class="small muted" style="max-width: 320px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;"><?= h($c['description']) ?></div>
                      <?php endif; ?>
                    </td>
                    <td>
                      <span class="badge badge-gray"><?= h($c['program_title'] ?? 'Unassigned') ?></span>
                      <?php if (!empty($c['batch_code'])): ?>
                        <div class="small muted" style="margin-top:4px;">Batch: <code><?= h($c['batch_code']) ?></code></div>
                      <?php endif; ?>
                    </td>
                    <td>
                      <code><?= $start_dt->format('M j, Y g:i A') ?> IST</code>
                    </td>
                    <td><?= $dur_min ?>m</td>
                    <td>
                      <div><a href="<?= h($c['meet_url']) ?>" target="_blank" style="color: var(--primary); font-family: monospace; font-size: 12px;">Meet Link &rarr;</a></div>
                      <?php if (!empty($c['classroom_url'])): ?>
                        <div><a href="<?= h($c['classroom_url']) ?>" target="_blank" style="color: #15803d; font-size: 12px;">Classroom &rarr;</a></div>
                      <?php endif; ?>
                    </td>
                    <td>
                      <?php if ($is_live): ?>
                        <span class="badge badge-green">LIVE NOW</span>
                      <?php elseif ($is_upcoming): ?>
                        <span class="badge badge-blue">Scheduled</span>
                      <?php else: ?>
                        <span class="badge badge-gray">Concluded</span>
                      <?php endif; ?>
                    </td>
                    <td class="right" style="white-space: nowrap;">
                      <button type="button" class="btn btn-sm btn-outline btn-edit-class"
                        data-id="<?= (int)$c['id'] ?>"
                        data-title="<?= h($c['title']) ?>"
                        data-desc="<?= h($c['description'] ?? '') ?>"
                        data-program="<?= (int)$c['program_id'] ?>"
                        data-starts="<?= date('Y-m-d\TH:i', strtotime($c['starts_at'])) ?>"
                        data-dur="<?= (int)$c['duration_min'] ?>"
                        data-meet="<?= h($c['meet_url']) ?>"
                        data-classroom="<?= h($c['classroom_url'] ?? '') ?>">
                        Edit
                      </button>
                      <button type="button" class="btn btn-sm btn-outline btn-dup-class"
                        data-title="<?= h($c['title']) ?> (Copy)"
                        data-desc="<?= h($c['description'] ?? '') ?>"
                        data-program="<?= (int)$c['program_id'] ?>"
                        data-starts="<?= date('Y-m-d\TH:i', strtotime($c['starts_at']) + 86400 * 7) ?>"
                        data-dur="<?= (int)$c['duration_min'] ?>"
                        data-meet="<?= h($c['meet_url']) ?>"
                        data-classroom="<?= h($c['classroom_url'] ?? '') ?>">
                        Duplicate
                      </button>
                      <form method="post" style="display: inline-block; margin-left: 2px;" onsubmit="return confirm('Delete this live class session?');">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="class_id" value="<?= (int)$c['id'] ?>">
                        <button type="submit" class="btn btn-sm btn-outline" style="color: var(--red); border-color: #fca5a5;">Delete</button>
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

<!-- ADD / DUPLICATE CLASS MODAL -->
<div class="modal-overlay" id="addClassModal">
  <div class="modal-dialog">
    <div class="modal-head">
      <h3 id="addClassModalTitle">Schedule Live Class</h3>
      <button type="button" class="modal-close" id="closeAddModal">&times;</button>
    </div>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" id="addActionField" value="create">

      <div class="modal-body" style="display:flex; flex-direction:column; gap:14px;">
        <label>Class Title *
          <input type="text" name="title" id="addTitle" required class="input" style="width:100%; margin-top:4px;" placeholder="e.g. Session 14: Clock Tree Synthesis Debug">
        </label>

        <label>Enrolled Program *
          <select name="program_id" id="addProgram" required class="input" style="width:100%; margin-top:4px;">
            <option value="">Select Training Program...</option>
            <?php foreach ($programs as $p): ?>
              <option value="<?= (int)$p['id'] ?>"><?= h($p['title']) ?></option>
            <?php endforeach; ?>
          </select>
        </label>

        <label>Cohort Batch (Optional)
          <select name="batch_id" id="addBatch" class="input" style="width:100%; margin-top:4px;">
            <option value="">All Batches in Program</option>
            <?php foreach ($batches as $b): ?>
              <option value="<?= (int)$b['id'] ?>"><?= h($b['code']) ?> — <?= h($b['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </label>

        <div style="display:grid; grid-template-columns: 2fr 1fr; gap:12px;">
          <label>Scheduled Start Time (IST) *
            <input type="datetime-local" name="starts_at" id="addStartsAt" required class="input" style="width:100%; margin-top:4px;">
          </label>
          <label>Duration *
            <select name="duration_min" id="addDuration" class="input" style="width:100%; margin-top:4px;">
              <option value="60">60 mins</option>
              <option value="90">90 mins</option>
              <option value="120">120 mins</option>
              <option value="180" selected>180 mins</option>
              <option value="240">240 mins</option>
            </select>
          </label>
        </div>

        <label>Google Meet URL *
          <input type="url" name="meet_url" id="addMeet" required class="input" style="width:100%; margin-top:4px;" placeholder="https://meet.google.com/xxx-yyyy-zzz">
        </label>

        <label>Google Classroom URL (Optional)
          <input type="url" name="classroom_url" id="addClassroom" class="input" style="width:100%; margin-top:4px;" placeholder="https://classroom.google.com/c/...">
        </label>

        <label>Session Agenda / Topic Overview
          <textarea name="description" id="addDesc" rows="3" class="input" style="width:100%; margin-top:4px;" placeholder="Key discussion points, lab exercises to review..."></textarea>
        </label>
      </div>
      <div class="modal-foot">
        <button type="button" class="btn btn-outline" id="cancelAddModal">Cancel</button>
        <button type="submit" class="btn btn-primary">Schedule Class</button>
      </div>
    </form>
  </div>
</div>

<!-- EDIT CLASS MODAL -->
<div class="modal-overlay" id="editClassModal">
  <div class="modal-dialog">
    <div class="modal-head">
      <h3>Edit Live Class</h3>
      <button type="button" class="modal-close" id="closeEditModal">&times;</button>
    </div>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="edit">
      <input type="hidden" name="class_id" id="editClassId" value="">

      <div class="modal-body" style="display:flex; flex-direction:column; gap:14px;">
        <label>Class Title *
          <input type="text" name="title" id="editTitle" required class="input" style="width:100%; margin-top:4px;">
        </label>

        <label>Enrolled Program *
          <select name="program_id" id="editProgram" required class="input" style="width:100%; margin-top:4px;">
            <option value="">Select Training Program...</option>
            <?php foreach ($programs as $p): ?>
              <option value="<?= (int)$p['id'] ?>"><?= h($p['title']) ?></option>
            <?php endforeach; ?>
          </select>
        </label>

        <div style="display:grid; grid-template-columns: 2fr 1fr; gap:12px;">
          <label>Scheduled Start Time (IST) *
            <input type="datetime-local" name="starts_at" id="editStartsAt" required class="input" style="width:100%; margin-top:4px;">
          </label>
          <label>Duration *
            <select name="duration_min" id="editDuration" class="input" style="width:100%; margin-top:4px;">
              <option value="60">60 mins</option>
              <option value="90">90 mins</option>
              <option value="120">120 mins</option>
              <option value="180">180 mins</option>
              <option value="240">240 mins</option>
            </select>
          </label>
        </div>

        <label>Google Meet URL *
          <input type="url" name="meet_url" id="editMeet" required class="input" style="width:100%; margin-top:4px;">
        </label>

        <label>Google Classroom URL (Optional)
          <input type="url" name="classroom_url" id="editClassroom" class="input" style="width:100%; margin-top:4px;">
        </label>

        <label>Session Agenda / Topic Overview
          <textarea name="description" id="editDesc" rows="3" class="input" style="width:100%; margin-top:4px;"></textarea>
        </label>
      </div>
      <div class="modal-foot">
        <button type="button" class="btn btn-outline" id="cancelEditModal">Cancel</button>
        <button type="submit" class="btn btn-primary">Save Changes</button>
      </div>
    </form>
  </div>
</div>

<script src="/assets/app.js"></script>
<script>
// Open Add Modal
document.getElementById('btnOpenAddModal')?.addEventListener('click', () => {
  document.getElementById('addActionField').value = 'create';
  document.getElementById('addClassModalTitle').textContent = 'Schedule Live Class';
  document.getElementById('addTitle').value = '';
  document.getElementById('addProgram').value = '';
  document.getElementById('addStartsAt').value = '';
  document.getElementById('addDuration').value = '180';
  document.getElementById('addMeet').value = '';
  document.getElementById('addClassroom').value = '';
  document.getElementById('addDesc').value = '';
  document.getElementById('addClassModal').classList.add('open');
});

// Open Duplicate Modal
document.querySelectorAll('.btn-dup-class').forEach(btn => {
  btn.addEventListener('click', () => {
    document.getElementById('addActionField').value = 'duplicate';
    document.getElementById('addClassModalTitle').textContent = 'Duplicate Live Class';
    document.getElementById('addTitle').value = btn.dataset.title;
    document.getElementById('addProgram').value = btn.dataset.program;
    document.getElementById('addStartsAt').value = btn.dataset.starts;
    document.getElementById('addDuration').value = btn.dataset.dur;
    document.getElementById('addMeet').value = btn.dataset.meet;
    document.getElementById('addClassroom').value = btn.dataset.classroom;
    document.getElementById('addDesc').value = btn.dataset.desc;
    document.getElementById('addClassModal').classList.add('open');
  });
});

// Open Edit Modal
document.querySelectorAll('.btn-edit-class').forEach(btn => {
  btn.addEventListener('click', () => {
    document.getElementById('editClassId').value = btn.dataset.id;
    document.getElementById('editTitle').value = btn.dataset.title;
    document.getElementById('editProgram').value = btn.dataset.program;
    document.getElementById('editStartsAt').value = btn.dataset.starts;
    document.getElementById('editDuration').value = btn.dataset.dur;
    document.getElementById('editMeet').value = btn.dataset.meet;
    document.getElementById('editClassroom').value = btn.dataset.classroom;
    document.getElementById('editDesc').value = btn.dataset.desc;
    document.getElementById('editClassModal').classList.add('open');
  });
});

document.getElementById('closeAddModal')?.addEventListener('click', () => document.getElementById('addClassModal').classList.remove('open'));
document.getElementById('cancelAddModal')?.addEventListener('click', () => document.getElementById('addClassModal').classList.remove('open'));
document.getElementById('closeEditModal')?.addEventListener('click', () => document.getElementById('editClassModal').classList.remove('open'));
document.getElementById('cancelEditModal')?.addEventListener('click', () => document.getElementById('editClassModal').classList.remove('open'));
</script>
</body>
</html>
