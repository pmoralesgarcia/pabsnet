<?php

namespace Fed;

/**
 * One front controller for the three hosts this container answers:
 *  - the website (lifeofpablo.com), whose Traefik forwards only /.well-known/{webfinger,nodeinfo,host-meta}
 *    and /ap/* here, adding the shared X-Pabs-Fed-Proxy header;
 *  - the admin host (fed.lifeofpablo.com), for signing in and checking on things;
 *  - gone hosts (social.lifeofpablo.com), which answer 410 to everything.
 */
class App
{
    public const PROXY_HEADER = 'x-pabs-fed-proxy';

    private const PUBLIC_PATHS = '#^/(\.well-known/(webfinger|nodeinfo|host-meta)|ap(/.*)?)$#';

    public static function run(): void
    {
        $host = strtolower(preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST'] ?? ''));
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $uri = $_SERVER['REQUEST_URI'] ?? '/';
        $path = parse_url($uri, PHP_URL_PATH) ?: '/';
        $headers = array_change_key_case(function_exists('getallheaders') ? (getallheaders() ?: []) : [], CASE_LOWER);
        $accept = $headers['accept'] ?? '';

        if (in_array($host, Config::goneHosts(), true)) {
            Gone::respond($host, $path, $accept);
        }

        if (preg_match(self::PUBLIC_PATHS, $path)) {
            if (!self::publicAllowed($headers)) {
                // Only the website's address is the account. Saying so beats serving a second copy,
                // and unlike a redirect it cannot loop if the proxy header goes missing.
                self::json(421, ['error' => 'Use ' . Config::publicOrigin() . $path], 'application/json');
            }
            self::publicRoute($method, $path, $uri, $headers, $accept);
            return;
        }
        if (self::viaProxy($headers)) {
            // A fediverse server asking for one of the site's pages (say, a post's permalink pasted
            // into Mastodon's search) gets its fediverse version. The website's Traefik sends these
            // here by their Accept header. Nothing else from the proxy is served: the admin stays out of reach.
            if (in_array($method, ['GET', 'HEAD'], true) && self::wantsActivity($accept)) {
                self::permalink($path);
            }
            self::json(404, ['error' => 'Not found'], 'application/json');
        }
        if ($path === '/api/interactions' && in_array($method, ['GET', 'HEAD'], true)) {
            // What the website shows under a post. Only visible, public replies and reactions, so it needs no key.
            $target = is_string($_GET['target'] ?? null) ? $_GET['target'] : '';
            $doc = Interactions::forTarget($target, Store::open());
            $doc === null ? self::json(404, ['error' => 'Unknown post'], 'application/json') : self::json(200, $doc, 'application/json', 60);
        }
        if (preg_match('#^/media/([^/]+)$#', $path, $m) && Media::driver() === 'local') {
            Media::serveLocal($m[1]);
        }
        Admin::route($method, $path);
    }

    /** Whether the public paths may be served: through the website's Traefik, or anywhere when no secret is set. */
    public static function publicAllowed(array $headers): bool
    {
        return Config::proxySecret() === '' || self::viaProxy($headers);
    }

    /** True only when the request carries the website Traefik's secret. */
    public static function viaProxy(array $headers): bool
    {
        $secret = Config::proxySecret();
        $sent = $headers[self::PROXY_HEADER] ?? '';
        return $secret !== '' && is_string($sent) && $sent !== '' && hash_equals($secret, $sent);
    }

    private static function publicRoute(string $method, string $path, string $uri, array $headers, string $accept): void
    {
        $store = Store::open();
        $id = Actor::id();
        $user = '/ap/' . Config::username();
        $read = in_array($method, ['GET', 'HEAD'], true);

        if ($path === '/.well-known/webfinger' && $read) {
            $doc = Actor::webfinger(is_string($_GET['resource'] ?? null) ? $_GET['resource'] : '');
            $doc === null ? self::json(404, ['error' => 'Unknown resource'], 'application/jrd+json') : self::json(200, $doc, 'application/jrd+json', 3600);
        }
        if ($path === '/.well-known/nodeinfo' && $read) {
            self::json(200, Actor::nodeinfoLinks(), 'application/json', 3600);
        }
        if ($path === '/ap/nodeinfo/2.1' && $read) {
            self::json(200, Actor::nodeinfo(), 'application/json; profile="http://nodeinfo.diaspora.software/ns/schema/2.1#"', 3600);
        }
        if ($path === '/.well-known/host-meta' && $read) {
            self::cors();
            header('Content-Type: application/xrd+xml; charset=utf-8');
            header('Cache-Control: public, max-age=3600');
            echo Actor::hostMeta();
            exit;
        }
        if ($path === $user && $read) {
            header('Vary: Accept');
            if (self::wantsHtml($accept)) {
                header('Location: ' . Config::profileUrl(), true, 302);
                exit;
            }
            self::json(200, Actor::document($store), 'application/activity+json', 300);
        }
        if ($path === "$user/outbox" && $read) {
            self::json(200, Outbox::page($store, is_string($_GET['page'] ?? null) ? (int) $_GET['page'] : 0), 'application/activity+json', 60);
        }
        if (preg_match('#^' . preg_quote($user, '#') . '/posts/([0-9a-f]{20})(/activity)?$#', $path, $m) && $read) {
            header('Vary: Accept');
            $post = $store->post($m[1]);
            if ($post !== null && self::wantsHtml($accept)) {
                header('Location: ' . $post['url'], true, 302);
                exit;
            }
            self::servePost($post, ($m[2] ?? '') !== '');
        }
        if ($path === "$user/followers" && $read) {
            self::json(200, Actor::collection($id . '/followers', $store->followerCount()), 'application/activity+json', 60);
        }
        if ($path === "$user/following" && $read) {
            self::json(200, Actor::collection($id . '/following', $store->followingCount()), 'application/activity+json', 60);
        }
        if ($path === "$user/inbox" || $path === '/ap/inbox') {
            if ($method !== 'POST') {
                header('Allow: POST');
                self::json(405, ['error' => 'POST activities here'], 'application/json');
            }
            $body = (string) file_get_contents('php://input', false, null, 0, Inbox::MAX_BODY + 1);
            [$status, $reason] = Inbox::receive($headers['content-type'] ?? '', $body, $headers, Config::clientIp(), $store, $path);
            if ($status === 503) {
                header('Retry-After: 300');
            }
            self::json($status, ['status' => $reason], 'application/json');
        }
        self::json(404, ['error' => 'Not found'], 'application/json');
    }

    /** Serves a post's object (or its Create), 410 once it was taken back. Skipped and unknown posts are 404. */
    private static function servePost(?array $post, bool $activity): never
    {
        if ($post === null || $post['status'] === 'skipped') {
            self::json(404, ['error' => 'Not found'], 'application/activity+json');
        }
        $doc = json_decode($post['doc'], true);
        if ($post['status'] === 'deleted') {
            self::json(410, ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => $doc['id'], 'type' => 'Tombstone'], 'application/activity+json');
        }
        if (in_array($post['type'], ['Like', 'Announce'], true)) {
            self::json(200, $doc, 'application/activity+json', 300);
        }
        if ($activity) {
            self::json(200, Publisher::create($doc), 'application/activity+json', 300);
        }
        $doc = ['@context' => ['https://www.w3.org/ns/activitystreams', ['sensitive' => 'as:sensitive']]] + $doc;
        self::json(200, $doc, 'application/activity+json', 300);
    }

