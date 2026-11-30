<?php

namespace Fed;

/**
 * Admin sign-in with your website, through its own IndieAuth server (indieauth.lifeofpablo.com).
 * Adapted from login-service's client: identity only, PKCE, one-use state, RFC 9207 iss check.
 * Only FED_ADMIN_ME may finish, so this can never let anyone else in.
 */
class IndieAuthLogin
{
    private const PENDING_TTL = 600;

    public static function callbackUri(): string
    {
        return Config::appUrl() . 'admin/indieauth/callback';
    }

    /** @return array{me:string, authorization_endpoint:string, issuer:?string, iss_required:bool} */
    public static function discover(string $me): array
    {
        $page = SafeHttp::request('GET', $me, ['Accept: text/html, application/xhtml+xml'], null, true);
        if ($page === null || $page['status'] >= 400) {
            throw new \RuntimeException('Could not reach ' . $me . ' to find its IndieAuth server.');
        }
        $links = self::links($page['headers'], $page['body'], $page['url']);
        $found = ['me' => $page['url'], 'authorization_endpoint' => $links['authorization_endpoint'] ?? null, 'issuer' => null, 'iss_required' => false];
        if (isset($links['indieauth-metadata'])) {
            $response = SafeHttp::request('GET', $links['indieauth-metadata'], ['Accept: application/json'], null, true);
            $doc = $response !== null && $response['status'] === 200 ? json_decode($response['body'], true) : null;
            if (is_array($doc) && is_string($doc['issuer'] ?? null) && is_string($doc['authorization_endpoint'] ?? null) && str_starts_with($links['indieauth-metadata'], $doc['issuer'])) {
                $found['authorization_endpoint'] = $doc['authorization_endpoint'];
                $found['issuer'] = $doc['issuer'];
                $found['iss_required'] = ($doc['authorization_response_iss_parameter_supported'] ?? false) === true;
            }
        }
        $scheme = strtolower((string) parse_url((string) $found['authorization_endpoint'], PHP_URL_SCHEME));
        if ($found['authorization_endpoint'] === null || ($scheme !== 'https' && !(SafeHttp::allowPrivate() && $scheme === 'http'))) {
            throw new \RuntimeException($me . ' does not list an HTTPS IndieAuth server.');
        }
        return $found;
    }

    /** @return array<string,string> rel => absolute URL. HTTP headers win over the page. */
    public static function links(array $headers, string $body, string $base): array
    {
        $wanted = ['indieauth-metadata', 'authorization_endpoint'];
        $links = [];
        foreach ($headers['link'] ?? [] as $header) {
            preg_match_all('/<([^>]*)>\s*((?:;\s*[\w*-]+(?:=(?:"[^"]*"|[^;,]*))?\s*)*)/', $header, $matches, PREG_SET_ORDER);
            foreach ($matches as $match) {
                if (preg_match('/;\s*rel=(?:"([^"]*)"|([^;,\s]*))/i', $match[2], $rel)) {
                    foreach (preg_split('/\s+/', strtolower($rel[1] !== '' ? $rel[1] : ($rel[2] ?? ''))) as $name) {
                        if (in_array($name, $wanted, true) && !isset($links[$name])) {
                            $links[$name] = SafeHttp::resolveUrl($base, $match[1]);
                        }
                    }
                }
            }
        }
        if (trim($body) === '') {
            return $links;
        }
        $dom = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8"?>' . $body, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        foreach ((new \DOMXPath($dom))->query('//link[@rel][@href] | //a[@rel][@href]') as $element) {
            foreach (preg_split('/\s+/', strtolower(trim($element->getAttribute('rel')))) as $name) {
                if (in_array($name, $wanted, true) && !isset($links[$name])) {
                    $links[$name] = SafeHttp::resolveUrl($base, $element->getAttribute('href'));
                }
            }
        }
        return $links;
    }

    public static function begin(): string
    {
        $me = Config::adminMe();
        if ($me === null) {
            throw new \RuntimeException('FED_ADMIN_ME is not set.');
        }
        $found = self::discover($me);
        $state = bin2hex(random_bytes(16));
        $verifier = bin2hex(random_bytes(32));
        $pending = $_SESSION['indieauth'] ?? [];
        $pending[$state] = $found + ['verifier' => $verifier, 'created' => time()];
        $_SESSION['indieauth'] = array_slice($pending, -5, null, true);
        $endpoint = $found['authorization_endpoint'];
        return $endpoint . (str_contains($endpoint, '?') ? '&' : '?') . http_build_query([
            'response_type' => 'code',
            'client_id' => Config::appUrl(),
            'redirect_uri' => self::callbackUri(),
            'state' => $state,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'me' => $me,
        ]);
    }

    /** @return string The signed-in website, which is always FED_ADMIN_ME. */
    public static function finish(array $query): string
    {
        $state = is_string($query['state'] ?? null) ? $query['state'] : '';
        $pending = $_SESSION['indieauth'][$state] ?? null;
        unset($_SESSION['indieauth'][$state]);
        if (!is_array($pending) || time() - $pending['created'] > self::PENDING_TTL) {
            throw new \RuntimeException('This sign-in expired. Please start again.');
        }
        if (is_string($query['error'] ?? null)) {
            throw new \RuntimeException($query['error'] === 'access_denied' ? 'Sign-in was cancelled.' : 'Your IndieAuth server returned an error.');
        }
        if (isset($query['iss']) || $pending['iss_required']) {
            if ($pending['issuer'] === null || !is_string($query['iss'] ?? null) || !hash_equals($pending['issuer'], $query['iss'])) {
                throw new \RuntimeException('The sign-in response came from an unexpected server.');
            }
        }
        if (!is_string($query['code'] ?? null) || $query['code'] === '') {
            throw new \RuntimeException('Your IndieAuth server did not send a code.');
        }
        $response = SafeHttp::request('POST', $pending['authorization_endpoint'], ['Accept: application/json', 'Content-Type: application/x-www-form-urlencoded'], http_build_query([
            'grant_type' => 'authorization_code',
            'code' => $query['code'],
            'client_id' => Config::appUrl(),
            'redirect_uri' => self::callbackUri(),
            'code_verifier' => $pending['verifier'],
        ]));
        $doc = $response === null ? null : json_decode($response['body'], true);
        $me = is_string($doc['me'] ?? null) ? Urls::profile($doc['me']) : null;
        if ($response === null || $response['status'] !== 200 || $me === null) {
            throw new \RuntimeException('Your IndieAuth server did not confirm who you are.');
        }
        if ($me !== Config::adminMe()) {
            throw new \RuntimeException('Only ' . Config::adminMe() . ' can sign in here.');
        }
        return $me;
    }
}
