<?php
/**
 * Converts one uploaded video to MP4 (H.264 video, AAC sound, at most video_max_px on its longest side)
 * and makes a poster frame, then stores both like any other upload.
 *
 * Studio starts this in the background after an upload: php bin/transcode.php <job id>
 * It only runs from the command line, and nginx never serves this folder.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/lib.php';
@ini_set('memory_limit', '1024M');
set_time_limit(0);

$id = (string) ($argv[1] ?? '');
if (!preg_match('/^[0-9a-f]{16}$/', $id)) {
    fwrite(STDERR, "Usage: php transcode.php <job id>\n");
    exit(2);
}
$dir = data_dir('videos');
$jobFile = "$dir/$id.json";
$job = read_json($jobFile);
if (!$job || $job['status'] !== 'processing') {
    exit(0);
}
$src = "$dir/$id.src";
$mp4 = "$dir/$id.mp4";
$jpg = "$dir/$id.jpg";

$finish = function (array $changes) use ($jobFile, &$job, $src): void {
    $job = $changes + ['updated' => time()] + $job;
    write_json($jobFile, $job);
    @unlink($src);
};

try {
    $c = studio_config();
    $ffmpeg = escapeshellarg($c['ffmpeg']);
    $max = max(240, (int) $c['video_max_px']);
    // Scale the longest side down to $max (never up), keep even sizes, and use the colour format every browser can play.
    $scale = "scale='if(gte(iw,ih),min($max,iw),-2)':'if(gte(iw,ih),-2,min($max,ih))',format=yuv420p";
    $cmd = "$ffmpeg -nostdin -hide_banner -loglevel error -y -i " . escapeshellarg($src)
        . ' -map 0:v:0 -map 0:a:0? -vf ' . escapeshellarg($scale)
        . ' -c:v libx264 -preset veryfast -crf 24 -profile:v high -level:v 4.1'
        . ' -c:a aac -b:a 128k -ac 2 -movflags +faststart -map_metadata -1 '
        . escapeshellarg($mp4) . ' 2>&1';
    exec($cmd, $out, $code);
    if ($code !== 0 || !is_file($mp4) || filesize($mp4) === 0) {
        throw new RuntimeException("This video couldn't be converted. " . trim(implode(' ', array_slice($out, -2))));
    }
    // A poster frame from half a second in (or the first frame of a very short clip).
    exec("$ffmpeg -nostdin -hide_banner -loglevel error -y -ss 0.5 -i " . escapeshellarg($mp4) . ' -frames:v 1 -q:v 4 ' . escapeshellarg($jpg) . ' 2>&1', $o2, $c2);
    if ($c2 !== 0 || !is_file($jpg) || !filesize($jpg)) {
        exec("$ffmpeg -nostdin -hide_banner -loglevel error -y -i " . escapeshellarg($mp4) . ' -frames:v 1 -q:v 4 ' . escapeshellarg($jpg) . ' 2>&1');
    }

    $video = store_upload($mp4, $job['name'], 'video/mp4');
    $poster = is_file($jpg) && filesize($jpg) ? store_upload($jpg, $job['poster'], 'image/jpeg') : null;
    @unlink($mp4); // Already moved when stored locally; a leftover copy when sent to the bucket.
    @unlink($jpg);
    $finish(['status' => 'ready', 'size' => $video['size'] ?? 0, 'posterUrl' => $poster['url'] ?? null]);
    echo "Converted {$job['name']}\n";
} catch (Throwable $e) {
    @unlink($mp4);
    @unlink($jpg);
    $finish(['status' => 'failed', 'error' => $e->getMessage()]);
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
