<?php
require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../includes/fee_helper.php';

$student = require_role(['student', 'admin', 'teacher']);
$pdo = get_db();

$classes = [];
if ($pdo) {
    try {
        if ($student['role'] === 'admin' || $student['role'] === 'teacher') {
            // Admins and teachers see all scheduled live classes
            $stmt = $pdo->query("SELECT ls.*, p.title as program_title 
                FROM live_sessions ls 
                LEFT JOIN programs p ON ls.program_id = p.id 
                WHERE ls.type = 'class' 
                ORDER BY ls.starts_at ASC");
            $classes = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } else {
            // Students see classes for programs they are enrolled in, scoped to their batch (or program-wide)
            $grace_days = (int)lms_get_fee_defaults($pdo)['grace_days'];
            $stu_bid = !empty($student['batch_id']) ? (int)$student['batch_id'] : 0;
            $stmt = $pdo->prepare("SELECT ls.*, p.title as program_title,
                (e.expires_at IS NULL OR DATE_ADD(e.expires_at, INTERVAL ? DAY) > NOW()) AS has_valid_sub
                FROM live_sessions ls 
                JOIN programs p ON ls.program_id = p.id 
                JOIN enrollments e ON e.program_id = p.id 
                WHERE ls.type = 'class' 
                  AND e.user_id = ? 
                  AND e.status = 'active'
                  AND (ls.batch_id IS NULL OR ls.batch_id = ? OR ? = 0)
                ORDER BY ls.starts_at ASC");
            $stmt->execute([$grace_days, $student['id'], $stu_bid, $stu_bid]);
            $classes = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
    } catch (PDOException $e) {
        error_log("Live classes fetch error: " . $e->getMessage());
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
<title>Live Classes - VLSI LMS</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap">
<link rel="stylesheet" href="/assets/style.css">
</head>
<body class="role-student">
<div class="shell">
  <?php 
  $active_tab = 'live';
  include __DIR__ . '/../includes/sidebar_student.php'; 
  ?>

  <div class="main">
    <header class="topbar">
      <button class="icon-btn menu-btn"><svg class="ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="18" x2="21" y2="18"/></svg></button>
      <h1>Live Class Sessions</h1>
      <div class="top-user" style="display: flex; align-items: center; gap: 12px;">
        <?php include __DIR__ . '/../includes/topbar_student_bell.php'; ?>
        <a href="/student/index.php" class="btn btn-sm">Return to Classroom</a>
      </div>
    </header>

    <main class="content">
      <?php include __DIR__ . '/../includes/fee_banner.php'; ?>

      <div style="margin-bottom: 24px;">
        <span class="badge badge-blue">Interactive Video Training</span>
        <h2 style="margin: 6px 0 4px 0; font-size: 20px;">Scheduled Live Class Sessions</h2>
        <p class="muted" style="margin: 0;">Connect to live Google Meet sessions and access your Google Classroom resources.</p>
      </div>

      <div id="joinStatusAlert" style="display:none; padding: 12px 14px; border-radius: 8px; font-weight: 500; margin-bottom: 18px;"></div>

      <?php if (empty($classes)): ?>
        <div class="card" style="padding: 32px; text-align: center; border: 1px dashed var(--line);">
          <svg width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="#94a3b8" stroke-width="1.5" style="margin-bottom: 12px;">
            <circle cx="12" cy="12" r="10"/><polygon points="10 8 16 12 10 16 10 8"/>
          </svg>
          <p class="muted" style="margin: 0 0 14px 0; font-size: 15px;">No live classes scheduled for your enrolled programs.</p>
          <a href="/student/programs.php" class="btn btn-primary btn-sm">Explore VLSI Programs</a>
        </div>
      <?php else: ?>
        <div style="display: flex; flex-direction: column; gap: 16px;">
          <?php foreach ($classes as $c): ?>
            <?php
              $start_dt = new DateTime($c['starts_at'], $tz);
              $starts_at_ts = $start_dt->getTimestamp();
              $dur_min = !empty($c['duration_min']) ? (int)$c['duration_min'] : 180;
              $diff = $now_ts - $starts_at_ts;

              $is_live = ($diff >= -600 && $diff <= ($dur_min * 60 + 1800));
              $is_upcoming = ($diff < -600);
              $is_past = ($diff > ($dur_min * 60 + 1800));
            ?>
            <div class="card" style="padding: 20px; display: flex; justify-content: space-between; align-items: center; gap: 16px; flex-wrap: wrap;">
              <div style="max-width: 650px;">
                <div style="display: flex; align-items: center; gap: 8px; margin-bottom: 6px;">
                  <?php if ($is_live): ?>
                    <span class="badge badge-green" style="animation: pulse 1.5s infinite;">LIVE NOW</span>
                  <?php elseif ($is_upcoming): ?>
                    <span class="badge badge-blue">UPCOMING</span>
                  <?php else: ?>
                    <span class="badge badge-grey">CONCLUDED</span>
                  <?php endif; ?>
                  <span class="badge badge-gray"><?= h($c['program_title'] ?? 'Training Program') ?></span>
                </div>
                <h3 style="margin: 0 0 6px 0; font-size: 17px;"><?= h($c['title']) ?></h3>
                <?php if (!empty($c['description'])): ?>
                  <p class="muted" style="margin: 0 0 10px 0; font-size: 13.5px;"><?= h($c['description']) ?></p>
                <?php endif; ?>
                <div style="display: flex; gap: 16px; font-size: 13px; color: var(--muted); flex-wrap: wrap;">
                  <span><strong>Date:</strong> <?= $start_dt->format('D, M j, Y') ?></span>
                  <span><strong>Time:</strong> <?= $start_dt->format('g:i A') ?> IST</span>
                  <span><strong>Duration:</strong> <?= $dur_min ?> mins</span>
                </div>
              </div>

              <div style="display: flex; flex-direction: column; gap: 8px; min-width: 160px; text-align: right;">
                <?php if ($student['role'] === 'student' && empty($c['has_valid_sub'])): ?>
                  <a href="/student/fees.php?expired=1&program=<?= (int)$c['program_id'] ?>" class="btn btn-danger btn-sm">Renew to Join</a>
                <?php else: ?>
                  <button type="button" class="btn btn-primary btn-join-class" data-id="<?= (int)$c['id'] ?>" <?= $is_past ? 'disabled' : '' ?>>
                    <?= $is_live ? 'Join Class Now' : ($is_upcoming ? 'Join Meeting' : 'Concluded') ?>
                  </button>
                <?php endif; ?>
                <?php if (!empty($c['classroom_url']) && filter_var($c['classroom_url'], FILTER_VALIDATE_URL)): ?>
                  <a href="<?= h($c['classroom_url']) ?>" target="_blank" rel="noopener noreferrer" class="btn btn-sm btn-outline" style="text-align: center;">
                    Google Classroom &rarr;
                  </a>
                <?php endif; ?>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </main>
  </div>
</div>

<script src="/assets/app.js"></script>
<script src="/assets/heartbeat.js"></script>
<script>
document.querySelectorAll('.btn-join-class').forEach(btn => {
  btn.addEventListener('click', function() {
    const sessionId = this.dataset.id;
    const alertBox = document.getElementById('joinStatusAlert');
    this.disabled = true;
    this.textContent = 'Connecting...';

    fetch('/api/live_join.php?id=' + encodeURIComponent(sessionId))
      .then(res => res.json().then(data => ({ status: res.status, body: data })))
      .then(({ status, body }) => {
        if (status === 200 && body.success && body.meet_url) {
          alertBox.style.display = 'block';
          alertBox.style.background = '#f0fdf4';
          alertBox.style.color = '#166534';
          alertBox.style.border = '1px solid #bbf7d0';
          alertBox.textContent = 'Launching session: ' + body.title + '...';
          window.open(body.meet_url, '_blank');
        } else {
          alertBox.style.display = 'block';
          alertBox.style.background = '#fef2f2';
          alertBox.style.color = '#991b1b';
          alertBox.style.border = '1px solid #fecaca';
          alertBox.textContent = body.error || 'Unable to join session.';
        }
      })
      .catch(() => {
        alertBox.style.display = 'block';
        alertBox.style.background = '#fef2f2';
        alertBox.style.color = '#991b1b';
        alertBox.style.border = '1px solid #fecaca';
        alertBox.textContent = 'Network error while attempting to connect to live class.';
      })
      .finally(() => {
        this.disabled = false;
        this.textContent = 'Join Meeting';
      });
  });
});
</script>
</body>
</html>
