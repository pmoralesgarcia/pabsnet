<?php
/** LibrarianDB front controller: every request comes here (see the Dockerfile's rewrite rule). */
declare(strict_types=1);

namespace Librarian;

require __DIR__ . '/../src/app.php';
require __DIR__ . '/../src/Jwt.php';
require __DIR__ . '/../src/Oidc.php';
require __DIR__ . '/../src/Sheets.php';
require __DIR__ . '/../src/views.php';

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
            sign_in(Oidc::finish($_GET));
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

    if (!preg_match('#^/c/([a-z0-9-]+)(?:/(new|refresh|\d+)(?:/(edit))?)?$#', $path, $m) || !isset($cols[$m[1]])) {
        http_response_code(404);
        message_page('Not found', 'There is nothing here.');
        exit;
    }
    $col = $cols[$m[1]];
    $sub = $m[2] ?? '';
    $edit = ($m[3] ?? '') === 'edit';

    if ($sub === 'refresh' && $post) {
        Sheets::load($col, true);
        flash('Reloaded from Google Sheets.');
        redirect(url('c/' . $col['slug']));
    }

    $data = Sheets::load($col);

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
        item_page($col, $data, $row);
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
    if ($row === null) {
        Sheets::append($col, $data['tab'], $data['header_row'], $cells);
        flash('Added.');
        redirect(url('c/' . $col['slug']));
    }
    Sheets::update($col, $data['tab'], $row, $cells);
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
