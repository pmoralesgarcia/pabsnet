<?php

namespace Studio;

/**
 * Sign-in with OpenID Connect (Kanidm or any spec-compliant provider), adapted from pabs-fed:
 * authorization code + PKCE, a signed ID token, and nonce, issuer, audience and expiry checks.
 * Having an account on the provider is not enough: only addresses or subjects on the allow-list get in.
 */
final class Oidc
{
    private const PENDING_TTL = 600;
    private const CACHE_TTL = 3600;

    public static function callbackUri(): string
    {
        return studio_url() . 'oidc.php';
    }

    /** @return string The provider URL to send the browser to. */
    public static function begin(): string
    {
        $c = studio_config();
        $discovery = self::discover();
        $state = bin2hex(random_bytes(16));
        $nonce = bin2hex(random_bytes(16));
        $verifier = self::b64url(random_bytes(32));
        $_SESSION['oidc'] = ['state' => $state, 'nonce' => $nonce, 'verifier' => $verifier, 'created' => time()];
        $endpoint = $discovery['authorization_endpoint'];
        return $endpoint . (str_contains($endpoint, '?') ? '&' : '?') . http_build_query([
            'response_type' => 'code',
            'client_id' => $c['oidc_client_id'],
            'redirect_uri' => self::callbackUri(),
            'scope' => $c['oidc_scopes'],
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => self::b64url(hash('sha256', $verifier, true)),
            'code_challenge_method' => 'S256',
        ]);
    }

    /** @return string Who signed in (their email, or their subject id). */
    public static function finish(array $query): string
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
        $discovery = self::discover();
        $tokens = self::exchange($discovery['token_endpoint'], $query['code'], $pending['verifier']);
        if (!is_string($tokens['id_token'] ?? null)) {
            throw new \RuntimeException('The sign-in server sent no ID token.');
        }
        try {
            $claims = Jwt::decodeAndVerify($tokens['id_token'], self::cachedJson($discovery['jwks_uri']));
        } catch (\RuntimeException) {
            // The provider may have rotated its keys since we cached them.
            $claims = Jwt::decodeAndVerify($tokens['id_token'], self::cachedJson($discovery['jwks_uri'], true));
        }
        self::checkClaims($claims, $discovery, $pending['nonce']);
        return self::authorize($claims);
    }

    public static function checkClaims(array $claims, array $discovery, string $nonce, ?int $now = null): void
    {
        $c = studio_config();
        $now ??= time();
        $aud = $claims['aud'] ?? null;
        $ok = ($claims['iss'] ?? null) === ($discovery['issuer'] ?? $c['oidc_issuer'])
            && ($aud === $c['oidc_client_id'] || (is_array($aud) && in_array($c['oidc_client_id'], $aud, true)))
            && isset($claims['exp']) && $now <= (int) $claims['exp'] + 60
            && is_string($claims['nonce'] ?? null) && hash_equals($nonce, $claims['nonce']);
        if (!$ok) {
            throw new \RuntimeException('The ID token did not check out.');
        }
    }

    public static function authorize(array $claims): string
    {
        $c = studio_config();
        $sub = (string) ($claims['sub'] ?? '');
        $email = strtolower((string) ($claims['email'] ?? ''));
        // An address the provider has not verified could belong to anyone who typed it in.
        $emailOk = $email !== '' && ($claims['email_verified'] ?? true) !== false && in_array($email, $c['oidc_allowed_emails'], true);
        if (($sub !== '' && in_array($sub, $c['oidc_allowed_subjects'], true)) || $emailOk) {
            return $email !== '' ? $email : $sub;
        }
        throw new \RuntimeException('That account is not allowed to use Studio.');
    }

    private static function discover(): array
    {
        $doc = self::cachedJson(studio_config()['oidc_issuer'] . '/.well-known/openid-configuration');
        foreach (['authorization_endpoint', 'token_endpoint', 'jwks_uri'] as $k) {
            if (!is_string($doc[$k] ?? null)) {
                throw new \RuntimeException('The OIDC discovery document is missing endpoints.');
            }
        }
        return $doc;
    }

    private static function cachedJson(string $url, bool $fresh = false): array
    {
        $file = data_dir('cache') . '/oidc-' . substr(hash('sha256', $url), 0, 24) . '.json';
        $cached = read_json($file);
        if (!$fresh && $cached && ($cached['at'] ?? 0) > time() - self::CACHE_TTL) {
            return $cached['doc'];
        }
        $doc = json_decode(self::http($url, null), true);
        if (!is_array($doc)) {
            throw new \RuntimeException('The sign-in server sent invalid JSON.');
        }
        write_json($file, ['at' => time(), 'doc' => $doc]);
        return $doc;
    }

    private static function exchange(string $endpoint, string $code, string $verifier): array
    {
        $doc = json_decode(self::http($endpoint, http_build_query([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => self::callbackUri(),
            'client_id' => studio_config()['oidc_client_id'],
            'code_verifier' => $verifier,
        ])), true);
        if (!is_array($doc)) {
            throw new \RuntimeException('The token endpoint sent invalid JSON.');
        }
        return $doc;
    }

    /** Plain http is only allowed for a provider on this machine, for local testing. */
    private static function allowHttp(string $url): bool
    {
        return in_array(parse_url($url, PHP_URL_HOST), ['localhost', '127.0.0.1', '::1'], true);
    }

    private static function http(string $url, ?string $post): string
    {
        $insecure = self::allowHttp($url);
        if (!str_starts_with($url, 'https://') && !$insecure) {
            throw new \RuntimeException('OIDC endpoints must use HTTPS.');
        }
        $curl = curl_init($url);
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | ($insecure ? CURLPROTO_HTTP : 0),
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
        ];
        if ($post !== null) {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = $post;
            $options[CURLOPT_HTTPHEADER][] = 'Content-Type: application/x-www-form-urlencoded';
            $secret = studio_config()['oidc_client_secret'];
            if ($secret !== '') {
                $options[CURLOPT_USERPWD] = studio_config()['oidc_client_id'] . ':' . $secret; // client_secret_basic
            }
        }
        curl_setopt_array($curl, $options);
        $body = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        if ($body === false || $status >= 400) {
            throw new \RuntimeException('The sign-in server answered HTTP ' . $status . '.');
        }
        return (string) $body;
    }

    private static function b64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
