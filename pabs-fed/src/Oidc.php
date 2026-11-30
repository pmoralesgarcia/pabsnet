<?php

namespace Fed;

/**
 * Admin sign-in with OIDC/OAuth2 (Kanidm or any spec-compliant provider): authorization code + PKCE,
 * with nonce, issuer, audience and expiry checks on the ID token. Adapted from selfauth2's OidcClient,
 * minus delegates: only identities on FED_OIDC_ALLOWED_EMAILS / FED_OIDC_ALLOWED_SUBJECTS get in.
 */
class Oidc
{
    private const PENDING_TTL = 600;
    private const CACHE_TTL = 3600;

    public static function callbackUri(): string
    {
        return Config::appUrl() . 'admin/oidc/callback';
    }

    public static function begin(Store $store): string
    {
        $discovery = self::discover($store);
        $state = bin2hex(random_bytes(16));
        $nonce = bin2hex(random_bytes(16));
        $verifier = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $_SESSION['oidc'] = ['state' => $state, 'nonce' => $nonce, 'verifier' => $verifier, 'created' => time()];
        return $discovery['authorization_endpoint'] . (str_contains($discovery['authorization_endpoint'], '?') ? '&' : '?') . http_build_query([
            'response_type' => 'code',
            'client_id' => Config::oidcClientId(),
            'redirect_uri' => self::callbackUri(),
            'scope' => Config::oidcScopes(),
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ]);
    }

    /** @return string Who signed in, for the admin page. */
    public static function finish(array $query, Store $store): string
    {
        $pending = $_SESSION['oidc'] ?? null;
        unset($_SESSION['oidc']);
        if (!is_array($pending) || time() - $pending['created'] > self::PENDING_TTL) {
            throw new \RuntimeException('This sign-in expired. Please start again.');
        }
        if (is_string($query['error'] ?? null)) {
            throw new \RuntimeException($query['error'] === 'access_denied' ? 'Sign-in was cancelled.' : 'The sign-in server returned an error.');
        }
        if (!is_string($query['state'] ?? null) || !hash_equals($pending['state'], $query['state']) || !is_string($query['code'] ?? null)) {
            throw new \RuntimeException('This sign-in could not be verified. Please start again.');
        }
        $discovery = self::discover($store);
        $tokens = self::exchange($discovery['token_endpoint'], $query['code'], $pending['verifier']);
        if (!is_string($tokens['id_token'] ?? null)) {
            throw new \RuntimeException('The sign-in server sent no ID token.');
        }
        $claims = Jwt::decodeAndVerify($tokens['id_token'], self::cachedJson($store, $discovery['jwks_uri']));
        self::checkClaims($claims, $discovery, $pending['nonce']);
        return self::authorize($claims);
    }

    public static function checkClaims(array $claims, array $discovery, string $nonce, ?int $now = null): void
    {
        $now ??= time();
        $aud = $claims['aud'] ?? null;
        $ok = ($claims['iss'] ?? null) === ($discovery['issuer'] ?? Config::oidcIssuer())
            && ($aud === Config::oidcClientId() || (is_array($aud) && in_array(Config::oidcClientId(), $aud, true)))
            && isset($claims['exp']) && $now <= (int) $claims['exp']
            && is_string($claims['nonce'] ?? null) && hash_equals($nonce, $claims['nonce']);
        if (!$ok) {
            throw new \RuntimeException('The ID token did not check out.');
        }
    }

    /** Proving you have an account on the provider is not enough: you must be on the allow-list. */
    public static function authorize(array $claims): string
    {
        $sub = (string) ($claims['sub'] ?? '');
        $email = strtolower((string) ($claims['email'] ?? ''));
        // An address the provider has not verified could belong to anyone who typed it in.
        $emailOk = $email !== '' && ($claims['email_verified'] ?? true) !== false && in_array($email, Config::oidcAllowedEmails(), true);
        if (($sub !== '' && in_array($sub, Config::oidcAllowedSubjects(), true)) || $emailOk) {
            return $email !== '' ? $email : $sub;
        }
        throw new \RuntimeException('That account is not allowed to manage this server.');
    }

    private static function discover(Store $store): array
    {
        $doc = self::cachedJson($store, Config::oidcIssuer() . '/.well-known/openid-configuration');
        if (!is_string($doc['authorization_endpoint'] ?? null) || !is_string($doc['token_endpoint'] ?? null) || !is_string($doc['jwks_uri'] ?? null)) {
            throw new \RuntimeException('The OIDC discovery document is missing endpoints.');
        }
        return $doc;
    }

    /** The issuer is our own configuration, not user input, so a plain request is fine here. */
    private static function cachedJson(Store $store, string $url): array
    {
        $key = 'oidc_cache_' . hash('sha256', $url);
        $cached = json_decode((string) $store->get($key), true);
        if (is_array($cached) && ($cached['at'] ?? 0) > time() - self::CACHE_TTL) {
            return $cached['doc'];
        }
        $response = self::http($url, null);
        $doc = json_decode($response, true);
        if (!is_array($doc)) {
            throw new \RuntimeException('The sign-in server sent invalid JSON.');
        }
        $store->set($key, json_encode(['at' => time(), 'doc' => $doc]));
        return $doc;
    }

    private static function exchange(string $endpoint, string $code, string $verifier): array
    {
        $doc = json_decode(self::http($endpoint, http_build_query([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => self::callbackUri(),
            'client_id' => Config::oidcClientId(),
            'code_verifier' => $verifier,
        ])), true);
        if (!is_array($doc)) {
            throw new \RuntimeException('The token endpoint sent invalid JSON.');
        }
        return $doc;
    }

    private static function http(string $url, ?string $post): string
    {
        if (!str_starts_with($url, 'https://') && !SafeHttp::allowPrivate()) {
            throw new \RuntimeException('OIDC endpoints must use HTTPS.');
        }
        $curl = curl_init($url);
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | (SafeHttp::allowPrivate() ? CURLPROTO_HTTP : 0),
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
        ];
        if ($post !== null) {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = $post;
            $options[CURLOPT_HTTPHEADER][] = 'Content-Type: application/x-www-form-urlencoded';
            if (Config::oidcClientSecret() !== null) {
                $options[CURLOPT_USERPWD] = Config::oidcClientId() . ':' . Config::oidcClientSecret(); // client_secret_basic
            }
        }
        curl_setopt_array($curl, $options);
        $body = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        if ($body === false || $status >= 400) {
            throw new \RuntimeException('The sign-in server answered HTTP ' . $status . '.');
        }
        return $body;
    }
}
