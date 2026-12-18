<?php
/**
 * LibrarianDB: config, sessions, sign-in and small helpers.
 * Everything is configured with LIBRARIAN_* environment variables (see README.md).
 */
declare(strict_types=1);

namespace Librarian;

function env(string $name, string $default = ''): string
{
    $v = getenv('LIBRARIAN_' . $name);
    $v = $v === false ? '' : trim($v);
    // A quoted value in docker-compose's list form ("- X=\"a\"") keeps its quotes; drop one matching pair.
    if (strlen($v) >= 2 && ($v[0] === '"' || $v[0] === "'") && $v[-1] === $v[0]) {
        $v = trim(substr($v, 1, -1));
    }
    return $v === '' ? $default : $v;
}

function env_list(string $name): array
{
    return array_values(array_filter(array_map('trim', preg_split('/[,\s]+/', env($name)) ?: [])));
}

function env_bool(string $name, bool $default = false): bool
{
    $v = strtolower(env($name));
    return $v === '' ? $default : in_array($v, ['1', 'true', 'yes', 'on'], true);
}

function config(): array
{
    static $c = null;
    return $c ??= [
        'url' => rtrim(env('URL', 'http://localhost:8080'), '/') . '/',
        'title' => env('TITLE', 'Library'),
        'cache_seconds' => (int) env('CACHE_SECONDS', '300'),
        'allow_edit' => env_bool('ALLOW_EDIT'),
        'facets' => env_list('FACETS'),
        'hidden' => array_map('strtolower', env_list('HIDDEN')),
        'openlibrary_covers' => env_bool('OPENLIBRARY_COVERS'),
        'trust_proxy' => env_bool('TRUST_PROXY'),
        'data_dir' => env('DATA_DIR', sys_get_temp_dir() . '/librariandb'),
        'password_hash' => env('PASSWORD_HASH'),
        'password' => env('PASSWORD'),
        'oidc_issuer' => rtrim(env('OIDC_ISSUER'), '/'),
        'oidc_client_id' => env('OIDC_CLIENT_ID'),
        'oidc_client_secret' => env('OIDC_CLIENT_SECRET'),
        'oidc_scopes' => env('OIDC_SCOPES', 'openid email profile'),
        'oidc_allowed_emails' => array_map('strtolower', env_list('OIDC_ALLOWED_EMAILS')),
        'oidc_allowed_subjects' => env_list('OIDC_ALLOWED_SUBJECTS'),
        'oidc_label' => env('OIDC_LABEL', 'Sign in with SSO'),
    ];
}

const LAYOUT_CHOICES = [
    'view' => ['grid', 'table'],
    'shape' => ['portrait', 'square', 'wide'],
    'size' => ['small', 'medium', 'large'],
    'fit' => ['cover', 'contain'],
];

/**
 * LIBRARIAN_LAYOUT: default display per collection, e.g. "vinyls=square; cds=square small; *=grid".
 * Rules are separated by ";" or ","; each is a tab name, a collection label or "*" for all,
 * "=", then words in any order (see LAYOUT_CHOICES). Words after a comma with no "=" belong
 * to the rule before them, so "vinyls=square, large" works too.
 * The Settings page overrides these per collection.
 */
function layout_rules(): array
{
    static $rules = null;
    if ($rules !== null) {
        return $rules;
    }
    $rules = [];
    foreach (preg_split('/[;,\n]+/', env('LAYOUT')) ?: [] as $chunk) {
        if (str_contains($chunk, '=')) {
            [$key, $chunk] = explode('=', $chunk, 2);
            $rules[] = [mb_strtolower(trim($key)), []];
        }
        if ($rules) {
            $last = array_key_last($rules);
            $rules[$last][1] = array_merge($rules[$last][1], preg_split('/\s+/', strtolower(trim($chunk)), -1, PREG_SPLIT_NO_EMPTY));
        }
    }
    return $rules;
}

function layout_for(array $col): array
{
    $layout = ['view' => null, 'shape' => 'portrait', 'size' => 'medium', 'fit' => 'cover'];
    $names = array_map('mb_strtolower', array_filter([$col['slug'], $col['label'], $col['tab'] ?? null, $col['group']]));
    foreach (layout_rules() as [$key, $words]) {
        if ($key !== '*' && !in_array($key, $names, true)) {
            continue;
        }
        foreach ($words as $w) {
            foreach (LAYOUT_CHOICES as $prop => $choices) {
                if (in_array($w, $choices, true)) {
                    $layout[$prop] = $w;
                }
            }
        }
    }
    foreach (LAYOUT_CHOICES as $prop => $choices) {
        $v = collection_settings($col)[$prop] ?? null;
        if (in_array($v, $choices, true)) {
            $layout[$prop] = $v;
        }
    }
    return $layout;
}

/** Settings saved from the Settings page, in the data volume (settings.json), keyed by collection. */
function settings(): array
{
    static $s = null;
    return $s ??= read_json(data_dir() . '/settings.json') ?? ['collections' => []];
}

function collection_settings(array $col): array
{
    return settings()['collections'][$col['slug']] ?? [];
}

