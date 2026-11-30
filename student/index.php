<?php
require_once __DIR__ . '/../db.php';
$student = require_role(['student', 'admin', 'teacher']);
$pdo = get_db();

if (!$pdo) {
    http_response_code(500);
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Database Error</title><link rel="stylesheet" href="/assets/style.css"></head><body style="padding:40px;text-align:center;"><h2>Database Connection Unavailable</h2><p class="muted">The LMS database is temporarily unreachable. Please contact the system administrator.</p></body></html>';
    exit;
}

$continue_video = null;
$enrolled_programs = [];
$free_lectures = [];
$announcements = [];

try {
    // 1. Fetch real active or recently expired enrollments
    $enr_stmt = $pdo->prepare("SELECT e.*, p.title as program_title, p.slug as program_slug, p.description as program_desc,
        (SELECT COUNT(*) FROM videos v WHERE v.program_id = p.id AND v.status = 'approved') as approved_videos_count
        FROM enrollments e
        JOIN programs p ON e.program_id = p.id
        WHERE e.user_id = ? AND e.status = 'active'
        ORDER BY e.created_at DESC");
    $enr_stmt->execute([$student['id']]);
    $enrolled_programs = $enr_stmt->fetchAll();

    // 2. Fetch most recent unfinished video from video_progress
    $prog_stmt = $pdo->prepare("SELECT vp.*, v.title as video_title, v.duration_sec, p.title as program_title
        FROM video_progress vp
        JOIN videos v ON vp.video_id = v.id
        JOIN programs p ON v.program_id = p.id
        WHERE vp.user_id = ? AND vp.completed = 0 AND v.status = 'approved'
        ORDER BY vp.updated_at DESC LIMIT 1");
    $prog_stmt->execute([$student['id']]);
    $continue_video = $prog_stmt->fetch();

    // 3. Approved Free Preview Lectures (AES-128 HLS)
    $fl_stmt = $pdo->query("SELECT v.id, v.title, v.description, v.duration_sec, p.title AS program_title
        FROM videos v
        JOIN programs p ON v.program_id = p.id
        WHERE v.is_trial = 1 AND v.status = 'approved'
        ORDER BY v.sort_order ASC, v.id ASC");
    $free_lectures = $fl_stmt->fetchAll();

    // 4. Batch-scoped Announcements + personal notifications (prepared statement)
    $stu_bid = !empty($student['batch_id']) ? (int)$student['batch_id'] : 0;
    $ann_stmt = $pdo->prepare("SELECT title, content AS body, created_at FROM lms_announcements WHERE batch_id IS NULL OR batch_id = ? ORDER BY id DESC LIMIT 5");
    $ann_stmt->execute([$stu_bid]);
    $announcements = $ann_stmt->fetchAll();
} catch (PDOException $e) {
    error_log("Student dashboard fetch error: " . $e->getMessage());
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="<?= h(csrf_token()) ?>">
<title>Student Learning Portal - VLSI LMS</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap">
<link rel="stylesheet" href="/assets/style.css">
</head>
<body class="role-student">
<div class="shell">
  <?php 
  $active_tab = 'batches';
  include __DIR__ . '/../includes/sidebar_student.php'; 
  ?>

  <div class="main">
    <header class="topbar">
      <button class="icon-btn menu-btn"><svg class="ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="18" x2="21" y2="18"/></svg></button>
      <div style="display: flex; justify-content: space-between; align-items: center; width: 100%;">
        <div>
          <h1 style="margin: 0; font-size: 20px;">Welcome back, <?= h($student['name']) ?></h1>
          <span class="small muted">Student Portal</span>
        </div>
        <div style="display: flex; align-items: center; gap: 12px;">
          <?php include __DIR__ . '/../includes/topbar_student_bell.php'; ?>
          <?php if (!empty($enrolled_programs)): ?>
            <span class="badge badge-green">Enrolled Student</span>
          <?php else: ?>
            <span class="badge badge-grey">Free Preview Access</span>
          <?php endif; ?>
        </div>
      </div>
    </header>

    <main class="content">
      <?php include __DIR__ . '/../includes/fee_banner.php'; ?>

      <!-- RESUME WATCHING HERO -->
      <?php if ($continue_video): ?>
        <?php 
          $dur = (int)$continue_video['duration_sec'];
          $pos = (int)$continue_video['position_sec'];
          $pct = $dur > 0 ? min(100, round(($pos / $dur) * 100)) : 0;
        ?>
        <section class="card resume-hero" style="margin-bottom: 24px; background: linear-gradient(135deg, #0f172a 0%, #1e293b 100%); color: #fff; padding: 24px; border-radius: 12px;">
          <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 16px;">
            <div style="max-width: 600px;">
              <span class="badge" style="background: rgba(255,255,255,0.15); color: #fff; margin-bottom: 8px;">Continue Watching</span>
              <h2 style="color: #fff; margin: 4px 0 8px 0; font-size: 20px;"><?= h($continue_video['video_title']) ?></h2>
              <p style="color: #94a3b8; margin: 0; font-size: 14px;"><?= h($continue_video['program_title']) ?> | Resume at <?= gmdate("i:s", $pos) ?></p>
            </div>
            <div style="min-width: 180px;">
              <span>Watched <?= $pct ?>%</span>
              <div class="progress-bar-wrap" style="margin-top: 8px; height: 8px; background: rgba(255,255,255,0.2); border-radius: 4px; overflow: hidden;">
                <div class="fill" style="width: <?= $pct ?>%; background: #38bdf8; height: 100%;"></div>
              </div>
              <a href="/student/watch.php?id=<?= (int)$continue_video['video_id'] ?>" class="btn btn-primary btn-sm" style="margin-top: 10px; display: inline-block;">Resume Watching</a>
            </div>
          </div>
        </section>
      <?php endif; ?>

      <!-- ENROLLED PROGRAMS -->
      <h2>My Enrolled Programs</h2>
      <?php if (empty($enrolled_programs)): ?>
        <div class="card" style="padding: 24px; margin-bottom: 24px; text-align: center;">
          <p class="muted" style="margin: 0 0 12px 0;">You are not currently enrolled in any paid training programs.</p>
          <a href="/student/programs.php" class="btn btn-primary btn-sm">Explore VLSI Programs</a>
        </div>
      <?php else: ?>
        <div class="grid-2" style="margin-bottom: 24px;">
          <?php foreach ($enrolled_programs as $enr): ?>
            <?php 
              $is_expired = false;
              if (!empty($enr['expires_at']) && strtotime($enr['expires_at']) < time()) {
                  $is_expired = true;
              }
            ?>
            <div class="card class-card">
              <div class="card-head">
                <span class="badge <?= $is_expired ? 'badge-amber' : 'badge-green' ?>">
                  <?= $is_expired ? 'Renewal Due' : 'Active Enrollment' ?>
                </span>
                <span class="badge badge-grey"><?= h($enr['program_slug']) ?></span>
              </div>
              <h3><?= h($enr['program_title']) ?></h3>
              <p class="muted small"><?= h($enr['program_desc'] ?? '') ?></p>
              <div class="mini-stats" style="margin-top: 8px;">
                <span class="mini-stat-item">
                  <svg class="ic" style="width:15px;height:15px;" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><polygon points="5 3 19 12 5 21 5 3"/></svg>
                  <?= (int)$enr['approved_videos_count'] ?> Recorded Lectures
                </span>
                <?php if (!empty($enr['expires_at'])): ?>
                  <span class="mini-stat-item">
                    <svg class="ic" style="width:15px;height:15px;" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                    Valid until <?= h(substr($enr['expires_at'], 0, 10)) ?>
                  </span>
                <?php endif; ?>
              </div>
              <div style="margin-top: 14px;">
                <?php if ($is_expired): ?>
                  <a href="/student/fees.php?expired=1&program=<?= (int)$enr['program_id'] ?>" class="btn btn-outline btn-block" style="border-color: var(--red); color: var(--red);">Renew Subscription to Access</a>
                <?php else: ?>
                  <a href="/student/watch.php?program=<?= (int)$enr['program_id'] ?>" class="btn btn-primary btn-block">Watch Program Lectures</a>
                <?php endif; ?>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>

      <!-- FREE LECTURES (PROTECTED STREAM) -->
      <?php if (!empty($free_lectures)): ?>
        <h2>Free Lectures (Protected Preview)</h2>
        <div class="grid-2" style="margin-bottom: 24px;">
          <?php foreach ($free_lectures as $fl): ?>
            <div class="card class-card">
              <div class="card-head">
                <span class="badge badge-blue">Free Lecture</span>
                <span class="badge badge-grey"><?= round(((int)$fl['duration_sec']) / 60) ?>m</span>
              </div>
              <h3><?= h($fl['title']) ?></h3>
              <p class="muted small"><?= h($fl['program_title']) ?></p>
              <?php if (!empty($fl['description'])): ?>
                <p class="small" style="color: var(--ink-2); margin: 8px 0 12px 0; line-height: 1.5;"><?= h($fl['description']) ?></p>
              <?php endif; ?>
              <div style="margin-top: 10px;">
                <a href="/student/watch.php?id=<?= (int)$fl['id'] ?>" class="btn btn-primary btn-block">Watch Free Lecture</a>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>

      <!-- NOTIFICATIONS -->
      <?php if (!empty($announcements)): ?>
        <h2>Class Updates and Notifications</h2>
        <div style="display: flex; flex-direction: column; gap: 12px;">
          <?php foreach ($announcements as $a): ?>
            <div class="card" style="margin-bottom: 0;">
              <div class="card-head" style="margin-bottom: 6px;">
                <b class="mini-stat-item">
                  <svg class="ic" style="width:15px;height:15px;color:var(--brand);" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/></svg>
                  <?= h($a['title']) ?>
                </b>
                <span class="small muted"><?= h(substr($a['created_at'], 0, 10)) ?></span>
              </div>
              <p class="small" style="color: var(--ink-2); margin: 0; white-space: pre-line;"><?= h($a['body']) ?></p>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </main>
  </div>
</div>
<script src="/assets/app.js"></script>
<script src="/assets/heartbeat.js"></script>
</body>
</html>
