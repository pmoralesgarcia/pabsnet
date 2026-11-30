<?php

namespace Fed;

/** Deployment settings and per-request plumbing. Everything comes from the environment. */
class Config
{
    private static function env(string $name, string $default = ''): string
    {
        $value = getenv($name);
        return $value === false || trim($value) === '' ? $default : trim($value);
    }

    /** @return string[] */
    public static function list(string $name, string $default = ''): array
    {
        return preg_split('/[\s,]+/', self::env($name, $default), -1, PREG_SPLIT_NO_EMPTY);
    }

    /**
     * The origin every ActivityPub address lives on, e.g. https://lifeofpablo.com.
     * It is what other servers store forever, so it never comes from a request header.
     */
    public static function publicOrigin(): string
    {
        return rtrim(self::env('FED_PUBLIC_URL', 'https://lifeofpablo.com'), '/');
    }

    /** The handle's domain, and the host other servers sign their requests for. */
    public static function publicHost(): string
    {
        return strtolower((string) parse_url(self::publicOrigin(), PHP_URL_HOST));
    }

    /** Where the admin lives, with a trailing slash. It is also the IndieAuth client_id. */
    public static function appUrl(): string
    {
        return rtrim(self::env('FED_APP_URL', 'https://fed.lifeofpablo.com/'), '/') . '/';
    }

    public static function appHost(): string
    {
        return strtolower((string) parse_url(self::appUrl(), PHP_URL_HOST));
    }

    public static function username(): string
    {
        $name = strtolower(self::env('FED_USERNAME', 'pablo'));
        return preg_match('/^[a-z0-9_]{1,30}$/', $name) ? $name : 'pablo';
    }

    public static function displayName(): string
    {
        return self::env('FED_NAME', self::username());
    }

    public static function summary(): string
    {
        return self::env('FED_SUMMARY');
    }

    /** The person's home page, shown as their profile link. */
    public static function profileUrl(): string
    {
        return self::env('FED_PROFILE_URL', self::publicOrigin() . '/');
    }

    public static function iconUrl(): string
    {
        return self::env('FED_ICON');
    }

    public static function headerUrl(): string
    {
        return self::env('FED_HEADER');
    }

    /** Old or other accounts that are also this person, for a future Move. */
    public static function alsoKnownAs(): array
    {
        return array_values(array_filter(self::list('FED_ALSO_KNOWN_AS'), fn($u) => str_starts_with($u, 'https://')));
    }

    /** Hosts of servers that are gone for good, such as the old Mastodon. Every request to them gets 410. */
    public static function goneHosts(): array
    {
        return array_map('strtolower', self::list('FED_GONE_HOSTS'));
    }

    /** Servers whose activities are refused, with their subdomains. */
    public static function isBlocked(string $host): bool
    {
        $host = strtolower($host);
        foreach (self::list('FED_BLOCKED_DOMAINS') as $domain) {
            $domain = strtolower(ltrim($domain, '.'));
            if ($host === $domain || str_ends_with($host, '.' . $domain)) {
                return true;
            }
        }
        return false;
    }

    /** What the gone hosts tell visitors about where the account is now. */
    public static function handle(): string
    {
        return '@' . self::username() . '@' . self::publicHost();
    }

    // ---- Publishing the website's posts --------------------------------------------------

    /** @return string[] The site's RSS feeds to watch. The main feed leaves out notes, so both are read. */
    public static function feeds(): array
    {
        return self::list('FED_FEEDS', self::publicOrigin() . '/feed.xml ' . self::publicOrigin() . '/feed/folder:notes/page:feed.xml');
    }

    public static function pollInterval(): int
    {
        return max(60, (int) self::env('FED_POLL_INTERVAL', '300'));
    }

    /** Posts older than this when first seen are never sent: they were there before, or a feed was added late. */
    public static function maxAge(): int
    {
        return max(3600, (int) self::env('FED_MAX_AGE', '172800'));
    }

    /** Paths whose posts are articles (title and link on Mastodon) rather than notes. */
    public static function articlePaths(): array
    {
        return self::list('FED_ARTICLE_PATHS', '/blog/');
    }

    /** text: send check-ins as text, without coordinates or map. skip: do not send check-ins at all. */
    public static function checkins(): string
    {
        return self::env('FED_CHECKINS', 'text') === 'skip' ? 'skip' : 'text';
    }

    public static function dbPath(): string
    {
        return self::env('FED_DB_PATH', sys_get_temp_dir() . '/pabs-fed.sqlite');
    }

    /** Shared with the Traefik on the website's machine, which adds it to every request it forwards. */
    public static function proxySecret(): string
    {
        return self::env('FED_PROXY_SECRET');
    }

