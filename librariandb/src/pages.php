<?php
/** Search everywhere, advanced search, reports, profile and admin pages. */
declare(strict_types=1);

namespace Librarian;

/** Search tips, shown on the search pages. */
function search_help(): string
{
    $rows = [
        ['beatles', 'anywhere in an item'],
        ['"hard day"', 'an exact phrase'],
        ['artist:beatles', 'in one column (part of its name works: year finds copyright_year)'],
        ['genre:=rock', 'exactly this value'],
        ['year:>1990 &nbsp; year:<=2000', 'bigger or smaller (numbers, dates, text)'],
        ['has:thumbnail_url &nbsp; no:notes', 'the column is filled in, or empty'],
        ['-live &nbsp; -genre:rock', 'leave these out'],
    ];
    return '<details class="help"><summary>Search tips</summary><table>'
        . implode('', array_map(fn ($r) => '<tr><td><code>' . $r[0] . '</code></td><td>' . h($r[1]) . '</td></tr>', $rows))
        . '</table></details>';
}

function global_search_page(string $q): void
{
    $b = '<h1>Search everything</h1><form class="search big" method="get" action="' . h(url('search')) . '">'
        . '<input type="search" name="q" value="' . h($q) . '" placeholder="Search every collection" aria-label="Search" autofocus><button>Search</button></form>'
        . search_help();
    if ($q !== '') {
        $total = 0;
        $sections = '';
        foreach (Sheets::collections() as $col) {
            try {
                $data = Sheets::load($col);
            } catch (\RuntimeException $e) {
                $sections .= '<section class="results"><h2>' . h($col['label']) . '</h2><p class="error">' . h($e->getMessage()) . '</p></section>';
                continue;
            }
            $r = Query::run($data, ['q' => $q]);
            if (!$r['rows']) {
                continue;
            }
            $n = count($r['rows']);
            $total += $n;
            $state = ['q' => $q];
            $sections .= '<section class="results"><h2><a href="' . h(url('c/' . $col['slug'], $state)) . '">' . h($data['title']) . '</a> <em>' . $n . '</em></h2>'
                . '<ul class="grid ' . layout_classes(layout_for($col)) . ' size-small">' . grid_items($col, $data, array_slice($r['rows'], 0, 12, true), $state) . '</ul>'
                . ($n > 12 ? '<p><a href="' . h(url('c/' . $col['slug'], $state)) . '">All ' . $n . ' in ' . h($data['title']) . ' →</a></p>' : '') . '</section>';
        }
        $b .= '<p class="count">' . $total . ($total === 1 ? ' item' : ' items') . ' found</p>' . ($sections ?: '<p class="empty">Nothing matches.</p>');
    }
    layout($q === '' ? 'Search' : $q . ' · Search', $b, ['Search' => null]);
}

