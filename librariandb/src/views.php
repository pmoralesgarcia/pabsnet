<?php
/** HTML pages. Every value from the sheet goes through h(). */
declare(strict_types=1);

namespace Librarian;

const PER_PAGE = 60;

function layout(string $title, string $body, array $crumbs = [], string $class = ''): void
{
    $c = config();
    $flash = flash();
    $nav = '';
    foreach ($crumbs as $label => $href) {
        $nav .= ' <span>/</span> ' . ($href ? '<a href="' . h($href) . '">' . h((string) $label) . '</a>' : h((string) $label));
    }
    $user = '';
    if (who()) {
        $user = '<form class="global" method="get" action="' . h(url('search')) . '"><input type="search" name="q" placeholder="Search everything" aria-label="Search everything"></form>'
            . '<a href="' . h(url('me')) . '" class="me">' . h(display_name()) . '</a>'
            . (is_admin() ? '<a href="' . h(url('admin')) . '">Admin</a>' : '')
            . '<form method="post" action="' . h(url('logout')) . '">' . csrf_field() . '<button class="link">Sign out</button></form>';
    }
    $theme = who() ? pref('theme') : 'auto';
    echo '<!doctype html><html lang="en"' . ($theme !== 'auto' ? ' data-theme="' . $theme . '"' : '') . '><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<meta name="robots" content="noindex,nofollow"><title>' . h($title === $c['title'] ? $title : $title . ' · ' . $c['title']) . '</title>'
        . '<link rel="stylesheet" href="' . h(url('style.css')) . '"></head><body' . ($class ? ' class="' . h($class) . '"' : '') . '>'
        . '<header><nav><a href="' . h(url()) . '" class="brand">' . h($c['title']) . '</a>' . $nav . '</nav><div class="who">' . $user . '</div></header><main>'
        . ($flash ? '<p class="flash">' . h($flash) . '</p>' : '')
        . $body . '</main></body></html>';
}

function message_page(string $title, string $text): void
{
    layout($title, '<h1>' . h($title) . '</h1><p>' . h($text) . '</p><p><a href="' . h(url()) . '">Back to the library</a></p>');
}

function login_page(): void
{
    $b = '<section class="login"><h1>Sign in</h1>';
    if (oidc_enabled()) {
        $b .= '<p><a class="button" href="' . h(url('oidc/start')) . '">' . h(config()['oidc_label']) . '</a></p>';
    }
    if (password_enabled()) {
        $b .= (oidc_enabled() ? '<p class="or">or</p>' : '')
            . '<form method="post" action="' . h(url('login')) . '">' . csrf_field()
            . '<label>Password <input type="password" name="password" autocomplete="current-password" required autofocus></label>'
            . '<button>Sign in</button></form>';
    }
    if (!oidc_enabled() && !password_enabled()) {
        $b .= '<p>No sign-in method is set up. Set LIBRARIAN_PASSWORD_HASH or the LIBRARIAN_OIDC_* variables.</p>';
    }
    layout('Sign in', $b . '</section>');
}

function home_page(array $cols): void
{
    $b = '<h1>Collections</h1>';
    $group = null;
    foreach ($cols as $slug => $col) {
        if ($col['group'] !== $group) {
            $b .= ($group === null ? '' : '</ul>') . (count(array_unique(array_column($cols, 'group'))) > 1 ? '<h2>' . h($col['group']) . '</h2>' : '') . '<ul class="collections">';
            $group = $col['group'];
        }
        try {
            $d = Sheets::load($col);
            $b .= '<li><a href="' . h(url('c/' . $slug)) . '">' . h($d['title']) . '</a> <em>' . count($d['rows']) . (count($d['rows']) === 1 ? ' item' : ' items') . '</em></li>';
        } catch (\RuntimeException $e) {
            $b .= '<li>' . h($col['label'] ?? $slug) . ' <em class="error">' . h($e->getMessage()) . '</em></li>';
        }
    }
    $b .= $cols ? '</ul>' : '<p>No sheets yet. Set LIBRARIAN_SHEETS.</p>';
    layout(config()['title'], $b);
}

function cell(array $row, int $i): string
{
    return trim($row[$i] ?? '');
}

