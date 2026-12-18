<?php
/** LibrarianDB front controller: every request comes here (see the Dockerfile's rewrite rule). */
declare(strict_types=1);

namespace Librarian;

require __DIR__ . '/../src/app.php';
require __DIR__ . '/../src/Jwt.php';
require __DIR__ . '/../src/Oidc.php';
require __DIR__ . '/../src/Sheets.php';
require __DIR__ . '/../src/Query.php';
require __DIR__ . '/../src/Export.php';
require __DIR__ . '/../src/users.php';
require __DIR__ . '/../src/views.php';
require __DIR__ . '/../src/pages.php';

header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; img-src https: data:; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");

$base = (string) parse_url(config()['url'], PHP_URL_PATH);
$path = '/' . trim(substr((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH), strlen(rtrim($base, '/'))), '/');
$post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';

if ($path === '/healthz') {
    exit('ok');
}
start_session();
if ($post) {
    check_csrf();
}

try {
    // Sign-in routes are the only ones open to everyone.
    if ($path === '/login') {
        if ($post && password_enabled()) {
            if (!throttle()) {
                flash('Too many attempts. Try again in a few minutes.');
            } elseif (check_password((string) ($_POST['password'] ?? ''))) {
                sign_in('password');
                record_sign_in('password', 'password');
                redirect(url());
            } else {
                throttle(true);
                flash('That password is not right.');
            }
            redirect(url('login'));
        }
        if (who()) {
            redirect(url());
        }
        login_page();
        exit;
    }
    if ($path === '/oidc/start' && oidc_enabled()) {
        redirect(Oidc::begin());
    }
    if ($path === '/oidc' && oidc_enabled()) {
        try {
            $profile = Oidc::finish($_GET);
            sign_in($profile['who']);
            record_sign_in($profile['who'], 'oidc', $profile);
            redirect(url());
        } catch (\RuntimeException $e) {
            error_log('librariandb oidc: ' . $e->getMessage());
            flash($e->getMessage());
            redirect(url('login'));
        }
    }
    if ($path === '/logout' && $post) {
        session_destroy();
        redirect(url('login'));
    }
    // Everything below needs a signed-in user. Nothing is public.
    if (!who()) {
        redirect(url('login'));
    }

    $cols = Sheets::collections();
    if ($path === '/') {
        if (count($cols) === 1) {
            redirect(url('c/' . array_key_first($cols)));
        }
        home_page($cols);
        exit;
    }
    if ($path === '/search') {
        global_search_page(trim((string) ($_GET['q'] ?? '')));
        exit;
    }
    if ($path === '/me') {
        if ($post) {
            $prefs = [];
            foreach (PREF_CHOICES as $k => $choices) {
                if (in_array($_POST[$k] ?? '', $choices, true)) {
                    $prefs[$k] = $_POST[$k];
                }
            }
            save_prefs($prefs);
            flash('Preferences saved.');
            redirect(url('me'));
        }
        profile_page();
        exit;
    }
    if (str_starts_with($path, '/admin')) {
        require_admin();
        if ($path === '/admin/reload' && $post) {
            Sheets::collections(true);
            foreach (Sheets::collections() as $c) {
                Sheets::forget($c);
            }
            flash('Every sheet will be read again from Google.');
            redirect(url('admin'));
        }
        if ($path === '/admin/export') {
            $tables = [];
            foreach ($cols as $c) {
                $d = Sheets::load($c);
                $tables[] = export_table($d, $d['rows'], true);
            }
            $format = (string) ($_GET['format'] ?? 'xlsx');
            Export::send(isset(Export::FORMATS[$format]) ? $format : 'xlsx', config()['title'], $tables);
        }
        if ($path === '/admin') {
            admin_page();
            exit;
        }
    }

    if (!preg_match('#^/c/([a-z0-9-]+)(?:/(new|refresh|settings|advanced|report|export|print|\d+)(?:/(edit))?)?$#', $path, $m) || !isset($cols[$m[1]])) {
        http_response_code(404);
        message_page('Not found', 'There is nothing here.');
        exit;
    }
    $col = $cols[$m[1]];
    $sub = $m[2] ?? '';
    $edit = ($m[3] ?? '') === 'edit';

    if ($sub === 'refresh' && $post) {
        Sheets::collections(true); // also picks up new or renamed tabs
        Sheets::load($col, true);
        flash('Reloaded from Google Sheets.');
        redirect(url('c/' . $col['slug']));
    }

    $data = Sheets::load($col);

    if ($sub === 'advanced') {
        advanced_page($col, $data);
        exit;
    }
    if ($sub === 'report') {
        report_page($col, $data, $_GET);
        exit;
    }
    if ($sub === 'print') {
        list_page($col, $data, $_GET, true);
        exit;
    }
    if ($sub === 'export') {
        $format = (string) ($_GET['format'] ?? 'csv');
        $r = Query::run($data, $_GET);
        Export::send(isset(Export::FORMATS[$format]) ? $format : 'csv', $data['title'], [export_table($data, $r['rows'], ($_GET['cols'] ?? '') === 'all')]);
    }
    if ($sub === 'settings') {
        require_admin();
        if ($post) {
            save_settings($col, $data);
        }
        settings_page($col, $data);
        exit;
    }

    if ($sub === 'new' || $edit) {
        if (!config()['allow_edit']) {
            http_response_code(403);
            message_page('Read only', 'Editing is turned off. Edit the Google Sheet instead.');
            exit;
        }
        $row = $sub === 'new' ? null : (int) $sub;
        if ($row !== null && !isset($data['rows'][$row])) {
            http_response_code(404);
            message_page('Not found', 'That row is not in the sheet any more.');
            exit;
        }
        if ($post) {
            save_item($col, $data, $row);
        }
        form_page($col, $data, $row);
        exit;
    }

    if ($sub !== '') {
        $row = (int) $sub;
        if (!isset($data['rows'][$row])) {
            http_response_code(404);
            message_page('Not found', 'That row is not in the sheet any more.');
            exit;
        }
        item_page($col, $data, $row, $_GET);
        exit;
    }

    list_page($col, $data, $_GET);
} catch (\RuntimeException $e) {
    error_log('librariandb: ' . $e->getMessage());
    http_response_code(502);
    message_page('Could not reach the sheet', $e->getMessage());
}

