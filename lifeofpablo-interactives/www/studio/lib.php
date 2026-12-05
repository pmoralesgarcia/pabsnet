<?php
/**
 * Studio: shared helpers for the interactive-post CMS.
 * Config, sign-in, CSRF, and JSON storage for posts, revisions and media.
 */
declare(strict_types=1);

define('STUDIO_DIR', __DIR__);
define('WEB_ROOT', dirname(__DIR__));
const RESERVED_PATHS = ['studio', 'assets', 'media'];

/** Settings that can be changed on Studio's Settings page (saved in data/settings.json). */
const SETTINGS_KEYS = ['site_name', 'author', 'avatar', 'home', 'nav', 'webmention', 'lang'];

function studio_config(bool $reload = false): array
{
    static $cfg = null;
    if ($cfg !== null && !$reload) {
        return $cfg;
    }
    $defaults = [
        'password_hash' => '',
        // Where published stories live. Studio itself is at site_url + "studio/".
        'site_url' => 'https://interactives.lifeofpablo.com/',
        'site_name' => 'Interactives',
        'author' => 'Pablo Morales',
        'avatar' => 'https://static.lifeofpablo.com/pabs-cropped.jpg',
        // Full URLs, so the links keep working whatever host serves the stories.
        'home' => 'https://lifeofpablo.com/',
        'nav' => [['Blog', 'https://lifeofpablo.com/blog'], ['Photography', 'https://lifeofpablo.com/photography'], ['Now', 'https://lifeofpablo.com/now']],
        'webmention' => 'https://indieauth.lifeofpablo.com/webmention.php',
        'lang' => 'en',
        'max_upload_mb' => 40,
        'data_dir' => __DIR__ . '/data',

        // Sign-in with OIDC (Kanidm or any OpenID Connect provider). Off until issuer, client id and an allow-list are set.
        'oidc_issuer' => '',
        'oidc_client_id' => '',
        'oidc_client_secret' => '',
        'oidc_scopes' => 'openid profile email',
        'oidc_allowed_emails' => [],
        'oidc_allowed_subjects' => [],
        'oidc_label' => 'Sign in with Kanidm',

        // Uploads: "local" keeps them in www/media; "s3" sends them to an S3-compatible bucket (Backblaze B2).
        'media_storage' => 'local',
        's3_endpoint' => 'https://s3.us-east-005.backblazeb2.com',
        's3_region' => 'us-east-005',
        's3_bucket' => 'lifeofpablo',
        's3_key_id' => '',
        's3_secret' => '',
        's3_prefix' => 'interactives',
        // The public address of the bucket (or the proxy in front of it), without the prefix.
        'media_url' => 'https://static.lifeofpablo.com',
    ];
    $file = __DIR__ . '/config.php';
    $cfg = array_replace($defaults, is_file($file) ? (array) require $file : []);
    // Every setting can also come from the environment: STUDIO_SITE_URL, STUDIO_S3_SECRET, and so on.
    foreach ($defaults as $key => $default) {
        $env = getenv('STUDIO_' . strtoupper($key));
        if ($env === false || trim($env) === '' || $key === 'nav') {
            continue;
        }
        $cfg[$key] = is_array($default) ? preg_split('/[\s,]+/', trim($env), -1, PREG_SPLIT_NO_EMPTY)
            : (is_int($default) ? (int) $env : trim($env));
    }
    $cfg['data_dir'] = rtrim($cfg['data_dir'], '/');
    // The Settings page wins over config.php, but not over the environment.
    $saved = read_json($cfg['data_dir'] . '/settings.json') ?? [];
    $cfg = array_replace($cfg, array_diff_key(array_intersect_key($saved, array_flip(SETTINGS_KEYS)), array_flip(locked_settings())));
    $cfg['site_url'] = rtrim($cfg['site_url'], '/') . '/';
    $cfg['oidc_issuer'] = rtrim($cfg['oidc_issuer'], '/');
    $cfg['oidc_allowed_emails'] = array_map('strtolower', (array) $cfg['oidc_allowed_emails']);
    return $cfg;
}

/** Settings the environment sets, which the Settings page can only show. */
function locked_settings(): array
{
    return array_values(array_filter(SETTINGS_KEYS, function ($k) {
        $v = getenv('STUDIO_' . strtoupper($k));
        return $k !== 'nav' && $v !== false && trim($v) !== '';
    }));
}

