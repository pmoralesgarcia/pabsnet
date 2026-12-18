<?php
/**
 * People and history, kept in the data volume:
 *   users/<hash>.json   one per person who signed in: name, email, picture, preferences, sign-in times
 *   activity.jsonl      every add and edit made through the app, newest last
 */
declare(strict_types=1);

namespace Librarian;

const PREF_CHOICES = [
    'theme' => ['auto', 'light', 'dark'],
    'per_page' => ['30', '60', '120', '240'],
    'view' => ['auto', 'grid', 'table'],
];

function user_file(string $who): string
{
    return data_dir('users') . '/' . substr(hash('sha256', $who), 0, 32) . '.json';
}

function user(?string $who = null): array
{
    $who ??= who();
    if ($who === null) {
        return [];
    }
    static $cache = [];
    return $cache[$who] ??= (read_json(user_file($who)) ?? ['who' => $who]);
}

/** Records a sign-in, with what the sign-in told us about the person. */
function record_sign_in(string $who, string $method, array $profile = []): void
{
    $u = read_json(user_file($who)) ?? ['who' => $who, 'first_seen' => time(), 'sign_ins' => 0, 'prefs' => []];
    $u = array_merge($u, array_filter([
        'name' => $profile['name'] ?? null,
        'email' => $profile['email'] ?? null,
        'picture' => isset($profile['picture']) && str_starts_with((string) $profile['picture'], 'https://') ? $profile['picture'] : null,
    ]));
    $u['method'] = $method;
    $u['last_seen'] = time();
    $u['sign_ins'] = (int) ($u['sign_ins'] ?? 0) + 1;
    write_json(user_file($who), $u);
}

function save_prefs(array $prefs): void
{
    $u = read_json(user_file(who())) ?? ['who' => who(), 'first_seen' => time()];
    $u['prefs'] = $prefs;
    write_json(user_file(who()), $u);
}

function pref(string $key): string
{
    $v = (string) (user()['prefs'][$key] ?? '');
    return in_array($v, PREF_CHOICES[$key], true) ? $v : PREF_CHOICES[$key][0];
}

function all_users(): array
{
    $list = array_filter(array_map('Librarian\read_json', glob(data_dir('users') . '/*.json') ?: []));
    usort($list, fn ($a, $b) => ($b['last_seen'] ?? 0) <=> ($a['last_seen'] ?? 0));
    return $list;
}

/** How the person is shown: their name, else email, else "Password user". */
function display_name(?array $u = null): string
{
    $u ??= user();
    $who = (string) ($u['who'] ?? '');
    return (string) ($u['name'] ?? null ?: ($u['email'] ?? null) ?: ($who === 'password' ? 'Password user' : $who));
}

/**
 * LIBRARIAN_ADMINS: emails (or "password" for the password sign-in) who see the admin panel and Settings.
 * Not set: everyone who can sign in is an admin, which suits a one-person library.
 */
function is_admin(?string $who = null): bool
{
    $who ??= who();
    $admins = array_map('strtolower', env_list('ADMINS'));
    return $who !== null && (!$admins || in_array(strtolower($who), $admins, true));
}

function require_admin(): void
{
    if (!is_admin()) {
        http_response_code(403);
        message_page('Admins only', 'Ask the library\'s owner to add you to LIBRARIAN_ADMINS.');
        exit;
    }
}

/** Appends one change to the activity log. $changes: field => [old, new]. */
function log_activity(array $col, string $action, int $row, string $title, array $changes): void
{
    $line = json_encode([
        't' => time(), 'who' => who(), 'col' => $col['slug'], 'label' => $col['label'], 'action' => $action,
        'row' => $row, 'title' => $title,
        'changes' => array_map(fn ($c) => array_map(fn ($v) => mb_strimwidth((string) $v, 0, 200, '…'), $c), $changes),
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    file_put_contents(data_dir() . '/activity.jsonl', $line . "\n", FILE_APPEND | LOCK_EX);
}

/** The newest entries first, optionally only one person's. */
function activity(int $limit = 50, ?string $who = null): array
{
    $file = data_dir() . '/activity.jsonl';
    $lines = is_file($file) ? file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [];
    $out = [];
    for ($i = count($lines) - 1; $i >= 0 && count($out) < $limit; $i--) {
        $e = json_decode($lines[$i], true);
        if (is_array($e) && ($who === null || ($e['who'] ?? null) === $who)) {
            $out[] = $e;
        }
    }
    return $out;
}

function ago(int $t): string
{
    $d = time() - $t;
    return match (true) {
        $d < 60 => 'just now',
        $d < 3600 => intdiv($d, 60) . ' min ago',
        $d < 86400 => intdiv($d, 3600) . ' h ago',
        $d < 86400 * 30 => intdiv($d, 86400) . ' d ago',
        default => date('M j, Y', $t),
    };
}
