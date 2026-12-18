<?php
/**
 * OpenID Connect sign-in (Kanidm or any spec-compliant provider), adapted from Studio:
 * authorization code + PKCE, a signed ID token, and nonce, issuer, audience and expiry checks.
 * An account on the provider is not enough: only allow-listed emails or subjects get in.
 */
declare(strict_types=1);

namespace Librarian;

final class Oidc
{
    private const PENDING_TTL = 600;
    private const CACHE_TTL = 3600;

    public static function callbackUri(): string
    {
        return config()['url'] . 'oidc';
    }

    public static function begin(): string
    {
        $c = config();
        $d = self::discover();
        $state = bin2hex(random_bytes(16));
        $nonce = bin2hex(random_bytes(16));
        $verifier = b64url(random_bytes(32));
        $_SESSION['oidc'] = ['state' => $state, 'nonce' => $nonce, 'verifier' => $verifier, 'created' => time()];
        $endpoint = $d['authorization_endpoint'];
        return $endpoint . (str_contains($endpoint, '?') ? '&' : '?') . http_build_query([
            'response_type' => 'code',
            'client_id' => $c['oidc_client_id'],
            'redirect_uri' => self::callbackUri(),
            'scope' => $c['oidc_scopes'],
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => b64url(hash('sha256', $verifier, true)),
            'code_challenge_method' => 'S256',
        ]);
    }

    /** @return array{who:string,name:?string,email:?string,picture:?string} Who signed in (email, or subject id) */
    public static function finish(array $query): array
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
        $c = config();
        $d = self::discover();
        $tokens = http_json('POST', $d['token_endpoint'], ['Content-Type: application/x-www-form-urlencoded'], http_build_query([
            'grant_type' => 'authorization_code',
            'code' => $query['code'],
            'redirect_uri' => self::callbackUri(),
            'client_id' => $c['oidc_client_id'],
            'code_verifier' => $pending['verifier'],
        ]), $c['oidc_client_secret'] !== '' ? $c['oidc_client_id'] . ':' . $c['oidc_client_secret'] : null);
        if (!is_string($tokens['id_token'] ?? null)) {
            throw new \RuntimeException('The sign-in server sent no ID token.');
        }
        try {
            $claims = Jwt::decodeAndVerify($tokens['id_token'], self::cachedJson($d['jwks_uri']));
        } catch (\RuntimeException) {
            // The provider may have rotated its keys since we cached them.
            $claims = Jwt::decodeAndVerify($tokens['id_token'], self::cachedJson($d['jwks_uri'], true));
        }
        $aud = $claims['aud'] ?? null;
        $ok = ($claims['iss'] ?? null) === ($d['issuer'] ?? $c['oidc_issuer'])
            && ($aud === $c['oidc_client_id'] || (is_array($aud) && in_array($c['oidc_client_id'], $aud, true)))
            && isset($claims['exp']) && time() <= (int) $claims['exp'] + 60
            && is_string($claims['nonce'] ?? null) && hash_equals($pending['nonce'], $claims['nonce']);
        if (!$ok) {
            throw new \RuntimeException('The ID token did not check out.');
        }
        return [
            'who' => self::authorize($claims),
            'name' => $claims['name'] ?? $claims['preferred_username'] ?? null,
            'email' => $claims['email'] ?? null,
            'picture' => $claims['picture'] ?? null,
        ];
    }

    private static function authorize(array $claims): string
    {
        $c = config();
        $sub = (string) ($claims['sub'] ?? '');
        $email = strtolower((string) ($claims['email'] ?? ''));
        // An address the provider has not verified could belong to anyone who typed it in.
        $emailOk = $email !== '' && ($claims['email_verified'] ?? true) !== false && in_array($email, $c['oidc_allowed_emails'], true);
        if (($sub !== '' && in_array($sub, $c['oidc_allowed_subjects'], true)) || $emailOk) {
            return $email !== '' ? $email : $sub;
        }
        throw new \RuntimeException('That account is not allowed in this library.');
    }

    private static function discover(): array
    {
        $doc = self::cachedJson(config()['oidc_issuer'] . '/.well-known/openid-configuration');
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
        $doc = http_json('GET', $url);
        write_json($file, ['at' => time(), 'doc' => $doc]);
        return $doc;
    }
}
