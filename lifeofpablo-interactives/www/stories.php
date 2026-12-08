<?php
/**
 * Finds the stories published from Studio, for the homepage, the RSS feed and the sitemap.
 * It reads the published pages themselves (the folders with a .studio-post marker).
 */
declare(strict_types=1);

require_once __DIR__ . '/studio/lib.php';

/** Folders (up to 4 levels deep) that hold a Studio page. */
function story_dirs(string $dir, string $rel = '', int $depth = 0): array
{
    $found = [];
    if ($rel !== '' && is_file("$dir/.studio-post") && is_file("$dir/index.html")) {
        $found[] = $rel;
    }
    if ($depth >= 4) {
        return $found;
    }
    foreach (scandir($dir) ?: [] as $name) {
        if ($name[0] === '.' || ($depth === 0 && in_array($name, RESERVED_PATHS, true)) || !is_dir("$dir/$name")) {
            continue;
        }
        array_push($found, ...story_dirs("$dir/$name", ltrim("$rel/$name", '/'), $depth + 1));
    }
    return $found;
}

function meta_tag(string $head, string $attr, string $name): string
{
    $n = preg_quote($name, '~');
    if (preg_match('~<meta\s+' . $attr . '="' . $n . '"\s+content="([^"]*)"~i', $head, $m)) {
        return html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
    return '';
}

function read_story(string $rel): ?array
{
    $file = WEB_ROOT . "/$rel/index.html";
    $head = explode('</head>', (string) file_get_contents($file, false, null, 0, 32768))[0];
    if (meta_tag($head, 'name', 'studio:unlisted') === 'true') {
        return null;
    }
    preg_match('~<title>(.*?)</title>~is', $head, $t);
    $date = meta_tag($head, 'property', 'article:published_time');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}/', $date)) {
        $date = gmdate('Y-m-d', (int) filemtime($file));
    }
    return [
        'path' => $rel,
        'title' => html_entity_decode($t[1] ?? $rel, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
        'summary' => meta_tag($head, 'property', 'og:description') ?: meta_tag($head, 'name', 'description'),
        'date' => substr($date, 0, 10),
        'image' => meta_tag($head, 'property', 'og:image'),
        'modified' => (int) filemtime($file),
    ];
}

/** Every listed story, newest first. */
function published_stories(): array
{
    $stories = array_values(array_filter(array_map('read_story', story_dirs(WEB_ROOT))));
    usort($stories, fn($a, $b) => [$b['date'], $a['title']] <=> [$a['date'], $b['title']]);
    return $stories;
}
