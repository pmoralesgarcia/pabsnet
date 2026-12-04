<?php

namespace Fed;

/**
 * Everything pabs-fed keeps, in one SQLite file under data/ (back up that volume and you have it all).
 * Loosely modelled on microblog.pub: a key/value table for settings and keys, received activities
 * queued for the worker, outgoing deliveries with retries, cached remote actors, and follow relationships.
 */
class Store
{
    /** Incoming activities waiting for the worker. Past this, inboxes answer 503 so senders retry later. */
    public const MAX_PENDING = 5000;

    /** Attempts before an incoming activity or a delivery is given up on. */
    public const MAX_INCOMING_TRIES = 5;
    public const MAX_DELIVERY_TRIES = 12;

    private const SCHEMA_VERSION = 4;

    private \PDO $pdo;

    public function __construct(string $path)
    {
        $this->pdo = new \PDO('sqlite:' . $path);
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC);
        $this->pdo->exec('PRAGMA busy_timeout = 5000');
        $this->pdo->exec('PRAGMA journal_mode = WAL');
        $this->migrate();
    }

    public static function open(): self
    {
        static $store = null;
        return $store ??= new self(Config::dbPath());
    }

    private function migrate(): void
    {
        $version = (int) $this->pdo->query('PRAGMA user_version')->fetchColumn();
        if ($version < 1) {
            $this->pdo->exec('CREATE TABLE IF NOT EXISTS meta (key TEXT PRIMARY KEY, value TEXT NOT NULL)');
            // Raw activities as they arrived. The worker verifies the signature and acts on them.
            $this->pdo->exec('CREATE TABLE IF NOT EXISTS incoming (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                received_at INTEGER NOT NULL,
                remote_ip TEXT NOT NULL,
                key_id TEXT NOT NULL,
                activity_id TEXT,
                type TEXT NOT NULL,
                actor TEXT NOT NULL,
                headers TEXT NOT NULL,
                body TEXT NOT NULL,
                status TEXT NOT NULL DEFAULT \'pending\',
                error TEXT
            )');
            $this->pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS incoming_activity ON incoming (activity_id) WHERE activity_id IS NOT NULL');
            $this->pdo->exec('CREATE INDEX IF NOT EXISTS incoming_status ON incoming (status, id)');
            $this->pdo->exec('CREATE TABLE IF NOT EXISTS followers (
                actor TEXT PRIMARY KEY, inbox TEXT NOT NULL, shared_inbox TEXT, follow_id TEXT, created_at INTEGER NOT NULL
            )');
            $this->pdo->exec('CREATE TABLE IF NOT EXISTS following (
                actor TEXT PRIMARY KEY, follow_id TEXT NOT NULL, accepted INTEGER NOT NULL DEFAULT 0, created_at INTEGER NOT NULL
            )');
        }
        if ($version < 2) {
            $this->pdo->exec('ALTER TABLE incoming ADD COLUMN tries INTEGER NOT NULL DEFAULT 0');
            $this->pdo->exec('ALTER TABLE incoming ADD COLUMN next_try_at INTEGER NOT NULL DEFAULT 0');
            $this->pdo->exec('ALTER TABLE incoming ADD COLUMN processed_at INTEGER');
            // Remote actors, so keys and inboxes are not fetched for every activity.
            $this->pdo->exec('CREATE TABLE IF NOT EXISTS actors (
                id TEXT PRIMARY KEY, inbox TEXT, shared_inbox TEXT, key_id TEXT, public_key TEXT,
                name TEXT, handle TEXT, url TEXT, doc TEXT, fetched_at INTEGER NOT NULL, gone INTEGER NOT NULL DEFAULT 0
            )');
            // One row per activity per inbox, retried with backoff as microblog.pub does.
            $this->pdo->exec('CREATE TABLE IF NOT EXISTS outgoing (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                inbox TEXT NOT NULL,
                activity_id TEXT NOT NULL,
                type TEXT NOT NULL,
                body TEXT NOT NULL,
                tries INTEGER NOT NULL DEFAULT 0,
                next_try_at INTEGER NOT NULL,
                status TEXT NOT NULL DEFAULT \'pending\',
                last_status INTEGER,
                last_error TEXT,
                created_at INTEGER NOT NULL,
                updated_at INTEGER NOT NULL
            )');
            $this->pdo->exec('CREATE INDEX IF NOT EXISTS outgoing_due ON outgoing (status, next_try_at)');
        }
        if ($version < 3) {
            // The website's posts as fediverse objects. status: sent, baseline (was already on the
            // site when pabs-fed started, so never delivered), skipped, or deleted.
            $this->pdo->exec('CREATE TABLE IF NOT EXISTS posts (
                id TEXT PRIMARY KEY,
                url TEXT NOT NULL UNIQUE,
                type TEXT NOT NULL,
                doc TEXT NOT NULL,
                content_hash TEXT NOT NULL,
                audience TEXT NOT NULL DEFAULT \'[]\',
                published INTEGER NOT NULL,
                status TEXT NOT NULL,
                sent_at INTEGER,
                updated_at INTEGER NOT NULL
            )');
            $this->pdo->exec('CREATE INDEX IF NOT EXISTS posts_published ON posts (status, published)');
        }
        if ($version < 4) {
            // Replies, likes and boosts of the site's posts (and mentions), shown on the website.
            $this->pdo->exec('CREATE TABLE IF NOT EXISTS interactions (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                activity_id TEXT NOT NULL UNIQUE,
                kind TEXT NOT NULL,
                post_id TEXT,
                actor TEXT NOT NULL,
                url TEXT,
                content TEXT NOT NULL DEFAULT \'\',
                published INTEGER NOT NULL,
                status TEXT NOT NULL,
                created_at INTEGER NOT NULL,
                updated_at INTEGER NOT NULL
            )');
            $this->pdo->exec('CREATE INDEX IF NOT EXISTS interactions_post ON interactions (post_id, status)');
            $this->pdo->exec('ALTER TABLE actors ADD COLUMN icon TEXT');
            $this->pdo->exec('ALTER TABLE actors ADD COLUMN icon_cached TEXT');
            $this->pdo->exec('ALTER TABLE actors ADD COLUMN icon_source TEXT');
            // Activities kept for this phase get a second look now that it can act on them.
            $this->pdo->exec("UPDATE incoming SET status = 'pending', next_try_at = 0 WHERE status = 'stored'");
        }
        $this->pdo->exec('PRAGMA user_version = ' . self::SCHEMA_VERSION);
    }

    // ---- interactions --------------------------------------------------------------------

    public function saveInteraction(string $activityId, string $kind, ?string $postId, string $actor, ?string $url, string $content, int $published, string $status): void
    {
        $now = time();
        // A repeat (say, an Update) keeps the moderation decision already made.
        $this->pdo->prepare('INSERT INTO interactions (activity_id, kind, post_id, actor, url, content, published, status, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON CONFLICT(activity_id) DO UPDATE SET content = excluded.content, url = excluded.url, updated_at = excluded.updated_at')
            ->execute([$activityId, $kind, $postId, $actor, $url, $content, $published, $status, $now, $now]);
    }

    public function interaction(string $activityId): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM interactions WHERE activity_id = ?');
        $st->execute([$activityId]);
        return $st->fetch() ?: null;
    }

    /** Only the actor who made it can take it back. @return bool whether one was removed. */
    public function removeInteraction(string $activityId, string $actor): bool
    {
        $st = $this->pdo->prepare('DELETE FROM interactions WHERE activity_id = ? AND actor = ?');
        $st->execute([$activityId, $actor]);
        return $st->rowCount() > 0;
    }

    /** A like or boost undone by naming its object rather than the activity. */
    public function removeReaction(string $kind, ?string $postId, string $actor): bool
    {
        $st = $this->pdo->prepare('DELETE FROM interactions WHERE kind = ? AND post_id = ? AND actor = ?');
        $st->execute([$kind, $postId, $actor]);
        return $st->rowCount() > 0;
    }

    public function hasInteractionsBy(string $actor): bool
    {
        $st = $this->pdo->prepare('SELECT 1 FROM interactions WHERE actor = ? LIMIT 1');
        $st->execute([$actor]);
        return (bool) $st->fetchColumn();
    }

    public function removeInteractionsBy(string $actor): void
    {
        $this->pdo->prepare('DELETE FROM interactions WHERE actor = ?')->execute([$actor]);
    }

    public function setInteractionStatus(int $id, string $status): void
    {
        // Private messages stay private: only public replies and reactions can be shown or hidden.
        $this->pdo->prepare("UPDATE interactions SET status = ?, updated_at = ? WHERE id = ? AND status IN ('visible', 'pending', 'hidden')")->execute([$status, time(), $id]);
    }

    /** @return array<int, array<string,mixed>> With what is known of each author. */
    public function interactionsFor(string $postId, bool $visibleOnly = true): array
    {
        $st = $this->pdo->prepare('SELECT i.*, a.name, a.handle, a.url AS author_url, COALESCE(a.icon_cached, a.icon) AS photo FROM interactions i LEFT JOIN actors a ON a.id = i.actor
            WHERE i.post_id = ?' . ($visibleOnly ? " AND i.status = 'visible'" : '') . ' ORDER BY i.published');
        $st->execute([$postId]);
        return $st->fetchAll();
    }

    /** @return array<int, array<string,mixed>> */
    public function recentInteractions(int $limit = 30): array
    {
        $st = $this->pdo->prepare('SELECT i.*, a.name, a.handle, a.url AS author_url, p.url AS post_url FROM interactions i LEFT JOIN actors a ON a.id = i.actor LEFT JOIN posts p ON p.id = i.post_id ORDER BY i.id DESC LIMIT ?');
        $st->bindValue(1, $limit, \PDO::PARAM_INT);
        $st->execute();
        return $st->fetchAll();
    }

    public function setActorIconCache(string $id, ?string $cached, ?string $source): void
    {
        $this->pdo->prepare('UPDATE actors SET icon_cached = ?, icon_source = ? WHERE id = ?')->execute([$cached, $source, $id]);
    }

    // ---- posts ---------------------------------------------------------------------------

    public function post(string $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM posts WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch() ?: null;
    }

    public function postByUrl(string $url): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM posts WHERE url = ?');
        $st->execute([$url]);
        return $st->fetch() ?: null;
    }

    /** $audience: extra inboxes beyond followers (a reply's author), for later Updates and Deletes. */
    public function savePost(string $id, string $url, string $type, array $doc, string $hash, int $published, string $status, array $audience = []): void
    {
        $now = time();
        $this->pdo->prepare('INSERT INTO posts (id, url, type, doc, content_hash, audience, published, status, sent_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON CONFLICT(id) DO UPDATE SET type = excluded.type, doc = excluded.doc, content_hash = excluded.content_hash, audience = excluded.audience,
            status = excluded.status, sent_at = COALESCE(posts.sent_at, excluded.sent_at), updated_at = excluded.updated_at')->execute([
            $id, $url, $type, json_encode($doc, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $hash, json_encode(array_values($audience)),
            $published, $status, $status === 'sent' ? $now : null, $now,
        ]);
    }

    public function setPostStatus(string $id, string $status): void
    {
        $this->pdo->prepare('UPDATE posts SET status = ?, updated_at = ? WHERE id = ?')->execute([$status, time(), $id]);
    }

    /** @return array<int, array<string,mixed>> Posts others may see (sent and baseline), newest first. */
    public function publicPosts(int $limit, int $offset = 0): array
    {
        $st = $this->pdo->prepare("SELECT * FROM posts WHERE status IN ('sent', 'baseline') AND type IN ('Note', 'Article', 'Announce') ORDER BY published DESC LIMIT ? OFFSET ?");
        $st->bindValue(1, $limit, \PDO::PARAM_INT);
        $st->bindValue(2, $offset, \PDO::PARAM_INT);
        $st->execute();
        return $st->fetchAll();
    }

    public function publicPostCount(): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM posts WHERE status IN ('sent', 'baseline') AND type IN ('Note', 'Article', 'Announce')")->fetchColumn();
    }

    /** @return array<int, array<string,mixed>> */
    public function recentPosts(int $limit = 20): array
    {
        $st = $this->pdo->prepare('SELECT id, url, type, status, published, sent_at FROM posts ORDER BY published DESC LIMIT ?');
        $st->bindValue(1, $limit, \PDO::PARAM_INT);
        $st->execute();
        return $st->fetchAll();
    }

    // ---- meta ----------------------------------------------------------------------------

    public function get(string $key): ?string
    {
        $st = $this->pdo->prepare('SELECT value FROM meta WHERE key = ?');
        $st->execute([$key]);
        $value = $st->fetchColumn();
        return $value === false ? null : $value;
    }

    public function set(string $key, string $value): void
    {
        $this->pdo->prepare('INSERT INTO meta (key, value) VALUES (?, ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value')->execute([$key, $value]);
    }

    /** Sets a value only if none exists yet, and returns whichever value won. Safe when two requests race on first start. */
    public function setOnce(string $key, string $value): string
    {
        $this->pdo->prepare('INSERT OR IGNORE INTO meta (key, value) VALUES (?, ?)')->execute([$key, $value]);
        return (string) $this->get($key);
    }

    public function delete(string $key): void
    {
        $this->pdo->prepare('DELETE FROM meta WHERE key = ?')->execute([$key]);
    }

    // ---- incoming ------------------------------------------------------------------------

    public function pendingCount(): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM incoming WHERE status = 'pending'")->fetchColumn();
    }

    /** @return bool false when the same activity id was already queued. */
    public function queueIncoming(string $ip, string $keyId, array $activity, array $headers, string $body): bool
    {
        $st = $this->pdo->prepare('INSERT OR IGNORE INTO incoming (received_at, remote_ip, key_id, activity_id, type, actor, headers, body) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        $st->execute([
            time(), $ip, $keyId,
            is_string($activity['id'] ?? null) ? $activity['id'] : null,
            (string) $activity['type'], (string) $activity['actor'],
            json_encode($headers, JSON_UNESCAPED_SLASHES), $body,
        ]);
        return $st->rowCount() === 1;
    }

    /** @return array<int, array<string,mixed>> */
    public function dueIncoming(int $limit = 20): array
    {
        $st = $this->pdo->prepare("SELECT * FROM incoming WHERE status = 'pending' AND next_try_at <= ? ORDER BY id LIMIT ?");
        $st->bindValue(1, time(), \PDO::PARAM_INT);
        $st->bindValue(2, $limit, \PDO::PARAM_INT);
        $st->execute();
        return $st->fetchAll();
    }

    /** $status: done (acted on), stored (kept for later phases), ignored, or failed. */
    public function finishIncoming(int $id, string $status, ?string $error = null): void
    {
        $this->pdo->prepare('UPDATE incoming SET status = ?, error = ?, processed_at = ? WHERE id = ?')->execute([$status, $error, time(), $id]);
    }

    /** A remote server was down: try again later, and give up after a few attempts. */
    public function retryIncoming(int $id, string $error): void
    {
        $st = $this->pdo->prepare('SELECT tries FROM incoming WHERE id = ?');
        $st->execute([$id]);
        $tries = (int) $st->fetchColumn() + 1;
        if ($tries >= self::MAX_INCOMING_TRIES) {
            $this->pdo->prepare("UPDATE incoming SET tries = ?, status = 'failed', error = ?, processed_at = ? WHERE id = ?")->execute([$tries, $error, time(), $id]);
            return;
        }
        $this->pdo->prepare('UPDATE incoming SET tries = ?, error = ?, next_try_at = ? WHERE id = ?')->execute([$tries, $error, time() + 60 * (2 ** $tries), $id]);
    }

    /** @return array<int, array<string,mixed>> */
    public function recentIncoming(int $limit = 20): array
    {
        $st = $this->pdo->prepare('SELECT id, received_at, type, actor, status, error FROM incoming ORDER BY id DESC LIMIT ?');
        $st->bindValue(1, $limit, \PDO::PARAM_INT);
        $st->execute();
        return $st->fetchAll();
    }

    // ---- actors --------------------------------------------------------------------------

    public function actor(string $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM actors WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch() ?: null;
    }

    public function actorByKey(string $keyId): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM actors WHERE key_id = ? AND gone = 0');
        $st->execute([$keyId]);
        return $st->fetch() ?: null;
    }

    public function saveActor(array $a): void
    {
        $this->pdo->prepare('INSERT INTO actors (id, inbox, shared_inbox, key_id, public_key, name, handle, url, icon, doc, fetched_at, gone)
            VALUES (:id, :inbox, :shared_inbox, :key_id, :public_key, :name, :handle, :url, :icon, :doc, :fetched_at, 0)
            ON CONFLICT(id) DO UPDATE SET inbox = excluded.inbox, shared_inbox = excluded.shared_inbox, key_id = excluded.key_id,
            public_key = excluded.public_key, name = excluded.name, handle = excluded.handle, url = excluded.url, icon = excluded.icon,
            doc = excluded.doc, fetched_at = excluded.fetched_at, gone = 0')->execute([
            'id' => $a['id'], 'inbox' => $a['inbox'], 'shared_inbox' => $a['shared_inbox'], 'key_id' => $a['key_id'],
            'public_key' => $a['public_key'], 'name' => $a['name'], 'handle' => $a['handle'], 'url' => $a['url'],
            'icon' => $a['icon'] ?? null, 'doc' => $a['doc'], 'fetched_at' => time(),
        ]);
    }

    public function markActorGone(string $id): void
    {
        $this->pdo->prepare('INSERT INTO actors (id, fetched_at, gone) VALUES (?, ?, 1) ON CONFLICT(id) DO UPDATE SET gone = 1, public_key = NULL, fetched_at = excluded.fetched_at')->execute([$id, time()]);
    }

    // ---- followers -----------------------------------------------------------------------

    public function addFollower(string $actor, string $inbox, ?string $sharedInbox, string $followId): void
    {
        $this->pdo->prepare('INSERT INTO followers (actor, inbox, shared_inbox, follow_id, created_at) VALUES (?, ?, ?, ?, ?)
            ON CONFLICT(actor) DO UPDATE SET inbox = excluded.inbox, shared_inbox = excluded.shared_inbox, follow_id = excluded.follow_id')
            ->execute([$actor, $inbox, $sharedInbox, $followId, time()]);
    }

    public function removeFollower(string $actor): bool
    {
        $st = $this->pdo->prepare('DELETE FROM followers WHERE actor = ?');
        $st->execute([$actor]);
        return $st->rowCount() === 1;
    }

    public function follower(string $actor): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM followers WHERE actor = ?');
        $st->execute([$actor]);
        return $st->fetch() ?: null;
    }

    /** @return array<int, array<string,mixed>> Followers with what is known of them, newest first. */
    public function followers(): array
    {
        return $this->pdo->query('SELECT f.*, a.name, a.handle, a.url FROM followers f LEFT JOIN actors a ON a.id = f.actor ORDER BY f.created_at DESC')->fetchAll();
    }

    /** @return string[] One inbox per server where possible, so a post reaches each server once. */
    public function followerInboxes(): array
    {
        return $this->pdo->query('SELECT DISTINCT COALESCE(shared_inbox, inbox) FROM followers ORDER BY 1')->fetchAll(\PDO::FETCH_COLUMN);
    }

    /** A follower's inbox answered 410: the account is gone. */
    public function removeFollowersAt(string $inbox): void
    {
        $this->pdo->prepare('DELETE FROM followers WHERE inbox = ?')->execute([$inbox]);
    }

    public function followerCount(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM followers')->fetchColumn();
    }

    public function followingCount(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM following WHERE accepted = 1')->fetchColumn();
    }

    // ---- outgoing ------------------------------------------------------------------------

    public function queueDelivery(string $inbox, array $activity): void
    {
        $now = time();
        $this->pdo->prepare('INSERT INTO outgoing (inbox, activity_id, type, body, next_try_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$inbox, $activity['id'], $activity['type'], json_encode($activity, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $now, $now, $now]);
    }

    /** @return array<int, array<string,mixed>> */
    public function dueDeliveries(int $limit = 20): array
    {
        $st = $this->pdo->prepare("SELECT * FROM outgoing WHERE status = 'pending' AND next_try_at <= ? ORDER BY next_try_at, id LIMIT ?");
        $st->bindValue(1, time(), \PDO::PARAM_INT);
        $st->bindValue(2, $limit, \PDO::PARAM_INT);
        $st->execute();
        return $st->fetchAll();
    }

    public function deliverySent(int $id, int $status): void
    {
        $this->pdo->prepare("UPDATE outgoing SET status = 'sent', tries = tries + 1, last_status = ?, last_error = NULL, updated_at = ? WHERE id = ?")->execute([$status, time(), $id]);
    }

    /** Backs off 1, 2, 4 ... minutes up to a day between tries; gives up when $final or after MAX_DELIVERY_TRIES. */
    public function deliveryFailed(int $id, ?int $status, string $error, bool $final = false): void
    {
        $st = $this->pdo->prepare('SELECT tries FROM outgoing WHERE id = ?');
        $st->execute([$id]);
        $tries = (int) $st->fetchColumn() + 1;
        $giveUp = $final || $tries >= self::MAX_DELIVERY_TRIES;
        $this->pdo->prepare('UPDATE outgoing SET tries = ?, status = ?, last_status = ?, last_error = ?, next_try_at = ?, updated_at = ? WHERE id = ?')->execute([
            $tries, $giveUp ? 'failed' : 'pending', $status, mb_substr($error, 0, 300), time() + min(86400, 60 * (2 ** ($tries - 1))), time(), $id,
        ]);
    }

    /** @return array<int, array<string,mixed>> */
    public function recentDeliveries(int $limit = 20): array
    {
        $st = $this->pdo->prepare('SELECT id, inbox, type, status, tries, last_status, last_error, updated_at FROM outgoing ORDER BY id DESC LIMIT ?');
        $st->bindValue(1, $limit, \PDO::PARAM_INT);
        $st->execute();
        return $st->fetchAll();
    }

    public function pendingDeliveryCount(): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM outgoing WHERE status = 'pending'")->fetchColumn();
    }
}
