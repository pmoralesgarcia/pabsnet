<?php
/**
 * Google Sheets as the database. Each configured sheet is a "collection":
 * its first non-empty row is the header, and every header becomes a field,
 * so adding, renaming or reordering columns in the sheet just works.
 */
declare(strict_types=1);

namespace Librarian;

final class Sheets
{
    private const API = 'https://sheets.googleapis.com/v4/spreadsheets/';
    private const SCOPE_RO = 'https://www.googleapis.com/auth/spreadsheets.readonly';
    private const SCOPE_RW = 'https://www.googleapis.com/auth/spreadsheets';

    /**
     * LIBRARIAN_SHEETS: one or more "Label=spreadsheet[#Tab]" separated by ";" or new lines.
     * spreadsheet is an id or a full docs.google.com URL. Without a label the sheet's own title is used.
     * @return array<string, array{slug:string,label:?string,id:string,tab:?string}>
     */
    public static function collections(): array
    {
        static $list = null;
        if ($list !== null) {
            return $list;
        }
        $list = [];
        foreach (preg_split('/[;\n]+/', env('SHEETS')) ?: [] as $entry) {
            $entry = trim($entry);
            if ($entry === '') {
                continue;
            }
            $label = null;
            if (preg_match('/^([^=]+)=(.+)$/', $entry, $m) && !str_starts_with($entry, 'http')) {
                [$label, $entry] = [trim($m[1]), trim($m[2])];
            }
            $tab = null;
            if (preg_match('/^(.*?)#(?!gid=)(.+)$/', $entry, $m)) {
                [$entry, $tab] = [$m[1], rawurldecode(trim($m[2]))];
            }
            $id = preg_match('#/spreadsheets/d/([\w-]+)#', $entry, $m) ? $m[1] : preg_replace('/[^\w-]/', '', $entry);
            $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($label ?? $tab ?? substr($id, 0, 8))), '-') ?: 'sheet';
            while (isset($list[$slug])) {
                $slug .= '-2';
            }
            $list[$slug] = ['slug' => $slug, 'label' => $label, 'id' => $id, 'tab' => $tab];
        }
        return $list;
    }

    /**
     * The whole sheet: header, rows keyed by sheet row number, and a guessed schema.
     * Cached for LIBRARIAN_CACHE_SECONDS.
     */
    public static function load(array $col, bool $fresh = false): array
    {
        $file = self::cacheFile($col);
        $cached = read_json($file);
        if (!$fresh && $cached && $cached['at'] > time() - config()['cache_seconds']) {
            return $cached;
        }
        $meta = self::request('GET', $col['id'] . '?fields=properties.title,sheets.properties(title,index)');
        $tab = $col['tab'] ?? ($meta['sheets'][0]['properties']['title'] ?? 'Sheet1');
        $values = self::request('GET', $col['id'] . '/values/' . rawurlencode(self::quote($tab)) . '?majorDimension=ROWS')['values'] ?? [];

        // The header is the first row with anything in it; rows are kept by their real row number.
        $headerRow = 0;
        while ($headerRow < count($values) && !array_filter($values[$headerRow], fn ($v) => trim((string) $v) !== '')) {
            $headerRow++;
        }
        $header = array_map(fn ($v) => trim((string) $v), $values[$headerRow] ?? []);
        $rows = [];
        for ($i = $headerRow + 1; $i < count($values); $i++) {
            if (array_filter($values[$i], fn ($v) => trim((string) $v) !== '')) {
                $rows[$i + 1] = array_map('strval', $values[$i]);
            }
        }
        $doc = [
            'at' => time(),
            'title' => $col['label'] ?? ($col['tab'] ?? ($meta['properties']['title'] ?? 'Sheet')),
            'tab' => $tab,
            'header' => $header,
            'header_row' => $headerRow + 1,
            'rows' => $rows,
        ];
        $doc['schema'] = Schema::guess($header, $rows);
        write_json($file, $doc);
        return $doc;
    }

    public static function forget(array $col): void
    {
        @unlink(self::cacheFile($col));
    }

    /** Fetches one row straight from the sheet (no cache). */
    public static function row(array $col, string $tab, int $row): array
    {
        $range = self::quote($tab) . '!' . $row . ':' . $row;
        return array_map('strval', self::request('GET', $col['id'] . '/values/' . rawurlencode($range))['values'][0] ?? []);
    }

    public static function update(array $col, string $tab, int $row, array $cells): void
    {
        $range = self::quote($tab) . '!A' . $row;
        self::request('PUT', $col['id'] . '/values/' . rawurlencode($range) . '?valueInputOption=USER_ENTERED', ['range' => $range, 'values' => [$cells]], true);
        self::forget($col);
    }

    public static function append(array $col, string $tab, int $headerRow, array $cells): void
    {
        $range = self::quote($tab) . '!A' . $headerRow;
        self::request('POST', $col['id'] . '/values/' . rawurlencode($range) . ':append?valueInputOption=USER_ENTERED&insertDataOption=INSERT_ROWS', ['values' => [$cells]], true);
        self::forget($col);
    }

    public static function sheetUrl(array $col): string
    {
        return 'https://docs.google.com/spreadsheets/d/' . rawurlencode($col['id']) . '/edit';
    }

    private static function quote(string $tab): string
    {
        return "'" . str_replace("'", "''", $tab) . "'";
    }

    private static function cacheFile(array $col): string
    {
        return data_dir('cache') . '/sheet-' . substr(hash('sha256', $col['id'] . '#' . ($col['tab'] ?? '')), 0, 24) . '.json';
    }

    private static function request(string $method, string $path, ?array $body = null, bool $write = false): array
    {
        $headers = ['Content-Type: application/json'];
        $url = self::API . $path;
        if (self::credentials()) {
            $headers[] = 'Authorization: Bearer ' . self::accessToken($write || config()['allow_edit']);
        } elseif (($key = env('GOOGLE_API_KEY')) !== '' && !$write) {
            $url .= (str_contains($url, '?') ? '&' : '?') . 'key=' . rawurlencode($key);
        } else {
            throw new \RuntimeException($write
                ? 'Editing needs a Google service account (LIBRARIAN_GOOGLE_CREDENTIALS).'
                : 'No Google credentials: set LIBRARIAN_GOOGLE_CREDENTIALS or LIBRARIAN_GOOGLE_API_KEY.');
        }
        return http_json($method, $url, $headers, $body === null ? null : json_encode($body, JSON_UNESCAPED_UNICODE));
    }

    /** The service account key: raw JSON, base64 of it, or a file path in LIBRARIAN_GOOGLE_CREDENTIALS_FILE. */
    private static function credentials(): ?array
    {
        static $creds = false;
        if ($creds !== false) {
            return $creds;
        }
        $raw = env('GOOGLE_CREDENTIALS');
        if ($raw === '' && ($file = env('GOOGLE_CREDENTIALS_FILE')) !== '' && is_readable($file)) {
            $raw = (string) file_get_contents($file);
        }
        if ($raw !== '' && !str_starts_with($raw, '{')) {
            $raw = (string) base64_decode($raw, true);
        }
        $doc = $raw === '' ? null : json_decode($raw, true);
        if ($raw !== '' && !is_array($doc)) {
            throw new \RuntimeException('LIBRARIAN_GOOGLE_CREDENTIALS is not valid service account JSON.');
        }
        return $creds = $doc;
    }

    /** Signs a JWT with the service account key and trades it for a one-hour access token (cached). */
    private static function accessToken(bool $write): string
    {
        $c = self::credentials();
        $scope = $write ? self::SCOPE_RW : self::SCOPE_RO;
        $file = data_dir('cache') . '/token-' . substr(hash('sha256', $c['client_email'] . $scope), 0, 24) . '.json';
        $cached = read_json($file);
        if ($cached && $cached['exp'] > time() + 60) {
            return $cached['token'];
        }
        $now = time();
        $aud = $c['token_uri'] ?? 'https://oauth2.googleapis.com/token';
        $input = b64url(json_encode(['alg' => 'RS256', 'typ' => 'JWT']))
            . '.' . b64url(json_encode(['iss' => $c['client_email'], 'scope' => $scope, 'aud' => $aud, 'iat' => $now, 'exp' => $now + 3600]));
        if (!openssl_sign($input, $sig, (string) ($c['private_key'] ?? ''), OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('Could not sign with the service account key.');
        }
        $doc = http_json('POST', $aud, ['Content-Type: application/x-www-form-urlencoded'], http_build_query([
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => $input . '.' . b64url($sig),
        ]));
        write_json($file, ['token' => $doc['access_token'], 'exp' => $now + (int) ($doc['expires_in'] ?? 3600)]);
        chmod($file, 0600);
        return $doc['access_token'];
    }
}

