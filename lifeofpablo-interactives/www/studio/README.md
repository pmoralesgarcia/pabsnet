# Studio

A small CMS for interactive posts. You build a story from blocks in the browser, and Studio publishes it as a plain static page under this folder (for example `blog/my-trip/index.html`). Hand-made interactives here are never overwritten.

Open it at `https://interactives.lifeofpablo.com/studio/` (or wherever `site_url` points, plus `studio/`).

## Set up

Settings live in `studio/config.php` (copy `config.example.php`) or in `STUDIO_*` environment variables: `STUDIO_` plus the setting name in capitals, with lists comma-separated. The Dockerfile lets php-fpm see those variables.

### Sign in with Kanidm (OIDC)

Make a group for the people who may use Studio, and add yourself:

```
kanidm group create interactives-studio-users
kanidm group add-members interactives-studio-users pablo
```

(Kanidm names must be unique across groups and clients, so the group can't also be called `interactives-studio`.)

Then create the client and give only that group access:

```
kanidm system oauth2 create interactives-studio "Interactives Studio" https://interactives.lifeofpablo.com/studio/
kanidm system oauth2 add-redirect-url interactives-studio https://interactives.lifeofpablo.com/studio/oidc.php
kanidm system oauth2 update-scope-map interactives-studio interactives-studio-users openid profile email
kanidm system oauth2 show-basic-secret interactives-studio
```

Then set:

```
STUDIO_OIDC_ISSUER=https://idm.lifeofpablo.com/oauth2/openid/interactives-studio
STUDIO_OIDC_CLIENT_ID=interactives-studio
STUDIO_OIDC_CLIENT_SECRET=<the secret from show-basic-secret>
STUDIO_OIDC_ALLOWED_EMAILS=<your email>
```

There are two locks: Kanidm only lets members of `interactives-studio-users` sign in to this client, and Studio only lets in accounts on its own allow-list. Any OpenID Connect provider works the same way.

### Or a password (also works as a backup)

```
php -r 'echo password_hash(readline("Password: "), PASSWORD_DEFAULT), "\n";'
```

Put the result in `password_hash` or `STUDIO_PASSWORD_HASH`. Leave it empty to allow OIDC only.

### Uploads to Backblaze B2

Make a B2 application key limited to the `lifeofpablo` bucket (read and write), then set:

```
STUDIO_MEDIA_STORAGE=s3
STUDIO_S3_KEY_ID=<keyID>
STUDIO_S3_SECRET=<applicationKey>
```

The other S3 settings default to the bucket behind static.lifeofpablo.com: endpoint `https://s3.us-east-005.backblazeb2.com`, region `us-east-005`, bucket `lifeofpablo`, folder `interactives/`, public address `https://static.lifeofpablo.com`. Studio keeps a list of what it uploaded in `data/media.json`, so the media library never has to list the bucket. Without these settings, uploads go to `www/media/` instead.

### Lighter photos and videos

- **Photos** are scaled down in the browser before they upload, then again on the server: at most 2400 px on the longest side, saved as JPEG at quality 82 (PNGs with transparency stay PNG). Studio also saves 800 and 1600 px copies (the `-w2400` in the name says so), and pages let each browser pick the size it needs. The server also turns phone photos upright and removes their metadata, including GPS location. GIFs are left alone, since they may be animated.
- **Videos** (MOV, MP4 or WebM, up to 600 MB) are converted in the background to MP4 with H.264 video and AAC sound, which every browser plays, at most 1080p, with a poster frame. The editor says when each one is ready, fills in the poster, and won't publish a story while one of its videos is still converting. This needs `ffmpeg`, which the Dockerfile installs; without it, videos upload as they are (up to 40 MB).
- Change the limits with `image_max_px`, `image_quality`, `video_max_px` and `max_video_mb` (or `STUDIO_IMAGE_MAX_PX` and so on). Files already in the library aren't changed.

### Files and permissions

PHP (www-data) needs write access to:
- `studio/data/` for posts, revisions, the media list and the sign-in log
- `media/`, only when uploads stay local
- the web root itself, so it can create `blog/<post>/` folders when publishing

On the server, from the repo root, give the container's www-data user (id 33) write access without taking the files away from you:

```
sudo chgrp -R 33 lifeofpablo-interactives/www && sudo chmod -R g+rwX lifeofpablo-interactives/www
```

### Deploying

The `interactives` service in `docker-compose.yml` serves this folder at interactives.lifeofpablo.com through Traefik. Its non-secret settings are in `docker-compose.yml`; the secrets come from the 1Password item `interactives-studio` in the `pablo` vault, with the fields `STUDIO_OIDC_CLIENT_SECRET`, `STUDIO_OIDC_ALLOWED_EMAILS`, `STUDIO_S3_KEY_ID` and `STUDIO_S3_SECRET`.

- `.github/workflows/docker.yml` writes those into the server's `.env` and restarts the stack. It runs when `docker-compose.yml`, the Dockerfile or the nginx config changes.
- `.github/workflows/interactives.yml` runs when anything in `www/` changes. It only pulls, because `www/` is mounted into the container.

Anything else, such as a backup `STUDIO_PASSWORD_HASH`, can go in `lifeofpablo-interactives/.env` on the server (see `../../.env.example`). Settings in `docker-compose.yml` win over that file.

Stories published from Studio exist only on the server: the posts are in `studio/data/` (not in git) and the pages are files in `www/`. Back up `studio/data/`. If you change a published page in git as well as in Studio, the next `git pull` on the server stops at that file.

`../nginx/default.conf` blocks `studio/data/` and `studio/inc/`, and never runs PHP in `media/`.

### Settings page

**Settings** on the story list changes your name, photo, language, home page, menu links and webmention endpoint. They're saved in `data/settings.json`. A `STUDIO_` environment variable for the same setting wins, and the page shows it as locked. Published pages keep the old values until they're published again; **Republish all stories** does that in one go, and skips any story with unpublished changes.

### Unpublishing

**Unpublish** sits next to Publish in the editor, and on each published story in the list. It removes the page and its folder, and drops it off the homepage. The story stays in Studio as a draft.

### Live data from APIs

The **Live data** block (under Interactive) shows JSON from any `https://` API as a list, a table or a big number:

1. Paste the API address and click **Load data**. Studio fetches it from the server and lists the fields it found.
2. **Where the data is** points at the part you want, like `results`, `data.items` or `stats.total`. `length` gives the size of a list.
3. For a list, write each line with `{{field}}`, like `**{{name}}**: {{score}}` or `[{{title}}]({{url}})`.

Studio saves a copy of the data with the story and fetches it again every time you publish. Set **Update the data** to *every visit* to have readers' browsers fetch it when they open the page (the saved copy shows until it arrives, or if the API fails). That only works with APIs that allow browser requests (CORS), and visitors can see the address, so keep API keys out of it.

The server only calls public addresses: it refuses private and local networks, and stops after 10 seconds or 2 MB.

### Feed, sitemap and webmentions

- `/feed.xml` (RSS) and `/sitemap.xml` list every story on the homepage, built from the published pages. Stories and the homepage link to the feed, and `robots.txt` points to the sitemap.
- Each story shows its webmentions at the end, read from the webmention endpoint in Settings (selfauth's public `?target=` API), with a form readers can use to send one.

### While you're signed in

Published stories show an **Edit in Studio** button in the corner, which opens that story in the editor. Studio sets a small `studio_hint` cookie when you sign in, so visitors' browsers never even ask; `whoami.php` checks the real session.

### Before publishing

If photos have no description (alt text), Publish lists them so you can describe each one, or publish anyway. Cover photos are treated as decoration and skipped.

### Keeping live data fresh

`bin/refresh-live.php` refetches every Live data block in published stories and rebuilds their pages, skipping stories with unpublished changes. The "Refresh interactives live data" GitHub workflow runs it nightly; run it by hand with `docker exec -u www-data interactives php /var/www/html/studio/bin/refresh-live.php`. It builds pages with Node.js (`bin/render.mjs`), which the Dockerfile installs.

### Custom code

- The **Custom HTML** block puts any HTML, iframe or script in the middle of a story.
- The **Story** tab has CSS for that story, plus code for `<head>` and for the end of the page.
- Scripts run in Preview and on the published page. They don't run in the editor, so a broken script can't lock you out of it.

## How it fits together

| Path | What it is |
| --- | --- |
| `studio/index.php` | Sign-in page and the editor app |
| `studio/api.php` | JSON API: posts, revisions, media, publish |
| `studio/app/blocks.js` | Every block: its fields and its HTML. Add new block types here |
| `studio/app/render.js` | Builds full pages and the themes |
| `studio/app/editor.js` | The editor UI |
| `assets/story/story.css`, `story.js` | Shared by every published story: styles, scroll animations, scrollytelling, counters, sliders, quizzes, maps, live data |
| `studio/data/` | Posts as JSON, a snapshot every few minutes (`revisions/`), and the Settings page values |
| `studio/inc/` | OIDC sign-in, JWT checks (both from pabs-fed), the S3 uploader, and the API fetcher for Live data |
| `studio/bin/transcode.php` | Converts one uploaded video to MP4 in the background (started by the upload) |
| `media/` | Uploaded photos, video and audio, when not using B2 |

Published pages link to `assets/story/`, so style fixes there reach every story without republishing. If you change the page template in `render.js`, open each story, click Published, then Publish again.

## Writing tips

- Begin with a Cover, then a short paragraph or two. Let the reader settle in before the interactive parts.
- Scrollytelling: one or two sentences per step. Leave a step's photo empty to keep the previous photo.
- Letter and Margin note blocks give a story a more personal, close-up feel.
- Check the phone view before you publish.
- Keyboard: ⌘Z / ⇧⌘Z undo and redo, ⌘S save, ⌘D duplicate, ⌫ delete, ⌥↑ / ⌥↓ move, Esc deselect.
