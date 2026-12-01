<?php
require_once __DIR__ . '/../db.php';
$admin = require_role(['admin']);
$pdo = get_db();

if (!$pdo) {
    http_response_code(500);
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Database Error</title><link rel="stylesheet" href="/assets/style.css"></head><body style="padding:40px;text-align:center;"><h2>Database Connection Unavailable</h2><p class="muted">The LMS database is temporarily unreachable. Please contact the system administrator.</p></body></html>';
    exit;
}

$batch_id = intval($_GET['batch'] ?? 0);
$status = trim($_GET['status'] ?? '');

$lectures = [];
$batches = [];

try {
    $batches = $pdo->query("SELECT id, code, name FROM lms_batches ORDER BY id ASC")->fetchAll();

    $sql = "SELECT l.*, b.name as batch_name, s.name as subject_name 
        FROM lms_lectures l 
        JOIN lms_batches b ON l.batch_id = b.id 
        JOIN lms_subjects s ON l.subject_id = s.id 
        WHERE 1=1";
    $params = [];
    if ($batch_id > 0) {
        $sql .= " AND l.batch_id = ?";
        $params[] = $batch_id;
    }
    if ($status !== '') {
        $sql .= " AND l.status = ?";
        $params[] = $status;
    }
    $sql .= " ORDER BY l.id DESC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $lectures = $stmt->fetchAll();
} catch (PDOException $e) {
    error_log("Lectures query error: " . $e->getMessage());
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Lectures - VLSI LMS</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap">
<link rel="stylesheet" href="<?= h(lms_asset('/assets/style.css')) ?>">
</head>
<body class="role-admin">
<div class="shell">
  <?php 
  $active_tab = 'lectures';
  include __DIR__ . '/../includes/sidebar_admin.php'; 
  ?>

  <div class="main">
    <header class="topbar">
      <button class="icon-btn menu-btn"><svg class="ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="18" x2="21" y2="18"/></svg></button>
      <h1>Recorded VLSI Lectures</h1>
      <div class="top-user">
        <a href="videos.php" class="btn btn-sm btn-primary">Go to Video Library &rarr;</a>
      </div>
    </header>

    <main class="content">
      <div class="alert alert-success">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
        <span><b>Tip:</b> Looking for HLS or MP4 stream lectures? Visit the <a href="videos.php" style="color:inherit;font-weight:600;text-decoration:underline;">Video Library</a> to manage uploaded packages, sort orders, and free preview lectures.</span>
      </div>

      <div class="filters">
        <form method="get" style="display:flex; gap:10px; flex-wrap:wrap;">
          <select name="batch" onchange="this.form.submit()">
            <option value="0">All Batches</option>
            <?php foreach ($batches as $b): ?>
              <option value="<?= $b['id'] ?>" <?= $batch_id == $b['id'] ? 'selected' : '' ?>><?= h($b['name']) ?></option>
            <?php endforeach; ?>
          </select>
          <select name="status" onchange="this.form.submit()">
            <option value="">All Statuses</option>
            <option value="published" <?= $status === 'published' ? 'selected' : '' ?>>Published</option>
            <option value="submitted" <?= $status === 'submitted' ? 'selected' : '' ?>>Submitted (Pending)</option>
            <option value="draft" <?= $status === 'draft' ? 'selected' : '' ?>>Draft</option>
          </select>
        </form>
      </div>

      <section class="card flush">
        <div class="table-wrap">
          <table>
            <thead>
              <tr>
                <th>Lecture Title</th>
                <th>Subject &amp; Cohort</th>
                <th>Instructor</th>
                <th>Duration</th>
                <th>Status</th>
                <th class="right">Action</th>
              </tr>
            </thead>
            <tbody>
              <?php if (empty($lectures)): ?>
                <tr>
                  <td colspan="6" class="muted" style="text-align: center; padding: 32px;">
                    No legacy recorded lectures found for the selected filters.
                  </td>
                </tr>
              <?php else: ?>
                <?php foreach ($lectures as $l): ?>
                  <tr>
                    <td><b><?= h($l['title']) ?></b></td>
                    <td><?= h($l['subject_name']) ?><div class="small muted"><?= h($l['batch_name']) ?></div></td>
                    <td><?= h($l['teacher_name']) ?></td>
                    <td class="font-mono small"><?= round($l['duration_seconds']/60) ?>m</td>
                    <td>
                      <?php
                        $badge_class = 'badge-blue';
                        if ($l['status'] === 'published') $badge_class = 'badge-green';
                        if ($l['status'] === 'submitted') $badge_class = 'badge-amber';
                        if ($l['status'] === 'draft') $badge_class = 'badge-grey';
                      ?>
                      <span class="badge <?= $badge_class ?>"><?= ucfirst($l['status']) ?></span>
                    </td>
                    <td class="right">
                      <a href="lecture_view.php?id=<?= $l['id'] ?>" class="btn btn-sm">Review &rarr;</a>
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
