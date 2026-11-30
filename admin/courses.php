<?php
require_once __DIR__ . '/../db.php';
$admin = require_role(['admin']);
$pdo = get_db();

if (!$pdo) {
    http_response_code(500);
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Database Error</title><link rel="stylesheet" href="/assets/style.css"></head><body style="padding:40px;text-align:center;"><h2>Database Connection Unavailable</h2><p class="muted">The LMS database is temporarily unreachable.</p></body></html>';
    exit;
}

$notice = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'add_program') {
            $title = trim($_POST['title'] ?? '');
            $slug = strtolower(preg_replace('/[^a-zA-Z0-9-]+/', '-', trim($_POST['slug'] ?? '')));
            $slug = trim($slug, '-');
            $price = max(0, (int)($_POST['price_inr'] ?? 0));
            $desc = trim($_POST['description'] ?? '');
            $url = trim($_POST['vlsiinsights_url'] ?? '');
            $active = !empty($_POST['is_active']) ? 1 : 0;

            if ($title === '' || $slug === '') {
                $error = 'Program title and slug are required.';
            } else {
                $ins = $pdo->prepare("INSERT INTO programs (slug, title, description, price_inr, vlsiinsights_url, is_active, created_at) VALUES (?, ?, ?, ?, ?, ?, NOW())");
                $ins->execute([$slug, $title, $desc ?: null, $price, $url ?: null, $active]);
                $pid = (int)$pdo->lastInsertId();
                lms_audit_log($admin['id'], 'create_program', 'programs', $pid, ['slug' => $slug, 'title' => $title, 'price_inr' => $price]);
                $notice = "Program '{$title}' created successfully.";
            }
        } elseif ($action === 'edit_program') {
            $pid = (int)($_POST['program_id'] ?? 0);
            $title = trim($_POST['title'] ?? '');
            $slug = strtolower(preg_replace('/[^a-zA-Z0-9-]+/', '-', trim($_POST['slug'] ?? '')));
            $slug = trim($slug, '-');
            $price = max(0, (int)($_POST['price_inr'] ?? 0));
            $desc = trim($_POST['description'] ?? '');
            $url = trim($_POST['vlsiinsights_url'] ?? '');
            $active = !empty($_POST['is_active']) ? 1 : 0;

            if ($pid <= 0 || $title === '' || $slug === '') {
                $error = 'Valid program ID, title, and slug are required.';
            } else {
                $upd = $pdo->prepare("UPDATE programs SET slug = ?, title = ?, description = ?, price_inr = ?, vlsiinsights_url = ?, is_active = ? WHERE id = ?");
                $upd->execute([$slug, $title, $desc ?: null, $price, $url ?: null, $active, $pid]);
                lms_audit_log($admin['id'], 'edit_program', 'programs', $pid, ['slug' => $slug, 'title' => $title, 'price_inr' => $price, 'is_active' => $active]);
                $notice = "Program '{$title}' updated successfully.";
            }
        } elseif ($action === 'delete_program') {
            $pid = (int)($_POST['program_id'] ?? 0);
            if ($pid > 0) {
                $chk = $pdo->prepare("SELECT (SELECT COUNT(*) FROM enrollments WHERE program_id = ?) AS enr, (SELECT COUNT(*) FROM videos WHERE program_id = ?) AS vid");
                $chk->execute([$pid, $pid]);
                $counts = $chk->fetch();
                if (!empty($counts['enr']) || !empty($counts['vid'])) {
                    $error = 'Cannot delete a program that has active enrollments or videos. Deactivate it instead.';
                } else {
                    $pdo->prepare("DELETE FROM programs WHERE id = ?")->execute([$pid]);
                    lms_audit_log($admin['id'], 'delete_program', 'programs', $pid, []);
                    $notice = 'Program deleted successfully.';
                }
            }
        } elseif ($action === 'add_course') {
            $code = strtoupper(trim($_POST['code'] ?? ''));
            $title = trim($_POST['title'] ?? '');
            $dur = trim($_POST['duration'] ?? '6 months');
            if ($code && $title) {
                $stmt = $pdo->prepare("INSERT INTO lms_courses (code, title, duration) VALUES (?, ?, ?)");
                $stmt->execute([$code, $title, $dur]);
                $notice = "Course track '{$title}' created.";
            }
        } elseif ($action === 'delete_course') {
            $id = (int)($_POST['id'] ?? 0);
            if ($id > 0) {
                $pdo->prepare("DELETE FROM lms_courses WHERE id = ?")->execute([$id]);
                $notice = 'Course track deleted.';
            }
        } elseif ($action === 'add_subject') {
            $cid = (int)($_POST['course_id'] ?? 0);
            $name = trim($_POST['name'] ?? '');
            if ($cid && $name) {
                $stmt_order = $pdo->prepare("SELECT COALESCE(MAX(order_idx),0) + 1 FROM lms_subjects WHERE course_id = ?");
                $stmt_order->execute([$cid]);
                $order = (int)$stmt_order->fetchColumn();
                $pdo->prepare("INSERT INTO lms_subjects (course_id, name, order_idx) VALUES (?, ?, ?)")->execute([$cid, $name, $order]);
                $notice = "Module '{$name}' added.";
            }
        }
    } catch (PDOException $e) {
        $error = 'Database error: ' . $e->getMessage();
    }
}

