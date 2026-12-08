<?php
/**
 * Studio: shared helpers for the interactive-post CMS.
 * Config, sign-in, CSRF, and JSON storage for posts, revisions and media.
 */
declare(strict_types=1);

define('STUDIO_DIR', __DIR__);
define('WEB_ROOT', dirname(__DIR__));
const RESERVED_PATHS = ['studio', 'assets', 'media', 'api'];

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
        // Videos are converted to MP4 (H.264 + AAC) after upload, so they can be bigger.
        'max_video_mb' => 600,
        // Photos are scaled down to this many pixels on their longest side and saved at this JPEG quality.
        'image_max_px' => 2400,
        'image_quality' => 82,
        // Converted videos are at most this many pixels on their longest side (1920 = 1080p).
        'video_max_px' => 1920,
        'ffmpeg' => 'ffmpeg',
        'php_cli' => 'php',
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
        'maxVideoMb' => (int) $c['max_video_mb'],
        'imageMaxPx' => (int) $c['image_max_px'],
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

/**
 * A harmless cookie that only says "this browser signed in to Studio", so published pages know
 * it's worth asking whether to show an Edit button. It grants nothing; the session cookie does that.
 */
function studio_hint(bool $on): void
{
    if ($on === isset($_COOKIE['studio_hint'])) {
        return;
    }
    setcookie('studio_hint', $on ? '1' : '', [
        'expires' => $on ? time() + 60 * 60 * 24 * 14 : time() - 3600,
        'path' => '/', 'samesite' => 'Lax', 'secure' => is_https(), 'httponly' => false,
    ]);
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
/* ---------- Visibility ---------- */
// public: listed on the homepage, in the feed, sitemap and API, and open to search engines.
// unlisted: anyone with the link can read it, but it isn't listed anywhere and asks search engines to skip it.
// private: kept outside the web folder (data/private) and shown by index.php only to you when signed in,
//          or to someone holding one of the story's private links (?key=...).

function post_visibility(array $post): string
{
    $v = $post['visibility'] ?? 'public';
    return in_array($v, ['public', 'unlisted', 'private'], true) ? $v : 'public';
}

/** Where a story's published page lives: the web folder, or data/private for private stories. */
function publish_root(bool $private): string
{
    return $private ? data_dir('private') : WEB_ROOT;
}

/** The private story published at $path, as [id, html file], or null. */
function private_page(string $path): ?array
{
    if (!preg_match('~^[a-z0-9]+(?:-[a-z0-9]+)*(?:/[a-z0-9]+(?:-[a-z0-9]+)*){0,3}$~', $path)) {
        return null;
    }
    $dir = data_dir('private') . "/$path";
    $id = is_file("$dir/.studio-post") ? trim((string) file_get_contents("$dir/.studio-post")) : '';
    return valid_id($id) && is_file("$dir/index.html") ? ['id' => $id, 'file' => "$dir/index.html"] : null;
}

/** True when $key is one of the story's private links. */
function share_key_ok(array $post, string $key): bool
{
    if (strlen($key) < 16) {
        return false;
    }
    foreach ($post['shareKeys'] ?? [] as $k) {
        if (hash_equals((string) ($k['key'] ?? ''), $key)) {
            return true;
        }
    }
    return false;
}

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
    $privateMarker = data_dir('private') . "/$path/.studio-post";
    if (is_file($privateMarker) && trim((string) file_get_contents($privateMarker)) !== $id) {
        return 'Another studio post is already published there.';
    }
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

/** Takes a story's page down from the web folder and the private folder (wherever it is). */
function remove_published(string $path, string $id, ?string $onlyRoot = null): void
{
    foreach ($onlyRoot ? [$onlyRoot] : [WEB_ROOT, data_dir('private')] as $root) {
        $dir = $root . '/' . $path;
        $marker = "$dir/.studio-post";
        if (!is_file($marker) || trim((string) file_get_contents($marker)) !== $id) {
            continue;
        }
        @unlink("$dir/index.html");
        @unlink($marker);
        // Remove now-empty folders up to the root.
        while ($dir !== $root && is_dir($dir) && count(scandir($dir)) === 2) {
            rmdir($dir);
            $dir = dirname($dir);
        }
    }
}

/**
 * Writes a story's page where its visibility says, and takes down any copy elsewhere.
 * Also keeps a copy of the story as published, for the public API.
 */
function write_published(array $post, string $html): void
{
    $path = $post['path'];
    $private = post_visibility($post) === 'private';
    $root = publish_root($private);
    $dir = "$root/$path";
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException("Can't create the folder $path. Check that PHP can write to " . ($private ? 'studio/data.' : 'the web root.'));
    }
    write_file_atomic("$dir/.studio-post", $post['id']);
    write_file_atomic("$dir/index.html", $html);
    remove_published($path, $post['id'], publish_root(!$private)); // A public page that just went private, or the reverse.
    $copy = $post;
    unset($copy['shareKeys']);
    write_json(data_dir('published') . "/{$post['id']}.json", $copy);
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
    if (!(is_uploaded_file($tmp) ? move_uploaded_file($tmp, $dest) : rename($tmp, $dest))) {
        throw new RuntimeException("Can't save the file. Check that PHP can write to www/media.");
    }
    chmod($dest, 0644);
    return media_info($dest, 'media/' . $name);
}

