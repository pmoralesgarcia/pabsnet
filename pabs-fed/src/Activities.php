<?php

namespace Fed;

/** Activities this account sends, and fan-out to followers. */
class Activities
{
    public const PUBLIC = 'https://www.w3.org/ns/activitystreams#Public';

    public static function newId(): string
    {
        return Actor::id() . '/activities/' . bin2hex(random_bytes(16));
    }

    /** Only the parts of a Follow that matter, so nothing odd from the sender is echoed back. */
    public static function followRef(array $follow): array
    {
        return ['id' => $follow['id'] ?? null, 'type' => 'Follow', 'actor' => $follow['actor'], 'object' => Actor::id()];
    }

    public static function accept(array $follow): array
    {
        return ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => self::newId(), 'type' => 'Accept', 'actor' => Actor::id(), 'object' => self::followRef($follow)];
    }

    /** Sent when removing a follower: Mastodon and others drop the follow when they see it. */
    public static function reject(string $followerId, ?string $followId): array
    {
        return ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => self::newId(), 'type' => 'Reject', 'actor' => Actor::id(),
            'object' => ['id' => $followId, 'type' => 'Follow', 'actor' => $followerId, 'object' => Actor::id()]];
    }

    /** Tells followers' servers the profile changed (name, avatar, header, key). */
    public static function updateProfile(Store $store): array
    {
        $doc = Actor::document($store);
        $context = $doc['@context'];
        unset($doc['@context']);
        return ['@context' => $context, 'id' => self::newId(), 'type' => 'Update', 'actor' => Actor::id(), 'to' => [self::PUBLIC], 'cc' => [Actor::id() . '/followers'], 'object' => $doc];
    }

    /** Queues one delivery per follower server. @return int How many inboxes. */
    public static function toFollowers(array $activity, Store $store): int
    {
        $inboxes = $store->followerInboxes();
        foreach ($inboxes as $inbox) {
            $store->queueDelivery($inbox, $activity);
        }
        return count($inboxes);
    }
}
