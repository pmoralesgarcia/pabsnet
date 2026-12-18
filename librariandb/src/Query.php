<?php
/**
 * Search: one engine for the list, global search, reports, exports and previous/next.
 *
 *   beatles                 anywhere in the item
 *   "hard day"              a phrase
 *   artist:beatles          in one column (name, or a unique part of it: "year" finds copyright_year)
 *   genre:=rock             exactly (for list cells, one of the values)
 *   year:>1990  year:<=2000 compare (numbers as numbers, otherwise text order)
 *   has:thumbnail_url       the column is filled in; no:notes is the opposite
 *   -word  -genre:rock      leave out what matches
 */
declare(strict_types=1);

namespace Librarian;

final class Query
{
    public const OPS = ['~' => 'contains', '=' => 'is exactly', '>' => 'greater than', '>=' => 'at least', '<' => 'less than', '<=' => 'at most', 'has' => 'is filled in', 'no' => 'is empty'];

    /** @return list<array{neg:bool,field:?string,op:string,value:string}> */
    public static function parse(string $q): array
    {
        preg_match_all('/(-?)(?:([\p{L}\p{N}_.\/-]+):(>=|<=|=|>|<)?)?(?:"([^"]*)"?|(\S+))/u', $q, $m, PREG_SET_ORDER);
        $terms = [];
        foreach ($m as $t) {
            $field = ($t[2] ?? '') !== '' ? $t[2] : null;
            $value = ($t[4] ?? '') !== '' ? $t[4] : ($t[5] ?? '');
            $op = ($t[3] ?? '') !== '' ? $t[3] : '~';
            if ($field !== null && in_array(strtolower($field), ['has', 'no'], true)) {
                [$op, $field] = [strtolower($field), $value];
                $value = '';
            }
            if ($value === '' && !in_array($op, ['has', 'no'], true)) {
                continue;
            }
            $terms[] = ['neg' => $t[1] === '-', 'field' => $field, 'op' => $op, 'value' => mb_strtolower($value)];
        }
        return $terms;
    }

    /** Builds search text from structured terms (the advanced search form). */
    public static function build(array $terms): string
    {
        $out = [];
        foreach ($terms as $t) {
            $v = trim((string) ($t['value'] ?? ''));
            $op = $t['op'] ?? '~';
            $field = trim((string) ($t['field'] ?? ''));
            if (in_array($op, ['has', 'no'], true)) {
                if ($field !== '') {
                    $out[] = ($t['neg'] ?? false ? '-' : '') . $op . ':' . self::quote($field);
                }
                continue;
            }
            if ($v === '') {
                continue;
            }
            $out[] = ($t['neg'] ?? false ? '-' : '') . ($field !== '' ? self::quote($field) . ':' . ($op === '~' ? '' : $op) : '') . self::quote($v);
        }
        return implode(' ', $out);
    }

    private static function quote(string $v): string
    {
        return preg_match('/[\s"]/', $v) ? '"' . str_replace('"', '', $v) . '"' : $v;
    }