function list_media(): array
{
    // Videos still converting (or that failed) are listed first.
    $pending = array_map(fn($j) => ['name' => $j['name'], 'url' => $j['url'], 'kind' => 'video', 'size' => $j['srcSize'] ?? 0, 'mtime' => $j['created'], 'processing' => $j['status'] === 'processing', 'error' => $j['error'] ?? null, 'job' => $j['id']],
        array_values(array_filter(video_jobs(), fn($j) => $j['status'] !== 'ready')));
    if (media_driver() === 's3') {
        return array_merge($pending, with_media_index(fn(array $items) => $items));
    }
    $items = [];
    foreach (array_filter(glob(media_dir() . '/*') ?: [], fn($f) => is_file($f) && !preg_match('/-w\d{3,5}-\d{3,4}\.(jpg|png|webp)$/', $f)) as $file) {
        $items[] = ['mtime' => filemtime($file)] + media_info($file, 'media/' . basename($file));
    }
    usort($items, fn($a, $b) => $b['mtime'] <=> $a['mtime']);
    return array_merge($pending, $items);
}

/** The public address a media file will have, whichever storage is in use. */
function media_url_for(string $name): string
{
    return media_driver() === 's3' ? rtrim(studio_config()['media_url'], '/') . '/' . s3_key($name) : 'media/' . $name;
}

/* ---------- Making uploads lighter ---------- */

/**
 * Scales a photo down to image_max_px, turns it upright, and saves it again without its metadata
 * (which also drops GPS location). Returns [path, mime, ext] of the new file, or null to keep the original.
 * GIFs (which may be animated) and AVIF are left alone.
 */
