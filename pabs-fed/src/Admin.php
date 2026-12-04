<?php

namespace Fed;

/** The admin at fed.lifeofpablo.com. Sign in with OIDC, IndieAuth or a password, whichever are switched on. */
class Admin
{
    public static function route(string $method, string $path): void
    {
        Config::htmlHeaders();
        if ($path === '/' && $method === 'GET') {
            self::home();
        }
        Config::startSession();
        $store = Store::open();
        try {
            match (true) {
                $path === '/admin' && $method === 'GET' => self::isSignedIn() ? self::dashboard($store) : self::signInPage(),
                $path === '/admin/password' && $method === 'POST' => self::password(),
                $path === '/admin/indieauth' && $method === 'POST' => self::start('indieauth', fn() => IndieAuthLogin::begin()),
                $path === '/admin/indieauth/callback' && $method === 'GET' => self::signIn('indieauth', IndieAuthLogin::finish($_GET)),
                $path === '/admin/oidc' && $method === 'POST' => self::start('oidc', fn() => Oidc::begin($store)),
                $path === '/admin/oidc/callback' && $method === 'GET' => self::signIn('oidc', self::enabled('oidc') ? Oidc::finish($_GET, $store) : ''),
                $path === '/admin/logout' && $method === 'POST' => self::logout(),
                $path === '/admin/profile-image' && $method === 'POST' => self::uploadImage($store),
                $path === '/admin/followers/remove' && $method === 'POST' => self::removeFollower($store),
                $path === '/admin/posts/remove' && $method === 'POST' => self::removePost($store),
                $path === '/admin/poll' && $method === 'POST' => self::pollNow($store),
                $path === '/admin/interactions/status' && $method === 'POST' => self::setInteraction($store),
                default => self::notFound(),
            };
        } catch (\RuntimeException $problem) {
            self::signInPage($problem->getMessage(), 400);
        }
    }

    public static function isSignedIn(): bool
    {
        return isset($_SESSION['admin']) && ($_SESSION['admin']['at'] ?? 0) > time() - 28800;
    }

    private static function enabled(string $method): bool
    {
        return in_array($method, Config::adminMethods(), true);
    }

    /** The IndieAuth client_id page: names this app and lists its redirect URI for the IndieAuth server. */
    private static function home(): never
    {
        self::start_page('pabs-fed', '<link rel="redirect_uri" href="' . e(IndieAuthLogin::callbackUri()) . '">');
        echo '<div class="h-app"><h1><a class="u-url p-name" href="' . e(Config::appUrl()) . '">pabs-fed</a></h1>';
        echo '<p class="p-summary">The fediverse server for <a href="' . e(Config::profileUrl()) . '">' . e(Config::handle()) . '</a>.</p></div>';
        echo '<p><a href="/admin">Admin</a></p>';
        self::end_page();
    }

    private static function signInPage(string $error = '', int $status = 200): never
    {
        http_response_code($status);
        self::start_page('Sign in');
        echo '<h1>Sign in</h1>';
        if ($error !== '') {
            echo '<p class="msg error" role="alert">' . e($error) . '</p>';
        }
        $methods = Config::adminMethods();
        if ($methods === []) {
            echo '<p class="msg error">No sign-in method is configured. Set FED_OIDC_*, FED_ADMIN_ME or FED_ADMIN_PASSWORD_HASH.</p>';
        }
        $csrf = '<input type="hidden" name="_csrf" value="' . e(Config::csrfToken()) . '">';
        if (in_array('oidc', $methods, true)) {
            echo '<form method="post" action="/admin/oidc">' . $csrf . '<button>Sign in with single sign-on</button></form>';
        }
        if (in_array('indieauth', $methods, true)) {
            echo '<form method="post" action="/admin/indieauth">' . $csrf . '<button>Sign in as ' . e(preg_replace('#^https://|/$#', '', (string) Config::adminMe())) . '</button></form>';
        }
        if (in_array('password', $methods, true)) {
            echo '<form method="post" action="/admin/password" class="password">' . $csrf
                . '<label for="password">Password</label><input id="password" name="password" type="password" autocomplete="current-password" required>'
                . '<button>Sign in</button></form>';
        }
        self::end_page();
    }