/** Guesses what each column is from its header and values, so no field config is needed. */
final class Schema
{
    /** Headers of free-text columns: never filters, and edited in a textarea. */
    public const PROSE = '/note|description|summary|comment|review|synopsis/i';

    public static function guess(array $header, array $rows): array
    {
        $c = config();
        $named = fn (string $re) => array_keys(array_filter($header, fn ($h) => $h !== '' && preg_match($re, $h)));
        $visible = array_keys(array_filter($header, fn ($h) => $h !== '' && !str_starts_with($h, '_') && !in_array(strtolower($h), $c['hidden'], true)));

        $title = $named('/^(title|name)$/i')[0] ?? $named('/title|name/i')[0] ?? ($visible[0] ?? 0);
        $image = $named('/cover|image|thumbnail|thumb|photo|picture|artwork|poster/i')[0] ?? null;
        $isbn = $named('/isbn/i')[0] ?? null;

        $facets = [];
        $multi = [];
        $total = max(1, count($rows));
        foreach ($visible as $i) {
            if ($i === $title || $i === $image) {
                continue;
            }
            $cells = array_filter(array_map(fn ($r) => trim($r[$i] ?? ''), $rows), fn ($v) => $v !== '');
            if (in_array(strtolower($header[$i]), array_map('strtolower', $c['facets']), true)) {
                $facets[] = $i;
                $multi[$i] = self::splits($cells);
                continue;
            }
            if ($c['facets'] || count($cells) < 2 || $i === $isbn || preg_match(self::PROSE, $header[$i])
                || array_filter($cells, fn ($v) => str_contains($v, "\n"))) {
                continue;
            }
            // A column is a filter when its values repeat a lot: few distinct, short values.
            // Tag-style cells ("Fiction, History") are tried split first.
            foreach (self::splits($cells) ? [true, false] : [false] as $split) {
                $vals = $split ? array_merge(...array_map([self::class, 'split'], array_values($cells))) : array_values($cells);
                $distinct = count(array_unique(array_map('mb_strtolower', $vals)));
                $avgLen = array_sum(array_map('mb_strlen', $vals)) / max(1, count($vals));
                if ($distinct <= 40 && $distinct <= max(3, $total * 0.5) && $distinct <= count($vals) * 0.6
                    && $avgLen <= 32 && !self::looksLikeUrl($vals[0])) {
                    $facets[] = $i;
                    $multi[$i] = $split;
                    break;
                }
            }
        }
        $list = array_values(array_filter($visible, fn ($i) => $i !== $image));
        return [
            'title' => $title,
            'image' => $image,
            'isbn' => $isbn,
            'facets' => $facets,
            'multi' => $multi,
            'visible' => $visible,
            'list' => array_slice($list, 0, 6),
        ];
    }

    /** Multi-value cells ("Fiction; History" or "Fiction, History") are split for filtering. */
    public static function split(string $v): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\s*[;,|]\s*/', $v)), fn ($s) => $s !== ''));
    }

    private static function splits(array $cells): bool
    {
        return (bool) array_filter($cells, fn ($v) => preg_match('/[;,|]/', $v));
    }

    public static function looksLikeUrl(string $v): bool
    {
        return (bool) preg_match('#^https?://\S+$#i', $v);
    }
}