$programs = [];
$courses = [];
$subjects = [];
try {
    $programs = $pdo->query("SELECT p.*,
        (SELECT COUNT(*) FROM videos WHERE program_id = p.id) AS video_count,
        (SELECT COUNT(*) FROM enrollments WHERE program_id = p.id AND status = 'active') AS student_count
        FROM programs p ORDER BY p.id ASC")->fetchAll();
    $courses = $pdo->query("SELECT c.*,
        (SELECT COUNT(*) FROM lms_subjects WHERE course_id = c.id) as sub_count,
        (SELECT COUNT(*) FROM lms_batches WHERE course_id = c.id) as batch_count
        FROM lms_courses c ORDER BY c.id ASC")->fetchAll();
    $subjects = $pdo->query("SELECT * FROM lms_subjects ORDER BY course_id ASC, order_idx ASC")->fetchAll();
} catch (PDOException $e) {
    error_log("Programs/Courses query error: " . $e->getMessage());
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Programs &amp; Courses - VLSI LMS</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap">
<link rel="stylesheet" href="/assets/style.css">
<style>
.modal-overlay { display: none; position: fixed; inset: 0; background: rgba(15,23,42,0.55); z-index: 1000; align-items: center; justify-content: center; padding: 16px; }
.modal-overlay.open { display: flex; }
.modal-dialog { background: var(--surface-elevated); border-radius: 14px; width: 100%; max-width: 520px; border: 1px solid var(--line); box-shadow: var(--shadow-md); overflow: hidden; }
.modal-head { display: flex; justify-content: space-between; align-items: center; padding: 16px 20px; border-bottom: 1px solid var(--line); }
.modal-close { background: none; border: none; font-size: 22px; cursor: pointer; color: var(--muted); }
.modal-body { padding: 20px; }
.modal-foot { display: flex; justify-content: flex-end; gap: 10px; padding: 14px 20px; background: var(--surface); border-top: 1px solid var(--line); }
</style>
</head>
<body class="role-admin">
<div class="shell">
  <?php $active_tab = 'programs'; include __DIR__ . '/../includes/sidebar_admin.php'; ?>

  <div class="main">
    <header class="topbar">
      <button class="icon-btn menu-btn"><svg class="ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="18" x2="21" y2="18"/></svg></button>
      <h1>Training Programs &amp; Courses</h1>
      <div class="top-user">
        <button type="button" class="btn btn-primary btn-sm" onclick="openModal('addProgramModal')">+ Add Program</button>
      </div>
    </header>

    <main class="content">
      <?php if ($notice): ?>
        <div style="background: var(--green-soft); color: var(--green); padding: 12px 16px; border-radius: 8px; margin-bottom: 16px; font-weight: 500;"><?= h($notice) ?></div>
      <?php endif; ?>
      <?php if ($error): ?>
        <div style="background: var(--red-soft); color: var(--red); padding: 12px 16px; border-radius: 8px; margin-bottom: 16px; font-weight: 500;"><?= h($error) ?></div>
      <?php endif; ?>

      <!-- ACTIVE LMS PROGRAMS TABLE -->
      <section class="card flush">
        <div class="card-head pad">
          <div>
            <h2 style="margin:0;">LMS Training Programs (<?= count($programs) ?>)</h2>
            <span class="small muted">Used by Enrollments, Videos, Live Classes, Notes, and Subscriptions</span>
          </div>
        </div>
        <div class="table-wrap">
          <table>
            <thead>
              <tr>
                <th>Program &amp; Slug</th>
                <th class="num">Fee (INR)</th>
                <th class="num">Videos</th>
                <th class="num">Active Students</th>
                <th>Status</th>
                <th class="right">Actions</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($programs as $p): ?>
                <tr>
                  <td>
                    <b><?= h($p['title']) ?></b>
                    <div class="small muted"><code><?= h($p['slug']) ?></code></div>
                  </td>
                  <td class="num"><b>INR <?= number_format((int)$p['price_inr']) ?></b></td>
                  <td class="num"><?= (int)$p['video_count'] ?></td>
                  <td class="num"><?= (int)$p['student_count'] ?></td>
                  <td>
                    <span class="badge <?= !empty($p['is_active']) ? 'badge-green' : 'badge-grey' ?>">
                      <?= !empty($p['is_active']) ? 'Active' : 'Hidden' ?>
                    </span>
                  </td>
                  <td class="right nowrap">
                    <button type="button" class="btn btn-sm btn-outline btn-edit-prog"
                      data-id="<?= (int)$p['id'] ?>"
                      data-title="<?= h($p['title']) ?>"
                      data-slug="<?= h($p['slug']) ?>"
                      data-price="<?= (int)$p['price_inr'] ?>"
                      data-desc="<?= h($p['description'] ?? '') ?>"
                      data-url="<?= h($p['vlsiinsights_url'] ?? '') ?>"
                      data-active="<?= !empty($p['is_active']) ? '1' : '0' ?>">Edit</button>
                    <form method="post" class="inline" onsubmit="return confirm('Delete this program?')">
                      <?= csrf_field() ?>
                      <input type="hidden" name="action" value="delete_program">
                      <input type="hidden" name="program_id" value="<?= (int)$p['id'] ?>">
                      <button type="submit" class="btn btn-sm btn-danger">Delete</button>
                    </form>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </section>

      <!-- COURSE TRACKS (LINKED TO BATCHES) -->
      <div class="grid-side align-start">
        <section class="card flush">
          <div class="card-head pad">
            <h2 style="margin:0;">Cohort Course Tracks (for Batches)</h2>
          </div>
          <div class="table-wrap">
            <table>
              <thead>
                <tr><th>Code</th><th>Course Track</th><th class="num">Batches</th><th class="right">Action</th></tr>
              </thead>
              <tbody>
                <?php foreach ($courses as $c): ?>
                  <tr>
                    <td><code><?= h($c['code']) ?></code></td>
                    <td><b><?= h($c['title']) ?></b><div class="small muted"><?= h($c['duration']) ?></div></td>
                    <td class="num"><?= (int)$c['batch_count'] ?></td>
                    <td class="right">
                      <form method="post" class="inline" onsubmit="return confirm('Delete course track?')">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="delete_course">
                        <input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
                        <button type="submit" class="btn btn-sm btn-outline" style="color:var(--red);">Delete</button>
                      </form>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </section>

        <div class="card">
          <h3>+ Create Cohort Course Track</h3>
          <form method="post" class="form" style="margin-top:12px;">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="add_course">
            <label>Course Code *<input type="text" name="code" required placeholder="e.g. PGVLSI"></label>
            <label>Course Title *<input type="text" name="title" required placeholder="e.g. Post Graduate VLSI"></label>
            <label>Duration<input type="text" name="duration" value="6 months"></label>
            <button type="submit" class="btn btn-primary btn-block">Create Track</button>
          </form>
        </div>
      </div>
    </main>
  </div>
</div>

<!-- ADD PROGRAM MODAL -->
<div id="addProgramModal" class="modal-overlay">
  <div class="modal-dialog">
    <div class="modal-head"><h3>Add New Program</h3><button type="button" class="modal-close" onclick="closeModal('addProgramModal')">&times;</button></div>
    <form method="post" class="form">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="add_program">
      <div class="modal-body">
        <label>Program Title *<input type="text" name="title" required placeholder="e.g. 6-Month VLSI Mastery Program"></label>
        <label>URL Slug *<input type="text" name="slug" required placeholder="e.g. vlsi-mastery"></label>
        <label>Monthly / Program Fee (INR)<input type="number" name="price_inr" value="5000" min="0"></label>
        <label>Description<textarea name="description" rows="3"></textarea></label>
        <label>Main Website URL (optional)<input type="url" name="vlsiinsights_url" placeholder="https://www.vlsiinsights.com/programs"></label>
        <label style="display:flex;align-items:center;gap:8px;"><input type="checkbox" name="is_active" value="1" checked> Active (visible to students)</label>
      </div>
      <div class="modal-foot">
        <button type="button" class="btn btn-sm" onclick="closeModal('addProgramModal')">Cancel</button>
        <button type="submit" class="btn btn-sm btn-primary">Create Program</button>
      </div>
    </form>
  </div>
</div>

<!-- EDIT PROGRAM MODAL -->
<div id="editProgramModal" class="modal-overlay">
  <div class="modal-dialog">
    <div class="modal-head"><h3>Edit Program</h3><button type="button" class="modal-close" onclick="closeModal('editProgramModal')">&times;</button></div>
    <form method="post" class="form">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="edit_program">
      <input type="hidden" name="program_id" id="epId">
      <div class="modal-body">
        <label>Program Title *<input type="text" name="title" id="epTitle" required></label>
        <label>URL Slug *<input type="text" name="slug" id="epSlug" required></label>
        <label>Fee (INR)<input type="number" name="price_inr" id="epPrice" min="0"></label>
        <label>Description<textarea name="description" id="epDesc" rows="3"></textarea></label>
        <label>Main Website URL<input type="url" name="vlsiinsights_url" id="epUrl"></label>
        <label style="display:flex;align-items:center;gap:8px;"><input type="checkbox" name="is_active" id="epActive" value="1"> Active (visible to students)</label>
      </div>
      <div class="modal-foot">
        <button type="button" class="btn btn-sm" onclick="closeModal('editProgramModal')">Cancel</button>
        <button type="submit" class="btn btn-sm btn-primary">Save Program</button>
      </div>
    </form>
  </div>
</div>

<script src="/assets/app.js"></script>
<script>
function openModal(id) { document.getElementById(id)?.classList.add('open'); }
function closeModal(id) { document.getElementById(id)?.classList.remove('open'); }
document.querySelectorAll('.btn-edit-prog').forEach(btn => {
  btn.addEventListener('click', () => {
    document.getElementById('epId').value = btn.dataset.id;
    document.getElementById('epTitle').value = btn.dataset.title;
    document.getElementById('epSlug').value = btn.dataset.slug;
    document.getElementById('epPrice').value = btn.dataset.price;
    document.getElementById('epDesc').value = btn.dataset.desc;
    document.getElementById('epUrl').value = btn.dataset.url;
    document.getElementById('epActive').checked = btn.dataset.active === '1';
    openModal('editProgramModal');
  });
});
</script>
</body>
</html>
