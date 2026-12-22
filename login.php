<?php
require __DIR__ . '/inc/bootstrap.php';
if (logged_in()) redirect('dashboard.php');

$error = '';
if (is_post()) {
    if (($_SESSION['login_lock'] ?? 0) > time()) {
        $error = 'Trop de tentatives. Réessayez dans une minute.';
    } else {
        $st = db()->prepare('SELECT id,password_hash FROM users WHERE username=? AND active=1 LIMIT 1');
        $st->execute([post_str('username')]);
        $u = $st->fetch();
        if ($u && password_verify((string)($_POST['password'] ?? ''), $u['password_hash'])) {
            session_regenerate_id(true);
            $_SESSION['login_fail'] = 0;
            $_SESSION['user'] = ['id' => (int)$u['id']];
            redirect('dashboard.php');
        }
        $_SESSION['login_fail'] = (int)($_SESSION['login_fail'] ?? 0) + 1;
        if ($_SESSION['login_fail'] >= 5) {
            $_SESSION['login_lock'] = time() + 60;
            $_SESSION['login_fail'] = 0;
        }
        $error = 'Identifiant ou mot de passe incorrect.';
    }
}



html_head('Connexion', 'login-body');
?>
<script>
try { if (!localStorage.getItem('ap-theme')) document.documentElement.setAttribute('data-theme','dark'); } catch (e) {}
</script>
<link rel="stylesheet" href="assets/login.css?v=5">
<div class="signin">
  <div class="signin-decoration" aria-hidden="true"></div>
  <header class="signin-top">
    <a class="signin-brand" href="login.php" aria-label="AssetPro">
      <span class="signin-brand-lockup"><img class="signin-logo" src="assets/assetpro-logo.png" alt="AssetPro"><small>Equipment Management &amp; Maintenance</small></span>
    </a>
    <button type="button" class="signin-theme" data-theme-toggle aria-label="Toggle color theme" title="Toggle color theme">
      <span class="theme-sun"><?= icon('sun',20) ?></span><span class="theme-moon"><?= icon('moon',20) ?></span>
    </button>
  </header>
  <main class="signin-main">
    <section class="signin-intro" aria-labelledby="intro-title">
      <h1 id="intro-title">Smarter <span>Asset</span><br> Management</h1>
      <div class="signin-rule" aria-hidden="true"></div>
      <p>Manage equipment with confidence</p>
      <div class="signin-features">
        <div><span><?= icon('grid',27) ?></span><b>Monitor<br>Assets</b></div>
        <div><span><?= icon('tool',27) ?></span><b>Schedule<br>Maintenance</b></div>
        <div><span>
          <svg width="27" height="27" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 22s8-4 8-11V5l-8-3-8 3v6c0 7 8 11 8 11z"/><path d="m9 12 2 2 4-4"/></svg>
        </span><b>Reduce<br>Downtime</b></div>
      </div>
    </section>
    <section class="signin-panel" aria-labelledby="signin-title">
      <h2 id="signin-title">Welcome Back</h2>
      <p class="signin-sub">Sign in to your AssetPro account</p>
      <?php if ($error): ?><div class="notice error" role="alert"><?= e($error) ?></div><?php endif; ?>
      <form method="post" autocomplete="on" id="signin-form">
        <?= csrf_field() ?>
        <label class="signin-field">
          <span class="sr-only">Username</span>
          <span class="field-icon" aria-hidden="true"><svg width="24" height="24" viewBox="0 0 24 24" fill="currentColor"><circle cx="12" cy="8" r="4"/><path d="M4 21v-2a8 8 0 0 1 16 0v2z"/></svg></span>
          <input name="username" placeholder="Username" autocomplete="username" required>
        </label>
        <label class="signin-field">
          <span class="sr-only">Password</span>
          <span class="field-icon" aria-hidden="true"><svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><rect x="5" y="10" width="14" height="11" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3m-4 5v2"/></svg></span>
          <input type="password" name="password" placeholder="Password" autocomplete="current-password" required>
          <button type="button" class="signin-eye" id="signin-eye" aria-label="Show password" aria-pressed="false">
            <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/><path d="M3 3l18 18"/></svg>
          </button>
        </label>
        <div class="signin-options">
          <label class="remember"><input type="checkbox" id="remember-username"> Remember username</label>
          <button class="help-link" type="button" id="login-help" aria-expanded="false" aria-controls="help-text">Need help?</button>
        </div>
        <p class="help-text" id="help-text" hidden>Contact your AssetPro administrator for help accessing your account.</p>
        <button type="submit" class="signin-submit">Sign In <span aria-hidden="true">→</span></button>
      </form>
      <div class="signin-note"><svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 2 3 6v6c0 5 4 9 9 11 5-2 9-6 9-11V6z"/></svg> AssetPro workspace</div>
    </section>
  </main>
  <footer class="signin-footer">AssetPro v1.0 <span>·</span> Equipment management</footer>
</div>
<script src="assets/app.js"></script>
<script>
(function () {
  var form = document.getElementById('signin-form');
  var username = form.elements.username;
  var remember = document.getElementById('remember-username');
  try {
    var saved = localStorage.getItem('ap-remembered-username');
    if (saved && !username.value) { username.value = saved; remember.checked = true; }
  } catch (e) {}
  form.addEventListener('submit', function () {
    try {
      if (remember.checked) localStorage.setItem('ap-remembered-username', username.value);
      else localStorage.removeItem('ap-remembered-username');
    } catch (e) {}
  });
  var eye = document.getElementById('signin-eye');
  eye.addEventListener('click', function () {
    var password = form.elements.password;
    var show = password.type === 'password';
    password.type = show ? 'text' : 'password';
    eye.setAttribute('aria-pressed', String(show));
    eye.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
  });
  var help = document.getElementById('login-help');
  var text = document.getElementById('help-text');
  help.addEventListener('click', function () {
    text.hidden = !text.hidden;
    help.setAttribute('aria-expanded', String(!text.hidden));
  });
})();
</script>
</body></html>
