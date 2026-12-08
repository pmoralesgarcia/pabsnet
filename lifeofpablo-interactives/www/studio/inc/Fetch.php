<?php
/**
 * Fetches JSON from a public API for the Live data block.
 *
 * It only talks to public addresses: it resolves the name itself, refuses private and
 * reserved ranges (so a story can't be used to poke at this server's own network),
 * pins the connection to the address it checked, re-checks every redirect, and caps
 * size and time.
 */
declare(strict_types=1);

namespace Studio;

final class Fetch
{
    public const MAX_BYTES = 2_000_000;

    public static function isPublicIp(string $ip): bool
    {
        return (bool) filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
    }

    /** Public addresses for a host, or [] if it has none or any of them is private. */
    public static function resolve(string $host): array
    {
        $host = trim($host, '[]');
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return self::isPublicIp($host) ? [$host] : [];
        }
        $ips = [];
        foreach (@dns_get_record($host, DNS_A | DNS_AAAA) ?: [] as $r) {
            $ips[] = $r['ip'] ?? $r['ipv6'] ?? null;
        }
        $ips = array_values(array_filter($ips)) ?: (gethostbynamel($host) ?: []);
        foreach ($ips as $ip) {
            if (!self::isPublicIp($ip)) {
                return [];
            }
        }
        return $ips;
    }

    /**
     * Returns the decoded JSON. Throws a RuntimeException with a message meant for the editor.
     * With $onlyHost set (when sending an API key), redirects to any other host are refused.
     */
    public static function json(string $url, array $headers = [], ?string $onlyHost = null): mixed
    {
        for ($hop = 0; $hop <= 3; $hop++) {
            $p = parse_url($url);
            if (!$p || empty($p['host']) || strtolower($p['scheme'] ?? '') !== 'https') {
                throw new \RuntimeException('Use an https:// address.');
            }
            if (isset($p['user']) || isset($p['pass'])) {
                throw new \RuntimeException('Leave the username and password out of the address.');
            }
            if ($onlyHost !== null && strtolower($p['host']) !== $onlyHost) {
                throw new \RuntimeException("That API redirected to another site, so Studio didn't send your key there.");
            }
            $port = (int) ($p['port'] ?? 443);
            $ips = self::resolve($p['host']);
            if (!$ips) {
                throw new \RuntimeException("Studio can't reach {$p['host']}. It only calls public web addresses.");
            }
            $host = trim($p['host'], '[]');
            $pin = str_contains($ips[0], ':') ? '[' . $ips[0] . ']' : $ips[0];
            $body = '';
            $location = null;
            $curl = curl_init($url);
            curl_setopt_array($curl, [
                CURLOPT_RETURNTRANSFER => false,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_TIMEOUT => 10,
                CURLOPT_CONNECTTIMEOUT => 4,
                CURLOPT_USERAGENT => 'lifeofpablo-Studio/1.0 (+https://interactives.lifeofpablo.com/)',
                CURLOPT_HTTPHEADER => array_merge(['Accept: application/json'], $headers),
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_RESOLVE => ["$host:$port:$pin"],
                CURLOPT_WRITEFUNCTION => function ($c, $chunk) use (&$body) {
                    $body .= $chunk;
                    return strlen($body) > self::MAX_BYTES ? -1 : strlen($chunk);
                },
                CURLOPT_HEADERFUNCTION => function ($c, $h) use (&$location) {
                    if (stripos($h, 'location:') === 0) {
                        $location = trim(substr($h, 9));
                    }
                    return strlen($h);
                },
            ]);
            $ok = curl_exec($curl);
            $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
            $err = curl_error($curl);

            if ($status >= 300 && $status < 400 && $location) {
                $url = self::absolute($url, $location);
                continue;
            }
            if ($ok === false) {
                throw new \RuntimeException(strlen($body) > self::MAX_BYTES ? 'That API sent more than 2 MB. Ask it for less, like with a limit in the address.' : "Couldn't reach that address ($err).");
            }
            if ($status >= 400) {
                throw new \RuntimeException("That API answered with an error ($status).");
            }
            $data = json_decode($body, true);
            if ($data === null && trim($body) !== 'null') {
                throw new \RuntimeException("That address didn't send JSON.");
            }
            return $data;
        }
        throw new \RuntimeException('That address redirected too many times.');
    }

    private static function absolute(string $base, string $rel): string
    {
        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $rel)) {
            return $rel;
        }
        $b = parse_url($base);
        $origin = $b['scheme'] . '://' . $b['host'] . (isset($b['port']) ? ':' . $b['port'] : '');
        if (str_starts_with($rel, '//')) {
            return $b['scheme'] . ':' . $rel;
        }
        if (str_starts_with($rel, '/')) {
            return $origin . $rel;
        }
        $dir = preg_replace('#/[^/]*$#', '/', $b['path'] ?? '/');
        return $origin . $dir . $rel;
    }
}
