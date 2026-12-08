<?php
/**
 * For PHP's built-in server (run-local.sh): does what nginx does on the server for the API,
 * feed and sitemap addresses, and keeps Studio's private files private.
 */
$www = dirname(__DIR__, 2);
$path = rawurldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/');
$run = function (string $file, array $get = []) use ($www) { $_GET = $get + $_GET; require "$www/$file"; return true; };

if (preg_match('~^/studio/(data|inc|seed|bin)(/|$)|^/studio/(config|lib)\.php$|^/stories\.php$~', $path)) {
    http_response_code(404);
    return true;
}
if ($path === '/api') { header('Location: /api/', true, 301); return true; }
if ($path === '/api/') return $run('public-api.php');
if ($path === '/api/stories.json') return $run('public-api.php', ['what' => 'list']);
if (preg_match('~^/api/stories/([a-z0-9/-]+)\.json$~', $path, $m)) return $run('public-api.php', ['what' => 'story', 'path' => $m[1]]);
if ($path === '/feed.xml') return $run('feed.php');
if ($path === '/sitemap.xml') return $run('sitemap.php');
return false;
