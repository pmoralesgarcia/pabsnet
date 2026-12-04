<?php

namespace Fed;

/**
 * Replies, likes and boosts of the website's posts, from verified activities. Shown on the site
 * through /api/interactions (shown at once, or held for review with FED_INTERACTIONS=review).
 * Mentions that are not replies are kept for the admin only.
 */
class Interactions
{
    public const MAX_TEXT = 2000;

    public static function initialStatus(): string
    {
        return getenv('FED_INTERACTIONS') === 'review' ? 'pending' : 'visible';
    }

    /** Which of this account's posts a reference (object id, activity id or permalink) means. */
    public static function postFor(mixed $ref, Store $store): ?array
    {
        $ref = is_array($ref) ? ($ref['id'] ?? null) : $ref;
        if (!is_string($ref)) {
            return null;
        }
        $prefix = Actor::id() . '/posts/';
        if (str_starts_with($ref, $prefix) && preg_match('#^([0-9a-f]{20})(/activity)?$#', substr($ref, strlen($prefix)), $m)) {
            $post = $store->post($m[1]);
        } else {
            $post = $store->postByUrl($ref) ?? $store->postByUrl(rtrim($ref, '/'));
        }
        return $post !== null && in_array($post['status'], ['sent', 'baseline'], true) ? $post : null;
    }

    /** @return array{0:string, 1:?string} Status for the incoming row and a note. */
    public static function handle(array $activity, array $actor, Store $store): array
    {
        $type = (string) $activity['type'];
        $object = $activity['object'] ?? null;
        $objectId = is_string($object) ? $object : (is_array($object) && is_string($object['id'] ?? null) ? $object['id'] : null);

        switch ($type) {
            case 'Create':
                return self::created($activity, $actor, $store);
            case 'Update':
                if (is_array($object) && $objectId !== null && ($existing = $store->interaction($objectId)) !== null && $existing['actor'] === $actor['id']) {
                    if (self::author($object) !== $actor['id']) {
                        return ['failed', 'Update of someone else\'s post'];
                    }
                    $store->saveInteraction($objectId, $existing['kind'], $existing['post_id'], $actor['id'], self::url($object), self::text((string) ($object['content'] ?? '')), (int) $existing['published'], $existing['status']);
                    return ['done', 'Reply edited'];
                }
                return ['ignored', 'Update of something not shown here'];
            case 'Like':
            case 'EmojiReact':
            case 'Announce':
                $post = self::postFor($object, $store);
                if ($post === null) {
                    return ['ignored', 'Not about one of your posts'];
                }
                if (!is_string($activity['id'] ?? null)) {
                    return ['failed', 'No id'];
                }
                $kind = $type === 'Announce' ? 'repost' : 'like';
                $store->saveInteraction($activity['id'], $kind, $post['id'], $actor['id'], null, '', self::time($activity), self::initialStatus());
                Avatars::ensure($actor['id'], $store);
                return ['done', ($kind === 'repost' ? 'Boosted ' : 'Liked ') . $post['url']];
            case 'Undo':
                if ($objectId !== null && $store->removeInteraction($objectId, $actor['id'])) {
                    return ['done', 'Taken back'];
                }
                // Some servers undo with a fresh copy of the activity under a new id.
                if (is_array($object) && in_array($object['type'] ?? null, ['Like', 'Announce', 'EmojiReact'], true)) {
                    $post = self::postFor($object['object'] ?? null, $store);
                    if ($post !== null && $store->removeReaction($object['type'] === 'Announce' ? 'repost' : 'like', $post['id'], $actor['id'])) {
                        return ['done', 'Taken back'];
                    }
                }
                return ['ignored', 'Nothing to undo'];
            case 'Delete':
                if ($objectId !== null && $store->removeInteraction($objectId, $actor['id'])) {
                    return ['done', 'Reply deleted'];
                }
                return ['ignored', 'Nothing of theirs here'];
        }
        return ['ignored', 'Not handled: ' . $type];
    }

