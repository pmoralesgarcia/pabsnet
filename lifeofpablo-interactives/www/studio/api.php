<?php
/** Studio JSON API. Every call needs a signed-in session; every POST also needs the CSRF header. */
declare(strict_types=1);

require __DIR__ . '/lib.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function reply(array $data, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function fail(string $message, int $status = 400, array $extra = []): never
{
    reply(['error' => $message] + $extra, $status);
}

function body(): array
{
    static $body = null;
    if ($body === null) {
        $body = json_decode((string) file_get_contents('php://input'), true);
        $body = is_array($body) ? $body : [];
    }
    return $body;
}

function require_post(): array
{
    $id = body()['id'] ?? '';
    $post = valid_id($id) ? load_post($id) : null;
    if (!$post) {
        fail('That post does not exist.', 404);
    }
    return $post;
}

function summary(array $p): array
{
    return [
        'id' => $p['id'],
        'title' => $p['title'] ?? '',
        'path' => $p['path'] ?? '',
        'description' => $p['description'] ?? '',
        'cover' => $p['cover'] ?? '',
        'thumb' => $p['thumb'] ?? '',
        'updated' => $p['updated'] ?? '',
        'created' => $p['created'] ?? '',
        'rev' => $p['rev'] ?? 0,
        'blocks' => count($p['blocks'] ?? []),
        'published' => $p['published'] ?? null,
    ];
}

start_session();
if (!is_authed()) {
    fail('Please sign in again.', 401);
}
$method = $_SERVER['REQUEST_METHOD'];
$action = (string) ($_GET['action'] ?? '');
if ($method === 'POST' && !check_csrf($_SERVER['HTTP_X_CSRF'] ?? null)) {
    fail('Your session expired. Reload the page.', 403);
}
session_write_close(); // Don't block parallel requests on the session lock.
import_seeds();

