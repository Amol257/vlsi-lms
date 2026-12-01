<?php
require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../includes/video_helper.php';

$admin = require_role(['admin']);
$pdo = get_db();

$notice = '';
$error = '';

// Storage usage calculation against 100 GB quota (HLS + MP4)
$usage = lms_get_video_storage_usage();
$used_bytes = (int)($usage['bytes'] ?? 0);
$quota_bytes = 100 * 1024 * 1024 * 1024; // 100 GB
$used_gb = round($used_bytes / (1024 * 1024 * 1024), 2);
$quota_percent = round(($used_bytes / $quota_bytes) * 100, 1);

// Handle POST actions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $pdo) {
    require_csrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'scan_incoming') {
        $incoming_dir = dirname(__DIR__) . '/media/incoming';
        $storage_base = lms_get_video_storage_dir();
        $imported_count = 0;
        $import_errors = [];

        if (is_dir($incoming_dir)) {
            $items = scandir($incoming_dir);
            foreach ($items as $item) {
                if ($item === '.' || $item === '..') continue;
                $pkg_dir = $incoming_dir . '/' . $item;
                $manifest_file = $pkg_dir . '/manifest.json';
                $legacy_info = $pkg_dir . '/packaging_info.json';
                $m3u8_file = $pkg_dir . '/index.m3u8';

                if (is_dir($pkg_dir) && file_exists($m3u8_file)) {
                    $raw_key = null;
                    $title = 'Uploaded Lecture';
                    $duration = 3600;
                    $size = 0;

                    if (file_exists($manifest_file)) {
                        $manifest_raw = preg_replace('/^\xEF\xBB\xBF/', '', file_get_contents($manifest_file));
                        $manifest = json_decode($manifest_raw, true);
                        if (!empty($manifest['key_hex']) && strlen($manifest['key_hex']) === 32 && ctype_xdigit($manifest['key_hex'])) {
                            $raw_key = hex2bin($manifest['key_hex']);
                            $title = $manifest['title'] ?? $title;
                            $duration = (int)($manifest['duration_sec'] ?? 3600);
                            $size = (int)($manifest['size_bytes'] ?? 0);
                        }
                    } elseif (file_exists($legacy_info)) {
                        $info_raw = preg_replace('/^\xEF\xBB\xBF/', '', file_get_contents($legacy_info));
                        $info = json_decode($info_raw, true);
                        if (!empty($info['key_hex']) && strlen($info['key_hex']) === 32 && ctype_xdigit($info['key_hex'])) {
                            $raw_key = hex2bin($info['key_hex']);
                            $title = $info['title'] ?? $title;
                            $duration = (int)($info['duration_sec'] ?? 3600);
                            $size = (int)($info['size_bytes'] ?? 0);
                        }
                    }

                    if ($raw_key === null || strlen($raw_key) !== 16) {
                        $import_errors[] = "Package {$item}: Missing valid key_hex in manifest.json.";
                        continue;
                    }

                    $key_enc = lms_encrypt_video_key($raw_key);
                    if ($key_enc === null) {
                        $import_errors[] = "Package {$item}: Encryption failed. Verify APP_KEY is set and valid.";
                        continue;
                    }

                    $hls_dir_name = bin2hex(random_bytes(16));
                    $target_path = $storage_base . '/' . $hls_dir_name;

                    if (@rename($pkg_dir, $target_path)) {
                        @unlink($target_path . '/manifest.json');
                        @unlink($target_path . '/packaging_info.json');
                        @unlink($target_path . '/enc.key');
                        @unlink($target_path . '/keyinfo.txt');

                        $prog_id = !empty($_POST['program_id']) ? (int)$_POST['program_id'] : 1;
                        $batch_id = !empty($_POST['batch_id']) ? (int)$_POST['batch_id'] : null;
                        $is_trial = !empty($_POST['is_trial']) ? 1 : 0;

                        $ins = $pdo->prepare("INSERT INTO videos (program_id, batch_id, title, sort_order, is_trial, status, uploaded_by, video_format, hls_dir, key_enc, duration_sec, size_bytes, created_at) VALUES (?, ?, ?, 0, ?, 'approved', ?, 'hls', ?, ?, ?, ?, NOW())");
                        $ins->execute([$prog_id, $batch_id, $title, $is_trial, $admin['id'], $hls_dir_name, $key_enc, $duration, $size]);
                        $new_vid = (int)$pdo->lastInsertId();

                        lms_audit_log($admin['id'], 'import_video', 'videos', $new_vid, [
                            'title' => $title, 'hls_dir' => $hls_dir_name, 'size' => $size, 'is_trial' => $is_trial
                        ]);
                        $imported_count++;
                    } else {
                        $import_errors[] = "Package {$item}: Failed to move files to storage.";
                    }
                }
            }
        }

        if ($imported_count > 0) {
            $notice = "Successfully scanned and imported {$imported_count} HLS video package(s).";
        }
        if (!empty($import_errors)) {
            $error = implode(' ', $import_errors);
        } elseif ($imported_count === 0) {
            $notice = "No new packaged HLS videos found in media/incoming/.";
        }
    } elseif ($action === 'scan_incoming_mp4') {
        $mp4_incoming = dirname(__DIR__) . '/media/incoming_mp4';
        $mp4_storage = lms_get_mp4_storage_dir();
        $imported = 0;

        if (is_dir($mp4_incoming)) {
            $prog_id = !empty($_POST['program_id']) ? (int)$_POST['program_id'] : 1;
            $batch_id = !empty($_POST['batch_id']) ? (int)$_POST['batch_id'] : null;
            $is_trial = !empty($_POST['is_trial']) ? 1 : 0;

            foreach (scandir($mp4_incoming) as $item) {
                if ($item === '.' || $item === '..') continue;
                $src = $mp4_incoming . '/' . $item;
                $ext = strtolower(pathinfo($item, PATHINFO_EXTENSION));
                if (is_file($src) && in_array($ext, ['mp4', 'mkv', 'webm', 'mov'], true)) {
                    $safe_base = preg_replace('/[^a-zA-Z0-9_-]/', '_', pathinfo($item, PATHINFO_FILENAME));
                    $dest_name = date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '_' . substr($safe_base, 0, 40) . '.' . $ext;
                    $dest = $mp4_storage . '/' . $dest_name;
                    $size = (int)filesize($src);
                    if (@rename($src, $dest)) {
                        $title = pathinfo($item, PATHINFO_FILENAME);
                        $ins = $pdo->prepare("INSERT INTO videos (program_id, batch_id, title, sort_order, is_trial, status, uploaded_by, video_format, hls_dir, key_enc, file_path, duration_sec, size_bytes, created_at) VALUES (?, ?, ?, 0, ?, 'approved', ?, 'mp4', '', '', ?, 3600, ?, NOW())");
                        $ins->execute([$prog_id, $batch_id, $title, $is_trial, $admin['id'], $dest_name, $size]);
                        $imported++;
                    }
                }
            }
        }
        $notice = $imported > 0 ? "Imported {$imported} MP4 video(s) from media/incoming_mp4/." : "No MP4/MKV files found in media/incoming_mp4/.";
    } elseif ($action === 'edit_video') {
        $vid = (int)($_POST['video_id'] ?? 0);
        $title = trim($_POST['title'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $sort_order = (int)($_POST['sort_order'] ?? 0);
        $prog_id = (int)($_POST['program_id'] ?? 1);
        $batch_id = !empty($_POST['batch_id']) ? (int)$_POST['batch_id'] : null;
        $status = $_POST['status'] ?? 'pending';
        $is_trial = !empty($_POST['is_trial']) ? 1 : 0;

        if ($vid <= 0 || empty($title)) {
            $error = 'Video ID and title are required.';
        } elseif (!in_array($status, ['draft', 'pending', 'approved', 'rejected'], true)) {
            $error = 'Invalid status selected.';
        } else {
            try {
                $upd = $pdo->prepare("UPDATE videos SET title = ?, description = ?, sort_order = ?, program_id = ?, batch_id = ?, status = ?, is_trial = ? WHERE id = ?");
                $upd->execute([$title, $description, $sort_order, $prog_id, $batch_id, $status, $is_trial, $vid]);
                lms_audit_log($admin['id'], 'edit_video', 'videos', $vid, [
                    'title' => $title, 'batch_id' => $batch_id, 'status' => $status, 'is_trial' => $is_trial
                ]);
                $notice = "Video #{$vid} updated successfully.";
            } catch (PDOException $e) {
                $error = 'Failed to update video: ' . $e->getMessage();
            }
        }
    } elseif ($action === 'delete_video') {
        $vid = (int)($_POST['video_id'] ?? 0);
        if ($vid > 0) {
            try {
                $stmt = $pdo->prepare("SELECT id, title, video_format, hls_dir, file_path FROM videos WHERE id = ? LIMIT 1");
                $stmt->execute([$vid]);
                $video_row = $stmt->fetch();

                if ($video_row) {
                    $del_stmt = $pdo->prepare("DELETE FROM videos WHERE id = ?");
                    $del_stmt->execute([$vid]);

                    if (!empty($video_row['hls_dir'])) {
                        $full_hls_path = lms_get_video_storage_dir() . '/' . $video_row['hls_dir'];
                        if (is_dir($full_hls_path)) {
                            lms_delete_directory_recursive($full_hls_path);
                        }
                    }
                    if (!empty($video_row['file_path'])) {
                        $full_mp4 = lms_get_mp4_storage_dir() . '/' . basename($video_row['file_path']);
                        if (is_file($full_mp4)) {
                            @unlink($full_mp4);
                        }
                    }

                    lms_audit_log($admin['id'], 'delete_video', 'videos', $vid, ['title' => $video_row['title']]);
                    $notice = "Video '{$video_row['title']}' deleted successfully.";
                } else {
                    $error = 'Video not found.';
                }
            } catch (PDOException $e) {
                $error = 'Failed to delete video: ' . $e->getMessage();
            }
        }
    } elseif ($action === 'update_status') {
        $vid = (int)($_POST['video_id'] ?? 0);
        $status = $_POST['status'] ?? 'pending';
        if ($vid > 0 && in_array($status, ['draft', 'pending', 'approved', 'rejected'], true)) {
            $upd = $pdo->prepare("UPDATE videos SET status = ? WHERE id = ?");
            $upd->execute([$status, $vid]);
            lms_audit_log($admin['id'], 'update_video_status', 'videos', $vid, ['status' => $status]);
            $notice = "Video #{$vid} marked as " . strtoupper($status) . ".";
        }
    }
}

$programs = [];
$batches = [];
$videos = [];
if ($pdo) {
    try {
        $programs = $pdo->query("SELECT id, title FROM programs ORDER BY id ASC")->fetchAll();
    } catch (PDOException $e) {
        error_log("Videos programs load error: " . $e->getMessage());
    }
    try {
        $batches = $pdo->query("SELECT id, code, name FROM lms_batches ORDER BY id ASC")->fetchAll();
    } catch (PDOException $e) {
        error_log("Videos batches load error: " . $e->getMessage());
    }
    try {
        $stmt = $pdo->query("SELECT v.*, p.title as program_title, b.name as batch_name, b.code as batch_code, u.name as uploader_name 
            FROM videos v 
            LEFT JOIN programs p ON v.program_id = p.id 
            LEFT JOIN lms_batches b ON v.batch_id = b.id
            LEFT JOIN lms_users u ON v.uploaded_by = u.id 
            ORDER BY FIELD(v.status, 'pending', 'approved', 'draft', 'rejected'), v.sort_order ASC, v.id DESC");
        $videos = $stmt->fetchAll();
    } catch (PDOException $e) {
        error_log("Videos primary load error: " . $e->getMessage());
        try {
            $stmt = $pdo->query("SELECT v.*, p.title as program_title, u.name as uploader_name 
                FROM videos v 
                LEFT JOIN programs p ON v.program_id = p.id 
                LEFT JOIN lms_users u ON v.uploaded_by = u.id 
                ORDER BY v.id DESC");
            $videos = $stmt->fetchAll();
        } catch (PDOException $e2) {
            error_log("Videos fallback load error: " . $e2->getMessage());
            $error = $error ?: ('Could not load video catalog: ' . $e2->getMessage());
        }
    }
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="<?= h(csrf_token()) ?>">
<title>Video Library &amp; Upload - VLSI LMS</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap">
<link rel="stylesheet" href="<?= h(lms_asset('/assets/style.css')) ?>">
</head>
<body class="role-admin">
<div class="shell">
  <?php 
  $active_tab = 'videos';
  include __DIR__ . '/../includes/sidebar_admin.php'; 
  ?>

  <div class="main">
    <header class="topbar">
      <button class="icon-btn menu-btn"><svg class="ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="18" x2="21" y2="18"/></svg></button>
      <h1>Video Library, Daily Upload &amp; Approvals</h1>
    </header>

    <main class="content">
      <?php if (!empty($notice)): ?>
        <div class="alert alert-success"><?= h($notice) ?></div>
      <?php endif; ?>
      <?php if (!empty($error)): ?>
        <div class="alert alert-danger"><?= h($error) ?></div>
      <?php endif; ?>

      <!-- STORAGE QUOTA WIDGET -->
      <section class="card">
        <div class="row-between" style="margin-bottom: 12px;">
          <div>
            <h3>Hostinger Video Disk Storage Quota</h3>
            <span class="small muted">HLS + MP4 recordings on your 100 GB Hostinger Premium plan</span>
          </div>
          <div class="num"><b><?= $used_gb ?> GB</b> / 100.00 GB (<?= $quota_percent ?>%)</div>
        </div>
        <div class="progress-bar-wrap" style="height: 8px; margin-top: 0;">
          <div class="fill <?= $quota_percent > 85 ? 'danger' : '' ?>" style="width: <?= min(100, $quota_percent) ?>%;"></div>
        </div>
      </section>

      <!-- TABBED UPLOAD / IMPORT PANEL -->
      <section class="card">
        <div class="row-between mb">
          <div>
            <h3>Add Lecture Video</h3>
            <p class="small muted" style="margin:4px 0 0;">Admin uploads are published immediately. Assign to a batch or mark as a Free Lecture.</p>
          </div>
          <div class="segmented-tabs" style="margin-bottom:0;" role="tablist">
            <button type="button" id="vidTabDirect" class="seg-tab active" onclick="setAdminUploadTab('direct')">Direct Upload (MP4)</button>
            <button type="button" id="vidTabFolder" class="seg-tab" onclick="setAdminUploadTab('folder')">FTP / Folder Import</button>
          </div>
        </div>

        <form id="adminChunkUploadForm" class="form">
          <div class="grid-2">
            <label>Lecture Title *
              <input type="text" id="upTitle" required placeholder="e.g. Lec 13 - SystemVerilog Assertions">
            </label>
            <label>Video File (MP4, MKV, WebM) *
              <input type="file" id="upFile" accept=".mp4,.mkv,.webm,.mov" required>
            </label>
          </div>
          <div class="grid-2">
            <label>Program *
              <select id="upProgram">
                <?php foreach ($programs as $p): ?>
                  <option value="<?= (int)$p['id'] ?>"><?= h($p['title']) ?></option>
                <?php endforeach; ?>
              </select>
            </label>
            <label>Batch (Optional)
              <select id="upBatch">
                <option value="">All Batches in Program</option>
                <?php foreach ($batches as $b): ?>
                  <option value="<?= (int)$b['id'] ?>"><?= h($b['code']) ?> - <?= h($b['name']) ?></option>
                <?php endforeach; ?>
              </select>
            </label>
          </div>
          <div class="grid-2">
            <label>Duration (minutes)
              <input type="number" id="upDuration" value="60" min="1">
            </label>
            <label style="display:flex;align-items:center;gap:8px;padding-top:24px;cursor:pointer;">
              <input type="checkbox" id="upIsTrial" value="1">
              <span><strong>Free Lecture</strong> (Visible to normal students without subscription)</span>
            </label>
          </div>
          <label>Description (optional)
            <textarea id="upDesc" rows="2" placeholder="Topics covered..."></textarea>
          </label>
          <div id="upProgressWrap" style="display:none;margin:12px 0;">
            <div class="progress-bar-wrap" style="height:8px;">
              <div id="upProgressBar" class="fill" style="width:0%;transition:width 0.2s;"></div>
            </div>
            <small id="upProgressText" class="muted"></small>
          </div>
          <button type="submit" id="btnChunkUpload" class="btn btn-primary">Upload &amp; Publish Video</button>
        </form>

        <div id="adminFolderImportWrap" class="grid-2" style="display:none;">
          <div class="upi-box" style="margin-bottom:0;">
            <h3 style="margin-bottom:4px;">Import Manual MP4 Folder</h3>
            <p class="small muted">Drop MP4/MKV files into <code>media/incoming_mp4/</code> via Hostinger File Manager/FTP and ingest.</p>
            <form method="post" class="form">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="scan_incoming_mp4">
              <label>Program
                <select name="program_id">
                  <?php foreach ($programs as $p): ?><option value="<?= (int)$p['id'] ?>"><?= h($p['title']) ?></option><?php endforeach; ?>
                </select>
              </label>
              <label>Batch
                <select name="batch_id">
                  <option value="">All Batches</option>
                  <?php foreach ($batches as $b): ?><option value="<?= (int)$b['id'] ?>"><?= h($b['code']) ?> - <?= h($b['name']) ?></option><?php endforeach; ?>
                </select>
              </label>
              <label class="row-gap" style="cursor:pointer;"><input type="checkbox" name="is_trial" value="1"> Free Lecture</label>
              <button type="submit" class="btn btn-outline btn-sm">Scan media/incoming_mp4/</button>
            </form>
          </div>

          <div class="upi-box" style="margin-bottom:0;">
            <h3 style="margin-bottom:4px;">Import Encrypted HLS Packages</h3>
            <p class="small muted">Scan <code>media/incoming/</code> for HLS packages from <code>tools/package_video</code>.</p>
            <form method="post" class="form">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="scan_incoming">
              <label>Program
                <select name="program_id">
                  <?php foreach ($programs as $p): ?><option value="<?= (int)$p['id'] ?>"><?= h($p['title']) ?></option><?php endforeach; ?>
                </select>
              </label>
              <label>Batch
                <select name="batch_id">
                  <option value="">All Batches</option>
                  <?php foreach ($batches as $b): ?><option value="<?= (int)$b['id'] ?>"><?= h($b['code']) ?> - <?= h($b['name']) ?></option><?php endforeach; ?>
                </select>
              </label>
              <label class="row-gap" style="cursor:pointer;"><input type="checkbox" name="is_trial" value="1"> Free Lecture</label>
              <button type="submit" class="btn btn-outline btn-sm">Scan media/incoming/</button>
            </form>
          </div>
        </div>
      </section>

      <!-- VIDEOS TABLE -->
      <section class="card flush">
        <div class="card-head pad">
          <h2 style="margin: 0; font-size: 18px;">Video Catalog &amp; Pending Teacher Reviews (<?= count($videos) ?>)</h2>
        </div>
        <div class="table-wrap">
          <table>
            <thead>
              <tr>
                <th style="width: 55px;">Order</th>
                <th>Video Title</th>
                <th>Program / Batch</th>
                <th>Format &amp; Size</th>
                <th>Status</th>
                <th class="right">Actions</th>
              </tr>
            </thead>
            <tbody>
              <?php if (empty($videos)): ?>
                <tr><td colspan="6" style="text-align: center; color: var(--muted); padding: 24px;">No videos uploaded yet.</td></tr>
              <?php else: ?>
                <?php foreach ($videos as $v): ?>
                  <tr>
                    <td><span class="badge badge-grey"><?= (int)$v['sort_order'] ?></span></td>
                    <td>
                      <b><?= h($v['title']) ?></b>
                      <?php if (!empty($v['is_trial'])): ?>
                        <span class="badge badge-blue" style="margin-left: 6px; font-size: 11px;">Free Lecture</span>
                      <?php endif; ?>
                      <div class="small muted">By <?= h($v['uploader_name'] ?? 'Admin') ?></div>
                    </td>
                    <td>
                      <?= h($v['program_title'] ?? 'General') ?>
                      <div class="small muted"><?= !empty($v['batch_name']) ? h($v['batch_code'] . ' - ' . $v['batch_name']) : 'All Batches' ?></div>
                    </td>
                    <td>
                      <span class="badge badge-grey"><?= strtoupper($v['video_format'] ?? 'hls') ?></span>
                      <span class="small muted"><?= round(((int)$v['size_bytes']) / (1024 * 1024), 1) ?> MB</span>
                    </td>
                    <td>
                      <span class="badge <?= $v['status'] === 'approved' ? 'badge-green' : ($v['status'] === 'rejected' ? 'badge-red' : 'badge-amber') ?>">
                        <?= ucfirst($v['status']) ?>
                      </span>
                    </td>
                    <td class="right nowrap">
                      <div class="btn-group">
                      <?php if ($v['status'] === 'pending'): ?>
                        <form method="post" class="inline">
                          <?= csrf_field() ?>
                          <input type="hidden" name="action" value="update_status">
                          <input type="hidden" name="video_id" value="<?= (int)$v['id'] ?>">
                          <input type="hidden" name="status" value="approved">
                          <button type="submit" class="btn btn-sm btn-primary">Approve</button>
                        </form>
                        <form method="post" class="inline">
                          <?= csrf_field() ?>
                          <input type="hidden" name="action" value="update_status">
                          <input type="hidden" name="video_id" value="<?= (int)$v['id'] ?>">
                          <input type="hidden" name="status" value="rejected">
                          <button type="submit" class="btn btn-sm btn-danger">Reject</button>
                        </form>
                      <?php endif; ?>
                      <a href="/student/watch.php?id=<?= (int)$v['id'] ?>" class="btn btn-sm btn-outline" target="_blank">Preview</a>
                      <button type="button" class="btn btn-sm btn-outline btn-edit-vid" 
                        data-id="<?= (int)$v['id'] ?>"
                        data-title="<?= h($v['title']) ?>"
                        data-desc="<?= h($v['description'] ?? '') ?>"
                        data-order="<?= (int)$v['sort_order'] ?>"
                        data-program="<?= (int)$v['program_id'] ?>"
                        data-batch="<?= (int)($v['batch_id'] ?? 0) ?>"
                        data-status="<?= h($v['status']) ?>"
                        data-trial="<?= !empty($v['is_trial']) ? '1' : '0' ?>">Edit</button>
                      <button type="button" class="btn btn-sm btn-danger btn-del-vid"
                        data-id="<?= (int)$v['id'] ?>"
                        data-title="<?= h($v['title']) ?>">Delete</button>
                      </div>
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

<!-- EDIT VIDEO MODAL -->
<div id="editVideoModal" class="modal-overlay">
  <div class="modal-dialog">
    <div class="modal-head">
      <h3>Edit Video Metadata</h3>
      <button type="button" class="modal-close" data-close-modal="editVideoModal">&times;</button>
    </div>
    <form method="post" action="videos.php">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="edit_video">
      <input type="hidden" name="video_id" id="editVidId" value="">
      <div class="modal-body">
        <div class="form-row"><label>Video Title *</label><input type="text" name="title" id="editVidTitle" required></div>
        <div class="form-row"><label>Curriculum Sort Order</label><input type="number" name="sort_order" id="editVidOrder" value="0"></div>
        <div class="form-row">
          <label>Program</label>
          <select name="program_id" id="editVidProgram">
            <?php foreach ($programs as $p): ?><option value="<?= (int)$p['id'] ?>"><?= h($p['title']) ?></option><?php endforeach; ?>
          </select>
        </div>
        <div class="form-row">
          <label>Batch</label>
          <select name="batch_id" id="editVidBatch">
            <option value="">All Batches in Program</option>
            <?php foreach ($batches as $b): ?><option value="<?= (int)$b['id'] ?>"><?= h($b['code']) ?> - <?= h($b['name']) ?></option><?php endforeach; ?>
          </select>
        </div>
        <div class="form-row"><label>Description</label><textarea name="description" id="editVidDesc" rows="3"></textarea></div>
        <div class="form-row">
          <label>Status</label>
          <select name="status" id="editVidStatus">
            <option value="draft">Draft</option>
            <option value="pending">Pending</option>
            <option value="approved">Approved</option>
            <option value="rejected">Rejected</option>
          </select>
        </div>
        <div class="form-row">
          <label style="display: inline-flex; align-items: center; gap: 8px; cursor: pointer;">
            <input type="checkbox" name="is_trial" id="editVidTrial" value="1">
            <span>Free Lecture (Open to all students without subscription)</span>
          </label>
        </div>
      </div>
      <div class="modal-foot">
        <button type="button" class="btn btn-sm" data-close-modal="editVideoModal">Cancel</button>
        <button type="submit" class="btn btn-sm btn-primary">Save Changes</button>
      </div>
    </form>
  </div>
</div>

<!-- DELETE VIDEO CONFIRM MODAL -->
<div id="deleteVideoModal" class="modal-overlay">
  <div class="modal-dialog" style="max-width: 440px;">
    <div class="modal-head">
      <h3 style="color: #b91c1c;">Confirm Deletion</h3>
      <button type="button" class="modal-close" data-close-modal="deleteVideoModal">&times;</button>
    </div>
    <form method="post" action="videos.php">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="delete_video">
      <input type="hidden" name="video_id" id="delVidId" value="">
      <div class="modal-body">
        <p style="margin-bottom: 12px;">Are you sure you want to permanently delete <b id="delVidTitle"></b>?</p>
        <p class="small muted" style="margin: 0;">This removes the DB record and server video files.</p>
      </div>
      <div class="modal-foot">
        <button type="button" class="btn btn-sm" data-close-modal="deleteVideoModal">Cancel</button>
        <button type="submit" class="btn btn-sm btn-danger">Yes, Delete Video</button>
      </div>
    </form>
  </div>
</div>

<script src="<?= h(lms_asset('/assets/app.js')) ?>"></script>
<script>
function setAdminUploadTab(tab) {
  document.getElementById('adminChunkUploadForm').style.display = tab === 'direct' ? 'block' : 'none';
  document.getElementById('adminFolderImportWrap').style.display = tab === 'folder' ? 'grid' : 'none';
  document.getElementById('vidTabDirect').className = tab === 'direct' ? 'seg-tab active' : 'seg-tab';
  document.getElementById('vidTabFolder').className = tab === 'folder' ? 'seg-tab active' : 'seg-tab';
}
function closeModal(id) { document.getElementById(id)?.classList.remove('open'); }
function openModal(id) { document.getElementById(id)?.classList.add('open'); }
document.querySelectorAll('[data-close-modal]').forEach(btn => btn.addEventListener('click', () => closeModal(btn.dataset.closeModal)));

document.querySelectorAll('.btn-edit-vid').forEach(btn => {
  btn.addEventListener('click', () => {
    document.getElementById('editVidId').value = btn.dataset.id;
    document.getElementById('editVidTitle').value = btn.dataset.title;
    document.getElementById('editVidDesc').value = btn.dataset.desc;
    document.getElementById('editVidOrder').value = btn.dataset.order;
    document.getElementById('editVidProgram').value = btn.dataset.program;
    document.getElementById('editVidBatch').value = btn.dataset.batch && btn.dataset.batch !== '0' ? btn.dataset.batch : '';
    document.getElementById('editVidStatus').value = btn.dataset.status;
    document.getElementById('editVidTrial').checked = btn.dataset.trial === '1';
    openModal('editVideoModal');
  });
});

document.querySelectorAll('.btn-del-vid').forEach(btn => {
  btn.addEventListener('click', () => {
    document.getElementById('delVidId').value = btn.dataset.id;
    document.getElementById('delVidTitle').textContent = btn.dataset.title;
    openModal('deleteVideoModal');
  });
});

document.getElementById('adminChunkUploadForm')?.addEventListener('submit', async function(e) {
  e.preventDefault();
  const file = document.getElementById('upFile').files[0];
  if (!file) return alert('Select a video file.');
  const btn = document.getElementById('btnChunkUpload');
  const wrap = document.getElementById('upProgressWrap');
  const bar = document.getElementById('upProgressBar');
  const txt = document.getElementById('upProgressText');
  const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';

  btn.disabled = true;
  wrap.style.display = 'block';
  const CHUNK_SIZE = 5 * 1024 * 1024;
  const totalChunks = Math.max(1, Math.ceil(file.size / CHUNK_SIZE));
  const uploadId = 'vid_' + Date.now() + '_' + Math.random().toString(36).slice(2, 8);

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
        fd.append('title', document.getElementById('upTitle').value.trim());
        fd.append('program_id', document.getElementById('upProgram').value);
        fd.append('batch_id', document.getElementById('upBatch').value);
        fd.append('duration_min', document.getElementById('upDuration').value);
        fd.append('is_trial', document.getElementById('upIsTrial').checked ? '1' : '0');
        fd.append('description', document.getElementById('upDesc').value.trim());
      }
      const res = await fetch('/api/upload_video_chunk.php', { method: 'POST', body: fd, credentials: 'same-origin' });
      const data = await res.json();
      if (!res.ok || !data.success) throw new Error(data.error || 'Chunk upload failed');
      const pct = Math.round(((i + 1) / totalChunks) * 100);
      bar.style.width = pct + '%';
      txt.textContent = `Uploading chunk ${i + 1} / ${totalChunks} (${pct}%)`;
    }
    location.reload();
  } catch (err) {
    alert('Upload failed: ' + err.message);
    btn.disabled = false;
  }
});
</script>
</body>
</html>