function image_for(array $data, array $row): ?string
{
    $s = $data['schema'];
    if ($s['image'] !== null && Schema::looksLikeUrl(cell($row, $s['image']))) {
        return cell($row, $s['image']);
    }
    if (config()['openlibrary_covers'] && $s['isbn'] !== null && ($isbn = preg_replace('/[^0-9X]/i', '', cell($row, $s['isbn'])))) {
        return 'https://covers.openlibrary.org/b/isbn/' . rawurlencode($isbn) . '-M.jpg';
    }
    return null;
}

/** Shows a value: links for URLs, line breaks kept. */
function show(string $v): string
{
    if (Schema::looksLikeUrl($v)) {
        return '<a href="' . h($v) . '" rel="noopener noreferrer" target="_blank">' . h(preg_replace('#^https?://(www\.)?#', '', $v)) . '</a>';
    }
    return nl2br(h($v));
}

/** Grid tiles; $state keeps the search in item links, for previous/next. */
function grid_items(array $col, array $data, array $rows, array $state = []): string
{
    $s = $data['schema'];
    $out = '';
    foreach ($rows as $n => $row) {
        $img = image_for($data, $row);
        $sub = array_values(array_filter(array_map(fn ($i) => cell($row, $i), array_slice(array_values(array_diff($s['list'], [$s['title']])), 0, 2))));
        $out .= '<li><a href="' . h(url('c/' . $col['slug'] . '/' . $n, $state)) . '">'
            . '<span class="cover">' . h(mb_substr(cell($row, $s['title']), 0, 1)) . ($img ? '<img src="' . h($img) . '" alt="" loading="lazy">' : '') . '</span>'
            . '<strong>' . h(cell($row, $s['title']) ?: 'Untitled') . '</strong>'
            . ($sub ? '<span>' . h(implode(' · ', $sub)) . '</span>' : '') . '</a></li>';
    }
    return $out;
}