function save_collection_settings(array $col, ?array $values): void
{
    $all = read_json(data_dir() . '/settings.json') ?? ['collections' => []];
    if ($values === null) {
        unset($all['collections'][$col['slug']]);
    } else {
        $all['collections'][$col['slug']] = $values;
    }
    write_json(data_dir() . '/settings.json', $all);
}

function password_enabled(): bool
{
    return config()['password_hash'] !== '' || config()['password'] !== '';
}

function oidc_enabled(): bool
{
    $c = config();
    return $c['oidc_issuer'] !== '' && $c['oidc_client_id'] !== ''
        && ($c['oidc_allowed_emails'] || $c['oidc_allowed_subjects']);
}

function check_password(string $given): bool
{
    $c = config();
    if ($c['password_hash'] !== '') {
        return password_verify($given, $c['password_hash']);
    }
    return $c['password'] !== '' && hash_equals($c['password'], $given);
}

function data_dir(string $sub = ''): string
{
    $dir = config()['data_dir'] . ($sub === '' ? '' : '/' . $sub);
    if (!is_dir($dir)) {
        mkdir($dir, 0700, true);
    }
    return $dir;
}

function read_json(string $file): ?array
{
    $raw = is_file($file) ? file_get_contents($file) : false;
    $doc = $raw === false ? null : json_decode($raw, true);
    return is_array($doc) ? $doc : null;
}

function write_json(string $file, array $doc): void
{
    $tmp = $file . '.' . bin2hex(random_bytes(4));
    file_put_contents($tmp, json_encode($doc, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    rename($tmp, $file);
}

function h(?string $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** A path inside the app, e.g. url('c/books') */
function url(string $path = '', array $query = []): string
{
    $q = http_build_query(array_filter($query, fn ($v) => $v !== '' && $v !== null && $v !== []));
    return parse_url(config()['url'], PHP_URL_PATH) . ltrim($path, '/') . ($q === '' ? '' : '?' . $q);
}

function redirect(string $to): never
{
    header('Location: ' . $to, true, 303);
    exit;
}

function client_ip(): string
{
    if (config()['trust_proxy'] && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        return trim(explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'])[0]);
    }
    return $_SERVER['REMOTE_ADDR'] ?? '';
}

function start_session(): void
{
    session_name('librarian');
    session_save_path(data_dir('sessions'));
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => parse_url(config()['url'], PHP_URL_PATH),
        'secure' => str_starts_with(config()['url'], 'https://'),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    ini_set('session.gc_maxlifetime', (string) (14 * 86400));
    session_start();
    $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
}

function sign_in(string $who): void
{
    session_regenerate_id(true);
    $_SESSION['who'] = $who;
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

function who(): ?string
{
    return $_SESSION['who'] ?? null;
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . h($_SESSION['csrf']) . '">';
}

function check_csrf(): void
{
    if (!hash_equals($_SESSION['csrf'] ?? '', (string) ($_POST['csrf'] ?? ''))) {
        http_response_code(400);
        exit('Your session expired. Go back and try again.');
    }
}

function flash(?string $msg = null): ?string
{
    if ($msg !== null) {
        $_SESSION['flash'] = $msg;
        return null;
    }
    $m = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $m;
}

/** Allows $max failed sign-ins per IP in $window seconds. Call with $failed=true to record one. */
function throttle(bool $failed = false, int $max = 10, int $window = 900): bool
{
    $file = data_dir('throttle') . '/' . hash('sha256', client_ip()) . '.json';
    $hits = array_filter(read_json($file) ?? [], fn ($t) => $t > time() - $window);
    if ($failed) {
        $hits[] = time();
        write_json($file, array_values($hits));
    }
    return count($hits) < $max;
}

/** HTTPS-only JSON over curl. Plain http is allowed only for localhost (local testing). */
function http_json(string $method, string $url, array $headers = [], ?string $body = null, ?string $basicAuth = null): array
{
    $local = in_array(parse_url($url, PHP_URL_HOST), ['localhost', '127.0.0.1', '::1'], true);
    if (!str_starts_with($url, 'https://') && !$local) {
        throw new \RuntimeException('Refusing a non-HTTPS request.');
    }
    $curl = curl_init($url);
    $opts = [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | ($local ? CURLPROTO_HTTP : 0),
        CURLOPT_HTTPHEADER => array_merge(['Accept: application/json'], $headers),
    ];
    if ($body !== null) {
        $opts[CURLOPT_POSTFIELDS] = $body;
    }
    if ($basicAuth !== null) {
        $opts[CURLOPT_USERPWD] = $basicAuth;
    }
    curl_setopt_array($curl, $opts);
    $raw = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $doc = is_string($raw) ? json_decode($raw, true) : null;
    if ($raw === false || $status >= 400 || !is_array($doc)) {
        $detail = is_array($doc) ? ($doc['error']['message'] ?? $doc['error_description'] ?? $doc['error'] ?? '') : '';
        throw new \RuntimeException(trim('HTTP ' . $status . ' from ' . parse_url($url, PHP_URL_HOST) . '. ' . (is_string($detail) ? $detail : '')));
    }
    return $doc;
}

function b64url(string $bytes): string
{
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}