/** A form that writes a field search for you. */
function advanced_page(array $col, array $data): void
{
    $names = array_map(fn ($i) => $data['header'][$i], $data['schema']['visible']);
    if (isset($_GET['go'])) {
        $terms = [];
        foreach (array_keys((array) ($_GET['op'] ?? [])) as $k) {
            [$field, $op, $value, $not] = [$_GET['field'][$k] ?? '', $_GET['op'][$k] ?? '', $_GET['value'][$k] ?? '', $_GET['not'][$k] ?? ''];
            if (!array_key_exists((string) $op, Query::OPS)) {
                continue;
            }
            $terms[] = ['field' => in_array($field, $names, true) ? $field : '', 'op' => $op, 'value' => (string) $value, 'neg' => $not === '1'];
        }
        redirect(url('c/' . $col['slug'], ['q' => Query::build($terms), 'sort' => $_GET['sort'] ?? '', 'dir' => $_GET['dir'] ?? '']));
    }
    // Start from the current search, so "Advanced" refines it.
    $current = Query::parse((string) ($_GET['q'] ?? ''));
    $f = '<form method="get" class="advanced"><input type="hidden" name="go" value="1"><table><thead><tr><th>Column</th><th>Condition</th><th>Value</th><th>Leave out</th></tr></thead><tbody>';
    for ($k = 0; $k < max(6, count($current) + 2); $k++) {
        $t = $current[$k] ?? ['field' => null, 'op' => '~', 'value' => '', 'neg' => false];
        $field = $t['field'] !== null && ($c = Query::column($data['header'], $t['field'])) !== null ? $data['header'][$c] : '';
        $f .= '<tr><td><select name="field[' . $k . ']"><option value="">Any column</option>'
            . implode('', array_map(fn ($n) => '<option' . ($n === $field ? ' selected' : '') . '>' . h($n) . '</option>', $names)) . '</select></td>'
            . '<td><select name="op[' . $k . ']">' . implode('', array_map(fn ($op, $label) => '<option value="' . h($op) . '"' . ($op === $t['op'] ? ' selected' : '') . '>' . h($label) . '</option>', array_keys(Query::OPS), Query::OPS)) . '</select></td>'
            . '<td><input name="value[' . $k . ']" value="' . h($t['value']) . '"></td>'
            . '<td class="center"><input type="checkbox" name="not[' . $k . ']" value="1"' . ($t['neg'] ? ' checked' : '') . ' aria-label="Leave out"></td></tr>';
    }
    $f .= '</tbody></table><p>Sort by <select name="sort"><option value="">Title</option>'
        . implode('', array_map(fn ($i) => '<option value="' . $i . '">' . h($data['header'][$i]) . '</option>', $data['schema']['visible']))
        . '</select> <select name="dir"><option value="">A to Z, low to high</option><option value="desc">Z to A, high to low</option></select></p>'
        . '<p class="actions"><button>Search</button> <a href="' . h(url('c/' . $col['slug'])) . '">Cancel</a></p>'
        . '<p class="hint">Every row must match. Blank rows are ignored. The search box takes the same thing as text (see the tips).</p></form>';
    layout('Advanced search · ' . $data['title'], '<h1>Advanced search: ' . h($data['title']) . '</h1>' . $f . search_help(),
        [$data['title'] => url('c/' . $col['slug']), 'Advanced search' => null]);
}

