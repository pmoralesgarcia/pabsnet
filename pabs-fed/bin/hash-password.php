<?php
// Makes FED_ADMIN_PASSWORD_HASH. Run: php bin/hash-password.php   (or inside the container)
// Put the result in .env inside single quotes, so Docker Compose leaves the $ signs alone.
fwrite(STDERR, 'Password: ');
system('stty -echo 2>/dev/null');
$password = rtrim((string) fgets(STDIN), "\r\n");
system('stty echo 2>/dev/null');
fwrite(STDERR, "\n");
if (strlen($password) < 12) {
    fwrite(STDERR, "Use at least 12 characters.\n");
    exit(1);
}
echo (defined('PASSWORD_ARGON2ID') ? password_hash($password, PASSWORD_ARGON2ID) : password_hash($password, PASSWORD_BCRYPT)), "\n";
