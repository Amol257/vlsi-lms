<?php
require_once __DIR__ . '/../db.php';
$admin = require_role(['admin']);
$pdo = get_db();

$notice = '';
$error = '';

$allowed_exts = ['pdf', 'tar', 'gz', 'zip', 'v', 'sv', 'vhd', 'tcl', 'txt', 'py', 'ppt', 'pptx', 'doc', 'docx'];
$candidate_dirs = [
    dirname(__DIR__, 3) . '/lms_storage/resources',
    dirname(__DIR__, 2) . '/lms_storage/resources',
    dirname(__DIR__) . '/lms_storage/resources'
];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $pdo) {
    require_csrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'create') {
        $title = trim($_POST['title'] ?? '');
        $program_id = (int)($_POST['program_id'] ?? 0);
        $batch_id = !empty($_POST['batch_id']) ? (int)$_POST['batch_id'] : null;
        $type = in_array($_POST['type'] ?? '', ['note', 'assignment', 'lab'], true) ? $_POST['type'] : 'note';
        $is_free = !empty($_POST['is_free']) ? 1 : 0;
        $due_at = !empty($_POST['due_at']) ? trim($_POST['due_at']) : null;

        if (empty($title) || $program_id <= 0 || empty($_FILES['resource_file']['name'])) {
            $error = 'Title, program selection, and resource file upload are required.';
        } else {
            $file = $_FILES['resource_file'];
            $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));

            if (!in_array($ext, $allowed_exts, true)) {
                $error = 'Invalid file type. Allowed: .pdf, .ppt, .pptx, .doc, .docx, .zip, .tar, .gz, .v, .sv, .vhd, .tcl, .txt, .py';
            } elseif ($file['size'] > 100 * 1024 * 1024) {
                $error = 'File size exceeds maximum 100MB limit.';
            } else {
                $storage_dir = null;
                foreach ($candidate_dirs as $cand) {
                    if (!is_dir($cand)) @mkdir($cand, 0755, true);
                    if (is_dir($cand) && is_writable($cand)) { $storage_dir = $cand; break; }
                }
                if (!$storage_dir) {
                    $storage_dir = dirname(__DIR__) . '/lms_storage/resources';
                    if (!is_dir($storage_dir)) @mkdir($storage_dir, 0755, true);
                }

                $safe_filename = 'res_' . $program_id . '_' . bin2hex(random_bytes(12)) . '.' . $ext;
                $dest = $storage_dir . '/' . $safe_filename;

                if (move_uploaded_file($file['tmp_name'], $dest)) {
                    $stmt = $pdo->prepare("INSERT INTO resources (program_id, batch_id, title, file_path, type, is_free, status, uploaded_by, due_at, created_at) 
                        VALUES (?, ?, ?, ?, ?, ?, 'approved', ?, ?, NOW())");
                    $stmt->execute([$program_id, $batch_id, $title, $safe_filename, $type, $is_free, $admin['id'], $due_at]);
                    lms_audit_log($admin['id'], 'upload_resource', 'resources', (int)$pdo->lastInsertId(), [
                        'title' => $title, 'program_id' => $program_id, 'batch_id' => $batch_id, 'is_free' => $is_free, 'type' => $type
                    ]);
                    $notice = 'Resource uploaded and published successfully.';
                } else {
                    $error = 'Failed to store file on server.';
                }
            }
        }
    } elseif ($action === 'update_status') {
        $res_id = (int)($_POST['resource_id'] ?? 0);
        $status = $_POST['status'] ?? '';
        if ($res_id > 0 && in_array($status, ['approved', 'rejected', 'pending'], true)) {
            $pdo->prepare("UPDATE resources SET status = ? WHERE id = ?")->execute([$status, $res_id]);
            lms_audit_log($admin['id'], 'update_resource_status', 'resources', $res_id, ['status' => $status]);
            $notice = "Resource #{$res_id} marked as " . strtoupper($status) . ".";
        }
    } elseif ($action === 'delete') {
        $res_id = (int)($_POST['resource_id'] ?? 0);
        if ($res_id > 0) {
            $stmt = $pdo->prepare("SELECT file_path FROM resources WHERE id = ? LIMIT 1");
            $stmt->execute([$res_id]);
            $file_path = $stmt->fetchColumn();

            $pdo->prepare("DELETE FROM resources WHERE id = ?")->execute([$res_id]);

            if ($file_path) {
                $base = basename($file_path);
                foreach ($candidate_dirs as $cand) {
                    $full = $cand . '/' . $base;
                    if (is_file($full)) @unlink($full);
                }
            }

            lms_audit_log($admin['id'], 'delete_resource', 'resources', $res_id, []);
            $notice = 'Resource deleted successfully.';
        }
    }
}

