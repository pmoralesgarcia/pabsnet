<?php
/**
 * The front page: every story published from Studio, newest first.
 *
 * It reads the published pages themselves (the folders with a .studio-post marker),
 * so it works the same whether a story was published on the server or pushed from git.
 * A story is left out when it was published with "List on the homepage" turned off.
 */

declare(strict_types=1);

require __DIR__ . '/studio/lib.php';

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
    $file = __DIR__ . "/$rel/index.html";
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
    ];
}

function nice_date(string $d): string
{
    $t = strtotime($d . 'T12:00:00Z');
    return $t ? gmdate('M j, Y', $t) : '';
}

// Only look at the Studio session when its cookie is there, so visitors never get one.
$signedIn = false;
if (isset($_COOKIE['studio_sid'])) {
    start_session();
    $signedIn = is_authed();
    session_write_close();
}

// Unknown addresses fall through to this page (see nginx), so answer them with a 404.
$requested = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$missing = !in_array($requested, ['/', '/index.php'], true);
if ($missing) {
    http_response_code(404);
}

$cfg = studio_config();
$stories = array_values(array_filter(array_map('read_story', story_dirs(__DIR__))));
usort($stories, fn($a, $b) => [$b['date'], $a['title']] <=> [$a['date'], $b['title']]);
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $missing ? 'Not found · ' : '' ?>Interactives · Pablo Morales</title>
<meta name="description" content="Interactive stories by Pablo Morales.">
<?php if (!$missing): ?>
<link rel="canonical" href="<?= e($cfg['site_url']) ?>">
<?php endif ?>
<?php if ($cfg['webmention'] !== ''): ?>
<link rel="webmention" href="<?= e($cfg['webmention']) ?>">
<?php endif ?>
<link rel="icon" href="/favicon.ico">
<style>
:root{--bg:#fbfaf7;--fg:#151515;--muted:#6b6862;--line:#e4e0d8;--accent:#ff6300;--serif:'Iowan Old Style','Palatino Linotype',Palatino,'Book Antiqua',Georgia,serif;--sans:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif}
*{box-sizing:border-box}
html{-webkit-text-size-adjust:100%}
body{margin:0;background:var(--bg);color:var(--fg);font:18px/1.55 var(--serif)}
a{color:inherit;text-decoration:none}
.studio-bar{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:8px clamp(18px,5vw,56px);background:var(--fg);color:#fff;font:500 14px/1.3 var(--sans)}
.studio-bar a{padding:5px 12px;border-radius:999px;background:var(--accent);color:#fff;font-weight:600}
.studio-bar a:hover{filter:brightness(1.1)}
.nav{display:flex;align-items:center;justify-content:space-between;gap:16px;padding:18px clamp(18px,5vw,56px);font:500 15px/1 var(--sans)}
.nav__home{display:flex;align-items:center;gap:10px}
.nav__home img{width:32px;height:32px;border-radius:50%;object-fit:cover}
.nav__links{display:flex;gap:clamp(14px,3vw,28px)}
.nav a:hover{opacity:.65}
main{width:min(760px,100% - 2*clamp(18px,5vw,56px));margin:0 auto}
header{padding:clamp(36px,8vw,80px) 0 clamp(20px,4vw,32px);border-bottom:1px solid var(--fg)}
h1{margin:0;font-weight:400;font-size:clamp(40px,7vw,72px);line-height:1;letter-spacing:-.02em}
header p{margin:14px 0 0;color:var(--muted)}
ol{list-style:none;margin:0;padding:0}
li{border-bottom:1px solid var(--line)}
li a{display:grid;grid-template-columns:7.5em minmax(0,1fr);gap:4px 20px;padding:20px 0}
time{padding-top:5px;font:500 13px/1.4 var(--sans);color:var(--muted);font-variant-numeric:tabular-nums}
li h2{margin:0;font-weight:400;font-size:24px;line-height:1.2}
li a:hover h2{color:var(--accent)}
li p{grid-column:2;margin:0;color:var(--muted);font-size:16px;line-height:1.45}
.empty{padding:40px 0;color:var(--muted)}
footer{padding:40px 0 56px;font:14px/1.5 var(--sans);color:var(--muted)}
@media (max-width:560px){li a{grid-template-columns:1fr}li p{grid-column:1}time{padding-top:0}}
</style>
</head>
<body>
<?php if ($signedIn): ?>
<div class="studio-bar"><span>You’re signed in to Studio.</span><a href="/studio/">Go to Studio</a></div>
<?php endif ?>
<nav class="nav">
  <a class="nav__home" href="<?= e($cfg['home']) ?>"><img src="<?= e($cfg['avatar']) ?>" alt=""><span><?= e($cfg['author']) ?></span></a>
  <span class="nav__links"><?php foreach ($cfg['nav'] as [$label, $href]): ?><a href="<?= e($href) ?>"><?= e($label) ?></a><?php endforeach ?></span>
</nav>

<main class="h-feed">
  <header>
    <?php if ($missing): ?>
      <h1 class="p-name">That page isn’t here</h1>
      <p>It may have moved. Here’s everything that’s published.</p>
    <?php else: ?>
      <h1 class="p-name">Interactives</h1>
    <?php endif ?>
  </header>

  <?php if ($stories): ?>
    <ol>
      <?php foreach ($stories as $s): ?>
        <li class="h-entry">
          <a class="u-url" href="/<?= e($s['path']) ?>/">
            <time class="dt-published" datetime="<?= e($s['date']) ?>"><?= e(nice_date($s['date'])) ?></time>
            <h2 class="p-name"><?= e($s['title']) ?></h2>
            <?php if ($s['summary']): ?><p class="p-summary"><?= e($s['summary']) ?></p><?php endif ?>
          </a>
        </li>
      <?php endforeach ?>
    </ol>
  <?php else: ?>
    <p class="empty">Nothing is published yet.</p>
  <?php endif ?>

  <footer><a href="<?= e($cfg['home']) ?>">lifeofpablo.com</a></footer>
</main>
</body>
</html>