function optimize_image(string $path, string $mime): ?array
{
    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true) || !function_exists('imagecreatefromstring')) {
        return null;
    }
    $c = studio_config();
    $dim = @getimagesize($path);
    if (!$dim || $dim[0] * $dim[1] > 60_000_000) {
        return null; // Too big to open safely; keep the original.
    }
    @ini_set('memory_limit', '768M');
    $img = @imagecreatefromstring((string) file_get_contents($path));
    if (!$img) {
        return null;
    }
    // Phones save photos sideways and mark which way is up. Turn the pixels instead.
    if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
        $o = (int) (@exif_read_data($path)['Orientation'] ?? 1);
        $img = match ($o) {
            3 => imagerotate($img, 180, 0),
            6 => imagerotate($img, -90, 0),
            8 => imagerotate($img, 90, 0),
            default => $img,
        };
    }
    [$w, $h] = [imagesx($img), imagesy($img)];
    $max = max(400, (int) $c['image_max_px']);
    if (max($w, $h) > $max) {
        $scale = $max / max($w, $h);
        [$nw, $nh] = [max(1, (int) round($w * $scale)), max(1, (int) round($h * $scale))];
        $small = imagecreatetruecolor($nw, $nh);
        imagealphablending($small, false);
        imagesavealpha($small, true);
        imagefill($small, 0, 0, imagecolorallocatealpha($small, 0, 0, 0, 127));
        imagecopyresampled($small, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);
        $img = $small;
    }
    $alpha = $mime !== 'image/jpeg' && image_has_alpha($img);
    $q = max(40, min(95, (int) $c['image_quality']));
    // Photos saved as PNG are much smaller as JPEG; PNGs with see-through parts stay PNG.
    $result = $mime === 'image/webp' ? ['mime' => 'image/webp', 'ext' => 'webp'] : ($alpha ? ['mime' => 'image/png', 'ext' => 'png'] : ['mime' => 'image/jpeg', 'ext' => 'jpg']);
    $save = function (GdImage $im) use ($result, $q): ?string {
        $out = tempnam(sys_get_temp_dir(), 'studio');
        if ($result['ext'] === 'jpg') {
            imageinterlace($im, true);
            $ok = imagejpeg($im, $out, $q);
        } else {
            imagesavealpha($im, true);
            $ok = $result['ext'] === 'webp' ? imagewebp($im, $out, $q) : imagepng($im, $out, 9);
        }
        if (!$ok || !filesize($out)) {
            @unlink($out);
            return null;
        }
        return $out;
    };
    $out = $save($img);
    if ($out === null) {
        return null;
    }
    // Smaller copies for phones and narrow layouts (see image_widths()).
    $result['w'] = imagesx($img);
    $result['variants'] = [];
    foreach (image_widths($result['w']) as $vw) {
        $vh = max(1, (int) round(imagesy($img) * $vw / $result['w']));
        $small = imagecreatetruecolor($vw, $vh);
        imagealphablending($small, false);
        imagesavealpha($small, true);
        imagecopyresampled($small, $img, 0, 0, 0, 0, $vw, $vh, imagesx($img), imagesy($img));
        if ($file = $save($small)) {
            $result['variants'][$vw] = $file;
        }
    }
    // Keep the new file when it's smaller, or when it fixed the size or orientation, or dropped a JPEG's metadata.
    $changed = imagesx($img) !== $dim[0] || imagesy($img) !== $dim[1] || $mime === 'image/jpeg';
    if (filesize($out) >= filesize($path) && !$changed && !$result['variants']) {
        @unlink($out);
        return null;
    }
    return ['path' => $out] + $result;
}

/**
 * The smaller widths saved next to a photo that is $w pixels wide. Keep in step with
 * imageWidths() in app/blocks.js, which builds srcset from the "-w<width>" in the file name.
 */
function image_widths(int $w): array
{
    return array_values(array_filter([800, 1600], fn($v) => $w >= $v * 1.25));
}

/** Stores a smaller copy of a photo without listing it in the media library. */
function store_variant(string $tmp, string $name, string $mime): void
{
    if (media_driver() === 's3') {
        s3_client()->putFile(s3_key($name), $tmp, $mime);
        @unlink($tmp);
        return;
    }
    $dest = media_dir() . '/' . $name;
    if (!rename($tmp, $dest)) {
        throw new RuntimeException("Can't save the file. Check that PHP can write to www/media.");
    }
    chmod($dest, 0644);
}

/** Names of the smaller copies saved for a photo, from the "-w<width>" in its name. */
function variant_names(string $name): array
{
    if (!preg_match('/^(.+-w(\d{3,5}))\.(jpg|png|webp)$/', $name, $m)) {
        return [];
    }
    return array_map(fn($vw) => "{$m[1]}-$vw.{$m[3]}", image_widths((int) $m[2]));
}

function image_has_alpha(GdImage $img): bool
{
    if (!imageistruecolor($img)) {
        return imagecolortransparent($img) >= 0;
    }
    [$w, $h] = [imagesx($img), imagesy($img)];
    $step = max(1, (int) floor(min($w, $h) / 60));
    for ($y = 0; $y < $h; $y += $step) {
        for ($x = 0; $x < $w; $x += $step) {
            if (((imagecolorat($img, $x, $y) >> 24) & 0x7F) > 0) {
                return true;
            }
        }
    }
    return false;
}