function list_page(array $col, array $data, array $q, bool $print = false): void
{
    $s = $data['schema'];
    $h = $data['header'];
    $r = Query::run($data, $q);
    $rows = $r['rows'];
    $search = $r['search'];
    $filters = $r['filters'];
    $sort = $r['sort'];
    $desc = $r['desc'];
    $state = Query::state($r);

    $total = count($rows);
    $per = $print ? max(1, $total) : (int) pref('per_page');
    $pages = max(1, (int) ceil($total / $per));
    $page = min($pages, max(1, (int) ($q['page'] ?? 1)));
    $rows = array_slice($rows, ($page - 1) * $per, $per, true);
    $hasImages = $s['image'] !== null || ($s['isbn'] !== null && config()['openlibrary_covers']);
    $lay = layout_for($col);
    $prefView = pref('view') !== 'auto' ? pref('view') : null;
    $view = $print ? 'table' : (in_array($q['view'] ?? '', ['grid', 'table'], true) ? $q['view'] : ($prefView ?? $lay['view'] ?? ($hasImages ? 'grid' : 'table')));
    $viewParam = in_array($q['view'] ?? '', ['grid', 'table'], true) ? $q['view'] : '';
    $link = fn (array $over) => url('c/' . $col['slug'], array_merge($state, ['view' => $viewParam, 'page' => ''], $over));
    $itemState = $state;

    // Facets: counts reflect the search and the other active filters, like the original's "browse by category".
    $aside = '';
    foreach ($r['unknown'] ? [] : $s['facets'] as $i) {
        $counts = [];
        $match = Query::matcher($data, $r['terms'], $filters, $i);
        foreach ($data['rows'] as $row) {
            if (!$match($row)) {
                continue;
            }
            $vals = ($s['multi'][$i] ?? false) ? Schema::split(cell($row, $i)) : [cell($row, $i)];
            foreach (array_unique(array_filter($vals, fn ($v) => $v !== '')) as $v) {
                $counts[$v] = ($counts[$v] ?? 0) + 1;
            }
        }
        if (!$counts) {
            continue;
        }
        uksort($counts, 'strnatcasecmp');
        $aside .= '<details open><summary>' . h($h[$i]) . '</summary><ul>';
        foreach ($counts as $v => $n) {
            $on = isset($filters[$i]) && mb_strtolower($filters[$i]) === mb_strtolower((string) $v);
            $f = $filters;
            if ($on) {
                unset($f[$i]);
            } else {
                $f[$i] = (string) $v;
            }
            $aside .= '<li' . ($on ? ' class="on"' : '') . '><a href="' . h($link(['f' => $f])) . '">' . h((string) $v) . '</a> <em>' . $n . '</em></li>';
        }
        $aside .= '</ul></details>';
    }

    $tools = '<form class="search" method="get" action="' . h(url('c/' . $col['slug'])) . '">'
        . '<input type="search" name="q" value="' . h($search) . '" placeholder="Search ' . count($data['rows']) . ' items, or artist:name year:>1990" aria-label="Search">';
    foreach ($filters as $i => $v) {
        $tools .= '<input type="hidden" name="f[' . (int) $i . ']" value="' . h($v) . '">';
    }
    foreach (['view' => $viewParam, 'sort' => $state['sort'], 'dir' => $state['dir']] as $k => $v) {
        $tools .= $v !== '' ? '<input type="hidden" name="' . $k . '" value="' . h($v) . '">' : '';
    }
    $exportHref = fn ($fmt) => url('c/' . $col['slug'] . '/export', array_merge($state, ['format' => $fmt]));
    $tools .= '<button>Search</button> <a href="' . h(url('c/' . $col['slug'] . '/advanced', ['q' => $search])) . '">Advanced</a></form><div class="actions">'
        . '<a href="' . h($link(['view' => $view === 'grid' ? 'table' : 'grid'])) . '">' . ($view === 'grid' ? 'Table' : 'Grid') . ' view</a>'
        . (config()['allow_edit'] ? '<a class="button" href="' . h(url('c/' . $col['slug'] . '/new')) . '">Add item</a>' : '')
        . '<a href="' . h(url('c/' . $col['slug'] . '/report', $state)) . '">Report</a>'
        . '<details class="menu"><summary>Export</summary><div><p>' . ($search !== '' || $filters ? 'These ' . $total . ' items' : 'All ' . $total . ' items') . ', shown columns:</p>'
        . export_links($exportHref) . '<p>Every column: ' . export_links(fn ($f) => url('c/' . $col['slug'] . '/export', array_merge($state, ['format' => $f, 'cols' => 'all'])), ['csv', 'xlsx', 'json'])
        . '</p><p><a href="' . h(url('c/' . $col['slug'] . '/print', $state)) . '">Print view</a></p></div></details>'
        . (is_admin() ? '<a href="' . h(url('c/' . $col['slug'] . '/settings')) . '">Settings</a>' : '')
        . '<a href="' . h(Sheets::sheetUrl($col)) . '" target="_blank" rel="noopener">Open sheet</a>'
        . '<form method="post" action="' . h(url('c/' . $col['slug'] . '/refresh')) . '">' . csrf_field() . '<button class="link" title="Data is cached for ' . config()['cache_seconds'] . 's">Reload</button></form></div>';

    $active = '';
    foreach ($filters as $i => $v) {
        $f = $filters;
        unset($f[$i]);
        $active .= '<a class="chip" href="' . h($link(['f' => $f])) . '">' . h($h[$i] . ': ' . $v) . ' ×</a>';
    }
    if ($search !== '' || $filters) {
        $active .= ' <span class="count">' . $total . ' found</span> <a href="' . h(url('c/' . $col['slug'], ['view' => $viewParam])) . '">Clear</a>';
    }
    if ($r['unknown']) {
        $active .= ' <span class="error">No column called ' . h(implode(', ', $r['unknown'])) . '. Columns: ' . h(implode(', ', array_map(fn ($i) => $h[$i], $s['visible']))) . '</span>';
    }

    if ($view === 'grid') {
        $items = '<ul class="grid ' . layout_classes($lay) . '">' . grid_items($col, $data, $rows, $itemState) . '</ul>';
    } else {
        $cols = $print ? $s['visible'] : $s['list'];
        $items = '<div class="scroll"><table><thead><tr>';
        foreach ($cols as $i) {
            $dir = $sort === $i && !$desc ? 'desc' : '';
            $items .= '<th><a href="' . h($link(['sort' => $i, 'dir' => $dir])) . '">' . h($h[$i]) . ($sort === $i ? ($desc ? ' ↓' : ' ↑') : '') . '</a></th>';
        }
        $items .= '</tr></thead><tbody>';
        foreach ($rows as $n => $row) {
            $items .= '<tr>';
            foreach ($cols as $i) {
                $v = cell($row, $i);
                $items .= '<td>' . ($i === $s['title'] ? '<a href="' . h(url('c/' . $col['slug'] . '/' . $n, $itemState)) . '">' . h($v ?: 'Untitled') . '</a>' : h($print ? $v : mb_strimwidth($v, 0, 80, '…'))) . '</td>';
            }
            $items .= '</tr>';
        }
        $items .= '</tbody></table></div>';
    }
    if (!$rows) {
        $items = '<p class="empty">Nothing matches.</p>';
    }

    $pager = '';
    if ($pages > 1) {
        $pager = '<nav class="pager">'
            . ($page > 1 ? '<a href="' . h($link(['page' => $page - 1])) . '">← Previous</a>' : '<span></span>')
            . '<span>Page ' . $page . ' of ' . $pages . '</span>'
            . ($page < $pages ? '<a href="' . h($link(['page' => $page + 1])) . '">Next →</a>' : '<span></span>') . '</nav>';
    }

    if ($print) {
        layout($data['title'], '<h1>' . h($data['title']) . '</h1><p class="count">' . $total . ' items' . ($search !== '' ? ' matching ' . h($search) : '')
            . ($filters ? ' · ' . h(implode(', ', array_map(fn ($i, $v) => $h[$i] . ': ' . $v, array_keys($filters), $filters))) : '') . ' · ' . h(date('M j, Y')) . '</p>'
            . '<p class="noprint"><a href="' . h(url('c/' . $col['slug'], $state)) . '">← Back</a> · Use your browser\'s Print command.</p>' . $items, [], 'print');
        return;
    }

    $siblings = array_filter(Sheets::collections(), fn ($c) => $c['group'] === $col['group']);
    $switch = '';
    if (count($siblings) > 1) {
        $switch = '<nav class="tabs" aria-label="' . h($col['group']) . '">';
        foreach ($siblings as $c) {
            $switch .= '<a href="' . h(url('c/' . $c['slug'])) . '"' . ($c['slug'] === $col['slug'] ? ' aria-current="page"' : '') . '>' . h($c['label']) . '</a>';
        }
        $switch .= '</nav>';
    }
    layout($data['title'], $switch . '<div class="toolbar"><h1>' . h($data['title']) . '</h1>' . $tools . '</div>'
        . ($active ? '<p class="active">' . $active . '</p>' : '')
        . '<div class="browse">' . ($aside ? '<aside>' . $aside . '</aside>' : '') . '<section>' . $items . $pager . '</section></div>',
        [$data['title'] => count(Sheets::collections()) > 1 ? url('c/' . $col['slug']) : null]);
}

