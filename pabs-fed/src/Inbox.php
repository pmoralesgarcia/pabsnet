<?php

namespace Fed;

/**
 * Accepts activities from other servers. It only screens and queues them, so it stays fast under load:
 * the worker verifies signatures and acts on them.
 */
class Inbox
{
    public const MAX_BODY = 262144;

    /** Where the request path is kept among the stored headers. Not a real header: a sent one is dropped. */
    public const PATH_KEY = ' path';

    /** @return array{0:int, 1:string} HTTP status and a short reason. */
    public static function receive(string $contentType, string $body, array $headers, string $ip, Store $store, string $path = '/ap/inbox'): array
    {
        if (!preg_match('#^application/(activity\+json|ld\+json|json)\b#i', trim($contentType))) {
            return [415, 'Send application/activity+json'];
        }
        if ($body === '' || strlen($body) > self::MAX_BODY) {
            return [413, 'Body is empty or too large'];
        }
        $sig = HttpSignature::parse($headers['signature'] ?? null);
        if ($sig === null) {
            return [401, 'Requests must be signed'];
        }
        $keyHost = strtolower((string) parse_url($sig['keyId'], PHP_URL_HOST));
        if ($keyHost === '' || !Config::allow('inbox:' . $keyHost, 600, 60)) {
            return [429, 'Slow down'];
        }
        if (Config::isBlocked($keyHost)) {
            return [403, 'Blocked'];
        }
        $activity = json_decode($body, true);
        if (!is_array($activity) || !is_string($activity['type'] ?? null) || !is_string($activity['actor'] ?? null)) {
            return [400, 'Not an activity'];
        }
        // The key must belong to the server the actor is on, or anyone could claim to be anyone.
        if (strtolower((string) parse_url($activity['actor'], PHP_URL_HOST)) !== $keyHost) {
            return [401, 'Key and actor are on different servers'];
        }
        // Servers announce every account deletion to everyone who ever saw the account.
        // None of those concern this account, so they are dropped here, as microblog.pub does.
        $object = $activity['object'] ?? null;
        // Deletions of followers and of anyone with replies or reactions here are kept, so the worker can remove them.
        if ($activity['type'] === 'Delete' && (is_string($object) ? $object : ($object['id'] ?? null)) === $activity['actor']
            && $store->follower($activity['actor']) === null && !$store->hasInteractionsBy($activity['actor'])) {
            return [202, 'Accepted'];
        }
        if ($store->pendingCount() >= Store::MAX_PENDING) {
            return [503, 'Busy, retry later'];
        }
        // Keep every header a signature might cover, minus anything secret.
        $keep = array_diff_key($headers, array_flip([App::PROXY_HEADER, 'cookie', 'authorization', self::PATH_KEY]));
        $keep[self::PATH_KEY] = $path;
        $store->queueIncoming($ip, $sig['keyId'], $activity, $keep, $body);
        return [202, 'Accepted'];
    }
}
