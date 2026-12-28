<?php
require_once __DIR__ . '/../db.php';

$supabase_url = lms_config('supabase.url');
$supabase_anon_key = lms_config('supabase.anon_key');
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Reset Password - VLSI LMS</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap">
<link rel="stylesheet" href="<?= h(lms_asset('/assets/style.css')) ?>">
<script src="/assets/vendor/supabase.min.js" integrity="sha384-o2Uz8M8jf3RRbNF9dFLYtjA2ohqUgp6vUxr43Uzvt8MJkkLNvpXvLCUVbWh+cadK" crossorigin="anonymous"></script>
</head>
<body class="auth-body">
<div class="auth-center">
  <div class="auth-card">
    <div class="brand" style="padding:0 0 20px; color:var(--ink);">
      <span class="brand-mark">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
          <rect x="6" y="6" width="12" height="12" rx="2"/>
          <path d="M9 2v4M15 2v4M9 18v4M15 18v4M2 9h4M2 15h4M18 9h4M18 15h4"/>
        </svg>
      </span>
      <span><b>VLSI Learning Portal</b></span>
    </div>

    <h1>Set New Password</h1>
    <p class="muted">Enter your new account password below (minimum 8 characters).</p>

    <div id="errorAlert" class="alert alert-danger" style="display:none;"></div>
    <div id="successAlert" class="alert alert-success" style="display:none;"></div>

    <form class="form" id="resetForm">
      <label>New Password
        <input type="password" id="newPass" name="new_password" autocomplete="new-password" required minlength="8" placeholder="At least 8 characters" autofocus>
      </label>
      <label>Confirm New Password
        <input type="password" id="confirmPass" name="confirm_password" autocomplete="new-password" required minlength="8" placeholder="Re-enter new password">
      </label>
      <button class="btn btn-primary btn-block" type="submit" id="saveBtn">Update Password</button>
    </form>

    <div id="expiredBox" style="display:none; text-align: center;" class="mt">
      <p class="muted">Password recovery link is invalid or has expired.</p>
      <a href="/login.php" class="btn btn-outline btn-block">Back to Sign In</a>
    </div>

    <p class="auth-alt" id="backToLoginAlt"><a href="/login.php">Back to Sign in</a></p>
  </div>
</div>

<script>
const SUPABASE_URL = <?= json_encode($supabase_url) ?>;
const SUPABASE_ANON_KEY = <?= json_encode($supabase_anon_key) ?>;

let sb = null;
if (SUPABASE_URL && SUPABASE_ANON_KEY && typeof supabase !== 'undefined') {
  sb = supabase.createClient(SUPABASE_URL, SUPABASE_ANON_KEY);
}

function showError(msg) {
  const el = document.getElementById('errorAlert');
  el.textContent = msg;
  el.style.display = 'block';
  document.getElementById('successAlert').style.display = 'none';
}

function showSuccess(msg) {
  const el = document.getElementById('successAlert');
  el.textContent = msg;
  el.style.display = 'block';
  document.getElementById('errorAlert').style.display = 'none';
}

document.addEventListener('DOMContentLoaded', async () => {
  if (!sb) {
    showError('Authentication service is currently unavailable.');
    return;
  }

  // Check if session or recovery token is present
  const { data: { session }, error } = await sb.auth.getSession();
  if (error || !session) {
    // Check if recovery tokens are in the hash fragment
    if (!window.location.hash.includes('access_token')) {
      document.getElementById('resetForm').style.display = 'none';
      document.getElementById('expiredBox').style.display = 'block';
      const altLink = document.getElementById('backToLoginAlt');
      if (altLink) altLink.style.display = 'none';
    }
  }
});

document.getElementById('resetForm').addEventListener('submit', async (e) => {
  e.preventDefault();
  const newPass = document.getElementById('newPass').value;
  const confirmPass = document.getElementById('confirmPass').value;
  const saveBtn = document.getElementById('saveBtn');

  if (newPass.length < 8) {
    showError('Password must be at least 8 characters long.');
    return;
  }

  if (newPass !== confirmPass) {
    showError('Passwords do not match.');
    return;
  }

  if (!sb) {
    showError('Authentication service is currently unavailable.');
    return;
  }

  saveBtn.disabled = true;
  saveBtn.textContent = 'Updating password...';

  try {
    const { data, error } = await sb.auth.updateUser({
      password: newPass
    });

    if (error) {
      throw error;
    }

    showSuccess('Password updated successfully! Redirecting to sign in...');
    document.getElementById('resetForm').style.display = 'none';

    // Sign out to enforce clean login with new credentials
    try {
      await sb.auth.signOut();
    } catch (_) {}

    setTimeout(() => {
      window.location.href = '/login.php?notice=password_updated';
    }, 1500);

  } catch (err) {
    showError(err.message || 'Failed to update password. Please try again.');
    saveBtn.disabled = false;
    saveBtn.textContent = 'Update Password';
  }
});
</script>
</body>
</html>