/** What the Settings page shows: editable values, which ones are locked, and how Studio is set up. */
function settings_view(): array
{
    $c = studio_config();
    $methods = login_methods();
    return [
        'values' => array_intersect_key($c, array_flip(SETTINGS_KEYS)),
        'locked' => locked_settings(),
        'info' => [
            'siteUrl' => $c['site_url'],
            'signIn' => array_map(fn($m) => $m === 'oidc' ? $c['oidc_label'] . ' (' . parse_url($c['oidc_issuer'], PHP_URL_HOST) . ')' : 'Password', $methods),
            'who' => (string) ($_SESSION['who'] ?? ''),
            'media' => media_driver() === 's3'
                ? 'Backblaze B2: ' . $c['s3_bucket'] . '/' . trim($c['s3_prefix'], '/') . '/, shown from ' . $c['media_url']
                : 'On this server, in www/media/',
            'maxUploadMb' => (int) $c['max_upload_mb'],
        ],
    ];
}

/** Validates and saves Settings page values. Returns a list of problems (empty when saved). */
function save_settings(array $in): array
{
    $locked = locked_settings();
    $url = fn($v) => $v === '' || (bool) preg_match('~^https?://[^\s"<>]+$~i', $v);
    $out = [];
    $problems = [];
    foreach (['site_name' => 80, 'author' => 80] as $k => $max) {
        if (array_key_exists($k, $in)) {
            $v = trim((string) $in[$k]);
            if ($k === 'site_name' && $v === '') {
                $problems[] = 'The site needs a name.';
            } elseif (mb_strlen($v) > $max) {
                $problems[] = "Keep the $k under $max characters.";
            }
            $out[$k] = $v;
        }
    }
    foreach (['avatar' => 'Photo', 'home' => 'Home page', 'webmention' => 'Webmention endpoint'] as $k => $label) {
        if (array_key_exists($k, $in)) {
            $v = trim((string) $in[$k]);
            if (!$url($v) || strlen($v) > 500) {
                $problems[] = "$label must be a full http(s):// address.";
            }
            $out[$k] = $v;
        }
    }
    if (array_key_exists('lang', $in)) {
        $v = trim((string) $in['lang']);
        if (!preg_match('/^[a-z]{2,3}(-[A-Za-z0-9]{2,8})?$/', $v)) {
            $problems[] = 'Language should be a code like en or es-MX.';
        }
        $out['lang'] = $v;
    }
    if (array_key_exists('nav', $in)) {
        $nav = [];
        foreach (array_slice((array) $in['nav'], 0, 8) as $item) {
            $label = trim((string) ($item[0] ?? ''));
            $href = trim((string) ($item[1] ?? ''));
            if ($label === '' && $href === '') {
                continue;
            }
            if ($label === '' || mb_strlen($label) > 30 || !($url($href) && $href !== '' || preg_match('~^/[^\s"<>]*$~', $href))) {
                $problems[] = 'Each menu link needs a short name and an address.';
                break;
            }
            $nav[] = [$label, $href];
        }
        $out['nav'] = $nav;
    }
    foreach ($locked as $k) {
        unset($out[$k]);
    }
    if ($problems) {
        return $problems;
    }
    $file = data_dir() . '/settings.json';
    write_json($file, array_replace(read_json($file) ?? [], $out));
    studio_config(true);
    return [];
}

/** The sign-in methods that are fully set up. */
function login_methods(): array
{
    $c = studio_config();
    $methods = [];
    if ($c['oidc_issuer'] !== '' && $c['oidc_client_id'] !== '' && ($c['oidc_allowed_emails'] || $c['oidc_allowed_subjects'])) {
        $methods[] = 'oidc';
    }
    if ($c['password_hash'] !== '') {
        $methods[] = 'password';
    }
    return $methods;
}

/** Studio's own public address, used for the OIDC redirect. Never taken from request headers. */
function studio_url(): string
{
    return studio_config()['site_url'] . 'studio/';
}

function media_driver(): string
{
    return studio_config()['media_storage'] === 's3' ? 's3' : 'local';
}

