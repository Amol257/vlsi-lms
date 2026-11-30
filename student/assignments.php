<?php
require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../includes/fee_helper.php';
$student = require_role(['student', 'admin', 'teacher']);
$pdo = get_db();

$notice = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $pdo) {
    require_csrf();
    $resource_id = (int)($_POST['resource_id'] ?? 0);

    if ($resource_id > 0 && isset($_FILES['submission_file']) && $_FILES['submission_file']['error'] === UPLOAD_ERR_OK) {
        // Verify student is authorized to submit to this resource
        $rchk = $pdo->prepare("SELECT program_id, batch_id, is_free, status FROM resources WHERE id = ? LIMIT 1");
        $rchk->execute([$resource_id]);
        $target_res = $rchk->fetch();

        $can_submit = false;
        if ($target_res && (($student['role'] !== 'student') || ($target_res['status'] ?? 'approved') === 'approved')) {
            if ($student['role'] !== 'student' || !empty($target_res['is_free'])) {
                $can_submit = true;
            } elseif (lms_user_has_valid_enrollment((int)$student['id'], (int)$target_res['program_id'], $pdo)) {
                $can_submit = empty($target_res['batch_id']) || empty($student['batch_id']) || (int)$target_res['batch_id'] === (int)$student['batch_id'];
            }
        }

        if (!$can_submit) {
            $error = 'Active subscription for this program/batch is required to submit this assignment.';
        } else {
            $file = $_FILES['submission_file'];
            $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
            $allowed_exts = ['pdf', 'tar', 'gz', 'zip', 'v', 'sv', 'vhd', 'tcl', 'txt', 'py'];

            if (!in_array($ext, $allowed_exts, true)) {
                $error = 'Invalid file type. Allowed: .pdf, .tar, .gz, .zip, .v, .sv, .vhd, .tcl, .txt, .py';
            } elseif ($file['size'] > 50 * 1024 * 1024) {
                $error = 'File size exceeds maximum 50MB limit.';
            } else {
                $candidate_dirs = [
                    dirname(__DIR__, 3) . '/lms_storage/submissions',
                    dirname(__DIR__, 2) . '/lms_storage/submissions',
                    dirname(__DIR__) . '/lms_storage/submissions'
                ];
                $storage_dir = null;
                foreach ($candidate_dirs as $cand) {
                    if (!is_dir($cand)) @mkdir($cand, 0755, true);
                    if (is_dir($cand) && is_writable($cand)) { $storage_dir = $cand; break; }
                }
                if (!$storage_dir) {
                    $storage_dir = dirname(__DIR__) . '/lms_storage/submissions';
                    if (!is_dir($storage_dir)) @mkdir($storage_dir, 0755, true);
                }

                $safe_filename = 'subm_' . $student['id'] . '_' . $resource_id . '_' . bin2hex(random_bytes(16)) . '.' . $ext;
                $dest = $storage_dir . '/' . $safe_filename;
                if (move_uploaded_file($file['tmp_name'], $dest)) {
                    $pdo->prepare("INSERT INTO submissions (resource_id, user_id, file_path, submitted_at) VALUES (?, ?, ?, NOW())")
                        ->execute([$resource_id, $student['id'], $safe_filename]);
                    lms_audit_log($student['id'], 'submit_assignment', 'submissions', (int)$pdo->lastInsertId(), ['resource_id' => $resource_id]);
                    $notice = 'Assignment submitted successfully!';
                } else {
                    $error = 'Failed to store submission file on server.';
                }
            }
        }
    } else {
        $error = 'Please select a file to submit.';
    }
}

