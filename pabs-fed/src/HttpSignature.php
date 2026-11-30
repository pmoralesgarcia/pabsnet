<?php

namespace Fed;

/**
 * HTTP Signatures as the fediverse uses them (draft-cavage-http-signatures-12, rsa-sha256),
 * with a SHA-256 Digest of the body.
 *
 * Requests reach this service through the website's Traefik, so the Host header here is
 * fed.lifeofpablo.com while the sender signed lifeofpablo.com. Verification therefore uses
 * the configured public host, never the header.
 */
class HttpSignature
{
    public const MAX_SKEW = 300;

    /** @return string[] Header lines to send, signed with the account key. */
    public static function sign(string $method, string $url, ?string $body, string $keyId, string $privatePem, ?int $now = null): array
    {
        $p = parse_url($url);
        $target = strtolower($method) . ' ' . ($p['path'] ?? '/') . (isset($p['query']) ? '?' . $p['query'] : '');
        $values = [
            '(request-target)' => $target,
            'host' => strtolower($p['host']) . (isset($p['port']) ? ':' . $p['port'] : ''),
            'date' => gmdate('D, d M Y H:i:s \G\M\T', $now ?? time()),
        ];
        if ($body !== null) {
            $values['digest'] = 'SHA-256=' . base64_encode(hash('sha256', $body, true));
        }
        $signingString = self::signingString(array_keys($values), $values);
        if (!openssl_sign($signingString, $signature, $privatePem, OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('Could not sign the request');
        }
        $lines = ['Host: ' . $values['host'], 'Date: ' . $values['date']];
        if (isset($values['digest'])) {
            $lines[] = 'Digest: ' . $values['digest'];
        }
        $lines[] = sprintf('Signature: keyId="%s",algorithm="rsa-sha256",headers="%s",signature="%s"', $keyId, implode(' ', array_keys($values)), base64_encode($signature));
        return $lines;
    }

    /** @return array{keyId:string, algorithm:string, headers:string[], signature:string}|null */
    public static function parse(?string $header): ?array
    {
        if ($header === null || strlen($header) > 4096) {
            return null;
        }
        preg_match_all('/(\w+)="([^"]*)"/', $header, $matches, PREG_SET_ORDER);
        $fields = [];
        foreach ($matches as $m) {
            $fields[strtolower($m[1])] ??= $m[2];
        }
        if (empty($fields['keyid']) || empty($fields['signature'])) {
            return null;
        }
        $signature = base64_decode($fields['signature'], true);
        if ($signature === false) {
            return null;
        }
        return [
            'keyId' => $fields['keyid'],
            'algorithm' => strtolower($fields['algorithm'] ?? 'rsa-sha256'),
            'headers' => preg_split('/\s+/', strtolower(trim($fields['headers'] ?? 'date')), -1, PREG_SPLIT_NO_EMPTY),
            'signature' => $signature,
        ];
    }

    /**
     * @param array<string,string> $headers Request headers, names lowercased.
     * @param string $path The path and query as received.
     */
    public static function verify(string $method, string $path, array $headers, string $body, string $publicPem, ?int $now = null): bool
    {
        $sig = self::parse($headers['signature'] ?? null);
        if ($sig === null || !in_array($sig['algorithm'], ['rsa-sha256', 'hs2019'], true)) {
            return false;
        }
        // A signature must cover the target, the date and, for anything with a body, the digest.
        // Otherwise it could be replayed against another endpoint or with another body.
        foreach (['(request-target)', 'host', 'date'] as $required) {
            if (!in_array($required, $sig['headers'], true)) {
                return false;
            }
        }
        if ($body !== '' && !in_array('digest', $sig['headers'], true)) {
            return false;
        }
        $date = strtotime($headers['date'] ?? '');
        if ($date === false || abs(($now ?? time()) - $date) > self::MAX_SKEW) {
            return false;
        }
        if (in_array('digest', $sig['headers'], true) && !self::digestMatches($headers['digest'] ?? '', $body)) {
            return false;
        }
        $values = $headers;
        $values['(request-target)'] = strtolower($method) . ' ' . $path;
        $values['host'] = Config::publicHost();
        foreach ($sig['headers'] as $name) {
            if (!isset($values[$name])) {
                return false;
            }
        }
        return openssl_verify(self::signingString($sig['headers'], $values), $sig['signature'], $publicPem, OPENSSL_ALGO_SHA256) === 1;
    }

    private static function digestMatches(string $header, string $body): bool
    {
        foreach (explode(',', $header) as $part) {
            [$alg, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            if (strtolower($alg) === 'sha-256') {
                return hash_equals(base64_encode(hash('sha256', $body, true)), $value);
            }
        }
        return false;
    }

    private static function signingString(array $names, array $values): string
    {
        return implode("\n", array_map(fn($name) => $name . ': ' . trim($values[$name]), $names));
    }
}
