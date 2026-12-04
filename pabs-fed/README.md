# pabs-fed

The fediverse account **@pablo@lifeofpablo.com**. A small single-user ActivityPub server, loosely modelled
on [microblog.pub](https://sr.ht/~tsileo/microblog.pub/) (design only; none of its AGPL code is used).

The account lives on the website's own domain, `https://lifeofpablo.com/ap/pablo`, so the software behind
it can change without the account's address ever changing. Every server that follows you stores that
address forever.

## Where things run

| Host | Machine | What |
|---|---|---|
| `lifeofpablo.com` | website | Traefik forwards `/.well-known/{webfinger,nodeinfo,host-meta}`, `/ap/*` and any request asking for ActivityPub JSON to `fed.lifeofpablo.com`, adding `X-Pabs-Fed-Proxy` (see `lifeofpablo/traefik-files/traefik-dynamic.yml`) |
| `fed.lifeofpablo.com` | pabsnet | This container. `/admin` is here and is never reachable through `lifeofpablo.com` |
| `social.lifeofpablo.com` | pabsnet | The old Mastodon. Every address answers **410 Gone**, so other servers forget the old account |

Because requests arrive with `Host: fed.lifeofpablo.com`, every address is built from `FED_PUBLIC_URL`
and signatures are checked against its host. Public paths requested without the proxy secret get
421 with a pointer to the real address.

## Status

- **Phase 0–1:** WebFinger, actor, NodeInfo, host-meta, empty outbox, inbox that screens and queues,
  410 for the old server, admin with OIDC / IndieAuth / password.
- **Phase 2:** the worker (`pabs-fed-worker`) verifies every queued activity's signature (against
  the time it arrived, so a backlog still verifies) and acts on it:
  - **Follow:** adds the follower and sends Accept. **Undo Follow:** removes them. **Delete** of an
    account: removes it, even when its key already answers 410. **Update** of a profile: refreshes it.
  - Likes, boosts and replies are kept as `stored` for phase 4.
  - Deliveries are signed, sent once per server (shared inbox), and retried with backoff (1 minute
    doubling to a day, 12 tries). A 410 drops that follower; other 4xx give up.
  - Keys are cached for 3 days and fetched again when a signature fails, so key rotation works.
  - Admin: followers (with Remove, which sends Reject), received and sent activity, and avatar/header
    upload. Uploads lose their EXIF/GPS data and go to **Backblaze B2** (or the data volume), and followers'
    servers get an Update.
- **Phase 3:** the website's posts go to followers. The worker reads the site's RSS feeds
  (`FED_FEEDS`; the main feed leaves out notes, so both are read) every 5 minutes, so a post goes out
  once it is live, whether it came through Micropub or not.
  - The first check takes a snapshot and sends nothing. Posts first seen more than 2 days after they
    were published (`FED_MAX_AGE`) are never sent either. At most 10 new posts per check.
  - `/blog/` posts are **Articles** (title and link on Mastodon). Notes are **Notes**, with their
    images as attachments (up to 4). Scripts, styles and handlers are removed; links made absolute.
  - **Check-ins** lose their coordinates and map; the venue and town stay. `FED_CHECKINS=skip` sends none.
  - A **reply** to a fediverse post threads under it, mentions its author and reaches their inbox.
    A **like** becomes a Like to the author; a **repost** becomes a boost. Pointed at a page that is not
    on the fediverse, they go out as ordinary notes with their "Replying to…" line.
  - Edits on the site send an **Update**. **Take back** in the admin sends a Delete (or an Undo).
  - Each post's address is `/ap/pablo/posts/<id>`, with its `url` the permalink. The website's Traefik
    also sends any request asking for `application/activity+json` here, so pasting a permalink (or the
    home page) into Mastodon's search finds the post (or the account).