try {
    match ("$method $action") {
        'GET bootstrap' => reply(['config' => public_config()]),

        'GET list' => reply(['posts' => array_map('summary', all_posts())]),

        'GET get' => (function () {
            $post = load_post((string) ($_GET['id'] ?? ''));
            $post ? reply(['post' => $post]) : fail('That post does not exist.', 404);
        })(),

        'POST create' => (function () {
            $in = body()['post'] ?? [];
            $now = gmdate('c');
            $post = (is_array($in) ? $in : []) + ['title' => 'Untitled story', 'blocks' => []];
            $post['id'] = new_id();
            $post['rev'] = 1;
            $post['created'] = $post['updated'] = $now;
            $post['published'] = null;
            $post['path'] = '';
            write_json(post_file($post['id']), $post);
            reply(['post' => $post]);
        })(),

        'POST save' => (function () {
            $in = body()['post'] ?? null;
            if (!is_array($in) || !valid_id($in['id'] ?? null)) {
                fail('Nothing to save.');
            }
            $file = post_file($in['id']);
            if (!is_file($file)) {
                fail('That post does not exist.', 404);
            }
            $fh = fopen($file, 'r+');
            flock($fh, LOCK_EX);
            $current = json_decode((string) stream_get_contents($fh), true);
            if (!is_array($current)) {
                flock($fh, LOCK_UN);
                fail('That post does not exist.', 404);
            }
            if ((int) (body()['rev'] ?? -1) !== (int) $current['rev']) {
                flock($fh, LOCK_UN);
                fail('This post was changed in another tab or window.', 409, ['post' => $current]);
            }
            $post = $in;
            foreach (['id', 'created', 'published', 'shareKeys'] as $k) {
                $post[$k] = $current[$k] ?? null;
            }
            $post['rev'] = (int) $current['rev'] + 1;
            $post['updated'] = gmdate('c');
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, json_encode($post, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            fflush($fh);
            flock($fh, LOCK_UN);
            fclose($fh);
            snapshot($post);
            reply(['rev' => $post['rev'], 'updated' => $post['updated']]);
        })(),

        'POST duplicate' => (function () {
            $post = require_post();
            $post['id'] = new_id();
            $post['title'] = trim(($post['title'] ?? '') . ' (copy)');
            $post['path'] = '';
            $post['rev'] = 1;
            $post['created'] = $post['updated'] = gmdate('c');
            $post['published'] = null;
            write_json(post_file($post['id']), $post);
            reply(['post' => summary($post)]);
        })(),

        'POST delete' => (function () {
            $post = require_post();
            if (!empty($post['published']['path'])) {
                remove_published($post['published']['path'], $post['id']);
            }
            @unlink(data_dir('published') . "/{$post['id']}.json");
            snapshot($post, true); // The revisions folder keeps a copy, in case.
            unlink(post_file($post['id']));
            reply(['ok' => true]);
        })(),

        'GET revisions' => (function () {
            $id = (string) ($_GET['id'] ?? '');
            if (!valid_id($id)) {
                fail('Bad id.');
            }
            $files = glob(data_dir("revisions/$id") . '/*.json') ?: [];
            rsort($files);
            reply(['revisions' => array_map(function ($f) {
                $p = read_json($f) ?? [];
                return ['ts' => (int) basename($f, '.json'), 'title' => $p['title'] ?? '', 'blocks' => count($p['blocks'] ?? [])];
            }, $files)]);
        })(),

        'GET revision' => (function () {
            $id = (string) ($_GET['id'] ?? '');
            $ts = (string) ($_GET['ts'] ?? '');
            if (!valid_id($id) || !ctype_digit($ts)) {
                fail('Bad revision.');
            }
            $post = read_json(data_dir("revisions/$id") . "/$ts.json");
            $post ? reply(['post' => $post]) : fail('That revision is gone.', 404);
        })(),

        'GET check_path' => (function () {
            $problem = path_problem((string) ($_GET['path'] ?? ''), (string) ($_GET['id'] ?? ''));
            reply(['ok' => $problem === null, 'problem' => $problem]);
        })(),

        'POST publish' => (function () {
            $post = require_post();
            $html = body()['html'] ?? null;
            $path = $post['path'] ?? '';
            if ((int) (body()['rev'] ?? -1) !== (int) $post['rev']) {
                fail('Save your changes before publishing.', 409);
            }
            if (!is_string($html) || strlen($html) > 8_000_000 || stripos($html, '<!doctype html') !== 0) {
                fail('The page could not be built.');
            }
            if ($path === '') {
                fail('Choose a web address in Post settings first.');
            }
            if ($problem = path_problem($path, $post['id'])) {
                fail($problem);
            }
            write_published($post, $html);
            $old = $post['published']['path'] ?? null;
            if ($old && $old !== $path) {
                remove_published($old, $post['id']);
            }
            $post['published'] = ['path' => $path, 'at' => gmdate('c'), 'rev' => $post['rev'], 'visibility' => post_visibility($post)];
            write_json(post_file($post['id']), $post);
            snapshot($post, true);
            reply(['published' => $post['published']]);
        })(),

        'POST unpublish' => (function () {
            $post = require_post();
            if (!empty($post['published']['path'])) {
                remove_published($post['published']['path'], $post['id']);
            }
            @unlink(data_dir('published') . "/{$post['id']}.json");
            $post['published'] = null;
            write_json(post_file($post['id']), $post);
            reply(['ok' => true]);
        })(),

        'POST fetch_data' => (function () {
            $url = trim((string) (body()['url'] ?? ''));
            if ($url === '' || strlen($url) > 2000) {
                fail('Paste the address of a JSON API first.');
            }
            try {
                reply(['data' => fetch_live_data($url, (string) (body()['secret'] ?? '')), 'at' => gmdate('c')]);
            } catch (RuntimeException $e) {
                fail($e->getMessage(), 422);
            }
        })(),

        // Private links for private stories: /path/?key=...
        'POST share_key' => (function () {
            $post = require_post();
            $label = trim(mb_substr((string) (body()['label'] ?? ''), 0, 60)) ?: 'Private link';
            $keys = $post['shareKeys'] ?? [];
            if (count($keys) >= 50) {
                fail('That story already has 50 private links. Remove some first.');
            }
            $keys[] = ['key' => rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '='), 'label' => $label, 'created' => gmdate('c')];
            $post['shareKeys'] = $keys;
            write_json(post_file($post['id']), $post);
            reply(['shareKeys' => $keys]);
        })(),

        'POST share_revoke' => (function () {
            $post = require_post();
            $key = (string) (body()['key'] ?? '');
            $post['shareKeys'] = array_values(array_filter($post['shareKeys'] ?? [], fn($k) => !hash_equals((string) $k['key'], $key)));
            write_json(post_file($post['id']), $post);
            reply(['shareKeys' => $post['shareKeys']]);
        })(),

        // API keys for Live data. Values never leave the server.
        'GET secrets' => reply(['secrets' => secrets_view()]),

        'POST secret_add' => (function () {
            $problem = secret_add(body());
            $problem ? fail($problem, 422) : reply(['secrets' => secrets_view()]);
        })(),

        'POST secret_delete' => (function () {
            secret_delete((string) (body()['id'] ?? ''));
            reply(['secrets' => secrets_view()]);
        })(),

        'GET settings' => reply(settings_view()),

        'POST settings' => (function () {
            $values = body()['values'] ?? null;
            if (!is_array($values)) {
                fail('Nothing to save.');
            }
            $problems = save_settings($values);
            $problems ? fail(implode(' ', $problems), 422) : reply(settings_view() + ['config' => public_config()]);
        })(),

        'GET media' => reply(['media' => list_media()]),

        'GET video_jobs' => reply(['jobs' => array_map(fn($j) => array_intersect_key($j, array_flip(['id', 'name', 'url', 'posterUrl', 'status', 'error', 'size', 'srcSize'])), video_jobs())]),

        'POST upload' => (function () {
            $f = $_FILES['file'] ?? null;
            if (!$f || !is_array($f) || ($f['error'] ?? 1) !== UPLOAD_ERR_OK) {
                $code = $f['error'] ?? 0;
                fail(in_array($code, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 'That file is too big for the server.' : 'The upload did not arrive.');
            }
            $c = studio_config();
            $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
            $ext = MEDIA_TYPES[$mime] ?? null;
            if (!$ext) {
                fail("Studio can't use $mime files. Try JPG, PNG, WebP, GIF, MP4, MOV, WebM or MP3.");
            }
            $isVideo = str_starts_with($mime, 'video/');
            $limit = $isVideo && ffmpeg_available() ? (int) $c['max_video_mb'] : (int) $c['max_upload_mb'];
            if ($f['size'] > $limit * 1024 * 1024) {
                fail("That file is bigger than $limit MB.");
            }
            $base = strtolower((string) preg_replace('/[^a-z0-9]+/i', '-', pathinfo((string) $f['name'], PATHINFO_FILENAME)));
            $base = trim(substr($base, 0, 40), '-') ?: 'file';
            $base .= '-' . bin2hex(random_bytes(4));
            if ($isVideo && ffmpeg_available()) {
                // Converted to MP4 in the background; the editor checks back until it's ready.
                reply(['media' => start_video_job($f['tmp_name'], $base, (int) $f['size'])]);
            }
            $tmp = $f['tmp_name'];
            if ($better = optimize_image($tmp, $mime)) {
                [$tmp, $mime, $ext] = [$better['path'], $better['mime'], $better['ext']];
                if ($better['variants']) {
                    $base .= '-w' . $better['w']; // Tells pages which smaller copies exist.
                }
            }
            try {
                foreach ($better['variants'] ?? [] as $vw => $file) {
                    store_variant($file, "$base-$vw.$ext", $mime);
                }
                $media = store_upload($tmp, "$base.$ext", $mime);
            } finally {
                foreach (array_merge([$better['path'] ?? null], array_values($better['variants'] ?? [])) as $leftover) {
                    if ($leftover) {
                        @unlink($leftover);
                    }
                }
            }
            reply(['media' => $media + ['original' => (int) $f['size']]]);
        })(),

        'POST media_delete' => (function () {
            delete_media((string) (body()['name'] ?? ''));
            reply(['ok' => true]);
        })(),

        default => fail('Unknown action.', 404),
    };
} catch (Throwable $err) {
    error_log('studio: ' . $err->getMessage());
    fail($err instanceof RuntimeException ? $err->getMessage() : 'Something went wrong on the server.', 500);
}