/* ---------- Video conversion ---------- */
// Uploaded videos are converted to MP4 (H.264 video, AAC sound), which every browser plays, by
// bin/transcode.php running in the background. A job file in data/videos tracks each one.

function ffmpeg_available(): bool
{
    static $ok = null;
    if ($ok === null) {
        $out = [];
        $code = 1;
        if (function_exists('exec')) {
            @exec(escapeshellarg(studio_config()['ffmpeg']) . ' -hide_banner -version 2>&1', $out, $code);
        }
        $ok = $code === 0;
    }
    return $ok;
}

function video_jobs(): array
{
    $jobs = [];
    foreach (glob(data_dir('videos') . '/*.json') ?: [] as $file) {
        $job = read_json($file);
        if (!$job) {
            continue;
        }
        // Forget finished jobs after a day, and give up on any that stalled for six hours.
        if ($job['status'] !== 'processing' && time() - (int) ($job['updated'] ?? $job['created']) > 86400) {
            @unlink($file);
            continue;
        }
        if ($job['status'] === 'processing' && time() - (int) $job['created'] > 21600) {
            $job = ['status' => 'failed', 'error' => 'The conversion stopped. Try uploading the video again.', 'updated' => time()] + $job;
            write_json($file, $job);
        }
        $jobs[] = $job;
    }
    usort($jobs, fn($a, $b) => $b['created'] <=> $a['created']);
    return $jobs;
}

/** Saves the uploaded video and starts converting it. Returns media info for the MP4 it will become. */
function start_video_job(string $tmp, string $base, int $size): array
{
    $id = bin2hex(random_bytes(8));
    $dir = data_dir('videos');
    $src = "$dir/$id.src";
    if (!(is_uploaded_file($tmp) ? move_uploaded_file($tmp, $src) : rename($tmp, $src))) {
        throw new RuntimeException("Can't save the video. Check that PHP can write to studio/data.");
    }
    $name = "$base.mp4";
    $job = [
        'id' => $id, 'name' => $name, 'url' => media_url_for($name),
        'poster' => "$base-poster.jpg", 'posterUrl' => media_url_for("$base-poster.jpg"),
        'status' => 'processing', 'srcSize' => $size, 'created' => time(), 'updated' => time(),
    ];
    write_json("$dir/$id.json", $job);
    $c = studio_config();
    $cmd = sprintf(
        '%s %s %s > %s 2>&1 &',
        escapeshellarg($c['php_cli']),
        escapeshellarg(__DIR__ . '/bin/transcode.php'),
        escapeshellarg($id),
        escapeshellarg("$dir/$id.log")
    );
    exec('nice -n 10 ' . $cmd);
    return ['name' => $name, 'url' => $job['url'], 'kind' => 'video', 'size' => $size, 'mtime' => time(), 'processing' => true, 'job' => $id, 'posterUrl' => $job['posterUrl']];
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
                    foreach (variant_names($name) as $v) {
                        s3_client()->delete(s3_key($v));
                    }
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
    foreach (variant_names($name) as $v) {
        @unlink(media_dir() . "/$v");
    }
}

/* ---------- API keys for Live data ----------
   Kept in data/secrets.json (never served, never sent to the browser). Each key only goes to its own
   host, so a story can't send it anywhere else, even through a redirect. */

function secrets_file(): string
{
    return data_dir() . '/secrets.json';
}

function secrets_all(): array
{
    return read_json(secrets_file()) ?? [];
}

/** What the editor may see: everything but the key itself. */
function secrets_view(): array
{
    return array_map(fn($s) => [
        'id' => $s['id'], 'name' => $s['name'], 'host' => $s['host'], 'mode' => $s['mode'], 'field' => $s['field'],
        'hint' => '••••' . mb_substr($s['value'], -4),
    ], secrets_all());
}

