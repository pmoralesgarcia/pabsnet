<?php
/**
 * Tells a published story whether the person reading it is signed in to Studio, and if so,
 * where to edit it. Story pages only ask when the studio_hint cookie is there.
 */
declare(strict_types=1);

require __DIR__ . '/lib.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$authed = false;
if (isset($_COOKIE['studio_sid'])) {
    start_session();
    $authed = is_authed();
    session_write_close();
}
if (!$authed) {
    studio_hint(false);
    echo json_encode(['authed' => false]);
    exit;
}

$out = ['authed' => true, 'studio' => 'studio/'];
// "/blog/my-trip/" -> "blog/my-trip"; only paths a story could live at.
$path = trim((string) parse_url((string) ($_GET['path'] ?? ''), PHP_URL_PATH), '/');
if ($path !== '' && preg_match('~^[a-z0-9]+(?:-[a-z0-9]+)*(?:/[a-z0-9]+(?:-[a-z0-9]+)*){0,3}$~', $path)) {
    $marker = WEB_ROOT . "/$path/.studio-post";
    $id = is_file($marker) ? trim((string) file_get_contents($marker)) : (private_page($path)['id'] ?? '');
    if (valid_id($id) && load_post($id)) {
        $out['edit'] = "studio/#/edit/$id";
    }
}
echo json_encode($out, JSON_UNESCAPED_SLASHES);