    /** Starting a sign-in is a POST with a CSRF token, so another site cannot start one for you. */
    private static function start(string $method, callable $begin): never
    {
        if (!self::enabled($method) || !Config::checkCsrf()) {
            throw new \RuntimeException('This page expired. Reload it and try again.');
        }
        if (!Config::allow('start:' . Config::clientIp(), 20, 600)) {
            throw new \RuntimeException('Too many attempts. Wait a few minutes.');
        }
        header('Location: ' . $begin(), true, 303);
        exit;
    }

    private static function password(): never
    {
        if (!self::enabled('password') || !Config::checkCsrf()) {
            throw new \RuntimeException('This page expired. Reload it and try again.');
        }
        if (!Config::allow('password:' . Config::clientIp(), 5, 900)) {
            throw new \RuntimeException('Too many attempts. Wait 15 minutes.');
        }
        $sent = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
        if (!password_verify($sent, Config::adminPasswordHash())) {
            throw new \RuntimeException('That password is not right.');
        }
        self::signIn('password', 'password');
    }

    private static function signIn(string $method, string $who): never
    {
        if (!self::enabled($method) || $who === '') {
            throw new \RuntimeException('That sign-in method is switched off.');
        }
        session_regenerate_id(true);
        $_SESSION['admin'] = ['method' => $method, 'who' => $who, 'at' => time()];
        unset($_SESSION['csrf']);
        header('Location: /admin', true, 303);
        exit;
    }

    private static function logout(): never
    {
        if (Config::checkCsrf()) {
            $_SESSION = [];
            session_regenerate_id(true);
        }
        header('Location: /admin', true, 303);
        exit;
    }

