<?php
/** RSS feed of published stories, served at /feed.xml. */
declare(strict_types=1);

require __DIR__ . '/stories.php';

$cfg = studio_config();
$site = $cfg['site_url'];
$stories = array_slice(published_stories(), 0, 30);
$x = fn(string $s) => htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
$rfc = fn(string $d) => gmdate(DATE_RSS, (int) strtotime($d . 'T12:00:00Z'));

header('Content-Type: application/rss+xml; charset=utf-8');
header('Cache-Control: public, max-age=900');
echo '<?xml version="1.0" encoding="utf-8"?>', "\n";
?>
<rss version="2.0" xmlns:atom="http://www.w3.org/2005/Atom" xmlns:media="http://search.yahoo.com/mrss/">
<channel>
  <title><?= $x($cfg['site_name']) ?> · <?= $x($cfg['author']) ?></title>
  <link><?= $x($site) ?></link>
  <description>Interactive stories by <?= $x($cfg['author']) ?>.</description>
  <language><?= $x($cfg['lang']) ?></language>
  <atom:link href="<?= $x($site . 'feed.xml') ?>" rel="self" type="application/rss+xml"/>
<?php if ($stories): ?>
  <lastBuildDate><?= $x(gmdate(DATE_RSS, max(array_column($stories, 'modified')))) ?></lastBuildDate>
<?php endif ?>
<?php foreach ($stories as $s): $url = $site . $s['path'] . '/'; ?>
  <item>
    <title><?= $x($s['title']) ?></title>
    <link><?= $x($url) ?></link>
    <guid isPermaLink="true"><?= $x($url) ?></guid>
    <pubDate><?= $x($rfc($s['date'])) ?></pubDate>
<?php if ($s['summary'] !== ''): ?>
    <description><?= $x($s['summary']) ?></description>
<?php endif ?>
<?php if ($s['image'] !== ''): ?>
    <media:content url="<?= $x($s['image']) ?>" medium="image"/>
<?php endif ?>
  </item>
<?php endforeach ?>
</channel>
</rss>