    /** A site page asked for as ActivityPub: the home page is the account, a permalink is its post. */
    private static function permalink(string $path): never
    {
        $store = Store::open();
        $url = Config::publicOrigin() . $path;
        if (rtrim($url, '/') === rtrim(Config::profileUrl(), '/')) {
            self::json(200, Actor::document($store), 'application/activity+json', 300);
        }
        $post = $store->postByUrl($url) ?? $store->postByUrl(rtrim($url, '/'));
        self::servePost($post, false);
    }

    /** True for fediverse servers: they ask for activity+json or ld+json. */
    public static function wantsActivity(string $accept): bool
    {
        return (bool) preg_match('#application/(activity\+json|ld\+json)#', $accept);
    }

    /** Browsers get the website. Fediverse servers ask for activity+json, and anything unclear gets JSON too. */
    public static function wantsHtml(string $accept): bool
    {
        return str_contains($accept, 'text/html') && !preg_match('#application/(activity\+json|ld\+json)#', $accept);
    }

    private static function cors(): void
    {
        header('Access-Control-Allow-Origin: *');
        header('X-Content-Type-Options: nosniff');
    }

    public static function json(int $status, array $doc, string $type, int $maxAge = 0): never
    {
        http_response_code($status);
        self::cors();
        header('Content-Type: ' . (str_contains($type, 'charset') ? $type : $type . '; charset=utf-8'));
        header('Cache-Control: ' . ($status === 200 && $maxAge > 0 ? "public, max-age=$maxAge" : 'no-store'));
        echo json_encode($doc, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }
}
