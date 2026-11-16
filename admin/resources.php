<?php
require_once __DIR__ . '/../db.php';
$admin = require_role(['admin']);
$pdo = get_db();

$notice = '';
$error = '';

$allowed_exts = ['pdf', 'tar', 'gz', 'zip', 'v', 'sv', 'txt', 'py'];
$allowed_mimes = [
    'application/pdf',
    'application/x-tar', 'application/tar', 'application/gzip', 'application/x-gzip',
    'application/zip', 'application/x-zip-compressed',
    'text/plain', 'text/x-verilog', 'text/x-python', 'application/octet-stream'
];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $pdo) {
    require_csrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'create') {
        $title = trim($_POST['title'] ?? '');
        $program_id = (int)($_POST['program_id'] ?? 0);
        $type = in_array($_POST['type'] ?? '', ['note', 'assignment', 'lab'], true) ? $_POST['type'] : 'note';
        $due_at = !empty($_POST['due_at']) ? trim($_POST['due_at']) : null;

        if (empty($title) || $program_id <= 0 || empty($_FILES['resource_file']['name'])) {
            $error = 'Title, program selection, and resource file upload are required.';
        } else {
            $file = $_FILES['resource_file'];
            $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));

            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            $mime = finfo_file($finfo, $file['tmp_name']);
            finfo_close($finfo);

            if (!in_array($ext, $allowed_exts, true) || !in_array($mime, $allowed_mimes, true)) {
                $error = 'Invalid file type. Allowed formats: .pdf, .zip, .tar, .gz, .v, .sv, .txt, .py';
            } elseif ($file['size'] > 50 * 1024 * 1024) {
                $error = 'File size exceeds maximum 50MB limit.';
            } else {
                $candidate_dirs = [
                    dirname(__DIR__, 3) . '/lms_storage/resources',
                    dirname(__DIR__, 2) . '/lms_storage/resources',
                    dirname(__DIR__) . '/lms_storage/resources'
                ];
                $storage_dir = null;
                foreach ($candidate_dirs as $cand) {
                    if (!is_dir($cand)) {
                        @mkdir($cand, 0755, true);
                    }
                    if (is_dir($cand) && is_writable($cand)) {
                        $storage_dir = $cand;
                        break;
                    }
                }
                if (!$storage_dir) {
                    $storage_dir = dirname(__DIR__) . '/lms_storage/resources';
                    if (!is_dir($storage_dir)) {
                        @mkdir($storage_dir, 0755, true);
                    }
                }

                $safe_filename = 'res_' . $program_id . '_' . bin2hex(random_bytes(12)) . '.' . $ext;
                $dest = $storage_dir . '/' . $safe_filename;

                if (move_uploaded_file($file['tmp_name'], $dest)) {
                    $stmt = $pdo->prepare("INSERT INTO resources (program_id, title, file_path, type, due_at, created_at) 
                        VALUES (?, ?, ?, ?, ?, NOW())");
                    $stmt->execute([$program_id, $title, $safe_filename, $type, $due_at]);
                    $new_id = (int)$pdo->lastInsertId();

                    lms_audit_log($admin['id'], 'upload_resource', 'resources', $new_id, [
                        'title' => $title,
                        'program_id' => $program_id,
                        'type' => $type
                    ]);
                    $notice = 'Course resource uploaded successfully.';
                } else {
                    $error = 'Failed to safely store file on server.';
                }
            }
        }
    } elseif ($action === 'delete') {
        $res_id = (int)($_POST['resource_id'] ?? 0);
        if ($res_id > 0) {
            $stmt = $pdo->prepare("SELECT file_path FROM resources WHERE id = ? LIMIT 1");
            $stmt->execute([$res_id]);
            $file_path = $stmt->fetchColumn();

            $del = $pdo->prepare("DELETE FROM resources WHERE id = ?");
            $del->execute([$res_id]);

            if ($file_path) {
                $storage_dir = dirname(__DIR__) . '/lms_storage/resources';
                $full = $storage_dir . '/' . basename($file_path);
                if (file_exists($full)) {
                    @unlink($full);
                }
            }

            lms_audit_log($admin['id'], 'delete_resource', 'resources', $res_id, []);
            $notice = 'Resource deleted successfully.';
        }
    }
}