function secret_add(array $in): ?string
{
    $name = trim(mb_substr((string) ($in['name'] ?? ''), 0, 60));
    $host = strtolower(trim((string) ($in['host'] ?? '')));
    $host = (string) (parse_url(str_contains($host, '://') ? $host : "https://$host", PHP_URL_HOST) ?? '');
    $mode = ($in['mode'] ?? '') === 'query' ? 'query' : 'header';
    $field = trim((string) ($in['field'] ?? ''));
    $format = trim((string) ($in['format'] ?? '{key}')) ?: '{key}';
    $value = trim((string) ($in['value'] ?? ''));
    if ($name === '' || $value === '') {
        return 'Give the key a name and paste the key.';
    }
    if (!preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/', $host)) {
        return 'Enter the API’s host, like api.example.com.';
    }
    if (!preg_match('/^[A-Za-z0-9_.-]{1,60}$/', $field)) {
        return $mode === 'header' ? 'Enter the header name, like Authorization or X-API-Key.' : 'Enter the query parameter name, like api_key.';
    }
    if ($mode === 'header' && !str_contains($format, '{key}')) {
        return 'The header value needs {key} where the key goes, like Bearer {key}.';
    }
    if (strlen($value) > 4000 || preg_match('/[\r\n]/', $value . $format)) {
        return 'That key looks wrong. Paste it on one line.';
    }
    $all = secrets_all();
    $all[] = ['id' => bin2hex(random_bytes(6)), 'name' => $name, 'host' => $host, 'mode' => $mode, 'field' => $field, 'format' => $mode === 'header' ? $format : '{key}', 'value' => $value, 'created' => gmdate('c')];
    write_json(secrets_file(), $all);
    @chmod(secrets_file(), 0600);
    return null;
}

function secret_delete(string $id): void
{
    write_json(secrets_file(), array_values(array_filter(secrets_all(), fn($s) => $s['id'] !== $id)));
}

/**
 * Fetches JSON for a Live data block, adding the chosen API key (by id) on the server.
 * The key only goes to the host it was saved for.
 */
function fetch_live_data(string $url, string $secretId = ''): mixed
{
    require_once __DIR__ . '/inc/Fetch.php';
    if ($secretId === '') {
        return Studio\Fetch::json($url);
    }
    $secret = null;
    foreach (secrets_all() as $s) {
        if ($s['id'] === $secretId) {
            $secret = $s;
        }
    }
    if (!$secret) {
        throw new RuntimeException('That API key was removed. Choose another in the block, or none.');
    }
    $host = strtolower((string) parse_url($url, PHP_URL_HOST));
    if ($host !== $secret['host']) {
        throw new RuntimeException("The key “{$secret['name']}” only works with {$secret['host']}.");
    }
    $headers = [];
    if ($secret['mode'] === 'query') {
        $url .= (str_contains($url, '?') ? '&' : '?') . rawurlencode($secret['field']) . '=' . rawurlencode($secret['value']);
    } else {
        $headers[] = $secret['field'] . ': ' . str_replace('{key}', $secret['value'], $secret['format']);
    }
    return Studio\Fetch::json($url, $headers, $secret['host']);
}

/**
 * Builds a story's published page on the server with Node.js (bin/render.mjs), the same renderer
 * the editor uses. Returns the HTML, or null if Node isn't there or the build failed.
 */
function render_page_with_node(array $post): ?string
{
    $node = getenv('STUDIO_NODE') ?: 'node';
    $site = tempnam(sys_get_temp_dir(), 'site');
    $file = tempnam(sys_get_temp_dir(), 'post');
    $cfg = public_config();
    $cfg['who'] = '';
    file_put_contents($site, json_encode($cfg, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    file_put_contents($file, json_encode($post, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    $html = (string) shell_exec(escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/bin/render.mjs') . ' ' . escapeshellarg($file) . ' ' . escapeshellarg($site) . ' 2>/dev/null');
    @unlink($site);
    @unlink($file);
    return stripos($html, '<!doctype html') === 0 ? $html : null;
}

/** Replaces any string in $data that exactly matches a key of $map. Returns how many it changed. */
function replace_values(mixed &$data, array $map): int
{
    if (is_string($data)) {
        if (isset($map[$data])) {
            $data = $map[$data];
            return 1;
        }
        return 0;
    }
    $n = 0;
    if (is_array($data)) {
        foreach ($data as &$v) {
            $n += replace_values($v, $map);
        }
    }
    return $n;
}
