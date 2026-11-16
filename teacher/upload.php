<?php
require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../includes/video_helper.php';

$teacher = require_role(['teacher', 'admin']);
$pdo = get_db();

if (!$pdo) {
    http_response_code(500);
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Database Error</title><link rel="stylesheet" href="/assets/style.css"></head><body style="padding:40px;text-align:center;"><h2>Database Connection Unavailable</h2><p class="muted">The LMS database is temporarily unreachable. Please contact the system administrator.</p></body></html>';
    exit;
}

$error = '';
$notice = '';

// Check available incoming packages in media/incoming
$incoming_dir = dirname(__DIR__) . '/media/incoming';
$incoming_packages = [];
if (is_dir($incoming_dir)) {
    $items = scandir($incoming_dir);
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') continue;
        $pkg_path = $incoming_dir . '/' . $item;
        if (is_dir($pkg_path) && file_exists($pkg_path . '/index.m3u8')) {
            $incoming_packages[] = $item;
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $upload_type = $_POST['upload_type'] ?? 'hls';

    if ($upload_type === 'hls') {
        $package_name = trim($_POST['package_name'] ?? '');
        $title = trim($_POST['title'] ?? '');
        $program_id = intval($_POST['program_id'] ?? 1);
        $desc = trim($_POST['description'] ?? '');

        if (empty($title)) {
            $error = 'Lecture title is required.';
        } elseif (empty($package_name) || !is_dir($incoming_dir . '/' . $package_name)) {
            $error = 'Please select a valid HLS package located in media/incoming/.';
        } else {
            $pkg_dir = $incoming_dir . '/' . $package_name;
            $manifest_file = $pkg_dir . '/manifest.json';
            $duration = 3600;
            $size = 0;
            $raw_key = null;

            if (file_exists($manifest_file)) {
                $raw_m = file_get_contents($manifest_file);
                $raw_m = preg_replace('/^\xEF\xBB\xBF/', '', $raw_m);
                $manifest = json_decode($raw_m, true);
                if (!empty($manifest['key_hex']) && strlen($manifest['key_hex']) === 32 && ctype_xdigit($manifest['key_hex'])) {
                    $raw_key = hex2bin($manifest['key_hex']);
                    $duration = (int)($manifest['duration_sec'] ?? 3600);
                    $size = (int)($manifest['size_bytes'] ?? 0);
                }
            }

            if ($raw_key === null || strlen($raw_key) !== 16) {
                $error = "Selected package is missing valid key_hex in manifest.json.";
            } else {
                $key_enc = lms_encrypt_video_key($raw_key);
                if ($key_enc === null) {
                    $error = "Encryption failed. Verify APP_KEY is set in configuration.";
                } else {
                    $storage_base = lms_get_video_storage_dir();
                    $hls_dir_name = bin2hex(random_bytes(16));
                    $target_path = $storage_base . '/' . $hls_dir_name;

                    if (@rename($pkg_dir, $target_path)) {
                        @unlink($target_path . '/manifest.json');
                        @unlink($target_path . '/packaging_info.json');
                        @unlink($target_path . '/enc.key');
                        @unlink($target_path . '/keyinfo.txt');

                        $ins = $pdo->prepare("INSERT INTO videos (program_id, title, sort_order, description, is_trial, status, uploaded_by, hls_dir, key_enc, duration_sec, size_bytes, created_at) VALUES (?, ?, 0, ?, 0, 'pending', ?, ?, ?, ?, ?, NOW())");
                        $ins->execute([$program_id, $title, $desc, $teacher['id'], $hls_dir_name, $key_enc, $duration, $size]);
                        $new_vid = (int)$pdo->lastInsertId();

                        lms_audit_log($teacher['id'], 'submit_video', 'videos', $new_vid, [
                            'title' => $title,
                            'program_id' => $program_id
                        ]);

                        header("Location: /teacher/index.php?notice=submitted_pending");
                        exit;
                    } else {
                        $error = "Failed to move package files to storage. Check filesystem permissions on lms_storage/hls.";
                    }
                }
            }
        }
    } else {
        // External link submission (lms_lectures)
        $title     = trim($_POST['title'] ?? '');
        $batch_id  = intval($_POST['batch_id'] ?? 1);
        $sub_id    = intval($_POST['subject_id'] ?? 1);
        $video_url = trim($_POST['video_url'] ?? '');
        $duration  = intval($_POST['duration'] ?? 60) * 60;
        $notes_url = !empty($_POST['notes_url']) ? trim($_POST['notes_url']) : null;
        $lab_url   = !empty($_POST['lab_url']) ? trim($_POST['lab_url']) : null;
        $desc      = trim($_POST['description'] ?? '');

        $is_valid_https = function(?string $u): bool {
            if ($u === null || $u === '') return true;
            if (!preg_match('#^https://#i', $u)) return false;
            return (bool)filter_var($u, FILTER_VALIDATE_URL);
        };

        if (empty($title) || empty($video_url)) {
            $error = 'Lecture title and video URL are required.';
        } elseif (!preg_match('#^https://#i', $video_url) || !filter_var($video_url, FILTER_VALIDATE_URL)) {
            $error = 'Video URL must be a valid secure URL starting with https://';
        } elseif ($notes_url !== null && !$is_valid_https($notes_url)) {
            $error = 'Notes URL must be a valid secure URL starting with https://';
        } elseif ($lab_url !== null && !$is_valid_https($lab_url)) {
            $error = 'Lab URL must be a valid secure URL starting with https://';
        } else {
            $stmt = $pdo->prepare("INSERT INTO lms_lectures 
                (batch_id, subject_id, teacher_id, teacher_name, title, description, video_type, video_url, duration_seconds, notes_url, lab_url, status) 
                VALUES (?, ?, ?, ?, ?, ?, 'youtube', ?, ?, ?, ?, 'submitted')");
            $stmt->execute([$batch_id, $sub_id, $teacher['id'], $teacher['name'], $title, $desc, $video_url, $duration, $notes_url, $lab_url]);
            $new_lec_id = (int)$pdo->lastInsertId();

            lms_audit_log($teacher['id'], 'upload_lecture', 'lms_lectures', $new_lec_id, [
                'title' => $title,
                'batch_id' => $batch_id
            ]);

            header("Location: /teacher/index.php?notice=uploaded");
            exit;
        }
    }
}

$batches = [];
$subjects = [];
$programs = [];
try {
    $batches = $pdo->query("SELECT id, code, name FROM lms_batches ORDER BY id ASC")->fetchAll();
    $subjects = $pdo->query("SELECT id, name, course_id FROM lms_subjects ORDER BY id ASC")->fetchAll();
    $programs = $pdo->query("SELECT id, title FROM programs ORDER BY id ASC")->fetchAll();
} catch (PDOException $e) {
    error_log("Upload page fetch error: " . $e->getMessage());
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Upload Lecture - VLSI LMS</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap">
<link rel="stylesheet" href="/assets/style.css">
</head>
<body class="role-teacher">
<div class="shell">
  <?php 
  $active_tab = 'upload';
  include __DIR__ . '/../includes/sidebar_teacher.php'; 
  ?>

  <div class="main">
    <header class="topbar">
      <button class="icon-btn menu-btn"><svg class="ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="18" x2="21" y2="18"/></svg></button>
      <h1>Upload Recorded Lecture</h1>
      <div class="top-user">
        <span class="who-name"><?= h($teacher['name']) ?></span>
      </div>
    </header>

    <main class="content">
      <?php if (!empty($error)): ?>
        <div style="background: var(--red-soft); color: var(--red); padding: 12px 14px; border-radius: 8px; margin-bottom: 16px; font-weight: 500;">
          <?= h($error) ?>
        </div>
      <?php endif; ?>

      <section class="card" style="margin-bottom: 20px;">
        <div style="display: flex; gap: 12px; margin-bottom: 16px;">
          <button type="button" id="tabHls" class="btn btn-sm btn-primary" onclick="setMode('hls')">Secure HLS Package (Recommended)</button>
          <button type="button" id="tabExt" class="btn btn-sm btn-outline" onclick="setMode('external')">External Reference Link</button>
        </div>

        <form method="post" class="form" id="uploadForm">
          <?= csrf_field() ?>
          <input type="hidden" name="upload_type" id="uploadTypeInput" value="hls">

          <label>Lecture Title *
            <input type="text" name="title" required placeholder="e.g. Lec 04: Clock Tree Routing and Skew Minimization">
          </label>

          <!-- HLS Specific Fields -->
          <div id="hlsFields">
            <div class="grid-2">
              <label>Select Incoming HLS Package *
                <select name="package_name" id="packageSelect">
                  <?php if (empty($incoming_packages)): ?>
                    <option value="">No packages found in media/incoming/</option>
                  <?php else: ?>
                    <?php foreach ($incoming_packages as $pkg): ?>
                      <option value="<?= h($pkg) ?>"><?= h($pkg) ?></option>
                    <?php endforeach; ?>
                  <?php endif; ?>
                </select>
                <span class="form-hint" style="font-size: 12px; color: var(--muted); margin-top: 4px; display: block;">
                  Package videos on your workstation using <code>tools/package_video.ps1</code> or <code>.sh</code> and upload to <code>media/incoming/</code>.
                </span>
              </label>

              <label>Assign to Program *
                <select name="program_id">
                  <?php foreach ($programs as $p): ?>
                    <option value="<?= (int)$p['id'] ?>"><?= h($p['title']) ?></option>
                  <?php endforeach; ?>
                </select>
              </label>
            </div>
          </div>

          <!-- External Reference Link Specific Fields -->
          <div id="externalFields" style="display: none;">
            <div class="grid-2">
              <label>Assigned Batch
                <select name="batch_id">
                  <?php foreach ($batches as $b): ?>
                    <option value="<?= (int)$b['id'] ?>"><?= h($b['code']) ?> (<?= h($b['name']) ?>)</option>
                  <?php endforeach; ?>
                </select>
              </label>

              <label>Subject / Curriculum Module
                <select name="subject_id">
                  <?php foreach ($subjects as $s): ?>
                    <option value="<?= (int)$s['id'] ?>"><?= h($s['name']) ?></option>
                  <?php endforeach; ?>
                </select>
              </label>
            </div>

            <label>Video Stream URL (HTTPS Only)
              <input type="url" name="video_url" id="videoUrlInput" placeholder="https://www.youtube.com/embed/... or direct MP4 stream">
            </label>

            <div class="grid-2">
              <label>Duration (in minutes)
                <input type="number" name="duration" value="60" min="1">
              </label>

              <label>Class Notes URL (PDF)
                <input type="url" name="notes_url" placeholder="https://vlsiinsights.com/docs/...pdf">
              </label>
            </div>

            <label>Lab Testbench URL (.tar.gz, .zip)
              <input type="url" name="lab_url" placeholder="https://vlsiinsights.com/labs/...tar.gz">
            </label>
          </div>

          <label>Lecture Description &amp; Topics Covered
            <textarea name="description" rows="4" placeholder="Brief outline of concepts covered, SDC files analyzed, and signoff checkpoints..."></textarea>
          </label>

          <button type="submit" class="btn btn-primary" style="margin-top: 10px;">Submit Lecture for Review</button>
        </form>
      </section>
    </main>
  </div>
</div>
<script src="/assets/app.js"></script>
<script>
function setMode(mode) {
  document.getElementById('uploadTypeInput').value = mode;
  const hlsDiv = document.getElementById('hlsFields');
  const extDiv = document.getElementById('externalFields');
  const tabHls = document.getElementById('tabHls');
  const tabExt = document.getElementById('tabExt');
  const videoUrlInput = document.getElementById('videoUrlInput');

  if (mode === 'hls') {
    hlsDiv.style.display = 'block';
    extDiv.style.display = 'none';
    tabHls.className = 'btn btn-sm btn-primary';
    tabExt.className = 'btn btn-sm btn-outline';
    videoUrlInput.removeAttribute('required');
  } else {
    hlsDiv.style.display = 'none';
    extDiv.style.display = 'block';
    tabHls.className = 'btn btn-sm btn-outline';
    tabExt.className = 'btn btn-sm btn-primary';
    videoUrlInput.setAttribute('required', 'required');
  }
}
</script>
</body>
</html>