/** Counts and statistics for the current search (or the whole collection). */
function report_page(array $col, array $data, array $params): void
{
    $s = $data['schema'];
    $h = $data['header'];
    $r = Query::run($data, $params);
    $rows = $r['rows'];
    $n = count($rows);
    $state = Query::state($r);
    $by = isset($params['by']) && in_array((int) $params['by'], $s['visible'], true) ? (int) $params['by'] : ($s['facets'][0] ?? $s['visible'][0] ?? 0);

    // Group by one column.
    $groups = report_groups($data, $rows, $by);
    if (($params['format'] ?? '') !== '' && isset(Export::FORMATS[$params['format']])) {
        Export::send($params['format'], $data['title'] . '-by-' . $h[$by], [[
            'name' => $data['title'] . ' by ' . $h[$by], 'header' => [$h[$by], 'Items', 'Percent'],
            'rows' => array_map(fn ($v, $c) => [$v, $c, $n ? round(100 * $c / $n, 1) : 0], array_keys($groups), $groups),
        ]]);
    }
    $max = max([1, ...array_values($groups)]);
    $g = '<form method="get" class="inline-form">';
    foreach (['q' => $r['search'], 'sort' => $state['sort'], 'dir' => $state['dir']] as $k => $v) {
        $g .= $v !== '' ? '<input type="hidden" name="' . $k . '" value="' . h($v) . '">' : '';
    }
    foreach ($r['filters'] as $i => $v) {
        $g .= '<input type="hidden" name="f[' . (int) $i . ']" value="' . h($v) . '">';
    }
    $g .= '<label>Group by <select name="by">' . implode('', array_map(fn ($i) => '<option value="' . $i . '"' . ($i === $by ? ' selected' : '') . '>' . h($h[$i]) . '</option>', $s['visible']))
        . '</select></label> <button>Show</button></form>';
    $g .= '<table class="report"><thead><tr><th>' . h($h[$by]) . '</th><th class="num">Items</th><th class="num">%</th><th></th></tr></thead><tbody>';
    foreach ($groups as $v => $c) {
        $term = $v === '(blank)' ? 'no:' . preg_replace('/\s+/', '_', $h[$by]) : Query::build([['field' => $h[$by], 'op' => '=', 'value' => (string) $v]]);
        $link = url('c/' . $col['slug'], array_merge($state, ['q' => trim($r['search'] . ' ' . $term)]));
        $g .= '<tr><td><a href="' . h($link) . '">' . h((string) $v) . '</a></td><td class="num">' . $c . '</td><td class="num">' . ($n ? round(100 * $c / $n) : 0) . '%</td>'
            . '<td class="bar"><meter min="0" max="' . $max . '" value="' . $c . '"></meter></td></tr>';
    }
    $g .= '</tbody></table><p class="actions">Download this table: ' . export_links(fn ($fmt) => url('c/' . $col['slug'] . '/report', array_merge($state, ['by' => $by, 'format' => $fmt])), ['csv', 'xlsx', 'json', 'md']) . '</p>';

    // Completeness and numbers, per column.
    $stats = '<table class="report"><thead><tr><th>Column</th><th class="num">Filled in</th><th></th><th class="num">Distinct</th><th>Numbers</th></tr></thead><tbody>';
    foreach ($s['visible'] as $i) {
        $vals = array_values(array_filter(array_map(fn ($row) => cell($row, $i), $rows), fn ($v) => $v !== ''));
        $filled = count($vals);
        $nums = array_map(fn ($v) => (float) str_replace(',', '', $v), array_filter($vals, fn ($v) => is_numeric(str_replace(',', '', $v))));
        $numText = '';
        if ($nums && count($nums) >= $filled * 0.8) {
            sort($nums);
            $mid = intdiv(count($nums), 2);
            $median = count($nums) % 2 ? $nums[$mid] : ($nums[$mid - 1] + $nums[$mid]) / 2;
            $fmt = fn ($x) => rtrim(rtrim(number_format($x, 2, '.', ','), '0'), '.');
            $numText = 'min ' . $fmt(min($nums)) . ' · max ' . $fmt(max($nums)) . ' · avg ' . $fmt(array_sum($nums) / count($nums)) . ' · median ' . $fmt($median) . ' · sum ' . $fmt(array_sum($nums));
        }
        $pct = $n ? round(100 * $filled / $n) : 0;
        $stats .= '<tr><td><a href="' . h(url('c/' . $col['slug'] . '/report', array_merge($state, ['by' => $i]))) . '">' . h($h[$i]) . '</a></td>'
            . '<td class="num">' . $filled . ' <em>(' . $pct . '%)</em></td><td class="bar"><meter min="0" max="100" value="' . $pct . '"></meter></td>'
            . '<td class="num">' . count(array_unique(array_map('mb_strtolower', $vals))) . '</td><td class="muted">' . h($numText) . '</td></tr>';
    }
    $stats .= '</tbody></table>';

    $scope = ($r['search'] !== '' || $r['filters']) ? ' <a class="chip" href="' . h(url('c/' . $col['slug'], $state)) . '">' . $n . ' items matching your search</a>' : '';
    layout('Report · ' . $data['title'], '<h1>Report: ' . h($data['title']) . '</h1>'
        . '<div class="cards"><div><strong>' . $n . '</strong><span>items' . $scope . '</span></div><div><strong>' . count($s['visible']) . '</strong><span>columns</span></div>'
        . '<div><strong>' . count($s['facets']) . '</strong><span>filters</span></div><div><strong>' . count(array_filter($rows, fn ($row) => image_for($data, $row))) . '</strong><span>with a cover</span></div></div>'
        . '<h2>By ' . h($h[$by]) . '</h2>' . $g . '<h2>Columns</h2>' . $stats,
        [$data['title'] => url('c/' . $col['slug'], $state), 'Report' => null]);
}