    /** Finds the column a search names: exact header, else the one header containing it. */
    public static function column(array $header, string $name): ?int
    {
        $norm = fn (string $s) => preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($s));
        $want = $norm($name);
        $partial = [];
        foreach ($header as $i => $h) {
            if ($norm($h) === $want) {
                return $i;
            }
            if ($want !== '' && str_contains($norm($h), $want)) {
                $partial[] = $i;
            }
        }
        return count($partial) === 1 ? $partial[0] : null;
    }

    /**
     * Rows matching ?q and ?f, in ?sort/?dir order.
     * @return array{rows:array,search:string,filters:array,sort:int,desc:bool,unknown:list<string>,terms:array}
     */
    public static function run(array $data, array $params): array
    {
        $s = $data['schema'];
        $search = trim((string) ($params['q'] ?? ''));
        $filters = array_filter(is_array($params['f'] ?? null) ? $params['f'] : [],
            fn ($v, $k) => is_string($v) && $v !== '' && isset($data['header'][(int) $k]), ARRAY_FILTER_USE_BOTH);
        $terms = self::parse($search);
        $unknown = [];
        foreach ($terms as &$t) {
            if ($t['field'] !== null) {
                $t['col'] = self::column($data['header'], $t['field']);
                if ($t['col'] === null) {
                    $unknown[] = $t['field'];
                }
            }
        }
        unset($t);
        $rows = $unknown ? [] : array_filter($data['rows'], self::matcher($data, $terms, $filters));

        $sort = isset($params['sort']) && in_array((int) $params['sort'], $s['visible'], true) ? (int) $params['sort'] : $s['title'];
        $desc = ($params['dir'] ?? '') === 'desc';
        uksort($rows, function ($a, $b) use ($rows, $sort, $desc) {
            $c = self::compare(cell($rows[$a], $sort), cell($rows[$b], $sort));
            return ($desc ? -$c : $c) ?: $a <=> $b;
        });
        return ['rows' => $rows, 'search' => $search, 'filters' => $filters, 'sort' => $sort, 'desc' => $desc,
            'sort_param' => isset($params['sort']) && $sort === (int) $params['sort'] ? (string) $sort : '',
            'unknown' => array_values(array_unique($unknown)), 'terms' => $terms];
    }

    /** A row test for these terms and filters; $skipFacet leaves one filter out (for facet counts). */
    public static function matcher(array $data, array $terms, array $filters, ?int $skipFacet = null): \Closure
    {
        $s = $data['schema'];
        $visible = array_flip($s['visible']);
        return function (array $row) use ($s, $visible, $terms, $filters, $skipFacet): bool {
            foreach ($filters as $i => $want) {
                if ((int) $i === $skipFacet) {
                    continue;
                }
                $vals = ($s['multi'][$i] ?? false) ? Schema::split(cell($row, (int) $i)) : [cell($row, (int) $i)];
                if (!in_array(mb_strtolower($want), array_map('mb_strtolower', $vals), true)) {
                    return false;
                }
            }
            $hay = null;
            foreach ($terms as $t) {
                if ($t['field'] === null) {
                    $hay ??= mb_strtolower(implode("\n", array_intersect_key($row, $visible)));
                    $hit = str_contains($hay, $t['value']);
                } else {
                    $hit = self::test(cell($row, $t['col']), $t, $s['multi'][$t['col']] ?? false);
                }
                if ($hit === $t['neg']) {
                    return false;
                }
            }
            return true;
        };
    }

    private static function test(string $cell, array $t, bool $multi): bool
    {
        $v = mb_strtolower($cell);
        return match ($t['op']) {
            'has' => $v !== '',
            'no' => $v === '',
            '=' => $v === $t['value'] || ($multi && in_array($t['value'], array_map('mb_strtolower', Schema::split($cell)), true)),
            '>' => $v !== '' && self::compare($v, $t['value']) > 0,
            '>=' => $v !== '' && self::compare($v, $t['value']) >= 0,
            '<' => $v !== '' && self::compare($v, $t['value']) < 0,
            '<=' => $v !== '' && self::compare($v, $t['value']) <= 0,
            default => str_contains($v, $t['value']),
        };
    }

    /** Numbers compare as numbers ("9" < "10"), everything else in natural, case-blind order. */
    public static function compare(string $a, string $b): int
    {
        $na = str_replace(',', '', $a);
        $nb = str_replace(',', '', $b);
        if (is_numeric($na) && is_numeric($nb)) {
            return (float) $na <=> (float) $nb;
        }
        if ($a === '' || $b === '') {
            return ($a === '') <=> ($b === ''); // blanks last
        }
        return strnatcasecmp($a, $b);
    }

    /** The query string that keeps a search, its filters and its order (for links between pages). */
    public static function state(array $r): array
    {
        return ['q' => $r['search'], 'f' => $r['filters'], 'sort' => $r['sort_param'] ?? '', 'dir' => $r['desc'] ? 'desc' : ''];
    }
}
