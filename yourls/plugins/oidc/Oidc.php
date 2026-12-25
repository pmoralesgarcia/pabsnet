<?php
/**
 * OpenID Connect client, adapted from librariandb: authorization code + PKCE (S256), a signed ID token,
 * and state, nonce, issuer, audience and expiry checks. Only allow-listed people get in.
 */
declare(strict_types=1);

namespace PabsOidc;

if (!defined('YOURLS_ABSPATH')) die();

/** An error whose message is safe and useful to show on the login page. */
final class UserError extends \RuntimeException {}

final class Oidc
{
    private const PENDING_TTL = 600;
    private const LEEWAY = 60;

    public function __construct(private array $c) {}

    /** Start a sign-in. Returns the provider URL to send the browser to. */
    public function begin(string $returnTo): string
    {
        $d = $this->discover();
        $pending = [
            'state' => bin2hex(random_bytes(16)),
            'nonce' => bin2hex(random_bytes(16)),
            'verifier' => self::b64url(random_bytes(32)),
            'return' => $returnTo,
            'created' => time(),
        ];
        $this->session();
        session_regenerate_id(true);
        $_SESSION['oidc'] = $pending;
        session_write_close();

        $endpoint = $d['authorization_endpoint'];
        return $endpoint . (str_contains($endpoint, '?') ? '&' : '?') . http_build_query([
            'response_type' => 'code',
            'client_id' => $this->c['client_id'],
            'redirect_uri' => $this->c['redirect_uri'],
            'scope' => $this->c['scopes'],
            'state' => $pending['state'],
            'nonce' => $pending['nonce'],
            'code_challenge' => self::b64url(hash('sha256', $pending['verifier'], true)),
            'code_challenge_method' => 'S256',
        ]);
    }

    /** Finish a sign-in. Returns [YOURLS user, page to go back to], or throws. */
    public function finish(array $query): array
    {
        $pending = $this->takePending();
        if (!is_array($pending) || time() - $pending['created'] > self::PENDING_TTL) {
            throw new UserError('This sign-in expired. Please start again.');
        }
        if (!is_string($query['state'] ?? null) || !hash_equals($pending['state'], $query['state'])) {
            throw new UserError('This sign-in could not be verified. Please start again.');
        }
        if (isset($query['error'])) {
            if ($query['error'] === 'access_denied') {
                throw new UserError('Sign-in was cancelled or not allowed.');
            }
            throw new \RuntimeException('Provider returned an error: ' . (is_string($query['error']) ? substr($query['error'], 0, 100) : '?'));
        }
        if (!is_string($query['code'] ?? null)) {
            throw new UserError('This sign-in could not be verified. Please start again.');
        }

        $d = $this->discover();
        $tokens = self::http($d['token_endpoint'], http_build_query([
            'grant_type' => 'authorization_code',
            'code' => $query['code'],
            'redirect_uri' => $this->c['redirect_uri'],
            'client_id' => $this->c['client_id'],
            'code_verifier' => $pending['verifier'],
        ]), $this->c['client_id'] . ':' . $this->c['client_secret']);
        if (!is_string($tokens['id_token'] ?? null)) {
            throw new \RuntimeException('The provider sent no ID token.');
        }

        $claims = Jwt::decodeAndVerify($tokens['id_token'], self::http($d['jwks_uri']));
        $this->checkClaims($claims, $pending['nonce']);
        return [$this->authorize($claims), $pending['return']];
    }

    private function checkClaims(array $claims, string $nonce): void
    {
        $id = $this->c['client_id'];
        $aud = (array) ($claims['aud'] ?? []);
        $checks = [
            'issuer' => is_string($claims['iss'] ?? null) && rtrim($claims['iss'], '/') === $this->c['issuer'],
            'audience' => in_array($id, $aud, true),
            'authorized party' => isset($claims['azp']) ? $claims['azp'] === $id : count($aud) === 1,
            'expiry' => is_numeric($claims['exp'] ?? null) && time() <= (int) $claims['exp'] + self::LEEWAY,
            'not before' => !isset($claims['nbf']) || (is_numeric($claims['nbf']) && time() >= (int) $claims['nbf'] - self::LEEWAY),
            'nonce' => is_string($claims['nonce'] ?? null) && hash_equals($nonce, $claims['nonce']),
            'subject' => is_string($claims['sub'] ?? null) && $claims['sub'] !== '',
        ];
        foreach ($checks as $name => $ok) {
            if (!$ok) {
                throw new \RuntimeException("The ID token failed the $name check.");
            }
        }
    }