    private static function dashboard(Store $store): never
    {
        $admin = $_SESSION['admin'];
        self::start_page('pabs-fed admin');
        echo '<header class="bar"><h1>pabs-fed</h1><form method="post" action="/admin/logout"><input type="hidden" name="_csrf" value="' . e(Config::csrfToken()) . '">'
            . '<span>Signed in as ' . e($admin['who']) . ' (' . e($admin['method']) . ')</span> <button class="link">Sign out</button></form></header>';
        $rows = [
            'Handle' => e(Config::handle()),
            'Account address' => '<a href="' . e(Actor::id()) . '">' . e(Actor::id()) . '</a>',
            'Shared inbox' => e(Actor::sharedInbox()),
            'Key fingerprint (SHA-256)' => '<code>' . e(Keys::fingerprint($store)) . '</code>',
            'Created' => e($store->get('created_at') ?? ''),
            'Followers' => (string) $store->followerCount(),
            'Following' => (string) $store->followingCount(),
            'Waiting for the worker' => (string) $store->pendingCount(),
            'Deliveries waiting' => (string) $store->pendingDeliveryCount(),
            'Media storage' => e(Media::driver() === 'b2' ? 'Backblaze B2' . (Media::b2Ready() ? '' : ' (not configured)') : 'Data volume'),
            'Old servers answering 410' => e(implode(', ', Config::goneHosts()) ?: 'none'),
            'Also known as' => e(implode(', ', Config::alsoKnownAs()) ?: 'none'),
        ];
        if (isset($_SESSION['flash'])) {
            [$kind, $text] = $_SESSION['flash'];
            unset($_SESSION['flash']);
            echo '<p class="msg ' . e($kind) . '" role="status">' . e($text) . '</p>';
        }
        echo '<section><h2>Account</h2><dl>';
        foreach ($rows as $k => $v) {
            echo '<dt>' . e($k) . '</dt><dd>' . $v . '</dd>';
        }
        echo '</dl></section>';
        echo '<section><h2>Check it from outside</h2><ul>';
        foreach ([
            Config::publicOrigin() . '/.well-known/webfinger?resource=' . rawurlencode('acct:' . Config::username() . '@' . Config::publicHost()),
            Config::publicOrigin() . '/.well-known/nodeinfo',
            Actor::id() . '/outbox',
        ] as $url) {
            echo '<li><a href="' . e($url) . '">' . e($url) . '</a></li>';
        }
        echo '</ul><p>Then search for <strong>' . e(Config::handle()) . '</strong> from any Mastodon account.</p></section>';
        $csrf = '<input type="hidden" name="_csrf" value="' . e(Config::csrfToken()) . '">';
        echo '<section><h2>Profile images</h2><div class="images">';
        foreach (['icon' => 'Avatar', 'header' => 'Header'] as $kind => $label) {
            $url = $store->get($kind . '_url') ?? ($kind === 'icon' ? Config::iconUrl() : Config::headerUrl());
            echo '<form method="post" action="/admin/profile-image" enctype="multipart/form-data">' . $csrf . '<input type="hidden" name="kind" value="' . $kind . '">'
                . '<h3>' . $label . '</h3>' . ($url !== '' ? '<img class="' . $kind . '" src="' . e($url) . '" alt="">' : '<p class="muted">None yet</p>')
                . '<input type="file" name="image" accept="image/jpeg,image/png,image/gif" required><button>Upload</button></form>';
        }
        echo '</div><p class="muted">JPEG, PNG or GIF, up to 5 MB. Location and camera data are removed. Followers\' servers are told about the change.</p></section>';

        $lastPoll = (int) $store->get('last_poll');
        echo '<section><h2>Posts</h2><form method="post" action="/admin/poll">' . $csrf . '<p>Watching ' . e(implode(', ', Config::feeds())) . ' every ' . e((string) intdiv(Config::pollInterval(), 60)) . ' minutes. '
            . ($lastPoll > 0 ? 'Last checked ' . e(date('Y-m-d H:i', $lastPoll)) . '.' : 'Not checked yet.') . ' <button class="link">Check now</button></p></form>';
        if ($store->get('last_poll_error') !== null) {
            echo '<p class="msg error">' . e($store->get('last_poll_error')) . '</p>';
        }
        if ($store->get('baseline_done') === null) {
            echo '<p class="muted">The first check takes a snapshot of what is already on the site and sends none of it. Posts after that go to followers.</p>';
        }
        $posts = $store->recentPosts();
        if ($posts !== []) {
            echo '<table><thead><tr><th>Published</th><th>Post</th><th>As</th><th>Status</th><th></th></tr></thead><tbody>';
            foreach ($posts as $p) {
                $label = ['sent' => 'sent', 'baseline' => 'was already on the site', 'skipped' => 'skipped (check-in)', 'deleted' => 'taken back'][$p['status']] ?? $p['status'];
                $button = $p['status'] === 'sent' ? '<form method="post" action="/admin/posts/remove">' . $csrf . '<input type="hidden" name="id" value="' . e($p['id']) . '"><button class="link">Take back</button></form>' : '';
                echo '<tr><td>' . e(date('Y-m-d H:i', (int) $p['published'])) . '</td><td><a href="' . e($p['url']) . '">' . e(preg_replace('#^https?://[^/]+#', '', $p['url'])) . '</a></td>'
                    . '<td>' . e($p['type']) . '</td><td>' . e($label) . '</td><td>' . $button . '</td></tr>';
            }
            echo '</tbody></table><p class="muted">Take back sends a Delete (or an Undo for likes and boosts). Servers that already showed it should remove it, but copies can remain.</p>';
        }
        echo '</section>';

        $responses = $store->recentInteractions();
        echo '<section><h2>Responses</h2>';
        if ($responses === []) {
            echo '<p>No replies, likes or boosts yet.</p>';
        } else {
            echo '<table><thead><tr><th>When</th><th>What</th><th>Who</th><th>On</th><th>Shown</th><th></th></tr></thead><tbody>';
            $labels = ['reply' => 'Reply', 'like' => 'Like', 'repost' => 'Boost', 'mention' => 'Mention'];
            $states = ['visible' => 'on the site', 'pending' => 'waiting for you', 'hidden' => 'hidden', 'private' => 'private message, never shown'];
            foreach ($responses as $i) {
                $who = $i['handle'] ?? $i['actor'];
                $on = $i['post_url'] ? '<a href="' . e($i['post_url']) . '">' . e(preg_replace('#^https?://[^/]+#', '', $i['post_url'])) . '</a>' : '';
                $what = e($labels[$i['kind']] ?? $i['kind']) . ($i['content'] !== '' ? '<br><span class="muted">' . e(mb_strimwidth($i['content'], 0, 160, '…')) . '</span>' : '');
                $link = $i['url'] ? ' <a href="' . e($i['url']) . '" rel="noopener noreferrer">view</a>' : '';
                $button = '';
                if (in_array($i['status'], ['visible', 'pending', 'hidden'], true) && $i['kind'] !== 'mention') {
                    $to = $i['status'] === 'visible' ? 'hidden' : 'visible';
                    $button = '<form method="post" action="/admin/interactions/status">' . $csrf . '<input type="hidden" name="id" value="' . e((string) $i['id']) . '"><input type="hidden" name="status" value="' . $to . '"><button class="link">'
                        . ($to === 'hidden' ? 'Hide' : ($i['status'] === 'pending' ? 'Approve' : 'Show')) . '</button></form>';
                }
                echo '<tr><td>' . e(date('Y-m-d H:i', (int) $i['published'])) . '</td><td>' . $what . $link . '</td><td>' . e($who) . '</td><td>' . $on . '</td><td>' . e($states[$i['status']] ?? $i['status']) . '</td><td>' . $button . '</td></tr>';
            }
            echo '</tbody></table>';
        }
        echo '<p class="muted">' . (Interactions::initialStatus() === 'pending' ? 'New replies, likes and boosts wait for your approval (FED_INTERACTIONS=review).' : 'New replies, likes and boosts show on the site straight away. Set FED_INTERACTIONS=review to approve them first.') . '</p></section>';

        $followers = $store->followers();
        echo '<section><h2>Followers (' . count($followers) . ')</h2>';
        if ($followers === []) {
            echo '<p>No one yet.</p>';
        } else {
            echo '<table><thead><tr><th>Who</th><th>Since</th><th></th></tr></thead><tbody>';
            foreach ($followers as $f) {
                $name = $f['handle'] ?? $f['actor'];
                $link = is_string($f['url'] ?? null) ? $f['url'] : $f['actor'];
                echo '<tr><td><a href="' . e($link) . '" rel="noopener noreferrer">' . e($name) . '</a>' . ($f['name'] ? ' <span class="muted">' . e($f['name']) . '</span>' : '') . '</td>'
                    . '<td>' . e(date('Y-m-d', (int) $f['created_at'])) . '</td>'
                    . '<td><form method="post" action="/admin/followers/remove">' . $csrf . '<input type="hidden" name="actor" value="' . e($f['actor']) . '"><button class="link">Remove</button></form></td></tr>';
            }
            echo '</tbody></table>';
        }
        echo '</section>';

        echo '<section><h2>Received</h2>';
        $recent = $store->recentIncoming();
        if ($recent === []) {
            echo '<p>Nothing yet.</p>';
        } else {
            echo '<table><thead><tr><th>When</th><th>Type</th><th>From</th><th>Status</th></tr></thead><tbody>';
            foreach ($recent as $r) {
                echo '<tr><td>' . e(date('Y-m-d H:i', (int) $r['received_at'])) . '</td><td>' . e($r['type']) . '</td><td>' . e($r['actor']) . '</td><td>' . e($r['status']) . ($r['error'] ? ' <span class="muted">' . e($r['error']) . '</span>' : '') . '</td></tr>';
            }
            echo '</tbody></table><p class="muted">"done" was acted on, "ignored" was verified but not about you, "failed" did not check out.</p>';
        }
        echo '</section>';

        echo '<section><h2>Sent</h2>';
        $sent = $store->recentDeliveries();
        if ($sent === []) {
            echo '<p>Nothing yet.</p>';
        } else {
            echo '<table><thead><tr><th>When</th><th>Type</th><th>To</th><th>Status</th></tr></thead><tbody>';
            foreach ($sent as $d) {
                $detail = $d['status'] === 'sent' ? '' : ' <span class="muted">' . e(trim(($d['last_error'] ?? '') . ' · try ' . $d['tries'], ' ·')) . '</span>';
                echo '<tr><td>' . e(date('Y-m-d H:i', (int) $d['updated_at'])) . '</td><td>' . e($d['type']) . '</td><td>' . e((string) parse_url($d['inbox'], PHP_URL_HOST)) . '</td><td>' . e($d['status']) . $detail . '</td></tr>';
            }
            echo '</tbody></table>';
        }
        echo '</section>';
        self::end_page();
    }