$programs = [];
$batches = [];
$resources = [];
if ($pdo) {
    try {
        $programs = $pdo->query("SELECT id, title FROM programs ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
        $batches = $pdo->query("SELECT id, code, name FROM lms_batches ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
        $stmt = $pdo->query("SELECT r.*, p.title as program_title, b.code as batch_code, b.name as batch_name, u.name as uploader_name
            FROM resources r 
            JOIN programs p ON r.program_id = p.id 
            LEFT JOIN lms_batches b ON r.batch_id = b.id
            LEFT JOIN lms_users u ON r.uploaded_by = u.id
            ORDER BY FIELD(r.status, 'pending', 'approved', 'rejected'), r.id DESC");
        $resources = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("Resources query error: " . $e->getMessage());
    }
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Notes, Labs &amp; Assignments - VLSI LMS</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap">
<link rel="stylesheet" href="<?= h(lms_asset('/assets/style.css')) ?>">
</head>
<body class="role-admin">
<div class="shell">
  <?php $active_tab = 'resources'; include __DIR__ . '/../includes/sidebar_admin.php'; ?>

  <div class="main">
    <header class="topbar">
      <button class="icon-btn menu-btn"><svg class="ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="18" x2="21" y2="18"/></svg></button>
      <h1>Notes, Lab Files &amp; Assignments</h1>
    </header>

    <main class="content">
      <?php if ($notice): ?>
        <div style="background: var(--green-soft); color: var(--green); padding: 12px 16px; border-radius: 8px; margin-bottom: 16px; font-weight: 500;"><?= h($notice) ?></div>
      <?php endif; ?>
      <?php if ($error): ?>
        <div style="background: var(--red-soft); color: var(--red); padding: 12px 16px; border-radius: 8px; margin-bottom: 16px; font-weight: 500;"><?= h($error) ?></div>
      <?php endif; ?>

      <section class="card" style="margin-bottom: 24px;">
        <h2 style="margin-top:0;">Upload Lecture Notes / Assignment / Lab File</h2>
        <form method="post" enctype="multipart/form-data" class="form">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="create">
          <div class="grid-2">
            <label>Title *<input type="text" name="title" required placeholder="e.g. Digital Electronics Notes - Week 1"></label>
            <label>File (PDF, PPT, ZIP, Verilog/SV/TCL) *<input type="file" name="resource_file" required></label>
          </div>
          <div class="grid-3">
            <label>Program *
              <select name="program_id" required>
                <?php foreach ($programs as $p): ?><option value="<?= (int)$p['id'] ?>"><?= h($p['title']) ?></option><?php endforeach; ?>
              </select>
            </label>
            <label>Batch (Optional)
              <select name="batch_id">
                <option value="">All Batches in Program</option>
                <?php foreach ($batches as $b): ?><option value="<?= (int)$b['id'] ?>"><?= h($b['code']) ?> — <?= h($b['name']) ?></option><?php endforeach; ?>
              </select>
            </label>
            <label>Type *
              <select name="type">
                <option value="note">Lecture Notes (PDF/Slides)</option>
                <option value="assignment">Assignment (Requires Submission)</option>
                <option value="lab">Lab Exercise (Requires Submission)</option>
              </select>
            </label>
          </div>
          <div class="grid-2">
            <label>Due Date (Optional — for Assignments/Labs)<input type="datetime-local" name="due_at"></label>
            <label style="display:flex;align-items:center;gap:8px;padding-top:24px;cursor:pointer;">
              <input type="checkbox" name="is_free" value="1">
              <span><strong>Free Material</strong> (Open to all students without subscription)</span>
            </label>
          </div>
          <button type="submit" class="btn btn-primary btn-sm">Upload &amp; Publish Resource</button>
        </form>
      </section>

      <section class="card flush">
        <div class="card-head pad">
          <h2 style="margin:0;">Uploaded Notes &amp; Assignments (<?= count($resources) ?>)</h2>
        </div>
        <div class="table-wrap">
          <table>
            <thead>
              <tr>
                <th>Title</th>
                <th>Program / Batch</th>
                <th>Type</th>
                <th>Status</th>
                <th class="right">Actions</th>
              </tr>
            </thead>
            <tbody>
              <?php if (empty($resources)): ?>
                <tr><td colspan="5" class="muted" style="text-align:center;padding:24px;">No notes or assignments uploaded yet.</td></tr>
              <?php else: ?>
                <?php foreach ($resources as $r): ?>
                  <?php $st = $r['status'] ?? 'approved'; ?>
                  <tr>
                    <td>
                      <b><?= h($r['title']) ?></b>
                      <?php if (!empty($r['is_free'])): ?><span class="badge badge-blue" style="margin-left:6px;">Free</span><?php endif; ?>
                      <?php if (!empty($r['uploader_name'])): ?><div class="small muted">By <?= h($r['uploader_name']) ?></div><?php endif; ?>
                    </td>
                    <td>
                      <?= h($r['program_title']) ?>
                      <div class="small muted"><?= !empty($r['batch_name']) ? h($r['batch_code'] . ' — ' . $r['batch_name']) : 'All Batches' ?></div>
                    </td>
                    <td><span class="badge badge-grey"><?= ucfirst($r['type']) ?></span></td>
                    <td>
                      <span class="badge <?= $st === 'approved' ? 'badge-green' : ($st === 'rejected' ? 'badge-red' : 'badge-amber') ?>"><?= ucfirst($st) ?></span>
                    </td>
                    <td class="right nowrap">
                      <?php if ($st === 'pending'): ?>
                        <form method="post" class="inline">
                          <?= csrf_field() ?>
                          <input type="hidden" name="action" value="update_status">
                          <input type="hidden" name="resource_id" value="<?= (int)$r['id'] ?>">
                          <input type="hidden" name="status" value="approved">
                          <button type="submit" class="btn btn-sm btn-primary">Approve</button>
                        </form>
                        <form method="post" class="inline">
                          <?= csrf_field() ?>
                          <input type="hidden" name="action" value="update_status">
                          <input type="hidden" name="resource_id" value="<?= (int)$r['id'] ?>">
                          <input type="hidden" name="status" value="rejected">
                          <button type="submit" class="btn btn-sm btn-danger">Reject</button>
                        </form>
                      <?php endif; ?>
                      <a href="/api/download.php?type=resource&id=<?= (int)$r['id'] ?>" class="btn btn-sm btn-outline">Download</a>
                      <form method="post" class="inline" onsubmit="return confirm('Delete this resource permanently?')">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="resource_id" value="<?= (int)$r['id'] ?>">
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
<script src="<?= h(lms_asset('/assets/app.js')) ?>"></script>
</body>
</html>