    /** The YOURLS account this person is paired with. The subject wins, because it never changes. */
    private function authorize(array $claims): string
    {
        $email = is_string($claims['email'] ?? null) ? strtolower($claims['email']) : '';
        // An address the provider says is unverified could belong to anyone who typed it in.
        $emailOk = $email !== '' && ($claims['email_verified'] ?? true) === true;
        $user = $this->c['subjects'][$claims['sub']] ?? ($emailOk ? $this->c['emails'][$email] ?? null : null);
        if ($user === null) {
            // The subject goes to the log so it can be copied into YOURLS_OIDC_ALLOWED_SUBJECTS.
            error_log('YOURLS OIDC: refused subject ' . preg_replace('/[^\w.@:-]/', '?', substr($claims['sub'], 0, 100)));
            throw new UserError('That account is not allowed here.');
        }
        return $user;
    }

    private function discover(): array
    {
        $d = self::http($this->c['issuer'] . '/.well-known/openid-configuration');
        foreach (['issuer', 'authorization_endpoint', 'token_endpoint', 'jwks_uri'] as $k) {
            if (!is_string($d[$k] ?? null)) {
                throw new \RuntimeException("The discovery document has no $k.");
            }
        }
        if (rtrim($d['issuer'], '/') !== $this->c['issuer']) {
            throw new \RuntimeException('The discovery document is for another issuer.');
        }
        return $d;
    }

    /** A short-lived session that only holds the sign-in in progress; YOURLS keeps its own login cookie. */
    private function session(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        $secure = str_starts_with($this->c['redirect_uri'], 'https://');
        session_name(($secure ? '__Host-' : '') . 'yourls_oidc');
        session_start([
            'cookie_path' => '/', 'cookie_domain' => '', 'cookie_lifetime' => 0,
            'cookie_secure' => $secure, 'cookie_httponly' => true,
            'cookie_samesite' => 'Lax', // Strict would drop it on the way back from the provider
            'use_strict_mode' => true, 'use_only_cookies' => true,
        ]);
    }

    /** Each sign-in can be used once, whether or not it works. */
    private function takePending(): mixed
    {
        $this->session();
        $pending = $_SESSION['oidc'] ?? null;
        unset($_SESSION['oidc']);
        session_write_close();
        return $pending;
    }

    /** GET, or POST when there is a body. HTTPS only, except to this machine for local testing. */
    private static function http(string $url, ?string $body = null, ?string $basicAuth = null): array
    {
        $local = in_array(parse_url($url, PHP_URL_HOST), ['localhost', '127.0.0.1'], true);
        if (!str_starts_with($url, 'https://') && !$local) {
            throw new \RuntimeException('Refusing a non-HTTPS request.');
        }
        $curl = curl_init($url);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | ($local ? CURLPROTO_HTTP : 0),
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
        ];
        if ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = $body;
        }
        if ($basicAuth !== null) {
            $opts[CURLOPT_USERPWD] = $basicAuth;
        }
        curl_setopt_array($curl, $opts);
        $raw = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $doc = is_string($raw) ? json_decode($raw, true) : null;
        if ($status !== 200 || !is_array($doc)) {
            $why = is_array($doc) && is_string($doc['error'] ?? null) ? $doc['error'] : curl_error($curl);
            throw new \RuntimeException("HTTP $status from " . parse_url($url, PHP_URL_HOST) . parse_url($url, PHP_URL_PATH) . ' ' . $why);
        }
        return $doc;
    }

    private static function b64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
