<?php

namespace Fed;

/**
 * Where this account's own media goes: Backblaze B2 (FED_MEDIA_STORAGE=b2), served from
 * static.lifeofpablo.com, or the data volume (local), served from FED_APP_URL/media/.
 * B2 keeps the server and its backups small.
 *
 * Images in your posts already live on B2 through selfauth's Micropub, so this holds the
 * avatar and header, and (with FED_CACHE_AVATARS=true) copies of commenters' avatars.
 */
class Media
{
    public const MAX_BYTES = 5 * 1024 * 1024;
    private const TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif'];

    /** @var null|callable For tests: replaces B2's HTTP calls. */
    public static $b2Http = null;

    public static function driver(): string
    {
        return getenv('FED_MEDIA_STORAGE') === 'b2' ? 'b2' : 'local';
    }

    public static function b2Ready(): bool
    {
        return (bool) getenv('FED_B2_KEY_ID') && (bool) getenv('FED_B2_APP_KEY') && (bool) getenv('FED_B2_BUCKET_ID') && (bool) getenv('FED_MEDIA_URL');
    }

    private static function prefix(): string
    {
        return trim(getenv('FED_B2_PREFIX') ?: 'media/fed', '/');
    }

    public static function localDir(): string
    {
        return getenv('FED_MEDIA_PATH') ?: dirname(Config::dbPath()) . '/media';
    }

    /**
     * Checks an uploaded image, strips its metadata (camera, GPS) and stores it.
     * @return string The public URL.
     */
    public static function storeImage(string $kind, string $bytes): string
    {
        if (strlen($bytes) === 0 || strlen($bytes) > self::MAX_BYTES) {
            throw new \RuntimeException('Images can be up to 5 MB.');
        }
        $type = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if (!isset(self::TYPES[$type])) {
            throw new \RuntimeException('Use a JPEG, PNG or GIF image.');
        }
        $size = @getimagesizefromstring($bytes);
        if ($size === false || $size[0] < 1 || $size[0] > 6000 || $size[1] < 1 || $size[1] > 6000) {
            throw new \RuntimeException('That image could not be read, or is larger than 6000 pixels.');
        }
        $clean = self::stripMetadata($bytes, $type);
        $name = preg_replace('/[^a-z]/', '', $kind) . '-' . substr(hash('sha256', $clean), 0, 20) . '.' . self::TYPES[$type];
        return self::put($name, $clean, $type);
    }

    public static function put(string $name, string $bytes, string $type): string
    {
        if (self::driver() === 'b2') {
            if (!self::b2Ready()) {
                throw new \RuntimeException('FED_MEDIA_STORAGE is b2, but the FED_B2_* settings or FED_MEDIA_URL are missing.');
            }
            $key = self::prefix() . '/' . $name;
            (new B2Store((string) getenv('FED_B2_KEY_ID'), (string) getenv('FED_B2_APP_KEY'), (string) getenv('FED_B2_BUCKET_ID'), 'https://api.backblazeb2.com', self::$b2Http))
                ->upload($key, $bytes, $type);
            return rtrim((string) getenv('FED_MEDIA_URL'), '/') . '/' . $key;
        }
        $dir = self::localDir();
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        file_put_contents($dir . '/' . $name, $bytes);
        return Config::appUrl() . 'media/' . $name;
    }

    /** Serves a locally stored file. Names are made here, so anything else is refused. */
    public static function serveLocal(string $name): never
    {
        $file = self::localDir() . '/' . $name;
        if (!preg_match('/^[a-z]+-[0-9a-f]{20}\.(jpg|png|gif|webp)$/', $name) || !is_file($file)) {
            http_response_code(404);
            exit;
        }
        $types = array_flip(self::TYPES) + ['webp' => 'image/webp'];
        header('Content-Type: ' . $types[pathinfo($name, PATHINFO_EXTENSION)]);
        header('Cache-Control: public, max-age=31536000, immutable'); // The name is the content's hash.
        header('X-Content-Type-Options: nosniff');
        header('Access-Control-Allow-Origin: *');
        header("Content-Security-Policy: default-src 'none'");
        readfile($file);
        exit;
    }

    /** Drops EXIF/XMP/IPTC and comments from JPEGs and text/EXIF chunks from PNGs. GIFs carry none worth worrying about. */
    public static function stripMetadata(string $bytes, string $type): string
    {
        if ($type === 'image/jpeg') {
            return self::stripJpeg($bytes);
        }
        if ($type === 'image/png') {
            return self::stripPng($bytes);
        }
        return $bytes;
    }

    private static function stripJpeg(string $b): string
    {
        $out = "\xFF\xD8";
        $i = 2;
        $len = strlen($b);
        while ($i + 4 <= $len && $b[$i] === "\xFF") {
            $marker = ord($b[$i + 1]);
            if ($marker === 0xDA) { // Start of scan: the image data runs to the end.
                return $out . substr($b, $i);
            }
            $size = unpack('n', substr($b, $i + 2, 2))[1];
            $segment = substr($b, $i, $size + 2);
            // APP1 (EXIF, XMP), APP2-APP12 except ICC in APP2, APP13 (IPTC), COM.
            $isIcc = $marker === 0xE2 && str_starts_with(substr($segment, 4), "ICC_PROFILE\0");
            $drop = ($marker >= 0xE1 && $marker <= 0xED && !$isIcc) || $marker === 0xFE;
            if (!$drop) {
                $out .= $segment;
            }
            $i += $size + 2;
        }
        throw new \RuntimeException('That JPEG could not be read.');
    }

    private static function stripPng(string $b): string
    {
        $out = substr($b, 0, 8);
        $i = 8;
        $len = strlen($b);
        while ($i + 12 <= $len) {
            $size = unpack('N', substr($b, $i, 4))[1];
            $chunk = substr($b, $i + 4, 4);
            if (!in_array($chunk, ['eXIf', 'tEXt', 'iTXt', 'zTXt', 'tIME'], true)) {
                $out .= substr($b, $i, $size + 12);
            }
            $i += $size + 12;
            if ($chunk === 'IEND') {
                return $out;
            }
        }
        throw new \RuntimeException('That PNG could not be read.');
    }
}
