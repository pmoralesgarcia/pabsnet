<?php
/**
 * Refreshes the Live data in published stories and rebuilds their pages, so they stay current
 * without anyone opening Studio. Run it on a schedule (the "Refresh interactives live data"
 * GitHub workflow does this nightly):
 *
 *   docker exec -u www-data interactives php /var/www/html/studio/bin/refresh-live.php
 *
 * Only stories whose draft matches what's published are touched, so unpublished edits never go live.
 * Needs Node.js to build the pages (the Dockerfile installs it).
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/lib.php';
@ini_set('memory_limit', '512M');

$node = getenv('STUDIO_NODE') ?: 'node';
$site = tempnam(sys_get_temp_dir(), 'site');
$cfg = public_config();
$cfg['who'] = '';
file_put_contents($site, json_encode($cfg, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
$changed = 0;

foreach (all_posts() as $summary) {
    $post = load_post($summary['id']);
    $pub = $post['published'] ?? null;
    $live = array_keys(array_filter($post['blocks'] ?? [], fn($b) => ($b['type'] ?? '') === 'live' && !empty($b['props']['url'])));
    if (!$pub || !$live) {
        continue;
    }
    $title = $post['title'] ?? $post['id'];
    if ((int) $pub['rev'] !== (int) $post['rev']) {
        echo "Skipped “{$title}”: it has changes that aren't published yet.\n";
        continue;
    }
    $updated = false;
    foreach ($live as $i) {
        $props = &$post['blocks'][$i]['props'];
        try {
            $data = fetch_live_data($props['url'], (string) ($props['secret'] ?? ''));
        } catch (RuntimeException $e) {
            echo "“{$title}”: kept the saved data for {$props['url']} ({$e->getMessage()})\n";
            unset($props);
            continue;
        }
        if (json_encode($data) !== json_encode($props['data'] ?? null)) {
            $props['data'] = $data;
            $updated = true;
        }
        $props['fetchedAt'] = gmdate('c');
        unset($props);
    }
    if (!$updated) {
        echo "“{$title}”: no new data.\n";
        continue;
    }

    // Build the page from the updated story, then save both, the same way publishing does.
    $tmp = tempnam(sys_get_temp_dir(), 'post');
    file_put_contents($tmp, json_encode($post, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    $html = (string) shell_exec(escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/render.mjs') . ' ' . escapeshellarg($tmp) . ' ' . escapeshellarg($site) . ' 2>/dev/null');
    @unlink($tmp);
    if (stripos($html, '<!doctype html') !== 0) {
        echo "“{$title}”: couldn't build the page (is Node.js installed?). Nothing changed.\n";
        continue;
    }
    // Re-read before writing, in case someone saved in Studio meanwhile.
    $current = load_post($post['id']);
    if (!$current || (int) $current['rev'] !== (int) $post['rev']) {
        echo "“{$title}”: changed in Studio while refreshing; skipped.\n";
        continue;
    }
    $dir = publish_root(post_visibility($post) === 'private') . '/' . $pub['path'];
    if (!is_file("$dir/.studio-post") || trim((string) file_get_contents("$dir/.studio-post")) !== $post['id']) {
        echo "“{$title}”: its page isn't where Studio expects; skipped.\n";
        continue;
    }
    write_published($post, $html);
    $post['rev'] = (int) $post['rev'] + 1;
    $post['published']['rev'] = $post['rev'];
    $post['published']['refreshed'] = gmdate('c');
    write_json(post_file($post['id']), $post);
    echo "Updated “{$title}”.\n";
    $changed++;
}
@unlink($site);
echo "Done: $changed " . ($changed === 1 ? 'story' : 'stories') . " updated.\n";
