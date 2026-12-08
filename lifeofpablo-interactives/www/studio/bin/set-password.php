<?php
/**
 * Sets the Studio password on this machine, for signing in without Kanidm.
 *
 *   php lifeofpablo-interactives/www/studio/bin/set-password.php
 *
 * Asks for the password twice (without showing it) and saves only its hash in studio/config.php,
 * which git ignores. Run it again to change the password.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/inc/LocalConfig.php';

use Studio\LocalConfig;

$password = LocalConfig::ask('New Studio password: ', true);
if (strlen($password) < 10) {
    fwrite(STDERR, "Use at least 10 characters.\n");
    exit(1);
}
if (LocalConfig::ask('Type it again: ', true) !== $password) {
    fwrite(STDERR, "Those didn't match. Nothing changed.\n");
    exit(1);
}
try {
    LocalConfig::set(['password_hash' => password_hash($password, PASSWORD_DEFAULT)]);
} catch (RuntimeException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
echo "Saved. Sign in at /studio/ with this password.\n";
if (getenv('STUDIO_PASSWORD_HASH')) {
    echo "Note: STUDIO_PASSWORD_HASH is set in this shell, and it wins over config.php.\n";
}