function item_page(array $col, array $data, int $n, array $q = []): void
{
    $s = $data['schema'];
    $row = $data['rows'][$n];
    $img = image_for($data, $row);
    $title = cell($row, $s['title']) ?: 'Untitled';

    // Previous / next follow the list the item was opened from (its search, filters and order).
    $r = Query::run($data, $q);
    $state = Query::state($r);
    $order = array_keys($r['rows']);
    $pos = array_search($n, $order, true);
    if ($pos === false) { // opened directly, or no longer in that search: use the whole collection
        $r = Query::run($data, []);
        $state = [];
        $order = array_keys($r['rows']);
        $pos = array_search($n, $order, true);
    }
    $pos = (int) $pos;
    $neighbour = function (int $k) use ($order, $data, $s, $col, $state, $pos): string {
        if (!isset($order[$k])) {
            return '<span></span>';
        }
        $m = $order[$k];
        $label = h(mb_strimwidth(cell($data['rows'][$m], $s['title']) ?: 'Untitled', 0, 40, '…'));
        return '<a href="' . h(url('c/' . $col['slug'] . '/' . $m, $state)) . '" rel="' . ($k < $pos ? 'prev' : 'next') . '">'
            . ($k < $pos ? '← <span>' . $label . '</span>' : '<span>' . $label . '</span> →') . '</a>';
    };
    $pager = '<nav class="pager item-pager">' . $neighbour($pos - 1)
        . '<a href="' . h(url('c/' . $col['slug'], $state)) . '">' . ($pos + 1) . ' of ' . count($order) . ($state && ($state['q'] !== '' || $state['f']) ? ' found' : '') . '</a>'
        . $neighbour($pos + 1) . '</nav>';

    $dl = '<dl>';
    foreach ($s['visible'] as $i) {
        $v = cell($row, $i);
        if ($v === '' || $i === $s['title']) {
            continue;
        }
        if (in_array($i, $s['facets'], true)) {
            $vals = ($s['multi'][$i] ?? false) ? Schema::split($v) : [$v];
            $v = implode(' ', array_map(fn ($x) => '<a class="chip" href="' . h(url('c/' . $col['slug'], ['f' => [$i => $x]])) . '">' . h($x) . '</a>', $vals));
        } else {
            $v = show($v);
        }
        $dl .= '<dt>' . h($data['header'][$i]) . '</dt><dd>' . $v . '</dd>';
    }
    $actions = '<p class="actions">'
        . (config()['allow_edit'] ? '<a class="button" href="' . h(url('c/' . $col['slug'] . '/' . $n . '/edit')) . '">Edit</a>' : '')
        . '<a href="' . h(Sheets::sheetUrl($col)) . '#range=A' . $n . '" target="_blank" rel="noopener">Row ' . $n . ' in the sheet</a></p>';
    layout($title, $pager . '<article class="item ' . layout_classes(layout_for($col)) . '">' . ($img ? '<span class="cover">' . h(mb_substr($title, 0, 1)) . '<img src="' . h($img) . '" alt=""></span>' : '')
        . '<div><h1>' . h($title) . '</h1>' . $dl . '</dl>' . $actions . '</div></article>',
        [$data['title'] => url('c/' . $col['slug'], $state), $title => null]);
}