/** value => count, biggest first; list cells count once per value. */
function report_groups(array $data, array $rows, int $by): array
{
    $multi = $data['schema']['multi'][$by] ?? false;
    $groups = [];
    $names = [];
    foreach ($rows as $row) {
        $vals = $multi ? Schema::split(cell($row, $by)) : [cell($row, $by)];
        foreach (array_unique($vals ?: ['']) as $v) {
            $key = mb_strtolower($v);
            $names[$key] ??= $v === '' ? '(blank)' : $v;
            $groups[$names[$key]] = ($groups[$names[$key]] ?? 0) + 1;
        }
    }
    uksort($groups, fn ($a, $b) => [$groups[$b], $a === '(blank)'] <=> [$groups[$a], $b === '(blank)'] ?: strnatcasecmp($a, $b));
    return $groups;
}

function export_links(callable $href, ?array $formats = null): string
{
    $formats ??= array_keys(Export::FORMATS);
    return implode(' ', array_map(fn ($f) => '<a class="chip" href="' . h($href($f)) . '">' . h(Export::FORMATS[$f][0]) . '</a>', $formats));
}

/** The rows of a search as an export table: visible columns, or every column with ?cols=all. */
function export_table(array $data, array $rows, bool $all): array
{
    $cols = $all ? array_keys(array_filter($data['header'], fn ($x) => $x !== '')) : $data['schema']['visible'];
    return [
        'name' => $data['title'],
        'header' => array_map(fn ($i) => $data['header'][$i], $cols),
        'rows' => array_values(array_map(fn ($row) => array_map(fn ($i) => $row[$i] ?? '', $cols), $rows)),
    ];
}

function profile_page(): void
{
    $u = user();
    $who = who();
    $pic = $u['picture'] ?? null;
    $initial = mb_strtoupper(mb_substr(display_name(), 0, 1));
    $b = '<div class="profile"><span class="avatar">' . ($pic ? '<img src="' . h($pic) . '" alt="">' : h($initial)) . '</span><div>'
        . '<h1>' . h(display_name()) . '</h1><dl>'
        . (!empty($u['email']) ? '<dt>Email</dt><dd>' . h($u['email']) . '</dd>' : '')
        . '<dt>Signed in with</dt><dd>' . (($u['method'] ?? '') === 'oidc' ? h(config()['oidc_label'] ? preg_replace('/^Sign in with /i', '', config()['oidc_label']) : 'SSO') : 'Password') . '</dd>'
        . '<dt>Role</dt><dd>' . (is_admin() ? 'Admin' : 'Member') . '</dd>'
        . (isset($u['first_seen']) ? '<dt>First visit</dt><dd>' . h(date('M j, Y', (int) $u['first_seen'])) . '</dd>' : '')
        . (isset($u['last_seen']) ? '<dt>Last sign-in</dt><dd>' . h(ago((int) $u['last_seen'])) . ' · ' . (int) ($u['sign_ins'] ?? 0) . ' sign-ins</dd>' : '')
        . '</dl></div></div>';

    $labels = ['theme' => ['Theme', ['auto' => 'Match my device', 'light' => 'Light', 'dark' => 'Dark']],
        'per_page' => ['Items per page', ['30' => '30', '60' => '60', '120' => '120', '240' => '240']],
        'view' => ['Lists open in', ['auto' => 'The collection\'s layout', 'grid' => 'Grid', 'table' => 'Table']]];
    $b .= '<h2>Preferences</h2><form method="post" class="settings">' . csrf_field() . '<fieldset>';
    foreach ($labels as $k => [$label, $opts]) {
        $b .= '<label>' . h($label) . ' <select name="' . $k . '">' . implode('', array_map(fn ($v, $t) => '<option value="' . h((string) $v) . '"' . (pref($k) === (string) $v ? ' selected' : '') . '>' . h($t) . '</option>', array_keys($opts), $opts)) . '</select></label>';
    }
    $b .= '</fieldset><p class="actions"><button>Save preferences</button></p></form>';
    $b .= '<h2>Your recent changes</h2>' . activity_table(activity(25, $who), false);
    layout('Profile', $b, ['Profile' => null]);
}