- **Phase 4 (this):** replies, likes and boosts of the site's posts show on the website.
  - The worker matches replies (by `inReplyTo`, the post's address or its permalink), likes and boosts
    to your posts, and handles their Undo, Update and Delete. Only the author can edit or remove theirs;
    a deleted account takes its responses with it. Activities kept as `stored` before this phase are
    looked at again on upgrade.
  - Private messages are never shown, and cannot be switched on. Mentions that are not replies are
    listed in the admin only.
  - Shown at once, like webmentions (`FED_INTERACTIONS=review` holds them for approval). The admin
    lists them with Hide / Show / Approve.
  - `GET /api/interactions?target=<permalink>` on `fed.lifeofpablo.com` returns what is visible for a
    post (replies with plain-text content, likes, boosts, and each author's name, handle, link and avatar).
    The website's `responses.html` layout (lifeofpablo repo) merges it with selfauth's webmentions,
    caches it for 5 minutes, and keeps the last copy if pabs-fed is down.
  - With `FED_CACHE_AVATARS=true`, commenters' avatars are copied (metadata stripped) to B2 or the data
    volume, so the website does not load images from other servers. Copied again when they change.

## Settings

| Variable | Purpose |
|---|---|
| `FED_PUBLIC_URL` | Origin the account lives on, e.g. `https://lifeofpablo.com`. **Never change it once people follow you.** |
| `FED_APP_URL` | This service's own URL (admin, IndieAuth `client_id`) |
| `FED_USERNAME` | The part before the `@` |
| `FED_NAME`, `FED_SUMMARY`, `FED_ICON`, `FED_HEADER`, `FED_PROFILE_URL` | Profile. Summary is plain text |
| `FED_ALSO_KNOWN_AS` | Other accounts that are you, for moving followers later |
| `FED_GONE_HOSTS` | Hosts that answer 410 to everything |
| `FED_PROXY_SECRET` | Shared with the website's Traefik (`PABS_FED_PROXY_SECRET` there) |
| `FED_TRUST_PROXY` | `true` behind Traefik, which appends the real address to `X-Forwarded-For` |
| `FED_DB_PATH`, `FED_SESSION_PATH` | Keep both on the data volume |
| `FED_ADMIN_AUTH` | Which sign-in methods to offer: any of `oidc,indieauth,password`. A method also needs its settings below |
| `FED_ADMIN_ME` | Website allowed to sign in with IndieAuth, e.g. `https://lifeofpablo.com/` |
| `FED_ADMIN_PASSWORD_HASH` | From `php bin/hash-password.php` |
| `FED_OIDC_ISSUER`, `FED_OIDC_CLIENT_ID`, `FED_OIDC_CLIENT_SECRET`, `FED_OIDC_SCOPES` | OIDC provider, e.g. Kanidm |
| `FED_OIDC_ALLOWED_EMAILS`, `FED_OIDC_ALLOWED_SUBJECTS` | Who may sign in with OIDC. Required: without one, OIDC stays off |
| `FED_MEDIA_STORAGE` | `b2` for Backblaze, otherwise the data volume (served at `FED_APP_URL/media/`) |
| `FED_B2_KEY_ID`, `FED_B2_APP_KEY`, `FED_B2_BUCKET_ID` | B2 application key and bucket. Compose reuses selfauth's Micropub ones |
| `FED_MEDIA_URL`, `FED_B2_PREFIX` | Public base for B2 files (`https://static.lifeofpablo.com`) and the folder in the bucket (`media/fed`) |
| `FED_FEEDS` | Site feeds to watch, space-separated |
| `FED_POLL_INTERVAL`, `FED_MAX_AGE` | Seconds between checks (300), and the age past which a newly seen post is not sent (172800) |
| `FED_ARTICLE_PATHS` | Paths whose posts are Articles (`/blog/`) |
| `FED_CHECKINS` | `text` (default) or `skip` |
| `FED_INTERACTIONS` | `show` (default) or `review` |
| `FED_CACHE_AVATARS` | `true` to copy commenters' avatars to `FED_MEDIA_STORAGE` |
| `FED_BLOCKED_DOMAINS` | Servers whose activities are refused, with their subdomains |
| `FED_ALLOW_PRIVATE` | **Tests only.** Allows plain HTTP and private addresses |

## Deploying

1. **DNS:** point `fed.lifeofpablo.com` and `social.lifeofpablo.com` at the pabsnet machine.
2. **Secret:** make one (`openssl rand -hex 32`) and put it in both machines' `.env` as `PABS_FED_PROXY_SECRET`.
3. **Kanidm (optional):** create an OAuth2 client with redirect URL
   `https://fed.lifeofpablo.com/admin/oidc/callback`, then set `PABS_FED_OIDC_ISSUER`
   (`https://idm.lifeofpablo.com/oauth2/openid/<client>`), `PABS_FED_OIDC_CLIENT_ID` and
   `PABS_FED_OIDC_CLIENT_SECRET` in pabsnet's `.env`. Allowed emails reuse `SELFAUTH_OIDC_ALLOWED_EMAILS`.
4. **Password (optional):** `docker compose run --rm pabs-fed php /app/bin/hash-password.php`, then put
   it in `.env` in single quotes: `PABS_FED_ADMIN_PASSWORD_HASH='$argon2id$...'`.
5. pabsnet: `docker compose up -d --build pabs-fed pabs-fed-worker`. Then on the website machine: `docker compose up -d reverse-proxy`.
6. Sign in at `https://fed.lifeofpablo.com/admin`, follow the links under "Check it from outside", then
   search for `@pablo@lifeofpablo.com` from a Mastodon account.

Worker logs: `docker compose logs -f pabs-fed-worker`.

**Back up the `fed_data` volume.** It holds the account key. Lose it and you lose your followers again.

## Tests

```bash
php tests/run.php
```

These run unit tests, then the app and a fake OIDC/IndieAuth provider under PHP's built-in server.
