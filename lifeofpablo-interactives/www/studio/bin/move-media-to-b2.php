<?php
/**
 * Moves photos, videos and audio uploaded on this machine (in www/media, not committed to git)
 * to the B2 bucket, points your stories at their new addresses, and rebuilds published pages
 * that used them. Put the B2 settings in lifeofpablo-interactives/.env first (STUDIO_MEDIA_STORAGE=s3,
 * STUDIO_S3_KEY_ID, STUDIO_S3_SECRET), then run it with those settings:
 *
 *   sh lifeofpablo-interactives/run-local.sh php studio/bin/move-media-to-b2.php
 *
 * Nothing local is deleted until every file is in the bucket. Reload Studio afterwards.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/lib.php';
if (isset($GLOBALS['studio_test_setup'])) {
    ($GLOBALS['studio_test_setup'])();
}

if (media_driver() !== 's3') {
    fwrite(STDERR, "Studio isn't set up for B2 here. Add STUDIO_MEDIA_STORAGE=s3, STUDIO_S3_KEY_ID and STUDIO_S3_SECRET\n"
        . "to lifeofpablo-interactives/.env, then run:\n  sh lifeofpablo-interactives/run-local.sh php studio/bin/move-media-to-b2.php\n");
    exit(1);
}

// Files committed to git stay where they are (published stories already point at them).
exec('git -C ' . escapeshellarg(WEB_ROOT) . ' ls-files --others --exclude-standard -- media 2>&1', $out, $code);
if ($code !== 0) {
    fwrite(STDERR, "Couldn't ask git which uploads are new: " . implode(' ', $out) . "\n");
    exit(1);
}
$names = array_values(array_filter(array_map(fn($f) => basename($f), $out), fn($n) => preg_match('/^[a-z0-9-]+\.[a-z0-9]+$/', $n)));
if (!$names) {
    echo "Nothing to move: www/media has no uploads that aren't in git.\n";
    exit(0);
}

/** True when the file is already being served from the bucket at the same size. */
function already_in_bucket(string $name, int $size): bool
{
    $c = curl_init(media_url_for($name));
    curl_setopt_array($c, [CURLOPT_NOBODY => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15]);
    curl_exec($c);
    return (int) curl_getinfo($c, CURLINFO_HTTP_CODE) === 200 && (int) curl_getinfo($c, CURLINFO_CONTENT_LENGTH_DOWNLOAD) === $size;
}

// 1. Upload everything. Stop before changing any story if one fails.
$finfo = new finfo(FILEINFO_MIME_TYPE);
$map = [];
$library = [];
foreach ($names as $name) {
    $path = media_dir() . "/$name";
    $mime = $finfo->file($path) ?: 'application/octet-stream';
    try {
        if (already_in_bucket($name, (int) filesize($path))) {
            echo "Already there: $name\n"; // From an earlier run that stopped partway.
        } else {
            echo "Uploading $name …\n";
            s3_client()->putFile(s3_key($name), $path, $mime);
        }
    } catch (RuntimeException $e) {
        fwrite(STDERR, "Stopped: $name didn't upload ({$e->getMessage()}). Nothing local was changed or deleted.\n");
        exit(1);
    }
    $map["media/$name"] = media_url_for($name);
    // Smaller copies (name-w2400-800.jpg) aren't listed in the library, same as new uploads.
    if (!preg_match('/-w\d{3,5}-\d{3,4}\.(jpg|png|webp)$/', $name)) {
        $library[] = ['key' => s3_key($name)] + media_info($path, $map["media/$name"]);
    }
}
with_media_index(function (array $items) use ($library) {
    $known = array_column($items, 'name');
    foreach ($library as $item) {
        if (!in_array($item['name'], $known, true)) {
            array_unshift($items, $item);
        }
    }
    return $items;
});

// 2. Point stories (and their published copies) at the bucket.
$rebuild = [];
foreach (glob(data_dir('posts') . '/*.json') ?: [] as $file) {
    $post = read_json($file);
    if (!$post || !replace_values($post, $map)) {
        continue;
    }
    $wasLive = !empty($post['published']) && (int) $post['published']['rev'] === (int) $post['rev'];
    $post['rev'] = (int) $post['rev'] + 1; // So an open editor reloads instead of saving the old addresses back.
    if ($wasLive) {
        $post['published']['rev'] = $post['rev'];
        $rebuild[] = $post;
    }
    write_json($file, $post);
    echo "Updated “" . ($post['title'] ?? $post['id']) . "”" . ($wasLive ? '' : ' (publish it again when you’re ready)') . ".\n";
}

// 3. Rebuild published pages that used the moved files.
$failed = 0;
foreach ($rebuild as $post) {
    $html = render_page_with_node($post);
    if ($html === null) {
        echo "Couldn't rebuild the page for “{$post['title']}” (is Node.js installed?). Open it in Studio and click Publish again.\n";
        $failed++;
        continue;
    }
    write_published($post, $html);
    echo "Rebuilt /{$post['published']['path']}/.\n";
}

// 4. Only now remove the local copies.
foreach ($names as $name) {
    @unlink(media_dir() . "/$name");
}
echo "\nMoved " . count($names) . " file(s) to " . studio_config()['media_url'] . '/' . trim(studio_config()['s3_prefix'], '/') . "/.\n";
echo $failed ? "Some pages need publishing again (above).\n" : '';
echo "Reload Studio if it's open.\n";
