<?php
/** OIDC redirect target: the provider sends the browser back here after sign-in. */
declare(strict_types=1);

require __DIR__ . '/lib.php';
require __DIR__ . '/inc/Jwt.php';
require __DIR__ . '/inc/Oidc.php';

start_session();
if (!in_array('oidc', login_methods(), true)) {
    http_response_code(404);
    exit('OIDC sign-in is not set up.');
}
try {
    $who = Studio\Oidc::finish($_GET);
    session_regenerate_id(true);
    $_SESSION['authed'] = true;
    $_SESSION['who'] = $who;
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
} catch (Throwable $err) {
    error_log('studio oidc: ' . $err->getMessage());
    $_SESSION['flash'] = $err instanceof RuntimeException ? $err->getMessage() : 'Sign-in failed.';
}
header('Location: ./');