    private static function created(array $activity, array $actor, Store $store): array
    {
        $object = $activity['object'] ?? null;
        if (is_string($object)) {
            // Only fetched from the actor's own server, so it cannot be someone else's post.
            if (strtolower((string) parse_url($object, PHP_URL_HOST)) !== strtolower((string) parse_url($actor['id'], PHP_URL_HOST))) {
                return ['failed', 'Object on another server'];
            }
            $r = Remote::get($object, $store);
            if ($r === null || $r['status'] >= 500) {
                throw new TemporaryError('Could not fetch ' . $object);
            }
            $object = $r['doc'];
        }
        if (!is_array($object) || !is_string($object['id'] ?? null)) {
            return ['failed', 'No object'];
        }
        if (self::author($object) !== $actor['id']) {
            return ['failed', 'Post by someone other than the sender'];
        }
        if (!in_array($object['type'] ?? null, ['Note', 'Article', 'Page', 'Question'], true)) {
            return ['ignored', 'Not a post: ' . ($object['type'] ?? '?')];
        }
        $post = self::postFor($object['inReplyTo'] ?? null, $store);
        $kind = $post !== null ? 'reply' : (self::mentionsMe($object) ? 'mention' : null);
        if ($kind === null) {
            return ['ignored', 'Not a reply to you'];
        }
        // Direct messages are not shown on the website, ever.
        $public = in_array(Activities::PUBLIC, array_merge((array) ($object['to'] ?? []), (array) ($object['cc'] ?? [])), true)
            || in_array('as:Public', array_merge((array) ($object['to'] ?? []), (array) ($object['cc'] ?? [])), true);
        $status = !$public ? 'private' : ($kind === 'reply' ? self::initialStatus() : 'visible');
        $store->saveInteraction($object['id'], $kind, $post['id'] ?? null, $actor['id'], self::url($object), self::text((string) ($object['content'] ?? '')), self::time($object), $status);
        Avatars::ensure($actor['id'], $store);
        return ['done', $kind === 'reply' ? 'Replied to ' . $post['url'] : ($public ? 'Mentioned you' : 'Sent you a private message')];
    }

    private static function author(array $object): ?string
    {
        $a = $object['attributedTo'] ?? null;
        $a = is_array($a) ? ($a['id'] ?? ($a[0]['id'] ?? $a[0] ?? null)) : $a;
        return is_string($a) ? $a : null;
    }

    private static function mentionsMe(array $object): bool
    {
        foreach ((array) ($object['tag'] ?? []) as $tag) {
            if (is_array($tag) && ($tag['type'] ?? null) === 'Mention' && ($tag['href'] ?? null) === Actor::id()) {
                return true;
            }
        }
        return false;
    }

    private static function url(array $object): ?string
    {
        $url = $object['url'] ?? $object['id'];
        $url = is_array($url) ? ($url['href'] ?? ($url[0]['href'] ?? $url[0] ?? null)) : $url;
        return is_string($url) && str_starts_with($url, 'https://') ? $url : null;
    }

    private static function time(array $doc): int
    {
        $t = is_string($doc['published'] ?? null) ? strtotime($doc['published']) : false;
        return $t === false || $t > time() + 300 ? time() : $t;
    }

    /** Plain text for the website: paragraphs and line breaks kept, the leading @mention of you dropped. */
    public static function text(string $html): string
    {
        $html = preg_replace(['#<br\s*/?>#i', '#</p>\s*<p[^>]*>#i'], ["\n", "\n\n"], $html);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $me = preg_quote(Config::username(), '#');
        $text = preg_replace('#^(\s*@' . $me . '(@' . preg_quote(Config::publicHost(), '#') . ')?\s*)+#iu', '', $text);
        $text = trim(preg_replace("/[ \t]+/", ' ', $text));
        return mb_strlen($text) > self::MAX_TEXT ? mb_substr($text, 0, self::MAX_TEXT) . '…' : $text;
    }

    /** What the website shows for one post. */
    public static function forTarget(string $url, Store $store): ?array
    {
        $post = $store->postByUrl($url) ?? $store->postByUrl(rtrim($url, '/'));
        if ($post === null) {
            return null;
        }
        $out = ['target' => $post['url'], 'replies' => [], 'likes' => [], 'reposts' => []];
        foreach ($store->interactionsFor($post['id']) as $i) {
            $author = ['name' => $i['name'] ?: ($i['handle'] ?? ''), 'handle' => $i['handle'], 'url' => $i['author_url'] ?: $i['actor'], 'photo' => $i['photo']];
            $entry = ['author' => $author, 'published' => gmdate('Y-m-d\TH:i:s\Z', (int) $i['published'])];
            if ($i['kind'] === 'reply') {
                $out['replies'][] = $entry + ['url' => $i['url'], 'content' => $i['content']];
            } elseif ($i['kind'] === 'like') {
                $out['likes'][] = $entry;
            } elseif ($i['kind'] === 'repost') {
                $out['reposts'][] = $entry;
            }
        }
        return $out;
    }
}