    // ---- Admin sign-in -------------------------------------------------------------

    /** @return string[] The sign-in methods that are switched on and fully configured. */
    public static function adminMethods(): array
    {
        $wanted = array_map('strtolower', self::list('FED_ADMIN_AUTH', 'oidc,indieauth,password'));
        $ready = [
            'oidc' => self::oidcIssuer() !== '' && self::oidcClientId() !== '' && (self::oidcAllowedEmails() !== [] || self::oidcAllowedSubjects() !== []),
            'indieauth' => self::adminMe() !== null,
            'password' => self::adminPasswordHash() !== '',
        ];
        return array_values(array_filter(['oidc', 'indieauth', 'password'], fn($m) => in_array($m, $wanted, true) && $ready[$m]));
    }

    /** The website allowed to sign in with IndieAuth. */
    public static function adminMe(): ?string
    {
        $me = self::env('FED_ADMIN_ME');
        return $me === '' ? null : Urls::profile($me);
    }

    /** A password_hash() string. Make one with: php bin/hash-password.php */
    public static function adminPasswordHash(): string
    {
        return self::env('FED_ADMIN_PASSWORD_HASH');
    }

    public static function oidcIssuer(): string
    {
        return rtrim(self::env('FED_OIDC_ISSUER'), '/');
    }

    public static function oidcClientId(): string
    {
        return self::env('FED_OIDC_CLIENT_ID');
    }

    public static function oidcClientSecret(): ?string
    {
        return self::env('FED_OIDC_CLIENT_SECRET') ?: null;
    }

    public static function oidcScopes(): string
    {
        return self::env('FED_OIDC_SCOPES', 'openid profile email');
    }

    /** @return string[] */
    public static function oidcAllowedEmails(): array
    {
        return array_map('strtolower', self::list('FED_OIDC_ALLOWED_EMAILS'));
    }

    /** @return string[] */
    public static function oidcAllowedSubjects(): array
    {
        return self::list('FED_OIDC_ALLOWED_SUBJECTS');
    }

    // ---- Request plumbing ----------------------------------------------------------

    public static function startSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        $path = self::env('FED_SESSION_PATH', sys_get_temp_dir() . '/pabs-fed-sessions');
        if (!is_dir($path)) {
            mkdir($path, 0700, true);
        }
        session_save_path($path);
        ini_set('session.use_strict_mode', '1');
        ini_set('session.gc_maxlifetime', '28800');
        session_name('fed_admin');
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => str_starts_with(self::appUrl(), 'https://'),
            'httponly' => true,
            'samesite' => 'Lax', // The sign-in callbacks are top-level navigations from another site.
        ]);
        session_start();
    }

    public static function htmlHeaders(): void
    {
        // form-action allows https because signing in redirects to the IndieAuth or OIDC server.
        $allowHttp = SafeHttp::allowPrivate() ? ' http:' : '';
        header("Content-Security-Policy: default-src 'none'; style-src 'self'; img-src 'self' https:; form-action 'self' https:$allowHttp; base-uri 'none'; frame-ancestors 'none'");
        header('X-Frame-Options: DENY');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');
        header('Cache-Control: no-store');
    }

    public static function csrfToken(): string
    {
        return $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
    }

    public static function checkCsrf(): bool
    {
        $sent = $_POST['_csrf'] ?? null;
        return is_string($sent) && isset($_SESSION['csrf']) && hash_equals($_SESSION['csrf'], $sent);
    }

    /** Traefik appends the real address last, so earlier values can be forged by the caller. */
    public static function clientIp(): string
    {
        if (self::env('FED_TRUST_PROXY') === 'true' && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $parts = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']);
            $ip = trim(end($parts));
            if (filter_var($ip, FILTER_VALIDATE_IP)) {
                return $ip;
            }
        }
        return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    }

    /** Fixed-window limit, shared across workers through a locked file. The caller picks the bucket. */
    public static function allow(string $bucket, int $max, int $window): bool
    {
        $file = self::env('FED_RATE_PATH', sys_get_temp_dir()) . '/pabs-fed-rate-' . hash('sha256', $bucket);
        $handle = fopen($file, 'c+');
        if ($handle === false) {
            return true;
        }
        flock($handle, LOCK_EX);
        $state = json_decode((string) stream_get_contents($handle), true);
        $now = time();
        if (!is_array($state) || $state['start'] + $window <= $now) {
            $state = ['start' => $now, 'count' => 0];
        }
        $state['count']++;
        ftruncate($handle, 0);
        rewind($handle);
        fwrite($handle, json_encode($state));
        flock($handle, LOCK_UN);
        fclose($handle);
        return $state['count'] <= $max;
    }
}
