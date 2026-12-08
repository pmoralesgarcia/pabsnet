<?php
/**
 * Public, read-only API of published stories:
 *   /api/                       what's here
 *   /api/stories.json           every story on the homepage, newest first
 *   /api/stories/<path>.json    one story: its details and blocks, as published
 * Only public stories that are listed on the homepage appear; unlisted and private ones never do.
 * nginx maps these addresses to this file.
 */
declare(strict_types=1);

require __DIR__ . '/stories.php';

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Cache-Control: public, max-age=300');
header('X-Content-Type-Options: nosniff');

$site = studio_config()['site_url'];
$out = fn(array $data, int $status = 200) => [http_response_code($status), print(json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))];
$summary = fn(array $s) => [
    'title' => $s['title'], 'summary' => $s['summary'], 'date' => $s['date'],
    'url' => $site . $s['path'] . '/', 'path' => $s['path'], 'image' => $s['image'] ?: null,
    'updated' => gmdate('c', $s['modified']), 'api' => $site . 'api/stories/' . $s['path'] . '.json',
];

$what = (string) ($_GET['what'] ?? '');
if ($what === 'list') {
    $out(['stories' => array_map($summary, published_stories())]);
    exit;
}
if ($what === 'story') {
    $path = trim((string) ($_GET['path'] ?? ''), '/');
    foreach (published_stories() as $s) {
        if ($s['path'] !== $path) {
            continue;
        }
        $id = trim((string) @file_get_contents(WEB_ROOT . "/$path/.studio-post"));
        // The story as published (not any newer draft).
        $post = valid_id($id) ? (read_json(data_dir('published') . "/$id.json") ?? null) : null;
        if (!$post && valid_id($id) && ($p = load_post($id)) && ($p['published']['rev'] ?? null) === ($p['rev'] ?? 0)) {
            $post = $p;
        }
        $blocks = array_map(function ($b) {
            $props = $b['props'] ?? [];
            unset($props['secret']); // Which API key a block uses is nobody else's business.
            return ['type' => $b['type'] ?? '', 'props' => $props];
        }, $post['blocks'] ?? []);
        $out($summary($s) + [
            'kicker' => $post['kicker'] ?? '',
            'author' => $post['author'] ?? studio_config()['author'],
            'blocks' => $blocks,
        ]);
        exit;
    }
    $out(['error' => 'No public story at that address.'], 404);
    exit;
}
$out([
    'name' => studio_config()['site_name'] . ' API',
    'about' => 'Read-only JSON of the published stories on ' . $site,
    'endpoints' => [
        'stories' => $site . 'api/stories.json',
        'story' => $site . 'api/stories/{path}.json',
        'feed' => $site . 'feed.xml',
    ],
]);