/** The settings the browser needs to render pages. Never includes the password hash. */
function public_config(): array
{
    $c = studio_config();
    return [
        'siteUrl' => rtrim($c['site_url'], '/') . '/',
        'siteName' => $c['site_name'],
        'author' => $c['author'],
        'avatar' => $c['avatar'],
        'home' => $c['home'],
        'nav' => $c['nav'],
        'webmention' => $c['webmention'],
        'lang' => $c['lang'],
        'maxUploadMb' => (int) $c['max_upload_mb'],
        'mediaStorage' => media_driver(),
        'who' => (string) ($_SESSION['who'] ?? ''),
    ];
}

function data_dir(string $sub = ''): string
{
    $dir = studio_config()['data_dir'] . ($sub !== '' ? '/' . $sub : '');
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException("Can't create $dir. Make it writable by PHP.");
    }
    return $dir;
}

function media_dir(): string
{
    $dir = WEB_ROOT . '/media';
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException("Can't create $dir. Make it writable by PHP.");
    }
    return $dir;
}

/* ---------- Sessions, sign-in, CSRF ---------- */

function is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
}

function start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $lifetime = 60 * 60 * 24 * 14;
    ini_set('session.gc_maxlifetime', (string) $lifetime);
    ini_set('session.use_strict_mode', '1');
    session_name('studio_sid');
    session_set_cookie_params([
        'lifetime' => $lifetime,
        'path' => '/',
        'httponly' => true,
        'samesite' => 'Lax', // Lax so the session survives the redirect back from the sign-in provider.
        'secure' => is_https(),
    ]);
    session_start();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
}

function is_authed(): bool
{
    return !empty($_SESSION['authed']);
}

function csrf_token(): string
{
    return (string) ($_SESSION['csrf'] ?? '');
}

function check_csrf(?string $sent): bool
{
    return is_string($sent) && $sent !== '' && hash_equals(csrf_token(), $sent);
}