function activity_table(array $entries, bool $showWho = true): string
{
    if (!$entries) {
        return '<p class="empty">No changes yet. Adds and edits made here show up in this list.</p>';
    }
    $cols = Sheets::collections();
    $t = '<table class="activity"><thead><tr><th>When</th>' . ($showWho ? '<th>Who</th>' : '') . '<th>Item</th><th>Change</th></tr></thead><tbody>';
    foreach ($entries as $e) {
        $href = (int) $e['row'] > 0 ? url('c/' . $e['col'] . '/' . (int) $e['row']) : url('c/' . $e['col'], ['q' => '"' . str_replace('"', '', (string) $e['title']) . '"']);
        $item = isset($cols[$e['col']]) ? '<a href="' . h($href) . '">' . h($e['title'] ?: 'row ' . $e['row']) . '</a>' : h($e['title']);
        $changes = [];
        foreach ($e['changes'] ?? [] as $field => [$old, $new]) {
            $changes[] = '<b>' . h($field) . '</b>: ' . ($e['action'] === 'add' ? h($new) : '<del>' . h($old ?: '—') . '</del> → ' . h($new ?: '—'));
        }
        $t .= '<tr><td title="' . h(date('Y-m-d H:i', (int) $e['t'])) . '">' . h(ago((int) $e['t'])) . '</td>'
            . ($showWho ? '<td>' . h(display_name(user($e['who']))) . '</td>' : '')
            . '<td>' . $item . ' <em>' . h($e['label'] ?? $e['col']) . ' · ' . ($e['action'] === 'add' ? 'added' : 'edited') . '</em></td>'
            . '<td class="changes">' . (implode('<br>', array_slice($changes, 0, 6)) . (count($changes) > 6 ? '<br><em>+' . (count($changes) - 6) . ' more</em>' : '')) . '</td></tr>';
    }
    return $t . '</tbody></table>';
}

