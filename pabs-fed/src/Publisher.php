<?php

namespace Fed;

/**
 * Watches the website's feeds and sends new posts to followers. The first poll only takes a
 * snapshot (so new followers are not flooded with old posts), and anything first seen more than
 * FED_MAX_AGE after it was published is treated the same way.
 *
 * Replies, likes and reposts of fediverse posts become real replies (threaded, with a mention),
 * Likes and boosts (Announce). When the target is not on the fediverse, they stay ordinary notes.
 */
class Publisher
{
    /** New posts sent per poll at most. The rest wait for the next poll. */
    public const MAX_PER_POLL = 10;
    private const RESOLVE_TRIES = 3;

    /** @var null|callable(string $url): ?array{status:int, body:string} For tests: fetches a feed. */
    public static $fetch = null;

    public static function due(Store $store): bool
    {
        return $store->get('poll_now') !== null || time() - (int) $store->get('last_poll') >= Config::pollInterval();
    }

    /** @return array{sent:int, updated:int, baseline:int, skipped:int, errors:string[]} */
    public static function poll(Store $store): array
    {
        $store->set('last_poll', (string) time());
        $store->delete('poll_now');
        $summary = ['sent' => 0, 'updated' => 0, 'baseline' => 0, 'skipped' => 0, 'errors' => []];
        $items = [];
        foreach (Config::feeds() as $feed) {
            $r = self::$fetch !== null ? (self::$fetch)($feed) : SafeHttp::request('GET', $feed, ['Accept: application/rss+xml, application/xml'], null, true, 20);
            if ($r === null || $r['status'] !== 200) {
                $summary['errors'][] = $feed . ($r === null ? ' could not be reached' : ' answered HTTP ' . $r['status']);
                continue;
            }
            try {
                foreach (Posts::parseFeed($r['body']) as $item) {
                    $items[$item['url']] = $item;
                }
            } catch (\RuntimeException $e) {
                $summary['errors'][] = $feed . ': ' . $e->getMessage();
            }
        }
        if ($items === [] && $summary['errors'] !== []) {
            $store->set('last_poll_error', implode('; ', $summary['errors']));
            return $summary; // Nothing read: do not take an empty snapshot.
        }
        $items = array_values($items);
        usort($items, fn($a, $b) => $a['published'] <=> $b['published']);
        $snapshot = $store->get('baseline_done') === null;

        foreach ($items as $item) {
            $analysis = Posts::analyse($item['html']);
            $hash = Posts::hash($item, $analysis);
            $existing = $store->postByUrl($item['url']);
            if ($existing !== null) {
                if ($existing['content_hash'] !== $hash && !in_array($existing['status'], ['deleted', 'skipped'], true)) {
                    $summary['updated'] += self::edited($existing, $item, $analysis, $hash, $store) ? 1 : 0;
                }
                continue;
            }
            $id = Posts::idFor($item['url']);
            if ($snapshot || $item['published'] < time() - Config::maxAge()) {
                $store->savePost($id, $item['url'], Posts::isArticle($item['url']) ? 'Article' : 'Note', Posts::object($item, $analysis, true), $hash, $item['published'], 'baseline');
                $summary['baseline']++;
                continue;
            }
            if ($analysis['checkin'] && Config::checkins() === 'skip') {
                $store->savePost($id, $item['url'], 'Note', Posts::object($item, $analysis, true), $hash, $item['published'], 'skipped');
                $summary['skipped']++;
                continue;
            }
            if ($summary['sent'] >= self::MAX_PER_POLL) {
                continue;
            }
            try {
                self::publish($item, $analysis, $hash, $store);
                $summary['sent']++;
            } catch (TemporaryError $e) {
                $summary['errors'][] = $item['url'] . ': ' . $e->getMessage();
            }
        }
        // The snapshot only counts once every feed was read; otherwise the missing feed's recent posts
        // would look new next time and all go out at once.
        if ($snapshot && $summary['errors'] === []) {
            $store->set('baseline_done', (string) time());
        }
        $summary['errors'] === [] ? $store->delete('last_poll_error') : $store->set('last_poll_error', implode('; ', $summary['errors']));
        return $summary;
    }

