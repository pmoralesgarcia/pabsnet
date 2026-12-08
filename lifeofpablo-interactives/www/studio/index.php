<?php
/** Studio entry: the sign-in page, or the editor app once signed in. */
declare(strict_types=1);

require __DIR__ . '/lib.php';

start_session();
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: same-origin');
$cfg = studio_config();
$error = (string) ($_SESSION['flash'] ?? '');
unset($_SESSION['flash']);
$methods = login_methods();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if (!check_csrf($_POST['csrf'] ?? null)) {
        $error = 'Your session expired. Try again.';
    } elseif ($action === 'logout') {
        $_SESSION = [];
        session_regenerate_id(true);
        studio_hint(false);
        header('Location: ./');
        exit;
    } elseif ($action === 'oidc' && in_array('oidc', $methods, true)) {
        require __DIR__ . '/inc/Jwt.php';
        require __DIR__ . '/inc/Oidc.php';
        try {
            header('Location: ' . Studio\Oidc::begin());
            exit;
        } catch (Throwable $err) {
            error_log('studio oidc: ' . $err->getMessage());
            $error = $err instanceof RuntimeException ? $err->getMessage() : 'Sign-in failed.';
        }
    } elseif ($action === 'login' && in_array('password', $methods, true)) {
        if (!login_allowed()) {
            $error = 'Too many tries. Wait 15 minutes.';
        } elseif (password_verify((string) ($_POST['password'] ?? ''), $cfg['password_hash'])) {
            session_regenerate_id(true);
            $_SESSION['authed'] = true;
            $_SESSION['who'] = 'password';
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
            header('Location: ./');
            exit;
        } else {
            $error = 'That password is not right.';
        }
    }
}

studio_hint(is_authed());
$v = fn(string $f) => e($f . '?v=' . @filemtime(__DIR__ . '/' . $f));
?><!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex, nofollow">
  <title>Studio · <?= e($cfg['site_name']) ?></title>
  <link rel="stylesheet" href="<?= $v('app/editor.css') ?>">
</head>
<?php if (is_authed()): ?>
<body class="studio">
  <div id="app" aria-live="polite"><p class="boot">Loading Studio…</p></div>
  <form id="logout" method="post" hidden><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="logout"></form>
  <script>window.STUDIO = { csrf: <?= json_encode(csrf_token()) ?> };</script>
  <script type="module" src="<?= $v('app/editor.js') ?>"></script>
</body>
<?php else: ?>
<body class="gate">
  <main class="gate-card">
    <img src="<?= e($cfg['avatar']) ?>" alt="" class="gate-avatar">
    <h1>Studio</h1>
    <p class="muted">Make interactive posts for <?= e($cfg['site_name']) ?>.</p>
    <?php if (!$methods): ?>
      <div class="gate-setup">
        <p><strong>Set up a way to sign in.</strong> Either connect your OIDC provider (Kanidm) with the <code>oidc_*</code> settings, or make a password hash on any machine with PHP:</p>
        <pre>php -r 'echo password_hash(readline("Password: "), PASSWORD_DEFAULT), "\n";'</pre>
        <p>Put the settings in <code>studio/config.php</code> (copy <code>config.example.php</code>) or in <code>STUDIO_*</code> environment variables. See <code>studio/README.md</code>.</p>
      </div>
    <?php else: ?>
      <?php if ($error): ?><p class="error gate-error" role="alert"><?= e($error) ?></p><?php endif; ?>
      <?php if (in_array('oidc', $methods, true)): ?>
        <form method="post" class="gate-form">
          <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
          <input type="hidden" name="action" value="oidc">
          <button class="btn primary"><?= e($cfg['oidc_label']) ?></button>
        </form>
      <?php endif; ?>
      <?php if (in_array('password', $methods, true)): ?>
        <?php if (in_array('oidc', $methods, true)): ?><p class="gate-or"><span>or use a password</span></p><?php endif; ?>
        <form method="post" class="gate-form">
          <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
          <input type="hidden" name="action" value="login">
          <label for="password">Password</label>
          <input id="password" name="password" type="password" autocomplete="current-password" required<?= in_array('oidc', $methods, true) ? '' : ' autofocus' ?>>
          <button class="btn<?= in_array('oidc', $methods, true) ? '' : ' primary' ?>">Sign in</button>
        </form>
      <?php endif; ?>
    <?php endif; ?>
  </main>
</body>
<?php endif; ?>
</html>