function form_page(array $col, array $data, ?int $n): void
{
    // The form is built from the live sheet, so new columns show up at once.
    $header = Sheets::row($col, $data['tab'], $data['header_row']);
    $row = $n === null ? [] : Sheets::row($col, $data['tab'], $n);
    $s = $data['schema'];
    $f = '<form method="post" class="edit">' . csrf_field()
        . '<input type="hidden" name="version" value="' . h(form_version($header, $row)) . '">';
    foreach ($header as $i => $name) {
        $name = trim($name);
        if ($name === '') {
            continue;
        }
        $v = $row[$i] ?? '';
        $id = 'f' . $i;
        $long = mb_strlen($v) > 80 || str_contains($v, "\n") || preg_match(Schema::PROSE, $name);
        $f .= '<label for="' . $id . '">' . h($name) . '</label>';
        if ($long) {
            $f .= '<textarea id="' . $id . '" name="f[' . $i . ']" rows="4">' . h($v) . '</textarea>';
        } else {
            $list = '';
            if (in_array($i, $s['facets'], true) && !($s['multi'][$i] ?? false)) {
                $opts = array_unique(array_filter(array_map(fn ($r) => cell($r, $i), $data['rows'])));
                natcasesort($opts);
                $list = '<datalist id="l' . $i . '">' . implode('', array_map(fn ($o) => '<option value="' . h($o) . '">', $opts)) . '</datalist>';
            }
            $f .= '<input id="' . $id . '" name="f[' . $i . ']" value="' . h($v) . '"' . ($list ? ' list="l' . $i . '"' : '') . '>' . $list;
        }
    }
    $back = $n === null ? url('c/' . $col['slug']) : url('c/' . $col['slug'] . '/' . $n);
    $f .= '<p class="actions"><button>' . ($n === null ? 'Add' : 'Save') . '</button> <a href="' . h($back) . '">Cancel</a></p>'
        . '<p class="hint">Columns come from the sheet\'s header row. To add or remove a field, change the sheet.</p></form>';
    $title = $n === null ? 'Add item' : 'Edit ' . (cell($row, $s['title']) ?: 'row ' . $n);
    layout($title, '<h1>' . h($title) . '</h1>' . $f, [$data['title'] => url('c/' . $col['slug']), $title => null]);
}

