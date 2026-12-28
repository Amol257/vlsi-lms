<?php
require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../includes/video_helper.php';

$student = require_role(['student', 'admin', 'teacher']);
$pdo = get_db();

$video_id = !empty($_GET['id']) ? (int)$_GET['id'] : 0;
$requested_program = !empty($_GET['program']) ? (int)$_GET['program'] : 0;
$is_embed = !empty($_GET['embed']);
$video = null;
$progress = null;
$program = null;
$playlist_url = '';
$all_videos = [];

if ($pdo && $video_id <= 0) {
    $stu_batch = !empty($student['batch_id']) ? (int)$student['batch_id'] : 0;

    if ($requested_program > 0) {
        $prog_cands = [];
        try {
            $p_stmt = $pdo->prepare("SELECT id FROM videos WHERE program_id = ? AND status = 'approved' AND (batch_id IS NULL OR batch_id = ? OR ? = 0) ORDER BY sort_order ASC, id ASC");
            $p_stmt->execute([$requested_program, $stu_batch, $stu_batch]);
            $prog_cands = $p_stmt->fetchAll(PDO::FETCH_COLUMN);
        } catch (PDOException $e) {
            try {
                $p_stmt = $pdo->prepare("SELECT id FROM videos WHERE program_id = ? AND status = 'approved' ORDER BY id ASC");
                $p_stmt->execute([$requested_program]);
                $prog_cands = $p_stmt->fetchAll(PDO::FETCH_COLUMN);
            } catch (PDOException $e2) {}
        }
        foreach ($prog_cands as $cand_id) {
            $cand_acc = lms_check_video_access($student, (int)$cand_id, $pdo);
            if ($cand_acc['allowed']) {
                $video_id = (int)$cand_id;
                break;
            }
        }
    }

    if ($video_id <= 0) {
        try {
            $recent_stmt = $pdo->prepare("SELECT vp.video_id 
                FROM video_progress vp
                JOIN videos v ON vp.video_id = v.id
                WHERE vp.user_id = ? AND v.status = 'approved'
                ORDER BY vp.updated_at DESC");
            $recent_stmt->execute([$student['id']]);
            foreach ($recent_stmt->fetchAll(PDO::FETCH_COLUMN) as $cand_id) {
                $cand_acc = lms_check_video_access($student, (int)$cand_id, $pdo);
                if ($cand_acc['allowed']) {
                    $video_id = (int)$cand_id;
                    break;
                }
            }
        } catch (PDOException $e) {}
    }

    if ($video_id <= 0 && $student['role'] === 'student') {
        $enr_cands = [];
        try {
            $e_stmt = $pdo->prepare("SELECT v.id
                FROM videos v
                JOIN enrollments e ON e.program_id = v.program_id
                WHERE e.user_id = ? AND e.status = 'active' AND v.status = 'approved'
                ORDER BY v.sort_order ASC, v.id ASC");
            $e_stmt->execute([$student['id']]);
            $enr_cands = $e_stmt->fetchAll(PDO::FETCH_COLUMN);
        } catch (PDOException $e) {
            try {
                $e_stmt = $pdo->prepare("SELECT v.id
                    FROM videos v
                    JOIN enrollments e ON e.program_id = v.program_id
                    WHERE e.user_id = ? AND e.status = 'active' AND v.status = 'approved'
                    ORDER BY v.id ASC");
                $e_stmt->execute([$student['id']]);
                $enr_cands = $e_stmt->fetchAll(PDO::FETCH_COLUMN);
            } catch (PDOException $e2) {}
        }
        foreach ($enr_cands as $cand_id) {
            $cand_acc = lms_check_video_access($student, (int)$cand_id, $pdo);
            if ($cand_acc['allowed']) {
                $video_id = (int)$cand_id;
                break;
            }
        }
    }

    if ($video_id <= 0) {
        try {
            $trial_stmt = $pdo->query("SELECT id FROM videos WHERE status = 'approved' AND is_trial = 1 ORDER BY sort_order ASC, id ASC LIMIT 1");
            $video_id = (int)$trial_stmt->fetchColumn();
        } catch (PDOException $e) {
            try {
                $trial_stmt = $pdo->query("SELECT id FROM videos WHERE status = 'approved' AND is_trial = 1 ORDER BY id ASC LIMIT 1");
                $video_id = (int)$trial_stmt->fetchColumn();
            } catch (PDOException $e2) {}
        }
    }

    if ($video_id <= 0 && ($student['role'] === 'admin' || $student['role'] === 'teacher')) {
        try {
            $any_stmt = $pdo->query("SELECT id FROM videos WHERE status = 'approved' ORDER BY sort_order ASC, id ASC LIMIT 1");
            $video_id = (int)$any_stmt->fetchColumn();
        } catch (PDOException $e) {
            try {
                $any_stmt = $pdo->query("SELECT id FROM videos WHERE status = 'approved' ORDER BY id ASC LIMIT 1");
                $video_id = (int)$any_stmt->fetchColumn();
            } catch (PDOException $e2) {}
        }
    }
}

$access_denied_reason = '';
if ($pdo && $video_id > 0) {
    // 1. Shared access check: Enforces admin/teacher allowance, video approved status, trial or active enrollment
    $access = lms_check_video_access($student, $video_id, $pdo);
    if ($access['allowed'] && !empty($access['video'])) {
        $video = $access['video'];
        $program = [
            'title' => $video['program_title'],
            'slug' => $video['program_slug']
        ];

        // Check previous playback position
        try {
            $prog_stmt = $pdo->prepare("SELECT position_sec, completed FROM video_progress WHERE user_id = ? AND video_id = ? LIMIT 1");
            $prog_stmt->execute([$student['id'], $video_id]);
            $progress = $prog_stmt->fetch();

            // Determine if student has full program enrollment to filter curriculum sidebar
            $is_enrolled = false;
            if ($student['role'] === 'admin' || $student['role'] === 'teacher') {
                $is_enrolled = true;
            } else {
                require_once __DIR__ . '/../includes/fee_helper.php';
                $is_enrolled = lms_user_has_valid_enrollment((int)$student['id'], (int)$video['program_id'], $pdo);
            }

            // Curriculum sidebar: Enrolled users see all approved videos for their batch/program; non-enrolled see only free lectures
            if ($is_enrolled) {
                $stu_batch = !empty($student['batch_id']) ? (int)$student['batch_id'] : 0;
                try {
                    $list_stmt = $pdo->prepare("SELECT id, title, duration_sec, is_trial FROM videos WHERE program_id = ? AND status = 'approved' AND (batch_id IS NULL OR batch_id = ? OR ? = 0) ORDER BY sort_order ASC, id ASC");
                    $list_stmt->execute([$video['program_id'], $stu_batch, $stu_batch]);
                    $all_videos = $list_stmt->fetchAll();
                } catch (PDOException $e) {
                    $list_stmt = $pdo->prepare("SELECT id, title, duration_sec, is_trial FROM videos WHERE program_id = ? AND status = 'approved' ORDER BY id ASC");
                    $list_stmt->execute([$video['program_id']]);
                    $all_videos = $list_stmt->fetchAll();
                }
            } else {
                try {
                    $list_stmt = $pdo->prepare("SELECT id, title, duration_sec, is_trial FROM videos WHERE program_id = ? AND status = 'approved' AND is_trial = 1 ORDER BY sort_order ASC, id ASC");
                    $list_stmt->execute([$video['program_id']]);
                    $all_videos = $list_stmt->fetchAll();
                } catch (PDOException $e) {
                    $list_stmt = $pdo->prepare("SELECT id, title, duration_sec, is_trial FROM videos WHERE program_id = ? AND status = 'approved' AND is_trial = 1 ORDER BY id ASC");
                    $list_stmt->execute([$video['program_id']]);
                    $all_videos = $list_stmt->fetchAll();
                }
            }

            $video_format = $video['video_format'] ?? 'hls';
            $playlist_url = ($video_format === 'mp4')
                ? "/api/video_stream.php?id=" . $video_id
                : "/api/video_playlist.php?id=" . $video_id;
        } catch (PDOException $e) {
            error_log("Watch page fetch error: " . $e->getMessage());
        }
    } else {
        $access_denied_reason = $access['reason'] ?? '';
    }
}

// Show renewal gate if denied access due to missing/expired subscription
if ($access_denied_reason === 'not_enrolled') {
    http_response_code(403);
    ?>
    <!doctype html>
    <html lang="en">
    <head>
      <meta charset="utf-8">
      <meta name="viewport" content="width=device-width, initial-scale=1">
      <title>Subscription Renewal Required - VLSI LMS</title>
      <link rel="stylesheet" href="<?= h(lms_asset('/assets/style.css')) ?>">
    </head>
    <body class="role-student">
      <div style="min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 20px;">
        <div class="card" style="max-width: 520px; text-align: center; padding: 36px;">
          <div style="width: 52px; height: 52px; border-radius: 14px; background: var(--red-soft); color: var(--red); display: inline-grid; place-items: center; margin-bottom: 14px;">
            <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
          </div>
          <h2 style="margin-bottom: 10px;">Subscription Renewal Required</h2>
          <p style="color: var(--muted); margin-bottom: 24px; line-height: 1.6;">
            Your subscription for this program has expired or is inactive. Please renew your subscription to access paid lecture recordings and materials. Free lectures remain open on your dashboard.
          </p>
          <div style="display: flex; gap: 12px; justify-content: center; flex-wrap: wrap;">
            <a href="/student/fees.php?expired=1" class="btn btn-primary">Renew Subscription</a>
            <a href="/student/index.php" class="btn btn-outline">Watch Free Lectures</a>
          </div>
        </div>
      </div>
    </body>
    </html>
    <?php
    exit;
}

// Clean 404 response if video does not exist or access is denied: no demo or fallback data in production paths
if (!$video) {
    http_response_code(404);
    ?>
    <!doctype html>
    <html lang="en">
    <head>
      <meta charset="utf-8">
      <meta name="viewport" content="width=device-width, initial-scale=1">
      <title>Video Not Found - VLSI LMS</title>
      <link rel="stylesheet" href="<?= h(lms_asset('/assets/style.css')) ?>">
    </head>
    <body class="role-student">
      <div style="min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 20px;">
        <div class="card" style="max-width: 480px; text-align: center; padding: 32px;">
          <h2 style="margin-bottom: 12px;">404: Video Not Found</h2>
          <p style="color: var(--muted); margin-bottom: 24px;">The requested video lecture does not exist, has been unpublished, or is unavailable.</p>
          <a href="/student/index.php" class="btn btn-primary">Return to Dashboard</a>
        </div>
      </div>
    </body>
    </html>
    <?php
    exit;
}

$client_ip = get_client_ip();
$resume_pos = !empty($progress['position_sec']) ? (int)$progress['position_sec'] : 0;
$hidden_pause_sec = (int)lms_config('player.hidden_pause_seconds', 60);
$is_student = ($student['role'] === 'student');
$watch_back_url = $student['role'] === 'admin' ? '/admin/videos.php' : ($student['role'] === 'teacher' ? '/teacher/index.php' : '/student/index.php');
$watch_back_label = $student['role'] === 'admin' ? 'Back to Video Library' : ($student['role'] === 'teacher' ? 'Back to Dashboard' : 'Back to Dashboard');
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="<?= h(csrf_token()) ?>">
<title><?= h($video['title']) ?> - VLSI LMS</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap">
<link rel="stylesheet" href="<?= h(lms_asset('/assets/style.css')) ?>">
<script src="/assets/vendor/hls.min.js" integrity="sha384-9v3HcdYrO3D+OPDTjZ40RXocgE4GtXVCd3/mCS62JsM93JXgI1afJVuwjFvsu6ni" crossorigin="anonymous"></script>
<style>
.video-stage-wrap {
  position: relative;
  width: 100%;
  background: #000000;
  border-radius: 10px;
  overflow: hidden;
  box-shadow: 0 8px 24px rgba(0,0,0,0.3);
}
.video-stage-wrap:fullscreen {
  width: 100vw !important;
  height: 100vh !important;
  max-height: 100vh !important;
  border-radius: 0 !important;
  display: flex;
  align-items: center;
  justify-content: center;
  background: #000;
}
.video-stage-wrap:fullscreen .video-player {
  max-height: 100vh !important;
  height: 100% !important;
}
.video-player {
  width: 100%;
  max-height: 580px;
  display: block;
  background: #000;
}
/* Subtle, Non-Distracting Security Watermark */
.security-watermark {
  position: absolute;
  pointer-events: none;
  color: rgba(255, 255, 255, 0.22);
  font-family: monospace;
  font-size: 11px;
  font-weight: 500;
  text-shadow: 0 1px 2px rgba(0,0,0,0.6);
  padding: 4px 8px;
  user-select: none;
  z-index: 10;
  transition: all 1.2s ease-in-out;
}
.player-error-overlay {
  display: none;
  position: absolute;
  inset: 0;
  background: rgba(15, 23, 42, 0.92);
  z-index: 20;
  color: #fff;
  align-items: center;
  justify-content: center;
  flex-direction: column;
  padding: 24px;
  text-align: center;
}
.security-blackout-overlay {
  display: none;
  position: absolute;
  inset: 0;
  background: #000000;
  z-index: 50;
  color: #ffffff;
  align-items: center;
  justify-content: center;
  flex-direction: column;
  padding: 32px;
  text-align: center;
}
.security-blackout-overlay .sec-badge {
  background: rgba(239, 68, 68, 0.2);
  color: #f87171;
  border: 1px solid rgba(239, 68, 68, 0.4);
  padding: 4px 12px;
  border-radius: 999px;
  font-size: 12px;
  font-weight: 600;
  text-transform: uppercase;
  letter-spacing: 0.05em;
  margin-bottom: 16px;
}
.security-blackout-overlay .sec-title {
  font-size: 20px;
  font-weight: 700;
  margin-bottom: 8px;
  color: #ffffff;
}
.security-blackout-overlay .sec-reason-text {
  font-size: 14px;
  color: #94a3b8;
  max-width: 480px;
  line-height: 1.6;
  margin-bottom: 20px;
}
.security-blackout-overlay .sec-watermark-notice {
  font-family: monospace;
  font-size: 11px;
  color: #64748b;
  border-top: 1px solid #1e293b;
  padding-top: 12px;
  max-width: 420px;
}
@media (max-width: 640px) {
  .video-player { max-height: 52vh; }
  .security-watermark { font-size: 9px; padding: 2px 6px; }
  .security-blackout-overlay { padding: 18px; }
  .security-blackout-overlay .sec-title { font-size: 17px; }
}
<?php if ($is_embed): ?>
html, body {
  margin: 0 !important;
  padding: 0 !important;
  width: 100% !important;
  height: 100% !important;
  overflow: hidden !important;
  background: #000 !important;
}
.video-stage-wrap {
  width: 100% !important;
  height: 100% !important;
  max-width: 100% !important;
  border-radius: 0 !important;
  box-shadow: none !important;
  position: relative !important;
  display: flex !important;
  align-items: center;
  justify-content: center;
}
.video-player {
  width: 100% !important;
  height: 100% !important;
  max-height: 100% !important;
  object-fit: contain;
}
<?php endif; ?>
</style>
</head>
<body class="role-<?= h($student['role']) ?> <?= $is_embed ? 'embed-mode' : '' ?>">
<?php if ($is_embed): ?>
  <div class="video-stage-wrap" id="playerContainer">
    <video id="lmsVideo" class="video-player" controls controlsList="nodownload noplaybackrate" disablePictureInPicture oncontextmenu="return false;" playsinline></video>
    <!-- Watermark Overlay -->
    <div id="watermark" class="security-watermark">
      <?= h($student['email']) ?> | <?= h($client_ip) ?> | <span id="watermarkClock"></span>
    </div>
    <!-- Friendly Player Error Overlay -->
    <div id="playerErrorOverlay" class="player-error-overlay">
      <p id="playerErrorText" style="font-size: 15px; margin-bottom: 16px; color: #fca5a5; max-width: 460px; line-height: 1.5;"></p>
      <button type="button" class="btn btn-sm btn-primary" id="btnReloadPlayer">Reload Player</button>
    </div>
    <!-- Pitch-Black Anti-Piracy and Screen Capture Blackout Overlay -->
    <div id="securityBlackoutOverlay" class="security-blackout-overlay">
      <span class="sec-badge">Security Guard Active</span>
      <div class="sec-title">Playback Paused</div>
      <div class="sec-reason-text">Screen recording, window blur, or capture utility detected. Return focus to this window to resume playback.</div>
      <div class="sec-watermark-notice">
        Session Monitored: <?= h($student['email']) ?> | <?= h($client_ip) ?>
      </div>
    </div>
  </div>
<?php else: ?>
<div class="shell">
  <?php 
  if ($student['role'] === 'admin') {
      $active_tab = 'videos';
      include __DIR__ . '/../includes/sidebar_admin.php';
  } elseif ($student['role'] === 'teacher') {
      $active_tab = 'lectures';
      include __DIR__ . '/../includes/sidebar_teacher.php';
  } else {
      $active_tab = 'player';
      include __DIR__ . '/../includes/sidebar_student.php';
  }
  ?>

  <div class="main">
    <header class="topbar">
      <button class="icon-btn menu-btn"><svg class="ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="18" x2="21" y2="18"/></svg></button>
      <h1><?= h($video['title']) ?></h1>
      <div class="top-user">
        <?php if ($is_student): ?>
          <?php include __DIR__ . '/../includes/topbar_student_bell.php'; ?>
        <?php endif; ?>
        <a href="<?= h($watch_back_url) ?>" class="btn btn-sm"><?= h($watch_back_label) ?></a>
      </div>
    </header>

    <main class="content">
      <?php if ($is_student): ?>
        <?php include __DIR__ . '/../includes/fee_banner.php'; ?>
      <?php endif; ?>
      <div class="grid-side align-start">
        <!-- VIDEO PLAYER MAIN CONTAINER -->
        <div>
          <div class="video-stage-wrap" id="playerContainer">
            <video id="lmsVideo" class="video-player" controls controlsList="nodownload noplaybackrate" disablePictureInPicture oncontextmenu="return false;" playsinline></video>
            <!-- Watermark Overlay -->
            <div id="watermark" class="security-watermark">
              <?= h($student['email']) ?> | <?= h($client_ip) ?> | <span id="watermarkClock"></span>
            </div>
            <!-- Friendly Player Error Overlay -->
            <div id="playerErrorOverlay" class="player-error-overlay">
              <p id="playerErrorText" style="font-size: 15px; margin-bottom: 16px; color: #fca5a5; max-width: 460px; line-height: 1.5;"></p>
              <button type="button" class="btn btn-sm btn-primary" id="btnReloadPlayer">Reload Player</button>
            </div>
            <!-- Pitch-Black Anti-Piracy and Screen Capture Blackout Overlay -->
            <div id="securityBlackoutOverlay" class="security-blackout-overlay">
              <span class="sec-badge">Security Guard Active</span>
              <div class="sec-title">Playback Paused</div>
              <div class="sec-reason-text">Screen recording, window blur, or capture utility detected. Return focus to this window to resume playback.</div>
              <div class="sec-watermark-notice">
                Session Monitored: <?= h($student['email']) ?> | <?= h($client_ip) ?>
              </div>
            </div>
          </div>

          <div class="card" style="margin-top: 20px;">
            <div class="card-head">
              <div>
                <h2 style="margin: 0 0 4px 0; font-size: 20px;"><?= h($video['title']) ?></h2>
                <span class="small muted"><?= h($video['program_title'] ?? 'VLSI Masterclass') ?></span>
              </div>
              <div id="statusIndicator">
                <?php if (!empty($progress['completed'])): ?>
                  <span class="badge badge-green">Watched</span>
                <?php else: ?>
                  <span class="badge badge-blue">In Progress</span>
                <?php endif; ?>
              </div>
            </div>

            <div class="prose" style="margin-top: 14px; color: var(--ink-2); line-height: 1.6;">
              <?= nl2br(h($video['description'] ?? '')) ?>
            </div>
          </div>
        </div>

        <!-- PROGRAM PLAYLIST SIDEBAR -->
        <div>
          <div class="card flush">
            <div class="card-head pad">
              <h3 style="margin: 0; font-size: 16px;">Program Curriculum</h3>
            </div>
            <ul class="lecture-list compact">
              <?php $i = 1; foreach ($all_videos as $item): ?>
                <?php $is_active = ((int)$item['id'] === (int)$video['id']); ?>
                <li class="<?= $is_active ? 'current' : '' ?>">
                  <a href="/student/watch.php?id=<?= (int)$item['id'] ?>">
                    <span class="ln"><?= $i++ ?></span>
                    <span class="lt">
                      <b><?= h($item['title']) ?></b>
                      <?php if (!empty($item['is_trial'])): ?>
                        <span class="badge badge-blue" style="font-size: 11px; padding: 3px 8px; align-self: flex-start; line-height: 1.2;">Free Preview</span>
                      <?php endif; ?>
                    </span>
                    <span class="lm"><?= round(((int)$item['duration_sec']) / 60) ?>m</span>
                  </a>
                </li>
              <?php endforeach; ?>
            </ul>
          </div>
        </div>
      </div>
    </main>
  </div>
</div>
<?php endif; ?>

<script src="<?= h(lms_asset('/assets/app.js')) ?>"></script>
<?php if ($is_student): ?>
<script src="/assets/heartbeat.js"></script>
<?php endif; ?>
<script src="/assets/js/anti_piracy.js"></script>

<script>
// Pluggable VideoProvider Interface (Allows Drop-in Hardware DRM later)
const VideoProvider = {
  type: 'hls_aes128',
  hlsInstance: null,
  networkRetryCount: 0,
  maxNetworkRetries: 3,
  retryDelayMs: 1500,
  hasRecovered403: false,
  isReloading403: false,

  showPlayerError(message) {
    const errorOverlay = document.getElementById('playerErrorOverlay');
    const errorText = document.getElementById('playerErrorText');
    if (errorOverlay && errorText) {
      errorText.textContent = message;
      errorOverlay.style.display = 'flex';
    } else {
      alert(message);
    }
  },

  hidePlayerError() {
    const errorOverlay = document.getElementById('playerErrorOverlay');
    if (errorOverlay) {
      errorOverlay.style.display = 'none';
    }
  },

  async handle403Recovery(videoEl, sourceUrl) {
    if (this.hasRecovered403 || this.isReloading403) {
      this.showPlayerError('Playback authorization expired or access was revoked. Please refresh the page or check your program enrollment.');
      if (this.hlsInstance) {
        this.hlsInstance.destroy();
      }
      return;
    }

    this.isReloading403 = true;
    this.hasRecovered403 = true;
    const resumeTime = Math.max(0, videoEl.currentTime || 0);

    try {
      const sep = sourceUrl.includes('?') ? '&' : '?';
      const refreshUrl = sourceUrl + sep + '_r=' + Date.now();
      const res = await fetch(refreshUrl, { credentials: 'same-origin' });
      if (!res.ok) {
        throw new Error('Failed to refresh playlist: HTTP ' + res.status);
      }

      if (this.hlsInstance) {
        this.hlsInstance.destroy();
      }

      this.init(videoEl, refreshUrl, resumeTime, this.type);
      this.isReloading403 = false;
    } catch (e) {
      this.isReloading403 = false;
      this.showPlayerError('Unable to renew playback session. Please sign in again or reload the page.');
    }
  },

  init(videoEl, sourceUrl, startSeconds, format) {
    this.hidePlayerError();
    if (format === 'mp4') {
      this.type = 'mp4';
      videoEl.src = sourceUrl;
      videoEl.addEventListener('loadedmetadata', () => {
        if (startSeconds > 5) {
          videoEl.currentTime = startSeconds;
        }
      });
      videoEl.addEventListener('error', () => {
        this.showPlayerError('Unable to load video file. Please refresh or check your subscription status.');
      });
      return;
    }
    if (Hls.isSupported()) {
      this.hlsInstance = new Hls({
        debug: false,
        xhrSetup: function(xhr) {
          xhr.withCredentials = true;
        }
      });

      this.hlsInstance.loadSource(sourceUrl);
      this.hlsInstance.attachMedia(videoEl);

      this.hlsInstance.on(Hls.Events.MANIFEST_PARSED, () => {
        this.networkRetryCount = 0;
        if (startSeconds > 5) {
          videoEl.currentTime = startSeconds;
        }
      });

      this.hlsInstance.on(Hls.Events.ERROR, (event, data) => {
        const httpStatus = data.response?.code || data.response?.status;

        // Displaced session (HTTP 401) immediately halts playback and redirects
        if (httpStatus === 401) {
          if (this.hlsInstance) {
            this.hlsInstance.destroy();
          }
          window.location.href = '/login.php?reason=other-device';
          return;
        }

        // Detect HTTP 403 on key or segment request
        const is403 = (httpStatus === 403) || 
                      (data.details === Hls.ErrorDetails.KEY_LOAD_ERROR && httpStatus === 403) ||
                      (data.details === Hls.ErrorDetails.FRAG_LOAD_ERROR && httpStatus === 403);

        if (is403) {
          this.handle403Recovery(videoEl, sourceUrl);
          return;
        }

        if (data.fatal) {
          if (data.type === Hls.ErrorTypes.NETWORK_ERROR) {
            if (this.networkRetryCount < this.maxNetworkRetries) {
              this.networkRetryCount++;
              setTimeout(() => {
                if (this.hlsInstance) {
                  this.hlsInstance.startLoad();
                }
              }, this.retryDelayMs);
            } else {
              this.showPlayerError('A network error occurred while streaming video segments. Please check your internet connection.');
              if (this.hlsInstance) {
                this.hlsInstance.destroy();
              }
            }
          } else {
            this.showPlayerError('A playback error occurred. Please try reloading the player.');
            if (this.hlsInstance) {
              this.hlsInstance.destroy();
            }
          }
        }
      });
    } else if (videoEl.canPlayType('application/vnd.apple.mpegurl')) {
      videoEl.src = sourceUrl;
      videoEl.addEventListener('loadedmetadata', () => {
        if (startSeconds > 5) {
          videoEl.currentTime = startSeconds;
        }
      });
      videoEl.addEventListener('error', () => {
        this.showPlayerError('Error loading video stream on your browser.');
      });
    }
  },

  destroy() {
    if (this.hlsInstance) {
      this.hlsInstance.destroy();
    }
  }
};

const videoEl = document.getElementById('lmsVideo');
const playlistUrl = <?= json_encode($playlist_url) ?>;
const videoFormat = <?= json_encode($video['video_format'] ?? 'hls') ?>;
const resumeSeconds = <?= (int)$resume_pos ?>;
const videoId = <?= (int)$video['id'] ?>;
const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

// Attach reload listener for error overlay without inline onclick
document.getElementById('btnReloadPlayer')?.addEventListener('click', () => {
  location.reload();
});

// Initialize Player via Provider Interface
VideoProvider.init(videoEl, playlistUrl, resumeSeconds, videoFormat);

const hiddenPauseSeconds = <?= (int)$hidden_pause_sec ?>;
const useAntiPiracy = Boolean(window.VLSI_AntiPiracy && !<?= $is_embed ? 'true' : 'false' ?>);

// Initialize Hardened Anti-Piracy and Screen-Capture Defense Engine (bypass window blur pause in embed mode)
if (useAntiPiracy) {
  VLSI_AntiPiracy.init({
    videoId: videoId,
    studentEmail: <?= json_encode($student['email']) ?>,
    clientIp: <?= json_encode($client_ip) ?>,
    csrfToken: csrfToken,
    hiddenPauseSeconds: hiddenPauseSeconds,
    videoElementId: 'lmsVideo',
    containerElementId: 'playerContainer',
    overlayElementId: 'securityBlackoutOverlay',
    watermarkElementId: 'watermark'
  });
}

// Discreet Watermark Corner Positioning (Never blocks slides or notes)
const watermarkCorners = [
  { top: '12px', right: '16px', bottom: 'auto', left: 'auto' },
  { bottom: '46px', right: '16px', top: 'auto', left: 'auto' },
  { bottom: '46px', left: '16px', top: 'auto', right: 'auto' },
  { top: '12px', left: '16px', bottom: 'auto', right: 'auto' }
];
let currentCornerIndex = 0;

function updateWatermark() {
  const wm = document.getElementById('watermark');
  const clock = document.getElementById('watermarkClock');
  if (!wm) return;
  if (clock) {
    const now = new Date();
    clock.textContent = now.toLocaleTimeString();
  }

  const pos = watermarkCorners[currentCornerIndex % watermarkCorners.length];
  wm.style.top = pos.top;
  wm.style.right = pos.right;
  wm.style.bottom = pos.bottom;
  wm.style.left = pos.left;
  currentCornerIndex++;
}
setInterval(updateWatermark, 45000);
updateWatermark();

// Progress snapshot on tab hide (fallback pause timer only if AntiPiracy module is inactive)
let hiddenTimer = null;

document.addEventListener('visibilitychange', () => {
  if (document.hidden) {
    // Send latest progress snapshot when tab is hidden
    sendProgress(Math.floor(videoEl.currentTime || 0), Math.floor(videoEl.duration || 0), false);

    if (!useAntiPiracy && hiddenPauseSeconds > 0) {
      hiddenTimer = setTimeout(() => {
        if (!videoEl.paused) {
          videoEl.pause();
        }
      }, hiddenPauseSeconds * 1000);
    }
  } else {
    if (hiddenTimer) {
      clearTimeout(hiddenTimer);
      hiddenTimer = null;
    }
  }
});

// Periodic progress recording (every 10 seconds)
let lastProgressTime = 0;
let consecutivePlaySeconds = 0;

videoEl.addEventListener('timeupdate', () => {
  const current = Math.floor(videoEl.currentTime || 0);

  // Reset 403 recovery allowance after 120 seconds of continuous playback
  if (!videoEl.paused) {
    consecutivePlaySeconds++;
    if (consecutivePlaySeconds >= 120) {
      VideoProvider.hasRecovered403 = false;
      consecutivePlaySeconds = 0;
    }
  }

  if (Math.abs(current - lastProgressTime) >= 10) {
    lastProgressTime = current;
    sendProgress(current, Math.floor(videoEl.duration || 0), false);
  }
});

// Reset lastProgressTime when seeking backwards
videoEl.addEventListener('seeking', () => {
  if (videoEl.currentTime < lastProgressTime) {
    lastProgressTime = Math.floor(videoEl.currentTime);
  }
});

// Progress on pause
videoEl.addEventListener('pause', () => {
  sendProgress(Math.floor(videoEl.currentTime || 0), Math.floor(videoEl.duration || 0), false);
});

// Progress on video completed
videoEl.addEventListener('ended', () => {
  sendProgress(Math.floor(videoEl.duration || 0), Math.floor(videoEl.duration || 0), true);
  const statusEl = document.getElementById('statusIndicator');
  if (statusEl) {
    statusEl.innerHTML = '<span class="badge badge-green">Watched</span>';
  }
});

// Asynchronous Progress Dispatcher with CSRF protection
async function sendProgress(pos, dur, completed) {
  try {
    const fd = new FormData();
    fd.append('video_id', videoId);
    fd.append('position_sec', pos);
    fd.append('duration_sec', dur);
    fd.append('csrf_token', csrfToken);
    if (completed) fd.append('completed', 1);

    await fetch('/api/video_progress.php', {
      method: 'POST',
      body: fd,
      headers: {
        'X-CSRF-Token': csrfToken
      },
      credentials: 'same-origin'
    });
  } catch (err) {
    // Silently continue
  }
}

// Beacon dispatch on window pagehide / unload
window.addEventListener('pagehide', () => {
  const fd = new FormData();
  fd.append('video_id', videoId);
  fd.append('position_sec', Math.floor(videoEl.currentTime || 0));
  fd.append('duration_sec', Math.floor(videoEl.duration || 0));
  fd.append('csrf_token', csrfToken);
  navigator.sendBeacon('/api/video_progress.php', fd);
});
</script>
</body>
</html>
