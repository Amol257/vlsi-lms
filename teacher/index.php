<?php
require_once __DIR__ . '/../db.php';
$teacher = require_role(['teacher', 'admin']);
$pdo = get_db();

if (!$pdo) {
    http_response_code(500);
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Database Error</title><link rel="stylesheet" href="/assets/style.css"></head><body style="padding:40px;text-align:center;"><h2>Database Connection Unavailable</h2><p class="muted">The LMS database is temporarily unreachable. Please contact the system administrator.</p></body></html>';
    exit;
}

$lectures = [];
$total_views = 0;
try {
    $stmt = $pdo->prepare("SELECT l.*, b.name as batch_name, s.name as subject_name 
        FROM lms_lectures l 
        JOIN lms_batches b ON l.batch_id = b.id 
        JOIN lms_subjects s ON l.subject_id = s.id 
        WHERE l.teacher_id = ? OR ? = 'admin' 
        ORDER BY l.id DESC");
    $stmt->execute([$teacher['id'], $teacher['role']]);
    $lectures = $stmt->fetchAll();

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM lms_progress p 
        JOIN lms_lectures l ON p.lecture_id = l.id 
        WHERE l.teacher_id = ? OR ? = 'admin'");
    $stmt->execute([$teacher['id'], $teacher['role']]);
    $total_views = (int)$stmt->fetchColumn();
} catch (PDOException $e) {
    error_log("Teacher lectures query error: " . $e->getMessage());
}

$published_count = count(array_filter($lectures, function($l) { return $l['status'] === 'published'; }));
$pending_count   = count(array_filter($lectures, function($l) { return $l['status'] === 'submitted'; }));
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Instructor Dashboard - VLSI LMS</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap">
<link rel="stylesheet" href="/assets/style.css">
</head>
<body class="role-teacher">
<div class="shell">
  <?php 
  $active_tab = 'lectures';
  include __DIR__ . '/../includes/sidebar_teacher.php'; 
  ?>

  <div class="main">
    <header class="topbar">
      <button class="icon-btn menu-btn"><svg class="ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="18" x2="21" y2="18"/></svg></button>
      <h1>Instructor Dashboard</h1>
      <div class="top-user">
        <a href="upload.php" class="btn btn-primary btn-sm">+ Upload New Lecture</a>
        <div class="who">
          <span class="avatar">T</span>
          <span class="who-name"><?= h($teacher['name']) ?></span>
        </div>
      </div>
    </header>

    <main class="content">
      <section class="stats">
        <div class="stat">
          <div class="stat-ic"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polygon points="5 3 19 12 5 21 5 3"/></svg></div>
          <div>
            <b><?= count($lectures) ?></b>
            <small>Total Uploads</small>
          </div>
        </div>
        <div class="stat">
          <div class="stat-ic"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="20 6 9 17 4 12"/></svg></div>
          <div>
            <b><?= $published_count ?></b>
            <small>Live to Students</small>
          </div>
        </div>
        <div class="stat">
          <div class="stat-ic"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg></div>
          <div>
            <b><?= $pending_count ?></b>
            <small>Pending Admin Review</small>
          </div>
        </div>
        <div class="stat">
          <div class="stat-ic"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/></svg></div>
          <div>
            <b><?= $total_views ?></b>
            <small>Student Completions</small>
          </div>
        </div>
      </section>

      <section class="card flush">
        <div class="card-head pad">
          <h2>My Submitted Lectures</h2>
        </div>
        <div class="table-wrap">
          <table>
            <thead>
              <tr>
                <th>Lecture Title</th>
                <th>Subject &amp; Cohort</th>
                <th class="num">Duration</th>
                <th>Status</th>
                <th class="right">Uploaded Date</th>
              </tr>
            </thead>
            <tbody>
              <?php if (empty($lectures)): ?>
                <tr><td colspan="5" style="text-align: center; padding: 24px;" class="muted">No lectures uploaded yet.</td></tr>
              <?php else: ?>
                <?php foreach ($lectures as $l): ?>
                  <?php 
                    $bCls = ($l['status'] === 'published') ? 'badge-green' : (($l['status'] === 'submitted') ? 'badge-amber' : 'badge-grey');
                  ?>
                  <tr>
                    <td><b><?= h($l['title']) ?></b></td>
                    <td><?= h($l['subject_name']) ?><div class="small muted"><?= h($l['batch_name']) ?></div></td>
                    <td class="num"><?= round($l['duration_seconds']/60) ?>m</td>
                    <td><span class="badge <?= $bCls ?>"><?= strtoupper($l['status']) ?></span></td>
                    <td class="right small muted"><?= h(substr($l['created_at'], 0, 10)) ?></td>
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
