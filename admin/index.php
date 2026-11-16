<?php
require_once __DIR__ . '/../db.php';
$admin = require_role(['admin']);
$pdo = get_db();

if (!$pdo) {
    http_response_code(500);
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Database Error</title><link rel="stylesheet" href="/assets/style.css"></head><body style="padding:40px;text-align:center;"><h2>Database Connection Unavailable</h2><p class="muted">The LMS database is temporarily unreachable. Please contact the system administrator.</p></body></html>';
    exit;
}

$total_students = (int)$pdo->query("SELECT COUNT(*) FROM lms_users WHERE role = 'student'")->fetchColumn();
$total_batches  = (int)$pdo->query("SELECT COUNT(*) FROM programs WHERE is_active = 1")->fetchColumn();
$total_lectures = (int)$pdo->query("SELECT COUNT(*) FROM videos WHERE status = 'approved'")->fetchColumn();

$total_sec = (int)$pdo->query("SELECT COALESCE(SUM(position_sec), 0) FROM video_progress")->fetchColumn();
$watch_hours = round($total_sec / 3600, 1) . 'h';

// Pending video lectures awaiting admin review
$stmt = $pdo->query("SELECT v.*, p.title as program_title, u.name as uploader_name 
    FROM videos v 
    LEFT JOIN programs p ON v.program_id = p.id 
    LEFT JOIN lms_users u ON v.uploaded_by = u.id 
    WHERE v.status = 'pending' 
    ORDER BY v.created_at DESC");
$pending_lecs = $stmt->fetchAll();

// Recent viewing activity from video_progress
$stmt = $pdo->query("SELECT vp.*, u.name as student_name, u.email as student_email, v.title as video_title, v.duration_sec 
    FROM video_progress vp 
    JOIN lms_users u ON vp.user_id = u.id 
    JOIN videos v ON vp.video_id = v.id 
    ORDER BY vp.updated_at DESC LIMIT 10");
$recent_views = $stmt->fetchAll();
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Dashboard - VLSI LMS Admin</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap">
<link rel="stylesheet" href="/assets/style.css">
</head>
<body class="role-admin">
<div class="shell">
  <?php 
  $active_tab = 'dashboard';
  include __DIR__ . '/../includes/sidebar_admin.php'; 
  ?>

  <div class="main">
    <header class="topbar">
      <button class="icon-btn menu-btn"><svg class="ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="18" x2="21" y2="18"/></svg></button>
      <h1>Operations Dashboard</h1>
      <div class="top-user">
        <span class="who-name"><?= h($admin['name']) ?></span>
      </div>
    </header>

    <main class="content">
      <!-- METRICS GRID -->
      <section class="stats-grid">
        <div class="stat">
          <div class="stat-ic"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg></div>
          <div>
            <b><?= $total_students ?></b>
            <small>Active Students</small>
          </div>
        </div>
        <div class="stat">
          <div class="stat-ic"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg></div>
          <div>
            <b><?= $total_batches ?></b>
            <small>Active Programs</small>
          </div>
        </div>
        <div class="stat">
          <div class="stat-ic"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polygon points="5 3 19 12 5 21 5 3"/></svg></div>
          <div>
            <b><?= $total_lectures ?></b>
            <small>Approved Videos</small>
          </div>
        </div>
        <div class="stat">
          <div class="stat-ic"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg></div>
          <div>
            <b><?= $watch_hours ?></b>
            <small>Watch Time Streamed</small>
          </div>
        </div>
      </section>

      <!-- PENDING REVIEWS -->
      <section class="card">
        <div class="card-head">
          <div>
            <h2>Pending Video Reviews</h2>
            <p class="muted small" style="margin: 0;">Teacher video submissions awaiting admin signoff.</p>
          </div>
          <span class="badge badge-amber"><?= count($pending_lecs) ?> Pending</span>
        </div>
        <div class="table-wrap">
          <table>
            <thead>
              <tr>
                <th>Video Title</th>
                <th>Program</th>
                <th>Instructor</th>
                <th>Uploaded</th>
                <th>Status</th>
                <th class="right">Action</th>
              </tr>
            </thead>
            <tbody>
              <?php if (empty($pending_lecs)): ?>
                <tr><td colspan="6" class="muted" style="text-align: center; padding: 24px;">No videos currently waiting for review.</td></tr>
              <?php else: ?>
                <?php foreach ($pending_lecs as $l): ?>
                  <tr>
                    <td><b><?= h($l['title']) ?></b></td>
                    <td><?= h($l['program_title'] ?? 'General') ?></td>
                    <td><?= h($l['uploader_name'] ?? 'Instructor') ?></td>
                    <td class="small muted"><?= h(substr($l['created_at'], 0, 16)) ?></td>
                    <td><span class="badge badge-amber"><?= strtoupper($l['status']) ?></span></td>
                    <td class="right">
                      <a href="videos.php" class="btn btn-sm btn-primary">Review in Video Library</a>
                    </td>
                  </tr>
                <?php endforeach; ?>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </section>

      <!-- VIEWING ACTIVITY -->
      <section class="card">
        <div class="card-head">
          <div>
            <h2>Student Viewing Activity</h2>
            <p class="muted small" style="margin: 0;">Recent video playback tracked in Hostinger MySQL.</p>
          </div>
          <a href="reports.php" class="btn btn-sm">Full Report &rarr;</a>
        </div>
        <div class="table-wrap">
          <table>
            <thead>
              <tr>
                <th>Student</th>
                <th>Video</th>
                <th>Watched %</th>
                <th>Position</th>
                <th>Status</th>
                <th class="right">Last Active</th>
              </tr>
            </thead>
            <tbody>
              <?php if (empty($recent_views)): ?>
                <tr><td colspan="6" class="muted" style="text-align: center; padding: 24px;">No student viewing sessions recorded yet.</td></tr>
              <?php else: ?>
                <?php foreach ($recent_views as $v): ?>
                  <?php 
                  $dur = (int)$v['duration_sec'];
                  $pos = (int)$v['position_sec'];
                  $pct = $dur > 0 ? min(100, round(($pos / $dur) * 100)) : ($v['completed'] ? 100 : 0);
                  ?>
                  <tr>
                    <td><b><?= h($v['student_name']) ?></b><div class="small muted"><?= h($v['student_email']) ?></div></td>
                    <td><?= h($v['video_title']) ?></td>
                    <td>
                      <div style="display:flex; align-items:center; gap:8px;">
                        <span><?= $pct ?>%</span>
                        <div class="progress-bar-wrap" style="width: 80px; margin: 0; height: 6px; background: #e2e8f0; border-radius: 3px; overflow: hidden;">
                          <div class="fill" style="width: <?= $pct ?>%; background: #0284c7; height: 100%;"></div>
                        </div>
                      </div>
                    </td>
                    <td class="small muted"><?= round($pos / 60) ?>m / <?= round($dur / 60) ?>m</td>
                    <td>
                      <?= !empty($v['completed']) ? '<span class="badge badge-green">Completed</span>' : '<span class="badge badge-blue">In Progress</span>' ?>
                    </td>
                    <td class="right small muted"><?= h(substr($v['updated_at'], 0, 16)) ?></td>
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