function layout_classes(array $lay): string
{
    return 'shape-' . $lay['shape'] . ' size-' . $lay['size'] . ' fit-' . $lay['fit'];
}

function settings_page(array $col, array $data): void
{
    $saved = collection_settings($col);
    $layout = layout_for($col);
    $labels = [
        'view' => ['Opens in', ['grid' => 'Grid', 'table' => 'Table']],
        'shape' => ['Cover shape', ['portrait' => 'Portrait 2:3 (books)', 'square' => 'Square 1:1 (records)', 'wide' => 'Wide 4:3 (films, photos)']],
        'size' => ['Cover size', ['small' => 'Small', 'medium' => 'Medium', 'large' => 'Large']],
        'fit' => ['Images', ['cover' => 'Fill the shape (crop)', 'contain' => 'Show the whole image']],
    ];
    $f = '<form method="post" class="settings">' . csrf_field() . '<fieldset><legend>Layout</legend>';
    foreach ($labels as $prop => [$label, $options]) {
        $f .= '<label>' . h($label) . ' <select name="' . $prop . '"><option value="">Default'
            . (($d = default_layout($col)[$prop]) ? ' (' . h($options[$d] ?? $d) . ')' : ' (automatic)') . '</option>';
        foreach ($options as $v => $text) {
            $f .= '<option value="' . $v . '"' . (($saved[$prop] ?? '') === $v ? ' selected' : '') . '>' . h($text) . '</option>';
        }
        $f .= '</select></label>';
    }
    $f .= '</fieldset>';

    $names = array_values(array_unique(array_filter(array_map('trim', $data['header']), fn ($h) => $h !== '' && !str_starts_with($h, '_'))));
    $current = array_map(fn ($i) => $data['header'][$i], $data['schema']['facets']);
    $manual = is_array($saved['facets'] ?? null);
    $f .= '<fieldset><legend>Filters</legend>'
        . '<label class="inline"><input type="radio" name="facet_mode" value="auto"' . ($manual ? '' : ' checked') . '> Pick automatically'
        . ($manual ? '' : ' <em>(now: ' . h(implode(', ', $current) ?: 'none') . ')</em>') . '</label>'
        . '<label class="inline"><input type="radio" name="facet_mode" value="manual"' . ($manual ? ' checked' : '') . '> Use these columns:</label><div class="checks">';
    foreach ($names as $n) {
        $f .= '<label class="inline"><input type="checkbox" name="facets[]" value="' . h($n) . '"' . (in_array($n, $current, true) ? ' checked' : '') . '> ' . h($n) . '</label>';
    }
    $f .= '</div></fieldset><fieldset><legend>Hidden columns</legend><p class="hint">Hidden from the list and the item page. They stay in the sheet and in the edit form.</p><div class="checks">';
    foreach ($names as $n) {
        $f .= '<label class="inline"><input type="checkbox" name="hidden[]" value="' . h($n) . '"' . (in_array($n, $saved['hidden'] ?? [], true) ? ' checked' : '') . '> ' . h($n) . '</label>';
    }
    $f .= '</div></fieldset><p class="actions"><button>Save</button> <a href="' . h(url('c/' . $col['slug'])) . '">Cancel</a>'
        . ($saved ? ' <button class="link" name="reset" value="1">Reset to defaults</button>' : '') . '</p>'
        . '<p class="hint">Saved on the server for everyone. Defaults come from LIBRARIAN_LAYOUT and automatic detection.</p></form>';
    layout('Settings: ' . $data['title'], '<h1>' . h($data['title']) . ' settings</h1>' . $f,
        [$data['title'] => url('c/' . $col['slug']), 'Settings' => null]);
}

/** The layout without this collection's saved settings, to label the "Default" choices. */
function default_layout(array $col): array
{
    // A slug no saved settings can match, so only LIBRARIAN_LAYOUT applies.
    return layout_for(['slug' => "\0", 'label' => $col['label'], 'tab' => $col['tab'] ?? null, 'group' => $col['group']]);
}