/** Writes a new or edited row, refusing if someone changed the sheet since the form was opened. */
function save_item(array $col, array $data, ?int $row): never
{
    $header = Sheets::row($col, $data['tab'], $data['header_row']);
    $current = $row === null ? [] : Sheets::row($col, $data['tab'], $row);
    if (!hash_equals(form_version($header, $current), (string) ($_POST['version'] ?? ''))) {
        Sheets::forget($col);
        flash('The sheet changed while you were editing (columns or this row). Your changes were not saved; here is the latest version.');
        redirect(url('c/' . $col['slug'] . '/' . ($row ?? 'new') . ($row ? '/edit' : '')));
    }
    $cells = array_pad($current, count($header), '');
    foreach ($header as $i => $name) {
        if (trim($name) !== '') {
            $cells[$i] = str_replace("\r\n", "\n", (string) ($_POST['f'][$i] ?? ''));
        }
    }
    if (!array_filter($cells, fn ($v) => trim($v) !== '')) {
        flash('Fill in at least one field.');
        redirect(url('c/' . $col['slug'] . '/new'));
    }
    $changes = [];
    foreach ($header as $i => $name) {
        $old = (string) ($current[$i] ?? '');
        if (trim($name) !== '' && $old !== $cells[$i]) {
            $changes[trim($name)] = [$old, $cells[$i]];
        }
    }
    $titleCol = $data['schema']['title'];
    $title = (string) ($cells[$titleCol] ?? '');
    if ($row === null) {
        Sheets::append($col, $data['tab'], $data['header_row'], $cells);
        log_activity($col, 'add', 0, $title, $changes);
        flash('Added.');
        redirect(url('c/' . $col['slug']));
    }
    if (!$changes) {
        flash('Nothing changed.');
        redirect(url('c/' . $col['slug'] . '/' . $row));
    }
    Sheets::update($col, $data['tab'], $row, $cells);
    log_activity($col, 'edit', $row, $title, $changes);
    flash('Saved.');
    redirect(url('c/' . $col['slug'] . '/' . $row));
}

function form_version(array $header, array $row): string
{
    return hash('sha256', json_encode([array_map('trim', $header), rtrim_cells($row)]));
}

function rtrim_cells(array $row): array
{
    while ($row && trim((string) end($row)) === '') {
        array_pop($row);
    }
    return array_map('strval', $row);
}

/** Saves the Settings form. Blank choices fall back to LIBRARIAN_LAYOUT and automatic detection. */
function save_settings(array $col, array $data): never
{
    if (isset($_POST['reset'])) {
        save_collection_settings($col, null);
        Sheets::forget($col);
        flash('Settings reset to the defaults.');
        redirect(url('c/' . $col['slug']));
    }
    $names = array_values(array_filter(array_map('trim', $data['header']), fn ($h) => $h !== ''));
    $pick = fn (string $key) => array_values(array_intersect($names, array_map('strval', (array) ($_POST[$key] ?? []))));
    $values = [];
    foreach (LAYOUT_CHOICES as $prop => $choices) {
        if (in_array($_POST[$prop] ?? '', $choices, true)) {
            $values[$prop] = $_POST[$prop];
        }
    }
    if (($_POST['facet_mode'] ?? 'auto') === 'manual') {
        $values['facets'] = $pick('facets');
    }
    if ($hidden = $pick('hidden')) {
        $values['hidden'] = $hidden;
    }
    save_collection_settings($col, $values ?: null);
    Sheets::forget($col); // filters and hidden columns are worked out when the sheet loads
    flash('Settings saved.');
    redirect(url('c/' . $col['slug']));
}