    /** @throws TemporaryError when a reply's target could not be reached yet. */
    private static function publish(array $item, array $analysis, string $hash, Store $store): void
    {
        $id = Posts::idFor($item['url']);
        $objectId = Actor::id() . '/posts/' . $id;
        $target = null;
        if ($analysis['context'] !== null) {
            try {
                $target = self::resolve($analysis['context']['url'], $store);
            } catch (TemporaryError $e) {
                $key = 'resolve_tries:' . $id;
                $tries = (int) $store->get($key) + 1;
                $store->set($key, (string) $tries);
                if ($tries < self::RESOLVE_TRIES) {
                    throw $e;
                }
                $target = null; // Give up on threading; send it as an ordinary note.
            }
            $store->delete('resolve_tries:' . $id);
        }
        $published = gmdate('Y-m-d\TH:i:s\Z', $item['published']);
        $kind = $analysis['context']['kind'] ?? null;

        if ($target !== null && $kind === 'like') {
            $like = ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => $objectId, 'type' => 'Like', 'actor' => Actor::id(), 'object' => $target['id'], 'published' => $published, 'to' => [$target['author']]];
            $store->savePost($id, $item['url'], 'Like', $like, $hash, $item['published'], 'sent', [$target['inbox']]);
            $store->queueDelivery($target['inbox'], $like);
            return;
        }
        if ($target !== null && $kind === 'repost') {
            $announce = ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => $objectId, 'type' => 'Announce', 'actor' => Actor::id(), 'object' => $target['id'], 'published' => $published,
                'to' => [Activities::PUBLIC], 'cc' => [$target['author'], Actor::id() . '/followers']];
            $store->savePost($id, $item['url'], 'Announce', $announce, $hash, $item['published'], 'sent', [$target['inbox']]);
            self::send($announce, [$target['inbox']], $store);
            return;
        }
        $audience = [];
        if ($target !== null && $kind === 'reply') {
            $object = Posts::object($item, $analysis, false, [
                'inReplyTo' => $target['id'],
                'cc' => [$target['author']],
                'tag' => [['type' => 'Mention', 'href' => $target['author'], 'name' => $target['handle'] ?? $target['author']]],
            ]);
            $audience = [$target['inbox']];
        } else {
            $object = Posts::object($item, $analysis, true);
        }
        $store->savePost($id, $item['url'], $object['type'], $object, $hash, $item['published'], 'sent', $audience);
        self::send(self::create($object), $audience, $store);
    }

    public static function create(array $object): array
    {
        return ['@context' => ['https://www.w3.org/ns/activitystreams', ['sensitive' => 'as:sensitive']], 'id' => $object['id'] . '/activity', 'type' => 'Create', 'actor' => Actor::id(),
            'published' => $object['published'], 'to' => $object['to'], 'cc' => $object['cc'], 'object' => $object];
    }

    /** A post changed on the website. Sent posts get an Update; others are just refreshed. */
    private static function edited(array $existing, array $item, array $analysis, string $hash, Store $store): bool
    {
        $old = json_decode($existing['doc'], true);
        if (!in_array($existing['type'], ['Note', 'Article'], true)) {
            $store->savePost($existing['id'], $item['url'], $existing['type'], $old, $hash, (int) $existing['published'], $existing['status'], json_decode($existing['audience'], true));
            return false;
        }
        $isReply = isset($old['inReplyTo']);
        $object = Posts::object($item, $analysis, !$isReply, array_filter([
            'inReplyTo' => $old['inReplyTo'] ?? null,
            'cc' => array_values(array_diff($old['cc'] ?? [], [Actor::id() . '/followers'])),
            'tag' => $old['tag'] ?? null,
        ]));
        $audience = json_decode($existing['audience'], true) ?: [];
        if ($existing['status'] !== 'sent') {
            $store->savePost($existing['id'], $item['url'], $object['type'], $object, $hash, (int) $existing['published'], $existing['status'], $audience);
            return false;
        }
        $object['updated'] = gmdate('Y-m-d\TH:i:s\Z');
        $store->savePost($existing['id'], $item['url'], $object['type'], $object, $hash, (int) $existing['published'], 'sent', $audience);
        self::send(['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => Activities::newId(), 'type' => 'Update', 'actor' => Actor::id(),
            'to' => $object['to'], 'cc' => $object['cc'], 'object' => $object], $audience, $store);
        return true;
    }

    /** Takes a sent post back: Delete for notes and articles, Undo for likes and boosts. */
    public static function remove(string $id, Store $store): void
    {
        $post = $store->post($id);
        if ($post === null || $post['status'] === 'deleted') {
            return;
        }
        if ($post['status'] === 'sent') {
            $doc = json_decode($post['doc'], true);
            $audience = json_decode($post['audience'], true) ?: [];
            if (in_array($post['type'], ['Like', 'Announce'], true)) {
                unset($doc['@context']);
                $activity = ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => Activities::newId(), 'type' => 'Undo', 'actor' => Actor::id(), 'to' => $doc['to'] ?? [], 'object' => $doc];
                $post['type'] === 'Like' ? array_map(fn($inbox) => $store->queueDelivery($inbox, $activity), $audience) : self::send($activity, $audience, $store);
            } else {
                self::send(['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => Activities::newId(), 'type' => 'Delete', 'actor' => Actor::id(), 'to' => [Activities::PUBLIC],
                    'object' => ['id' => $doc['id'], 'type' => 'Tombstone']], $audience, $store);
            }
        }
        $store->setPostStatus($id, 'deleted');
    }

    /** Queues an activity for every follower server plus any extra inboxes, each once. */
    private static function send(array $activity, array $extra, Store $store): void
    {
        foreach (array_unique(array_merge($store->followerInboxes(), $extra)) as $inbox) {
            $store->queueDelivery($inbox, $activity);
        }
    }

    /**
     * Whether a URL is a fediverse post, and whose.
     * @return array{id:string, author:string, inbox:string, handle:?string}|null null when it is not.
     * @throws TemporaryError
     */
    public static function resolve(string $url, Store $store): ?array
    {
        if (!str_starts_with($url, 'https://') || str_starts_with($url, Config::publicOrigin() . '/')) {
            return null;
        }
        $r = Remote::get($url, $store);
        if ($r === null || $r['status'] >= 500 || $r['status'] === 429) {
            throw new TemporaryError('Could not reach ' . $url);
        }
        $doc = $r['doc'];
        if ($r['status'] !== 200 || $doc === null || !is_string($doc['id'] ?? null)) {
            return null;
        }
        $host = strtolower((string) parse_url($doc['id'], PHP_URL_HOST));
        $author = $doc['attributedTo'] ?? null;
        $author = is_array($author) ? ($author['id'] ?? ($author[0]['id'] ?? $author[0] ?? null)) : $author;
        if ($host !== strtolower((string) parse_url($url, PHP_URL_HOST)) || !is_string($author) || strtolower((string) parse_url($author, PHP_URL_HOST)) !== $host) {
            return null; // Only trust a post that its own server vouches for.
        }
        $actor = $store->actor($author);
        if ($actor === null || $actor['gone'] || $actor['inbox'] === null) {
            $a = Remote::get($author, $store);
            if ($a === null || $a['status'] >= 500) {
                throw new TemporaryError('Could not reach ' . $author);
            }
            if ($a['status'] !== 200 || $a['doc'] === null) {
                return null;
            }
            try {
                $parsed = Remote::parseActor($a['doc'], (string) ($a['doc']['publicKey']['id'] ?? ''));
            } catch (\RuntimeException) {
                return null;
            }
            $store->saveActor($parsed);
            $actor = $store->actor($parsed['id']);
        }
        return ['id' => $doc['id'], 'author' => $actor['id'], 'inbox' => $actor['inbox'], 'handle' => $actor['handle']];
    }
}