function admin_page(): void
{
    $c = config();
    $cols = Sheets::collections();
    // Collections and their health.
    $t = '<table><thead><tr><th>Collection</th><th>Spreadsheet</th><th>Tab</th><th class="num">Items</th><th class="num">Columns</th><th>Loaded</th><th>Settings</th></tr></thead><tbody>';
    $totalItems = 0;
    foreach ($cols as $col) {
        try {
            $d = Sheets::load($col);
            $totalItems += count($d['rows']);
            $t .= '<tr><td><a href="' . h(url('c/' . $col['slug'])) . '">' . h($d['title']) . '</a></td><td>' . h($col['group']) . '</td><td>' . h($d['tab']) . '</td>'
                . '<td class="num">' . count($d['rows']) . '</td><td class="num">' . count(array_filter($d['header'])) . '</td><td>' . h(ago((int) $d['at'])) . '</td>'
                . '<td><a href="' . h(url('c/' . $col['slug'] . '/settings')) . '">' . (collection_settings($col) ? 'Custom' : 'Default') . '</a> · <a href="' . h(url('c/' . $col['slug'] . '/report')) . '">Report</a></td></tr>';
        } catch (\RuntimeException $e) {
            $t .= '<tr><td>' . h($col['label']) . '</td><td colspan="6" class="error">' . h($e->getMessage()) . '</td></tr>';
        }
    }
    $t .= '</tbody></table>';

    $users = all_users();
    $u = '<table><thead><tr><th>Person</th><th>Signs in with</th><th>Role</th><th>Last seen</th><th class="num">Sign-ins</th></tr></thead><tbody>';
    foreach ($users as $x) {
        $u .= '<tr><td>' . h(display_name($x)) . (($x['email'] ?? '') && display_name($x) !== $x['email'] ? ' <em>' . h($x['email']) . '</em>' : '') . '</td>'
            . '<td>' . (($x['method'] ?? '') === 'oidc' ? 'SSO' : 'Password') . '</td><td>' . (is_admin($x['who']) ? 'Admin' : 'Member') . '</td>'
            . '<td>' . (isset($x['last_seen']) ? h(ago((int) $x['last_seen'])) : '—') . '</td><td class="num">' . (int) ($x['sign_ins'] ?? 0) . '</td></tr>';
    }
    $u .= '</tbody></table>';

    $set = fn (string $k) => env($k) !== '' ? '<span class="ok">set</span>' : '<span class="muted">not set</span>';
    $show = fn (string $k) => env($k) !== '' ? '<code>' . h(env($k)) . '</code>' : '<span class="muted">not set</span>';
    $cfg = [
        ['Public URL', $show('URL')], ['Sheets', count($cols) . ' collections from ' . count(array_unique(array_column($cols, 'id'))) . ' spreadsheet(s)'],
        ['Google access', Sheets::serviceAccount() ? 'Service account <code>' . h(Sheets::serviceAccount()) . '</code>' : (env('GOOGLE_API_KEY') !== '' ? 'API key (read only)' : '<span class="error">none</span>')],
        ['Editing', $c['allow_edit'] ? 'On' : 'Off (LIBRARIAN_ALLOW_EDIT)'], ['Cache', $c['cache_seconds'] . ' seconds'],
        ['Layout defaults', $show('LAYOUT')], ['Filters', $show('FACETS') === '<span class="muted">not set</span>' ? 'Automatic' : $show('FACETS')],
        ['Password sign-in', password_enabled() ? (env('PASSWORD_HASH') !== '' ? 'On (hash)' : 'On (plain password)') : 'Off'],
        ['SSO sign-in', oidc_enabled() ? 'On · <code>' . h($c['oidc_issuer']) . '</code>' : 'Off'],
        ['SSO client secret', $set('OIDC_CLIENT_SECRET')], ['Allowed emails', h(implode(', ', $c['oidc_allowed_emails'])) ?: '<span class="muted">none</span>'],
        ['Admins', env('ADMINS') !== '' ? h(env('ADMINS')) : 'Everyone who can sign in (LIBRARIAN_ADMINS not set)'],
        ['Open Library covers', $c['openlibrary_covers'] ? 'On' : 'Off'],
    ];
    $conf = '<table class="kv"><tbody>' . implode('', array_map(fn ($r) => '<tr><th>' . h($r[0]) . '</th><td>' . $r[1] . '</td></tr>', $cfg)) . '</tbody></table>';

    $actions = '<div class="admin-actions"><form method="post" action="' . h(url('admin/reload')) . '">' . csrf_field() . '<button>Reload every sheet</button></form>'
        . '<span>Export everything: ' . export_links(fn ($f) => url('admin/export', ['format' => $f]), ['xlsx', 'json', 'html']) . '</span></div>';

    layout('Admin', '<h1>Admin</h1><div class="cards"><div><strong>' . count($cols) . '</strong><span>collections</span></div><div><strong>' . $totalItems . '</strong><span>items</span></div>'
        . '<div><strong>' . count($users) . '</strong><span>people</span></div><div><strong>' . count(activity(10000)) . '</strong><span>changes logged</span></div></div>'
        . $actions . '<h2>Collections</h2><div class="scroll">' . $t . '</div><h2>Recent changes</h2><div class="scroll">' . activity_table(activity(30)) . '</div>'
        . '<h2>People</h2><div class="scroll">' . $u . '</div><h2>Configuration</h2><p class="hint">Set with LIBRARIAN_* environment variables in docker-compose.yml and 1Password. Secrets are never shown.</p>' . $conf,
        ['Admin' => null]);
}