// Fetch resources and programs
$programs = [];
$resources = [];
if ($pdo) {
    try {
        $programs = $pdo->query("SELECT id, title FROM programs ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
        $stmt = $pdo->query("SELECT r.*, p.title as program_title 
            FROM resources r 
            JOIN programs p ON r.program_id = p.id 
            ORDER BY r.id DESC");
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
<title>Course Resources - VLSI LMS</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap">
<link rel="stylesheet" href="/assets/style.css">
</head>
<body class="role-admin">
<div class="shell">
  <?php 
  $active_tab = 'courses';
  include __DIR__ . '/../includes/sidebar_admin.php'; 
  ?>

  <div class="main">
    <header class="topbar">
      <button class="icon-btn menu-btn"><svg class="ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="18" x2="21" y2="18"/></svg></button>
      <h1>Course Resources &amp; Lab Materials</h1>
      <div class="top-user">
        <a href="courses.php" class="btn btn-sm">&larr; Courses</a>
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

      <!-- UPLOAD FORM -->
      <section class="card" style="margin-bottom: 24px;">
        <h2 style="margin-top: 0; font-size: 18px;">Upload Course Resource or Lab Exercise</h2>
        <form method="post" enctype="multipart/form-data" class="form" style="display: grid; grid-template-columns: 2fr 1fr 1fr; gap: 14px;">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="create">

          <label>Resource Title
            <input type="text" name="title" required class="input" placeholder="e.g. Lab 03: Floorplanning Constraints and Scripting">
          </label>

          <label>Program
            <select name="program_id" required class="input">
              <option value="">Select Program...</option>
              <?php foreach ($programs as $p): ?>
                <option value="<?= (int)$p['id'] ?>"><?= h($p['title']) ?></option>
              <?php endforeach; ?>
            </select>
          </label>

          <label>Resource Type
            <select name="type" class="input">
              <option value="assignment">Assignment</option>
              <option value="lab">Lab Exercise</option>
              <option value="note">Lecture Notes</option>
            </select>
          </label>

          <label>Deadline (Optional)
            <input type="datetime-local" name="due_at" class="input">
          </label>

          <label style="grid-column: span 2;">Attach File (.pdf, .zip, .tar, .gz, .v, .sv, .py)
            <input type="file" name="resource_file" required class="input">
          </label>

          <div style="grid-column: span 3;">
            <button type="submit" class="btn btn-primary">Upload Resource</button>
          </div>
        </form>
      </section>

      <!-- RESOURCES TABLE -->
      <section class="card flush">
        <div class="card-head pad">
          <h2 style="margin: 0; font-size: 18px;">Uploaded Course Materials (<?= count($resources) ?>)</h2>
        </div>
        <div class="table-wrap">
          <table>
            <thead>
              <tr>
                <th>Title</th>
                <th>Program</th>
                <th>Type</th>
                <th>Deadline</th>
                <th>File</th>
                <th class="right">Action</th>
              </tr>
            </thead>
            <tbody>
              <?php if (empty($resources)): ?>
                <tr><td colspan="6" style="text-align: center; color: var(--muted); padding: 24px;">No resources uploaded yet.</td></tr>
              <?php else: ?>
                <?php foreach ($resources as $r): ?>
                  <tr>
                    <td><b><?= h($r['title']) ?></b></td>
                    <td><?= h($r['program_title']) ?></td>
                    <td><span class="badge badge-gray"><?= strtoupper($r['type']) ?></span></td>
                    <td><?= $r['due_at'] ? date('M j, Y g:i A', strtotime($r['due_at'])) : 'None' ?></td>
                    <td>
                      <a href="/api/download.php?type=resource&id=<?= (int)$r['id'] ?>" class="btn btn-sm btn-outline">
                        Download File &darr;
                      </a>
                    </td>
                    <td class="right">
                      <form method="post" style="display:inline;" onsubmit="return confirm('Delete this resource file?');">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="resource_id" value="<?= (int)$r['id'] ?>">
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
<script src="/assets/app.js"></script>
</body>
</html>
