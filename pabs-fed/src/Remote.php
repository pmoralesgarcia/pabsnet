<?php

namespace Fed;

/**
 * Talking to other servers: fetching actors and their keys, and delivering activities.
 * Every request is signed with the account key, so servers that require signed fetches
 * ("authorized fetch") answer too. All of it goes through SafeHttp: no private addresses.
 */
class Remote
{
    public const ACCEPT = 'application/activity+json, application/ld+json; profile="https://www.w3.org/ns/activitystreams"';
    private const ACTOR_TTL = 86400 * 3;

    /** @var null|callable(string, string, string[], ?string): ?array For tests. */
    public static $http = null;

    /** @return array{status:int, doc:?array}|null null when the server could not be reached. */
    public static function get(string $url, ?Store $store = null): ?array
    {
        $headers = array_merge(['Accept: ' . self::ACCEPT], self::signed('GET', $url, null, $store));
        $r = self::send('GET', $url, $headers, null);
        if ($r === null) {
            return null;
        }
        $doc = json_decode($r['body'], true);
        return ['status' => $r['status'], 'doc' => is_array($doc) ? $doc : null];
    }

    /** @return array{status:int, body:string}|null */
    public static function post(string $url, string $body, ?Store $store = null): ?array
    {
        $headers = array_merge(['Content-Type: application/activity+json', 'Accept: ' . self::ACCEPT], self::signed('POST', $url, $body, $store));
        return self::send('POST', $url, $headers, $body);
    }

    private static function signed(string $method, string $url, ?string $body, ?Store $store): array
    {
        // SafeHttp sets Host from the URL; sending our own copy as well would only risk a mismatch.
        return array_values(array_filter(
            HttpSignature::sign($method, $url, $body, Actor::keyId(), Keys::privatePem($store)),
            fn($line) => !str_starts_with($line, 'Host:')
        ));
    }

    private static function send(string $method, string $url, array $headers, ?string $body): ?array
    {
        if (self::$http !== null) {
            return (self::$http)($method, $url, $headers, $body);
        }
        return SafeHttp::request($method, $url, $headers, $body, false, 15);
    }

    /**
     * The actor that owns a signing key, fetched or from the cache.
     * @return array{gone:bool, id:string, inbox:?string, shared_inbox:?string, public_key:?string}
     * @throws TemporaryError when the owner's server is unreachable
     * @throws \RuntimeException when the key or actor is not usable
     */
    public static function actorForKey(string $keyId, Store $store, bool $refresh = false): array
    {
        if (!$refresh) {
            $cached = $store->actorByKey($keyId);
            if ($cached !== null && $cached['fetched_at'] > time() - self::ACTOR_TTL) {
                return self::row($cached);
            }
        }
        $base = preg_replace('/#.*$/', '', $keyId);
        $r = self::get($base, $store);
        if ($r === null || $r['status'] >= 500 || $r['status'] === 429) {
            throw new TemporaryError('Could not fetch ' . $base . ($r ? ' (HTTP ' . $r['status'] . ')' : ''));
        }
        if ($r['status'] === 410) {
            $store->markActorGone($base);
            return ['gone' => true, 'id' => $base, 'inbox' => null, 'shared_inbox' => null, 'public_key' => null];
        }
        if ($r['status'] !== 200 || $r['doc'] === null) {
            throw new \RuntimeException('Key ' . $keyId . ' answered HTTP ' . $r['status']);
        }
        $doc = $r['doc'];
        // Some servers (GoToSocial) put the key at its own address, pointing at its owner.
        if (is_string($doc['publicKeyPem'] ?? null) && is_string($doc['owner'] ?? null) && $doc['owner'] !== $base) {
            $owner = self::get($doc['owner'], $store);
            if ($owner === null || $owner['status'] >= 500) {
                throw new TemporaryError('Could not fetch ' . $doc['owner']);
            }
            if ($owner['status'] !== 200 || $owner['doc'] === null) {
                throw new \RuntimeException('Key owner answered HTTP ' . $owner['status']);
            }
            $doc = $owner['doc'];
        }
        $actor = self::parseActor($doc, $keyId);
        $store->saveActor($actor);
        return self::row($store->actor($actor['id']));
    }

    /** Checks an actor document and pulls out what is needed. */
    public static function parseActor(array $doc, string $keyId): array
    {
        $id = is_string($doc['id'] ?? null) ? $doc['id'] : '';
        $host = strtolower((string) parse_url($id, PHP_URL_HOST));
        if ($host === '' || $host !== strtolower((string) parse_url($keyId, PHP_URL_HOST))) {
            throw new \RuntimeException('Actor and key are on different servers');
        }
        $inbox = is_string($doc['inbox'] ?? null) ? $doc['inbox'] : null;
        if ($inbox === null || strtolower((string) parse_url($inbox, PHP_URL_HOST)) !== $host) {
            throw new \RuntimeException('Actor has no inbox on its own server');
        }
        $keys = $doc['publicKey'] ?? [];
        $keys = isset($keys['publicKeyPem']) ? [$keys] : (is_array($keys) ? $keys : []);
        $pem = null;
        foreach ($keys as $key) {
            if (is_array($key) && is_string($key['publicKeyPem'] ?? null) && (($key['id'] ?? null) === $keyId || ($keyId === $id && count($keys) === 1))) {
                $pem = $key['publicKeyPem'];
            }
        }
        if ($pem === null || openssl_pkey_get_public($pem) === false) {
            throw new \RuntimeException('Actor does not publish key ' . $keyId);
        }
        $shared = $doc['endpoints']['sharedInbox'] ?? null;
        $shared = is_string($shared) && strtolower((string) parse_url($shared, PHP_URL_HOST)) === $host ? $shared : null;
        $username = is_string($doc['preferredUsername'] ?? null) ? $doc['preferredUsername'] : null;
        $icon = $doc['icon'] ?? null;
        $icon = is_array($icon) && array_is_list($icon) ? ($icon[0] ?? null) : $icon;
        $icon = is_array($icon) ? ($icon['url'] ?? null) : $icon;
        $icon = is_array($icon) ? ($icon['href'] ?? null) : $icon;
        return [
            'id' => $id,
            'inbox' => $inbox,
            'shared_inbox' => $shared,
            'key_id' => $keyId,
            'public_key' => $pem,
            'name' => is_string($doc['name'] ?? null) ? mb_substr($doc['name'], 0, 200) : null,
            'handle' => $username !== null ? '@' . mb_substr($username, 0, 100) . '@' . $host : null,
            'url' => is_string($doc['url'] ?? null) && str_starts_with($doc['url'], 'https://') ? $doc['url'] : null,
            'icon' => is_string($icon) && str_starts_with($icon, 'https://') ? $icon : null,
            'doc' => json_encode($doc, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ];
    }

    private static function row(array $a): array
    {
        return ['gone' => (bool) $a['gone'], 'id' => $a['id'], 'inbox' => $a['inbox'], 'shared_inbox' => $a['shared_inbox'], 'public_key' => $a['public_key']];
    }
}
