<?php

namespace Fed;

/**
 * The background half, as in microblog.pub: the inbox only queues, and this verifies and acts on
 * what was queued, watches the website for new posts, then delivers what this account sends,
 * retrying with backoff.
 * Run by bin/worker.php in its own container.
 */
class Worker
{
    /** @return int How many items it worked on. 0 means there was nothing to do. */
    public static function tick(Store $store): int
    {
        $done = 0;
        foreach ($store->dueIncoming() as $row) {
            self::processIncoming($row, $store);
            $done++;
        }
        if (Publisher::due($store)) {
            try {
                $summary = Publisher::poll($store);
                $done += $summary['sent'] + $summary['updated'];
            } catch (\Throwable $e) {
                $store->set('last_poll_error', $e->getMessage());
            }
        }
        foreach ($store->dueDeliveries() as $row) {
            self::deliver($row, $store);
            $done++;
        }
        return $done;
    }

    public static function processIncoming(array $row, Store $store): void
    {
        try {
            [$status, $note] = self::handle($row, $store);
            $store->finishIncoming((int) $row['id'], $status, $note);
        } catch (TemporaryError $e) {
            $store->retryIncoming((int) $row['id'], $e->getMessage());
        } catch (\Throwable $e) {
            // Anything else, including a bug, fails just this row so the queue keeps moving.
            $store->finishIncoming((int) $row['id'], 'failed', $e->getMessage());
        }
    }

    /** @return array{0:string, 1:?string} Status and a note for the admin. */
    private static function handle(array $row, Store $store): array
    {
        $headers = json_decode($row['headers'], true) ?: [];
        $activity = json_decode($row['body'], true);
        if (!is_array($activity)) {
            return ['failed', 'Not JSON'];
        }
        if (Config::isBlocked((string) parse_url($row['key_id'], PHP_URL_HOST))) {
            return ['ignored', 'Blocked server'];
        }
        $type = (string) $activity['type'];
        $object = $activity['object'] ?? null;
        $objectId = is_string($object) ? $object : (is_array($object) && is_string($object['id'] ?? null) ? $object['id'] : null);

        $actor = Remote::actorForKey($row['key_id'], $store);
        if ($actor['gone']) {
            // A deleted account's key can no longer be fetched. The 410 is proof enough that it is gone.
            if ($type === 'Delete' && $objectId === $activity['actor'] && $actor['id'] === $activity['actor']) {
                $store->removeFollower($activity['actor']);
                $store->removeInteractionsBy($activity['actor']);
                return ['done', 'Account deleted'];
            }
            return ['ignored', 'Sender is gone'];
        }
        $verified = false;
        foreach (self::candidatePaths($row, $headers) as $path) {
            if (HttpSignature::verify('POST', $path, $headers, $row['body'], (string) $actor['public_key'], (int) $row['received_at'])) {
                $verified = true;
                break;
            }
        }
        if (!$verified) {
            // Keys rotate. Fetch the actor again before giving up.
            $actor = Remote::actorForKey($row['key_id'], $store, true);
            foreach (self::candidatePaths($row, $headers) as $path) {
                if (!$actor['gone'] && HttpSignature::verify('POST', $path, $headers, $row['body'], (string) $actor['public_key'], (int) $row['received_at'])) {
                    $verified = true;
                    break;
                }
            }
        }
        if (!$verified) {
            return ['failed', 'Signature did not verify'];
        }
        if ($actor['id'] !== $activity['actor']) {
            return ['failed', 'Signed by ' . $actor['id'] . ', not the actor'];
        }

        switch ($type) {
            case 'Follow':
                if ($objectId !== Actor::id()) {
                    return ['ignored', 'Follow for someone else'];
                }
                $store->addFollower($actor['id'], (string) $actor['inbox'], $actor['shared_inbox'], (string) ($activity['id'] ?? ''));
                $store->queueDelivery((string) $actor['inbox'], Activities::accept($activity));
                return ['done', 'Now following you'];
            case 'Undo':
                $follower = $store->follower($actor['id']);
                $isFollow = (is_array($object) && ($object['type'] ?? null) === 'Follow') || ($follower !== null && $objectId !== null && $objectId === $follower['follow_id']);
                if ($isFollow) {
                    $store->removeFollower($actor['id']);
                    return ['done', 'Unfollowed'];
                }
                return Interactions::handle($activity, $actor, $store);
            case 'Delete':
                if ($objectId === $actor['id']) {
                    $store->removeFollower($actor['id']);
                    $store->removeInteractionsBy($actor['id']);
                    $store->markActorGone($actor['id']);
                    return ['done', 'Account deleted'];
                }
                return Interactions::handle($activity, $actor, $store);
            case 'Update':
                if ($objectId === $actor['id']) {
                    Remote::actorForKey($row['key_id'], $store, true);
                    Avatars::ensure($actor['id'], $store);
                    return ['done', 'Profile refreshed'];
                }
                return Interactions::handle($activity, $actor, $store);
            case 'Accept':
            case 'Reject':
                return ['ignored', 'This account follows no one yet'];
            default:
                return Interactions::handle($activity, $actor, $store);
        }
    }

    /**
     * The path the sender signed, which the inbox records. Rows queued before it did that
     * try both inboxes; the signature still pins everything else.
     * @return string[]
     */
    private static function candidatePaths(array $row, array $headers): array
    {
        if (is_string($headers[Inbox::PATH_KEY] ?? null)) {
            return [$headers[Inbox::PATH_KEY]];
        }
        return ['/ap/' . Config::username() . '/inbox', '/ap/inbox'];
    }

    public static function deliver(array $row, Store $store): void
    {
        $r = Remote::post($row['inbox'], $row['body'], $store);
        $id = (int) $row['id'];
        if ($r === null) {
            $store->deliveryFailed($id, null, 'Could not connect');
        } elseif ($r['status'] >= 200 && $r['status'] < 300) {
            $store->deliverySent($id, $r['status']);
        } elseif ($r['status'] === 410) {
            // The follower's account is gone. Stop sending to it.
            $store->removeFollowersAt($row['inbox']);
            $store->deliveryFailed($id, 410, 'Gone', true);
        } elseif ($r['status'] >= 400 && $r['status'] < 500 && !in_array($r['status'], [401, 408, 429], true)) {
            $store->deliveryFailed($id, $r['status'], mb_substr(trim(strip_tags($r['body'])), 0, 200) ?: 'Refused', true);
        } else {
            // 5xx, 429 and 401 (often a key the other side has not refreshed yet) are worth retrying.
            $store->deliveryFailed($id, $r['status'], 'HTTP ' . $r['status']);
        }
    }
}
