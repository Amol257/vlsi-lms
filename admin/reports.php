<?php
require_once __DIR__ . '/../db.php';
$admin = require_role(['admin']);
$pdo = get_db();

if (!$pdo) {
    http_response_code(500);
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Database Error</title><link rel="stylesheet" href="/assets/style.css"></head><body style="padding:40px;text-align:center;"><h2>Database Connection Unavailable</h2><p class="muted">The LMS database is temporarily unreachable. Please contact the system administrator.</p></body></html>';
    exit;
}

$reports = [];
$security_violations = [];

try {
    $stmt = $pdo->query("SELECT vp.*, u.name as student_name, u.email as student_email, v.title as video_title, v.duration_sec 
        FROM video_progress vp 
        JOIN lms_users u ON vp.user_id = u.id 
        JOIN videos v ON vp.video_id = v.id 
        ORDER BY vp.updated_at DESC");
    $reports = $stmt->fetchAll();

    $sec_stmt = $pdo->query("SELECT sv.*, u.name as student_name, u.email as student_email, u.status as user_status, v.title as video_title 
        FROM security_violations sv 
        JOIN lms_users u ON sv.user_id = u.id 
        LEFT JOIN videos v ON sv.video_id = v.id 
        ORDER BY sv.created_at DESC LIMIT 50");
    $security_violations = $sec_stmt->fetchAll();
} catch (PDOException $e) {
    error_log("Reports query error: " . $e->getMessage());
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Reports - VLSI LMS</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap">
<link rel="stylesheet" href="/assets/style.css">
</head>
<body class="role-admin">
<div class="shell">
  <?php 
  $active_tab = 'reports';
  include __DIR__ . '/../includes/sidebar_admin.php'; 
  ?>

  <div class="main">
    <header class="topbar">
      <button class="icon-btn menu-btn"><svg class="ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="18" x2="21" y2="18"/></svg></button>
      <h1>Student Viewing Analytics</h1>
    </header>

    <main class="content">
      <section class="card flush">
        <div class="table-wrap">
          <table>
            <thead>
              <tr>
                <th>Student</th>
                <th>Video Title</th>
                <th>Completion (%)</th>
                <th>Streamed Time</th>
                <th>Status</th>
                <th class="right">Last Active</th>
              </tr>
            </thead>
            <tbody>
              <?php if (empty($reports)): ?>
                <tr>
                  <td colspan="6" style="text-align: center; padding: 24px;" class="muted">No student viewing logs recorded yet.</td>
                </tr>
              <?php else: ?>
                <?php foreach ($reports as $r): ?>
                  <?php 
                  $dur = (int)$r['duration_sec'];
                  $pos = (int)$r['position_sec'];
                  $pct = $dur > 0 ? min(100, round(($pos / $dur) * 100)) : ($r['completed'] ? 100 : 0);
                  ?>
                  <tr>
                    <td><b><?= h($r['student_name']) ?></b><div class="small muted"><?= h($r['student_email']) ?></div></td>
                    <td><?= h($r['video_title']) ?></td>
                    <td>
                      <div style="display:flex; align-items:center; gap:8px;">
                        <span><b><?= $pct ?>%</b></span>
                        <div class="progress-bar-wrap" style="width: 100px; margin: 0; height: 6px; background: #e2e8f0; border-radius: 3px; overflow: hidden;">
                          <div class="fill" style="width: <?= $pct ?>%; background: #0284c7; height: 100%;"></div>
                        </div>
                      </div>
                    </td>
                    <td class="font-mono small"><?= round($pos / 60) ?>m / <?= round($dur / 60) ?>m</td>
                    <td>
                      <?= !empty($r['completed']) ? '<span class="badge badge-green">Completed</span>' : '<span class="badge badge-blue">In Progress</span>' ?>
                    </td>
                    <td class="right small muted"><?= h(substr($r['updated_at'], 0, 16)) ?></td>
                  </tr>
                <?php endforeach; ?>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </section>

      <div style="margin-top: 32px; margin-bottom: 16px; display: flex; justify-content: space-between; align-items: center;">
        <div>
          <h2 style="margin: 0 0 4px 0; font-size: 18px; color: #f87171; display: flex; align-items: center; gap: 8px;">
            <svg class="ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" style="color: #ef4444;"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
            Anti-Piracy &amp; Screen Capture Alerts
          </h2>
          <span class="small muted">Real-time incident log: window blur, screenshot keys, DevTools, and capture attempts</span>
        </div>
        <span class="badge badge-red font-mono"><?= count($security_violations) ?> Incidents Logged</span>
      </div>

      <section class="card flush">
        <div class="table-wrap">
          <table>
            <thead>
              <tr>
                <th>Student</th>
                <th>Lecture / Video</th>
                <th>Violation Type</th>
                <th>Details</th>
                <th>IP Address</th>
                <th>Account Status</th>
                <th class="right">Detected At</th>
              </tr>
            </thead>
            <tbody>
              <?php if (empty($security_violations)): ?>
                <tr>
                  <td colspan="7" style="text-align: center; padding: 24px;" class="muted">No anti-piracy violations detected. All sessions are compliant.</td>
                </tr>
              <?php else: ?>
                <?php foreach ($security_violations as $sv): ?>
                  <tr>
                    <td>
                      <b><?= h($sv['student_name']) ?></b>
                      <div class="small muted"><?= h($sv['student_email']) ?></div>
                    </td>
                    <td><?= h($sv['video_title'] ?? ('Video #' . $sv['video_id'])) ?></td>
                    <td>
                      <?php
                        $badge_class = 'badge-blue';
                        if (str_contains($sv['violation_type'], 'devtools') || str_contains($sv['violation_type'], 'share') || str_contains($sv['violation_type'], 'print')) {
                          $badge_class = 'badge-red';
                        } elseif (str_contains($sv['violation_type'], 'blur')) {
                          $badge_class = 'badge-amber';
                        }
                      ?>
                      <span class="badge <?= $badge_class ?> font-mono" style="font-size: 11px;">
                        <?= h($sv['violation_type']) ?>
                      </span>
                    </td>
                    <td class="small" style="max-width: 260px; color: var(--ink-2);"><?= h($sv['details'] ?? '') ?></td>
                    <td class="font-mono small"><?= h($sv['ip']) ?></td>
                    <td>
                      <?php if ($sv['user_status'] === 'blocked'): ?>
                        <span class="badge badge-red">BLOCKED</span>
                      <?php else: ?>
                        <span class="badge badge-green">Active</span>
                      <?php endif; ?>
                    </td>
                    <td class="right small muted font-mono"><?= h(substr($sv['created_at'], 0, 16)) ?></td>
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
