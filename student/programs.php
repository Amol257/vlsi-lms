<?php
require_once __DIR__ . '/../db.php';
$student = require_role(['student', 'admin', 'teacher']);
$pdo = get_db();

if (!$pdo) {
    http_response_code(500);
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Database Error</title><link rel="stylesheet" href="/assets/style.css"></head><body style="padding:40px;text-align:center;"><h2>Database Connection Unavailable</h2><p class="muted">The LMS database is temporarily unreachable. Please contact the system administrator.</p></body></html>';
    exit;
}

$programs = [];
$my_enrollments = [];
$free_lectures_by_program = [];

try {
    $stmt = $pdo->query("SELECT * FROM programs WHERE is_active = 1 ORDER BY id ASC");
    $programs = $stmt->fetchAll();

    $enr_stmt = $pdo->prepare("SELECT program_id, status, expires_at FROM enrollments WHERE user_id = ? AND status = 'active'");
    $enr_stmt->execute([$student['id']]);
    $rows = $enr_stmt->fetchAll();
    foreach ($rows as $r) {
        $my_enrollments[$r['program_id']] = $r;
    }

    $fl_stmt = $pdo->query("SELECT id, program_id, title FROM videos WHERE is_trial = 1 AND status = 'approved' ORDER BY sort_order ASC, id ASC");
    foreach ($fl_stmt->fetchAll() as $fl) {
        if (!isset($free_lectures_by_program[$fl['program_id']])) {
            $free_lectures_by_program[$fl['program_id']] = $fl;
        }
    }
} catch (PDOException $e) {
    error_log("Programs query error: " . $e->getMessage());
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="<?= h(csrf_token()) ?>">
<title>VLSI Programs Catalog - VLSI LMS</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap">
<link rel="stylesheet" href="/assets/style.css">
</head>
<body class="role-student">
<div class="shell">
  <?php 
  $active_tab = 'programs';
  include __DIR__ . '/../includes/sidebar_student.php'; 
  ?>

  <div class="main">
    <header class="topbar">
      <button class="icon-btn menu-btn"><svg class="ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="18" x2="21" y2="18"/></svg></button>
      <h1>VLSI Insights Training Programs</h1>
      <div class="top-user" style="display: flex; align-items: center; gap: 12px;">
        <?php include __DIR__ . '/../includes/topbar_student_bell.php'; ?>
        <a href="/student/index.php" class="btn btn-sm">Back to Classroom</a>
      </div>
    </header>

    <main class="content">
      <?php include __DIR__ . '/../includes/fee_banner.php'; ?>
      <div class="grid-2">
        <?php foreach ($programs as $p): ?>
          <?php 
            $enr = $my_enrollments[$p['id']] ?? null;
            $is_enrolled = ($enr !== null);
            $is_expired = false;
            if ($is_enrolled && !empty($enr['expires_at']) && strtotime($enr['expires_at']) < time()) {
                $is_expired = true;
            }
          ?>
          <div class="card" style="display: flex; flex-direction: column; justify-content: space-between;">
            <div>
              <div style="display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 8px;">
                <?php if ($is_enrolled && !$is_expired): ?>
                  <span class="badge badge-green">Enrolled &amp; Active</span>
                <?php elseif ($is_enrolled && $is_expired): ?>
                  <span class="badge badge-amber">Access Expired</span>
                <?php else: ?>
                  <span class="badge badge-blue">Available</span>
                <?php endif; ?>
                <span style="font-size: 18px; font-weight: 700; color: var(--ink);">INR <?= number_format($p['price_inr']) ?></span>
              </div>
              <h2 style="font-size: 18px; margin: 4px 0 8px 0;"><?= h($p['title']) ?></h2>
              <p class="small muted" style="margin-bottom: 12px; line-height: 1.5;"><?= h($p['description']) ?></p>
              <?php if ($is_enrolled && !empty($enr['expires_at'])): ?>
                <p class="small mini-stat-item" style="color: var(--ink-2); margin-bottom: 12px;">
                  <svg class="ic" style="width:15px;height:15px;" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                  Access valid through <b><?= h(substr($enr['expires_at'], 0, 10)) ?></b>
                </p>
              <?php endif; ?>
            </div>

            <div style="border-top: 1px solid var(--line); padding-top: 14px; margin-top: 14px; display: flex; flex-direction: column; gap: 8px;">
              <?php if ($is_enrolled && !$is_expired): ?>
                <a href="/student/watch.php?program=<?= (int)$p['id'] ?>" class="btn btn-primary btn-block">Watch Program Lectures</a>
              <?php elseif ($is_enrolled && $is_expired): ?>
                <a href="/student/fees.php?program=<?= (int)$p['id'] ?>" class="btn btn-primary btn-block" style="background: #d97706; border-color: #d97706;">Renew Program Access</a>
              <?php else: ?>
                <a href="/student/fees.php?program=<?= (int)$p['id'] ?>" class="btn btn-primary btn-block">Enroll in Program</a>
              <?php endif; ?>

              <?php if (!empty($free_lectures_by_program[$p['id']])): ?>
                <a href="/student/watch.php?id=<?= (int)$free_lectures_by_program[$p['id']]['id'] ?>" class="btn btn-outline btn-block">Watch Free Lecture</a>
              <?php endif; ?>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    </main>
  </div>
</div>

<script src="/assets/app.js"></script>
<script src="/assets/heartbeat.js"></script>
</body>
</html>