    private static function requireAdmin(): void
    {
        if (!self::isSignedIn() || !Config::checkCsrf()) {
            throw new \RuntimeException('This page expired. Sign in again.');
        }
    }

    private static function flash(string $kind, string $text): never
    {
        $_SESSION['flash'] = [$kind, $text];
        header('Location: /admin', true, 303);
        exit;
    }

    private static function uploadImage(Store $store): never
    {
        self::requireAdmin();
        $kind = ($_POST['kind'] ?? '') === 'header' ? 'header' : 'icon';
        $file = $_FILES['image'] ?? null;
        if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
            self::flash('error', ($file['error'] ?? 0) === UPLOAD_ERR_INI_SIZE ? 'Images can be up to 5 MB.' : 'No image arrived. Try again.');
        }
        try {
            $url = Media::storeImage($kind, (string) file_get_contents($file['tmp_name']));
        } catch (\RuntimeException $problem) {
            self::flash('error', $problem->getMessage());
        }
        $store->set($kind . '_url', $url);
        $servers = Activities::toFollowers(Activities::updateProfile($store), $store);
        self::flash('ok', ($kind === 'header' ? 'Header' : 'Avatar') . ' updated.' . ($servers > 0 ? " Telling $servers follower " . ($servers === 1 ? 'server' : 'servers') . '.' : ''));
    }

    private static function removeFollower(Store $store): never
    {
        self::requireAdmin();
        $actor = is_string($_POST['actor'] ?? null) ? $_POST['actor'] : '';
        $follower = $store->follower($actor);
        if ($follower === null) {
            self::flash('error', 'That account does not follow you.');
        }
        $store->removeFollower($actor);
        $store->queueDelivery($follower['inbox'], Activities::reject($actor, $follower['follow_id']));
        self::flash('ok', 'Removed. Their server is being told.');
    }

    private static function removePost(Store $store): never
    {
        self::requireAdmin();
        $id = is_string($_POST['id'] ?? null) ? $_POST['id'] : '';
        if ($store->post($id) === null) {
            self::flash('error', 'That post is not known here.');
        }
        Publisher::remove($id, $store);
        self::flash('ok', 'Taken back. Followers\' servers are being told.');
    }

    private static function pollNow(Store $store): never
    {
        self::requireAdmin();
        $store->set('poll_now', '1');
        self::flash('ok', 'The worker will check the site within a few seconds.');
    }

    private static function setInteraction(Store $store): never
    {
        self::requireAdmin();
        $status = ($_POST['status'] ?? '') === 'hidden' ? 'hidden' : 'visible';
        $store->setInteractionStatus((int) ($_POST['id'] ?? 0), $status);
        self::flash('ok', $status === 'hidden' ? 'Hidden from the site.' : 'Shown on the site.');
    }

    private static function notFound(): never
    {
        http_response_code(404);
        self::start_page('Not found');
        echo '<h1>Not found</h1><p><a href="/admin">Admin</a></p>';
        self::end_page();
    }

    private static function start_page(string $title, string $head = ''): void
    {
        echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">';
        echo '<title>' . e($title) . '</title><link rel="stylesheet" href="/style.css">' . $head . '</head><body><main>';
    }

    private static function end_page(): never
    {
        echo '</main></body></html>';
        exit;
    }
}
