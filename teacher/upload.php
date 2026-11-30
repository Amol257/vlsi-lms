<?php
require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../includes/video_helper.php';

$teacher = require_role(['teacher', 'admin']);
$pdo = get_db();

if (!$pdo) {
    http_response_code(500);
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Database Error</title><link rel="stylesheet" href="/assets/style.css"></head><body style="padding:40px;text-align:center;"><h2>Database Connection Unavailable</h2><p class="muted">The LMS database is temporarily unreachable.</p></body></html>';
    exit;
}

$error = '';
$incoming_dir = dirname(__DIR__) . '/media/incoming';
$incoming_packages = [];
if (is_dir($incoming_dir)) {
    foreach (scandir($incoming_dir) as $item) {
        if ($item === '.' || $item === '..') continue;
        if (is_dir($incoming_dir . '/' . $item) && file_exists($incoming_dir . '/' . $item . '/index.m3u8')) {
            $incoming_packages[] = $item;
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $upload_type = $_POST['upload_type'] ?? 'hls';

    if ($upload_type === 'resource') {
        $title = trim($_POST['title'] ?? '');
        $program_id = (int)($_POST['program_id'] ?? 0);
        $batch_id = !empty($_POST['batch_id']) ? (int)$_POST['batch_id'] : null;
        $res_type = in_array($_POST['res_type'] ?? '', ['note', 'assignment', 'lab'], true) ? $_POST['res_type'] : 'note';
        $is_free = !empty($_POST['is_free']) ? 1 : 0;
        $due_at = !empty($_POST['due_at']) ? trim($_POST['due_at']) : null;
        $allowed_exts = ['pdf', 'tar', 'gz', 'zip', 'v', 'sv', 'vhd', 'tcl', 'txt', 'py', 'ppt', 'pptx', 'doc', 'docx'];

        if (empty($title) || $program_id <= 0 || empty($_FILES['resource_file']['name'])) {
            $error = 'Title, program, and file are required.';
        } else {
            $file = $_FILES['resource_file'];
            $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
            if (!in_array($ext, $allowed_exts, true)) {
                $error = 'Unsupported note/lab file format.';
            } elseif ($file['size'] > 100 * 1024 * 1024) {
                $error = 'File exceeds 100MB limit.';
            } else {
                $storage_dir = dirname(__DIR__) . '/lms_storage/resources';
                if (!is_dir($storage_dir)) @mkdir($storage_dir, 0755, true);
                $safe_name = 'res_' . $program_id . '_' . bin2hex(random_bytes(12)) . '.' . $ext;
                if (move_uploaded_file($file['tmp_name'], $storage_dir . '/' . $safe_name)) {
                    $st = ($teacher['role'] === 'admin') ? 'approved' : 'pending';
                    $pdo->prepare("INSERT INTO resources (program_id, batch_id, title, file_path, type, is_free, status, uploaded_by, due_at, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())")
                        ->execute([$program_id, $batch_id, $title, $safe_name, $res_type, $is_free, $st, $teacher['id'], $due_at]);
                    lms_audit_log($teacher['id'], 'submit_resource', 'resources', (int)$pdo->lastInsertId(), ['title' => $title, 'status' => $st]);
                    header("Location: /teacher/index.php?notice=submitted_pending");
                    exit;
                } else {
                    $error = 'Failed to save uploaded note/lab file.';
                }
            }
        }
    } elseif ($upload_type === 'hls') {
        $package_name = trim($_POST['package_name'] ?? '');
        $title = trim($_POST['title'] ?? '');
        $program_id = intval($_POST['program_id'] ?? 1);
        $batch_id = !empty($_POST['batch_id']) ? intval($_POST['batch_id']) : null;
        $is_trial = !empty($_POST['is_trial']) ? 1 : 0;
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
                $raw_m = preg_replace('/^\xEF\xBB\xBF/', '', file_get_contents($manifest_file));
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

                        $ins = $pdo->prepare("INSERT INTO videos (program_id, batch_id, title, sort_order, description, is_trial, status, uploaded_by, video_format, hls_dir, key_enc, duration_sec, size_bytes, created_at) VALUES (?, ?, ?, 0, ?, ?, 'pending', ?, 'hls', ?, ?, ?, ?, NOW())");
                        $ins->execute([$program_id, $batch_id, $title, $desc, $is_trial, $teacher['id'], $hls_dir_name, $key_enc, $duration, $size]);
                        $new_vid = (int)$pdo->lastInsertId();

                        lms_audit_log($teacher['id'], 'submit_video', 'videos', $new_vid, [
                            'title' => $title, 'program_id' => $program_id, 'batch_id' => $batch_id
                        ]);

                        header("Location: /teacher/index.php?notice=submitted_pending");
                        exit;
                    } else {
                        $error = "Failed to move package files to storage.";
                    }
                }
            }
        }
    } else {
        $title     = trim($_POST['title'] ?? '');
        $batch_id  = intval($_POST['batch_id'] ?? 1);
        $sub_id    = intval($_POST['subject_id'] ?? 1);
        $video_url = trim($_POST['video_url'] ?? '');
        $duration  = intval($_POST['duration'] ?? 60) * 60;
        $notes_url = !empty($_POST['notes_url']) ? trim($_POST['notes_url']) : null;
        $lab_url   = !empty($_POST['lab_url']) ? trim($_POST['lab_url']) : null;
        $desc      = trim($_POST['description'] ?? '');

        $is_valid_https = fn(?string $u): bool => ($u === null || $u === '') || (preg_match('#^https://#i', $u) && filter_var($u, FILTER_VALIDATE_URL));

        if (empty($title) || empty($video_url)) {
            $error = 'Lecture title and video URL are required.';
        } elseif (!preg_match('#^https://#i', $video_url) || !filter_var($video_url, FILTER_VALIDATE_URL)) {
            $error = 'Video URL must start with https://';
        } elseif (!$is_valid_https($notes_url) || !$is_valid_https($lab_url)) {
            $error = 'Notes and Lab URLs must start with https://';
        } else {
            $stmt = $pdo->prepare("INSERT INTO lms_lectures (batch_id, subject_id, teacher_id, teacher_name, title, description, video_type, video_url, duration_seconds, notes_url, lab_url, status) VALUES (?, ?, ?, ?, ?, ?, 'youtube', ?, ?, ?, ?, 'submitted')");
            $stmt->execute([$batch_id, $sub_id, $teacher['id'], $teacher['name'], $title, $desc, $video_url, $duration, $notes_url, $lab_url]);
            $new_lec_id = (int)$pdo->lastInsertId();
            lms_audit_log($teacher['id'], 'upload_lecture', 'lms_lectures', $new_lec_id, ['title' => $title, 'batch_id' => $batch_id]);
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
<meta name="csrf-token" content="<?= h(csrf_token()) ?>">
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
      <h1>Upload Recorded Lecture (Pending Admin Approval)</h1>
      <div class="top-user"><span class="who-name"><?= h($teacher['name']) ?></span></div>
    </header>

    <main class="content">
      <?php if (!empty($error)): ?>
        <div style="background: var(--red-soft); color: var(--red); padding: 12px 14px; border-radius: 8px; margin-bottom: 16px; font-weight: 500;"><?= h($error) ?></div>
      <?php endif; ?>

      <section class="card" style="margin-bottom: 20px;">
        <div style="display: flex; gap: 10px; margin-bottom: 16px; flex-wrap: wrap;">
          <button type="button" id="tabMp4" class="btn btn-sm btn-primary" onclick="setMode('mp4')">Upload Video File (200-300 MB)</button>
          <button type="button" id="tabRes" class="btn btn-sm btn-outline" onclick="setMode('resource')">Upload Notes / Lab PDF</button>
          <button type="button" id="tabHls" class="btn btn-sm btn-outline" onclick="setMode('hls')">HLS Package (Server Folder)</button>
          <button type="button" id="tabExt" class="btn btn-sm btn-outline" onclick="setMode('external')">External Reference Link</button>
        </div>

        <!-- MODE 4: UPLOAD NOTES / LAB PDF (PENDING ADMIN APPROVAL) -->
        <form method="post" enctype="multipart/form-data" class="form" id="teacherResourceForm" style="display:none;">
          <?= csrf_field() ?>
          <input type="hidden" name="upload_type" value="resource">
          <div style="background:var(--amber-soft);color:var(--amber);padding:10px 14px;border-radius:8px;margin-bottom:14px;font-size:13px;">
            Teacher-uploaded Notes and Labs are saved as <strong>Pending Review</strong> until approved by Admin.
          </div>
          <div class="grid-2">
            <label>Title *<input type="text" name="title" required placeholder="e.g. Verilog FSM Notes PDF"></label>
            <label>File (PDF, PPT, ZIP, Verilog/SV/TCL) *<input type="file" name="resource_file" required></label>
          </div>
          <div class="grid-3">
            <label>Program *
              <select name="program_id">
                <?php foreach ($programs as $p): ?><option value="<?= (int)$p['id'] ?>"><?= h($p['title']) ?></option><?php endforeach; ?>
              </select>
            </label>
            <label>Batch (Optional)
              <select name="batch_id">
                <option value="">All Batches</option>
                <?php foreach ($batches as $b): ?><option value="<?= (int)$b['id'] ?>"><?= h($b['code']) ?> — <?= h($b['name']) ?></option><?php endforeach; ?>
              </select>
            </label>
            <label>Type
              <select name="res_type">
                <option value="note">Lecture Notes</option>
                <option value="assignment">Assignment</option>
                <option value="lab">Lab Exercise</option>
              </select>
            </label>
          </div>
          <div class="grid-2">
            <label>Due Date (Optional)<input type="datetime-local" name="due_at"></label>
            <label style="display:flex;align-items:center;gap:8px;padding-top:24px;">
              <input type="checkbox" name="is_free" value="1">
              <span>Propose as Free Material</span>
            </label>
          </div>
          <button type="submit" class="btn btn-primary">Submit Notes / Lab for Approval</button>
        </form>

        <!-- MODE 1: CHUNKED MP4 BROWSER UPLOAD -->
        <form id="teacherChunkForm" class="form">
          <div style="background:#fffbeb;border:1px solid #fde68a;color:#92400e;padding:10px 14px;border-radius:8px;margin-bottom:14px;font-size:13px;">
            All teacher uploads are submitted as <strong>Pending Review</strong> and become visible to students once verified and approved by the Admin.
          </div>
          <div class="grid-2">
            <label>Lecture Title *
              <input type="text" id="tMp4Title" required placeholder="e.g. Lec 05: SystemVerilog Constraints">
            </label>
            <label>Select Video File (MP4, MKV, WebM) *
              <input type="file" id="tMp4File" accept=".mp4,.mkv,.webm,.mov" required>
            </label>
          </div>
          <div class="grid-2">
            <label>Program *
              <select id="tMp4Program">
                <?php foreach ($programs as $p): ?><option value="<?= (int)$p['id'] ?>"><?= h($p['title']) ?></option><?php endforeach; ?>
              </select>
            </label>
            <label>Batch (Optional)
              <select id="tMp4Batch">
                <option value="">All Batches in Program</option>
                <?php foreach ($batches as $b): ?><option value="<?= (int)$b['id'] ?>"><?= h($b['code']) ?> — <?= h($b['name']) ?></option><?php endforeach; ?>
              </select>
            </label>
          </div>
          <div class="grid-2">
            <label>Duration (minutes)
              <input type="number" id="tMp4Duration" value="60" min="1">
            </label>
            <label style="display:flex;align-items:center;gap:8px;padding-top:24px;cursor:pointer;">
              <input type="checkbox" id="tMp4Free" value="1">
              <span>Propose as Free Lecture (Subject to Admin Approval)</span>
            </label>
          </div>
          <label>Description &amp; Topics Covered
            <textarea id="tMp4Desc" rows="3" placeholder="Brief outline of concepts covered..."></textarea>
          </label>
          <div id="tProgressWrap" style="display:none;margin:10px 0;">
            <div style="height:10px;background:#e2e8f0;border-radius:5px;overflow:hidden;">
              <div id="tProgressBar" style="height:100%;width:0%;background:#0284c7;transition:width 0.2s;"></div>
            </div>
            <small id="tProgressText" class="muted"></small>
          </div>
          <button type="submit" id="btnTeacherMp4" class="btn btn-primary">Submit Video for Admin Approval</button>
        </form>

        <!-- MODE 2 & 3: HLS OR EXTERNAL LINK -->
        <form method="post" class="form" id="uploadForm" style="display:none;">
          <?= csrf_field() ?>
          <input type="hidden" name="upload_type" id="uploadTypeInput" value="hls">
          <label>Lecture Title *
            <input type="text" name="title" required placeholder="e.g. Lec 04: Clock Tree Routing">
          </label>

          <div id="hlsFields">
            <div class="grid-2">
              <label>Select Incoming HLS Package *
                <select name="package_name" id="packageSelect">
                  <?php if (empty($incoming_packages)): ?>
                    <option value="">No packages found in media/incoming/</option>
                  <?php else: ?>
                    <?php foreach ($incoming_packages as $pkg): ?><option value="<?= h($pkg) ?>"><?= h($pkg) ?></option><?php endforeach; ?>
                  <?php endif; ?>
                </select>
              </label>
              <label>Assign to Program *
                <select name="program_id">
                  <?php foreach ($programs as $p): ?><option value="<?= (int)$p['id'] ?>"><?= h($p['title']) ?></option><?php endforeach; ?>
                </select>
              </label>
            </div>
            <div class="grid-2">
              <label>Batch (Optional)
                <select name="batch_id">
                  <option value="">All Batches in Program</option>
                  <?php foreach ($batches as $b): ?><option value="<?= (int)$b['id'] ?>"><?= h($b['code']) ?> — <?= h($b['name']) ?></option><?php endforeach; ?>
                </select>
              </label>
              <label style="display:flex;align-items:center;gap:8px;padding-top:24px;">
                <input type="checkbox" name="is_trial" value="1">
                <span>Propose as Free Lecture</span>
              </label>
            </div>
          </div>

          <div id="externalFields" style="display: none;">
            <div class="grid-2">
              <label>Assigned Batch
                <select name="batch_id">
                  <?php foreach ($batches as $b): ?><option value="<?= (int)$b['id'] ?>"><?= h($b['code']) ?> (<?= h($b['name']) ?>)</option><?php endforeach; ?>
                </select>
              </label>
              <label>Subject / Module
                <select name="subject_id">
                  <?php foreach ($subjects as $s): ?><option value="<?= (int)$s['id'] ?>"><?= h($s['name']) ?></option><?php endforeach; ?>
                </select>
              </label>
            </div>
            <label>Video Stream URL (HTTPS Only)
              <input type="url" name="video_url" id="videoUrlInput" placeholder="https://...">
            </label>
            <div class="grid-2">
              <label>Duration (minutes)<input type="number" name="duration" value="60" min="1"></label>
              <label>Class Notes URL (PDF)<input type="url" name="notes_url" placeholder="https://..."></label>
            </div>
            <label>Lab Testbench URL<input type="url" name="lab_url" placeholder="https://..."></label>
          </div>

          <label>Lecture Description<textarea name="description" rows="3"></textarea></label>
          <button type="submit" class="btn btn-primary" style="margin-top: 10px;">Submit Lecture for Review</button>
        </form>
      </section>
    </main>
  </div>
</div>
<script src="/assets/app.js"></script>
<script>
function setMode(mode) {
  const mp4Form = document.getElementById('teacherChunkForm');
  const resForm = document.getElementById('teacherResourceForm');
  const legacyForm = document.getElementById('uploadForm');
  const hlsDiv = document.getElementById('hlsFields');
  const extDiv = document.getElementById('externalFields');
  document.getElementById('tabMp4').className = mode === 'mp4' ? 'btn btn-sm btn-primary' : 'btn btn-sm btn-outline';
  document.getElementById('tabRes').className = mode === 'resource' ? 'btn btn-sm btn-primary' : 'btn btn-sm btn-outline';
  document.getElementById('tabHls').className = mode === 'hls' ? 'btn btn-sm btn-primary' : 'btn btn-sm btn-outline';
  document.getElementById('tabExt').className = mode === 'external' ? 'btn btn-sm btn-primary' : 'btn btn-sm btn-outline';

  mp4Form.style.display = mode === 'mp4' ? 'block' : 'none';
  resForm.style.display = mode === 'resource' ? 'block' : 'none';
  legacyForm.style.display = (mode === 'hls' || mode === 'external') ? 'block' : 'none';
  if (mode === 'hls' || mode === 'external') {
    document.getElementById('uploadTypeInput').value = mode;
    hlsDiv.style.display = mode === 'hls' ? 'block' : 'none';
    extDiv.style.display = mode === 'external' ? 'block' : 'none';
    const urlInput = document.getElementById('videoUrlInput');
    if (mode === 'external') urlInput.setAttribute('required', 'required');
    else urlInput.removeAttribute('required');
  }
}

document.getElementById('teacherChunkForm')?.addEventListener('submit', async function(e) {
  e.preventDefault();
  const file = document.getElementById('tMp4File').files[0];
  if (!file) return alert('Select a video file.');
  const btn = document.getElementById('btnTeacherMp4');
  const wrap = document.getElementById('tProgressWrap');
  const bar = document.getElementById('tProgressBar');
  const txt = document.getElementById('tProgressText');
  const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';

  btn.disabled = true;
  wrap.style.display = 'block';
  const CHUNK_SIZE = 5 * 1024 * 1024;
  const totalChunks = Math.max(1, Math.ceil(file.size / CHUNK_SIZE));
  const uploadId = 'tvid_' + Date.now() + '_' + Math.random().toString(36).slice(2, 8);

  try {
    for (let i = 0; i < totalChunks; i++) {
      const fd = new FormData();
      fd.append('csrf_token', csrf);
      fd.append('upload_id', uploadId);
      fd.append('file_name', file.name);
      fd.append('chunk_index', String(i));
      fd.append('total_chunks', String(totalChunks));
      fd.append('chunk', file.slice(i * CHUNK_SIZE, Math.min(file.size, (i + 1) * CHUNK_SIZE)), file.name);
      if (i === totalChunks - 1) {
        fd.append('title', document.getElementById('tMp4Title').value.trim());
        fd.append('program_id', document.getElementById('tMp4Program').value);
        fd.append('batch_id', document.getElementById('tMp4Batch').value);
        fd.append('duration_min', document.getElementById('tMp4Duration').value);
        fd.append('is_trial', document.getElementById('tMp4Free').checked ? '1' : '0');
        fd.append('description', document.getElementById('tMp4Desc').value.trim());
      }
      const res = await fetch('/api/upload_video_chunk.php', { method: 'POST', body: fd, credentials: 'same-origin' });
      const data = await res.json();
      if (!res.ok || !data.success) throw new Error(data.error || 'Upload failed');
      const pct = Math.round(((i + 1) / totalChunks) * 100);
      bar.style.width = pct + '%';
      txt.textContent = `Uploading chunk ${i + 1} / ${totalChunks} (${pct}%)`;
    }
    window.location.href = '/teacher/index.php?notice=submitted_pending';
  } catch (err) {
    alert('Upload failed: ' + err.message);
    btn.disabled = false;
  }
});
</script>
</body>
</html>
