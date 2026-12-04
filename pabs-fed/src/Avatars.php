<?php

namespace Fed;

/**
 * Optional copies of the avatars of people who reply, like or boost (FED_CACHE_AVATARS=true).
 * Stored where FED_MEDIA_STORAGE says (Backblaze B2 or the data volume), so the website does not
 * load images from other servers, and avatars do not break when people change them. Off by
 * default: the site then links to each avatar where it is.
 */
class Avatars
{
    private const TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];

    /** @var null|callable(string $url): ?array{status:int, body:string} For tests. */
    public static $fetch = null;

    public static function enabled(): bool
    {
        return getenv('FED_CACHE_AVATARS') === 'true';
    }

    /** Copies the actor's avatar if it is new or changed. Never throws: an avatar is not worth failing over. */
    public static function ensure(string $actorId, Store $store): void
    {
        if (!self::enabled()) {
            return;
        }
        $actor = $store->actor($actorId);
        $icon = $actor['icon'] ?? null;
        if ($actor === null || $icon === null) {
            return;
        }
        if ($actor['icon_source'] === $icon && $actor['icon_cached'] !== null) {
            return;
        }
        try {
            $r = self::$fetch !== null ? (self::$fetch)($icon) : SafeHttp::request('GET', $icon, ['Accept: image/*'], null, true, 15);
            if ($r === null || $r['status'] !== 200 || $r['body'] === '') {
                return;
            }
            $bytes = $r['body'];
            $type = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
            $size = @getimagesizefromstring($bytes);
            if (!isset(self::TYPES[$type]) || $size === false || $size[0] > 4000 || $size[1] > 4000) {
                return;
            }
            $bytes = Media::stripMetadata($bytes, $type);
            $url = Media::put('avatar-' . substr(hash('sha256', $bytes), 0, 20) . '.' . self::TYPES[$type], $bytes, $type);
            $store->setActorIconCache($actorId, $url, $icon);
        } catch (\Throwable) {
            // Leave it uncached; the site links to the original instead.
        }
    }
}
