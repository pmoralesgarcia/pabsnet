<?php
/** Sitemap of the homepage and published stories, served at /sitemap.xml. */
declare(strict_types=1);

require __DIR__ . '/stories.php';

$site = studio_config()['site_url'];
$stories = published_stories();
$x = fn(string $s) => htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');

header('Content-Type: application/xml; charset=utf-8');
header('Cache-Control: public, max-age=3600');
echo '<?xml version="1.0" encoding="utf-8"?>', "\n";
?>
<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">
  <url><loc><?= $x($site) ?></loc><?php if ($stories): ?><lastmod><?= gmdate('Y-m-d', max(array_column($stories, 'modified'))) ?></lastmod><?php endif ?></url>
<?php foreach ($stories as $s): ?>
  <url><loc><?= $x($site . $s['path'] . '/') ?></loc><lastmod><?= gmdate('Y-m-d', $s['modified']) ?></lastmod></url>
<?php endforeach ?>
</urlset>