function client_ip(): string
{
    return (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
}

/** Allows $max sign-in attempts per IP in $window seconds. */
function login_allowed(int $max = 8, int $window = 900): bool
{
    $file = data_dir() . '/logins.json';
    $fh = fopen($file, 'c+');
    flock($fh, LOCK_EX);
    $all = json_decode((string) stream_get_contents($fh), true) ?: [];
    $now = time();
    foreach ($all as $ip => $times) {
        $all[$ip] = array_values(array_filter($times, fn($t) => $t > $now - $window));
        if (!$all[$ip]) {
            unset($all[$ip]);
        }
    }
    $ip = client_ip();
    $ok = count($all[$ip] ?? []) < $max;
    if ($ok) {
        $all[$ip][] = $now;
    }
    ftruncate($fh, 0);
    rewind($fh);
    fwrite($fh, json_encode($all));
    flock($fh, LOCK_UN);
    fclose($fh);
    return $ok;
}

function e(?string $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/* ---------- JSON storage ---------- */

function read_json(string $file): ?array
{
    if (!is_file($file)) {
        return null;
    }
    $data = json_decode((string) file_get_contents($file), true);
    return is_array($data) ? $data : null;
}

function write_file_atomic(string $file, string $contents): void
{
    $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (file_put_contents($tmp, $contents, LOCK_EX) === false || !rename($tmp, $file)) {
        @unlink($tmp);
        throw new RuntimeException("Can't write " . basename($file) . '. Check that PHP can write to ' . dirname($file) . '.');
    }
}

function write_json(string $file, array $data): void
{
    write_file_atomic($file, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
}

function valid_id(mixed $id): bool
{
    return is_string($id) && preg_match('/^[a-z0-9]{12}$/', $id) === 1;
}

function new_id(): string
{
    return substr(bin2hex(random_bytes(8)), 0, 12);
}

function post_file(string $id): string
{
    return data_dir('posts') . "/$id.json";
}

function load_post(string $id): ?array
{
    return valid_id($id) ? read_json(post_file($id)) : null;
}

/**
 * Stories shipped in studio/seed/ (committed to git, unlike data/) are copied into data/posts once.
 * A story you later delete stays deleted, because data/seeded.json remembers what was imported.
 */
function import_seeds(): void
{
    $files = glob(__DIR__ . '/seed/*.json') ?: [];
    if (!$files) {
        return;
    }
    $listFile = data_dir() . '/seeded.json';
    $done = read_json($listFile) ?? [];
    $changed = false;
    foreach ($files as $file) {
        $post = read_json($file);
        $id = $post['id'] ?? null;
        if (!$post || !valid_id($id)) {
            continue;
        }
        if (in_array($id, $done, true)) {
            // Seeds imported before they had a date or the homepage setting: fill those in once,
            // without touching anything else.
            if (!in_array("$id:meta", $done, true)) {
                $current = read_json(post_file($id));
                if ($current) {
                    if (($current['date'] ?? '') === '' && ($post['date'] ?? '') !== '') {
                        $current['date'] = $post['date'];
                    }
                    if (!isset($current['unlisted']) && isset($post['unlisted'])) {
                        $current['unlisted'] = $post['unlisted'];
                    }
                    write_json(post_file($id), $current);
                }
                $done[] = "$id:meta";
                $changed = true;
            }
            continue;
        }
        if (!is_file(post_file($id))) {
            // Only claim a published page if it is really there and marked as this story's.
            $path = $post['published']['path'] ?? '';
            $marker = WEB_ROOT . '/' . $path . '/.studio-post';
            if ($path === '' || !is_file($marker) || trim((string) file_get_contents($marker)) !== $id) {
                $post['published'] = null;
            }
            write_json(post_file($id), $post);
        }
        $done[] = $id;
        $changed = true;
    }
    if ($changed) {
        write_json($listFile, $done);
    }
}

function all_posts(): array
{
    $posts = [];
    foreach (glob(data_dir('posts') . '/*.json') ?: [] as $file) {
        if ($p = read_json($file)) {
            $posts[] = $p;
        }
    }
    usort($posts, fn($a, $b) => strcmp($b['updated'] ?? '', $a['updated'] ?? ''));
    return $posts;
}

/** Keeps a snapshot of a post at most every 5 minutes, and the last 40 snapshots. */
function snapshot(array $post, bool $force = false): void
{
    $dir = data_dir('revisions/' . $post['id']);
    $files = glob("$dir/*.json") ?: [];
    sort($files);
    $last = $files ? (int) basename(end($files), '.json') : 0;
    if (!$force && time() - $last < 300) {
        return;
    }
    $file = "$dir/" . time() . '.json';
    write_json($file, $post);
    if (!in_array($file, $files, true)) {
        $files[] = $file;
    }
    foreach (array_slice($files, 0, max(0, count($files) - 40)) as $old) {
        @unlink($old);
    }
}

/* ---------- Published paths ---------- */

/** Returns an error message, or null when $path can be used for post $id. */
function path_problem(string $path, string $id): ?string
{
    if (!preg_match('~^[a-z0-9]+(?:-[a-z0-9]+)*(?:/[a-z0-9]+(?:-[a-z0-9]+)*){0,3}$~', $path)) {
        return 'Use lowercase letters, numbers and dashes, with up to 4 parts split by "/" (like blog/my-trip).';
    }
    if (in_array(explode('/', $path)[0], RESERVED_PATHS, true)) {
        return '"' . explode('/', $path)[0] . '" is reserved for the studio.';
    }
    $dir = WEB_ROOT . '/' . $path;
    $marker = "$dir/.studio-post";
    if (is_file($marker)) {
        return trim((string) file_get_contents($marker)) === $id ? null : 'Another studio post is already published there.';
    }
    if (is_file("$dir/index.html") || is_file("$dir/index.php")) {
        return 'A hand-made page already lives there, so the studio won\'t overwrite it.';
    }
    foreach (all_posts() as $p) {
        if ($p['id'] !== $id && ($p['published']['path'] ?? null) === $path) {
            return 'Another studio post is already published there.';
        }
    }
    return null;
}

function remove_published(string $path, string $id): void
{
    $dir = WEB_ROOT . '/' . $path;
    $marker = "$dir/.studio-post";
    if (!is_file($marker) || trim((string) file_get_contents($marker)) !== $id) {
        return;
    }
    @unlink("$dir/index.html");
    @unlink($marker);
    // Remove now-empty folders up to the web root.
    while ($dir !== WEB_ROOT && is_dir($dir) && count(scandir($dir)) === 2) {
        rmdir($dir);
        $dir = dirname($dir);
    }
}

/* ---------- Media: local folder or an S3 bucket (Backblaze B2) ---------- */

const MEDIA_TYPES = [
    'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp', 'image/avif' => 'avif',
    'video/mp4' => 'mp4', 'video/webm' => 'webm', 'video/quicktime' => 'mov',
    'audio/mpeg' => 'mp3', 'audio/mp4' => 'm4a', 'audio/x-m4a' => 'm4a', 'audio/ogg' => 'ogg', 'audio/wav' => 'wav', 'audio/x-wav' => 'wav',
];

function media_kind(string $name): string
{
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    return in_array($ext, ['mp4', 'webm', 'mov'], true) ? 'video' : (in_array($ext, ['mp3', 'm4a', 'ogg', 'wav'], true) ? 'audio' : 'image');
}

/** Facts about a local file: name, kind, size, and pixel size for images. */
function media_info(string $file, string $url): array
{
    $name = basename($file);
    $info = ['name' => $name, 'url' => $url, 'kind' => media_kind($name), 'size' => filesize($file), 'mtime' => time()];
    if ($info['kind'] === 'image' && ($dim = @getimagesize($file))) {
        $info['w'] = $dim[0];
        $info['h'] = $dim[1];
    }
    return $info;
}

function s3_client(): Studio\S3
{
    static $client = null;
    if ($client) {
        return $client;
    }
    require_once __DIR__ . '/inc/S3.php';
    $c = studio_config();
    if ($c['s3_key_id'] === '' || $c['s3_secret'] === '' || $c['s3_bucket'] === '' || $c['media_url'] === '') {
        throw new RuntimeException('media_storage is "s3", but the s3_key_id, s3_secret, s3_bucket or media_url setting is missing.');
    }
    return $client = new Studio\S3($c['s3_endpoint'], $c['s3_region'], $c['s3_bucket'], $c['s3_key_id'], $c['s3_secret']);
}

function s3_key(string $name): string
{
    $prefix = trim(studio_config()['s3_prefix'], '/');
    return ($prefix !== '' ? "$prefix/" : '') . $name;
}

/** Runs $fn on the bucket's file list (newest first) under a lock, and saves what it returns. */
function with_media_index(callable $fn): array
{
    $fh = fopen(data_dir() . '/media.json', 'c+');
    flock($fh, LOCK_EX);
    $items = json_decode((string) stream_get_contents($fh), true) ?: [];
    try {
        $items = $fn($items);
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, json_encode(array_values($items), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    } finally {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
    return $items;
}

/** Saves an uploaded temp file as $name and returns its media info. */
function store_upload(string $tmp, string $name, string $mime): array
{
    if (media_driver() === 's3') {
        $info = media_info($tmp, rtrim(studio_config()['media_url'], '/') . '/' . s3_key($name));
        $info['name'] = $name;
        $info['key'] = s3_key($name);
        s3_client()->putFile($info['key'], $tmp, $mime);
        with_media_index(function (array $items) use ($info) {
            array_unshift($items, $info);
            return $items;
        });
        return $info;
    }
    $dest = media_dir() . '/' . $name;
    if (!move_uploaded_file($tmp, $dest)) {
        throw new RuntimeException("Can't save the file. Check that PHP can write to www/media.");
    }
    chmod($dest, 0644);
    return media_info($dest, 'media/' . $name);
}

function list_media(): array
{
    if (media_driver() === 's3') {
        return with_media_index(fn(array $items) => $items);
    }
    $items = [];
    foreach (array_filter(glob(media_dir() . '/*') ?: [], 'is_file') as $file) {
        $items[] = ['mtime' => filemtime($file)] + media_info($file, 'media/' . basename($file));
    }
    usort($items, fn($a, $b) => $b['mtime'] <=> $a['mtime']);
    return $items;
}

function delete_media(string $name): void
{
    if (!preg_match('/^[a-z0-9-]+\.[a-z0-9]+$/', $name)) {
        throw new RuntimeException('That file does not exist.');
    }
    if (media_driver() === 's3') {
        with_media_index(function (array $items) use ($name) {
            foreach ($items as $i => $item) {
                if ($item['name'] === $name) {
                    s3_client()->delete($item['key'] ?? s3_key($name));
                    unset($items[$i]);
                    return $items;
                }
            }
            throw new RuntimeException('That file does not exist.');
        });
        return;
    }
    if (!is_file(media_dir() . "/$name")) {
        throw new RuntimeException('That file does not exist.');
    }
    unlink(media_dir() . "/$name");
}