$notes = [];
$assignments = [];
if ($pdo) {
    try {
        $grace_days = (int)lms_get_fee_defaults($pdo)['grace_days'];
        $stu_batch = !empty($student['batch_id']) ? (int)$student['batch_id'] : 0;

        if ($student['role'] === 'student') {
            $sql = "SELECT r.*, p.title as program_title, s.id as submission_id, s.file_path as submitted_file, s.submitted_at, s.grade, s.feedback
                FROM resources r
                JOIN programs p ON r.program_id = p.id
                LEFT JOIN submissions s ON r.id = s.resource_id AND s.user_id = :uid
                LEFT JOIN enrollments e ON e.program_id = r.program_id AND e.user_id = :uid2 AND e.status = 'active'
                  AND (e.expires_at IS NULL OR DATE_ADD(e.expires_at, INTERVAL :gdays DAY) > NOW())
                WHERE COALESCE(r.status, 'approved') = 'approved'
                  AND (
                    r.is_free = 1
                    OR (e.id IS NOT NULL AND (r.batch_id IS NULL OR r.batch_id = :bid OR :bid2 = 0))
                  )
                ORDER BY r.is_free DESC, r.due_at ASC, r.id DESC";
            $stmt = $pdo->prepare($sql);
            $stmt->execute([
                ':uid' => (int)$student['id'],
                ':uid2' => (int)$student['id'],
                ':gdays' => $grace_days,
                ':bid' => $stu_batch,
                ':bid2' => $stu_batch
            ]);
            $all = $stmt->fetchAll();
        } else {
            $stmt = $pdo->prepare("SELECT r.*, p.title as program_title, s.id as submission_id, s.file_path as submitted_file, s.submitted_at, s.grade, s.feedback
                FROM resources r
                JOIN programs p ON r.program_id = p.id
                LEFT JOIN submissions s ON r.id = s.resource_id AND s.user_id = ?
                ORDER BY r.id DESC");
            $stmt->execute([$student['id']]);
            $all = $stmt->fetchAll();
        }

        foreach ($all as $row) {
            if ($row['type'] === 'note') $notes[] = $row;
            else $assignments[] = $row;
        }
    } catch (PDOException $e) {
        error_log("Notes/Assignments query error: " . $e->getMessage());
    }
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="<?= h(csrf_token()) ?>">
<title>Notes, Labs &amp; Assignments - VLSI LMS</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap">
<link rel="stylesheet" href="/assets/style.css">
</head>
<body class="role-student">
<div class="shell">
  <?php $active_tab = 'assignments'; include __DIR__ . '/../includes/sidebar_student.php'; ?>

  <div class="main">
    <header class="topbar">
      <button class="icon-btn menu-btn"><svg class="ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="18" x2="21" y2="18"/></svg></button>
      <h1>Lecture Notes, Labs &amp; Assignments</h1>
      <div class="top-user">
        <?php include __DIR__ . '/../includes/topbar_student_bell.php'; ?>
        <a href="/student/index.php" class="btn btn-sm">Dashboard</a>
      </div>
    </header>

    <main class="content">
      <?php include __DIR__ . '/../includes/fee_banner.php'; ?>
      <?php if ($notice): ?>
        <div style="background: var(--green-soft); color: var(--green); padding: 12px 16px; border-radius: 8px; margin-bottom: 16px; font-weight: 500;"><?= h($notice) ?></div>
      <?php endif; ?>
      <?php if ($error): ?>
        <div style="background: var(--red-soft); color: var(--red); padding: 12px 16px; border-radius: 8px; margin-bottom: 16px; font-weight: 500;"><?= h($error) ?></div>
      <?php endif; ?>

      <!-- LECTURE NOTES & PDFs -->
      <section class="card flush" style="margin-bottom:24px;">
        <div class="card-head pad">
          <h2 style="margin:0;">Lecture Notes &amp; Study Material (<?= count($notes) ?>)</h2>
        </div>
        <div class="table-wrap">
          <table>
            <thead>
              <tr>
                <th>Note Title</th>
                <th>Program</th>
                <th>Added</th>
                <th class="right">Download</th>
              </tr>
            </thead>
            <tbody>
              <?php if (empty($notes)): ?>
                <tr><td colspan="4" class="muted" style="text-align:center;padding:24px;">No lecture notes available yet.</td></tr>
              <?php else: ?>
                <?php foreach ($notes as $n): ?>
                  <tr>
                    <td>
                      <b><?= h($n['title']) ?></b>
                      <?php if (!empty($n['is_free'])): ?><span class="badge badge-blue" style="margin-left:6px;">Free</span><?php endif; ?>
                    </td>
                    <td><?= h($n['program_title']) ?></td>
                    <td class="small muted"><?= h(substr($n['created_at'], 0, 10)) ?></td>
                    <td class="right">
                      <a href="/api/download.php?type=resource&id=<?= (int)$n['id'] ?>" class="btn btn-sm btn-primary">Download Notes</a>
                    </td>
                  </tr>
                <?php endforeach; ?>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </section>

      <!-- ASSIGNMENTS & LABS -->
      <section class="card flush">
        <div class="card-head pad">
          <h2 style="margin:0;">Lab Exercises &amp; Assignments (<?= count($assignments) ?>)</h2>
        </div>
        <div class="table-wrap">
          <table>
            <thead>
              <tr>
                <th>Title &amp; File</th>
                <th>Program</th>
                <th>Due Date</th>
                <th>Status &amp; Grade</th>
                <th class="right">Submit Work</th>
              </tr>
            </thead>
            <tbody>
              <?php if (empty($assignments)): ?>
                <tr><td colspan="5" class="muted" style="text-align:center;padding:24px;">No assignments or labs available for your active enrollments.</td></tr>
              <?php else: ?>
                <?php foreach ($assignments as $a): ?>
                  <tr>
                    <td>
                      <b><?= h($a['title']) ?></b>
                      <div style="margin-top:4px;">
                        <a href="/api/download.php?type=resource&id=<?= (int)$a['id'] ?>" class="small">Download Problem File</a>
                      </div>
                    </td>
                    <td><?= h($a['program_title']) ?></td>
                    <td><?= $a['due_at'] ? date('M j, Y', strtotime($a['due_at'])) : 'No Deadline' ?></td>
                    <td>
                      <?php if (!empty($a['submission_id'])): ?>
                        <span class="badge badge-green">Submitted</span>
                        <a href="/api/download.php?type=submission&id=<?= (int)$a['submission_id'] ?>" class="small" style="margin-left:6px;">My File</a>
                        <?php if (!empty($a['grade'])): ?>
                          <div class="small" style="margin-top:4px;">Grade: <b><?= h($a['grade']) ?></b> <?= !empty($a['feedback']) ? '— ' . h($a['feedback']) : '' ?></div>
                        <?php endif; ?>
                      <?php else: ?>
                        <span class="badge badge-blue">Pending</span>
                      <?php endif; ?>
                    </td>
                    <td class="right">
                      <form method="post" enctype="multipart/form-data" style="display:flex;gap:8px;align-items:center;justify-content:flex-end;">
                        <?= csrf_field() ?>
                        <input type="hidden" name="resource_id" value="<?= (int)$a['id'] ?>">
                        <input type="file" name="submission_file" required style="font-size:12px;max-width:170px;">
                        <button type="submit" class="btn btn-sm btn-primary">Upload</button>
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
<script src="/assets/heartbeat.js"></script>
</body>
</html>
