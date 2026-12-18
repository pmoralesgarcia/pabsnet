<?php
/** HTML pages. Every value from the sheet goes through h(). */
declare(strict_types=1);

namespace Librarian;

const PER_PAGE = 60;

function layout(string $title, string $body, array $crumbs = []): void
{
    $c = config();
    $flash = flash();
    $nav = '';
    foreach ($crumbs as $label => $href) {
        $nav .= ' <span>/</span> ' . ($href ? '<a href="' . h($href) . '">' . h($label) . '</a>' : h($label));
    }
    $user = who() ? '<form method="post" action="' . h(url('logout')) . '" class="who">' . csrf_field()
        . '<span>' . h(who() === 'password' ? 'Signed in' : who()) . '</span> <button class="link">Sign out</button></form>' : '';
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<meta name="robots" content="noindex,nofollow"><title>' . h($title === $c['title'] ? $title : $title . ' · ' . $c['title']) . '</title>'
        . '<link rel="stylesheet" href="' . h(url('style.css')) . '"></head><body>'
        . '<header><nav><a href="' . h(url()) . '" class="brand">' . h($c['title']) . '</a>' . $nav . '</nav>' . $user . '</header><main>'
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
    $b = '<h1>Collections</h1><ul class="collections">';
    foreach ($cols as $slug => $col) {
        try {
            $d = Sheets::load($col);
            $b .= '<li><a href="' . h(url('c/' . $slug)) . '">' . h($d['title']) . '</a> <em>' . count($d['rows']) . ' items</em></li>';
        } catch (\RuntimeException $e) {
            $b .= '<li>' . h($col['label'] ?? $slug) . ' <em class="error">' . h($e->getMessage()) . '</em></li>';
        }
    }
    if (!$cols) {
        $b .= '<li>No sheets yet. Set LIBRARIAN_SHEETS.</li>';
    }
    layout(config()['title'], $b . '</ul>');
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

function list_page(array $col, array $data, array $q): void
{
    $s = $data['schema'];
    $h = $data['header'];
    $search = trim((string) ($q['q'] ?? ''));
    $filters = array_filter(is_array($q['f'] ?? null) ? $q['f'] : [], fn ($v, $k) => is_string($v) && $v !== '' && in_array((int) $k, $s['facets'], true), ARRAY_FILTER_USE_BOTH);

    $matches = function (array $row, ?int $skip = null) use ($search, $filters, $s): bool {
        foreach ($filters as $i => $want) {
            if ((int) $i === $skip) {
                continue;
            }
            $vals = $s['multi'][$i] ?? false ? Schema::split(cell($row, (int) $i)) : [cell($row, (int) $i)];
            if (!in_array(mb_strtolower($want), array_map('mb_strtolower', $vals), true)) {
                return false;
            }
        }
        if ($search !== '') {
            $hay = mb_strtolower(implode(' ', array_intersect_key($row, array_flip($s['visible']))));
            foreach (preg_split('/\s+/', mb_strtolower($search)) as $word) {
                if (!str_contains($hay, $word)) {
                    return false;
                }
            }
        }
        return true;
    };
    $rows = array_filter($data['rows'], $matches);

    // Sorting: any visible column, title by default.
    $sort = isset($q['sort']) && in_array((int) $q['sort'], $s['visible'], true) ? (int) $q['sort'] : $s['title'];
    $desc = ($q['dir'] ?? '') === 'desc';
    uasort($rows, fn ($a, $b) => ($desc ? -1 : 1) * strnatcasecmp(cell($a, $sort), cell($b, $sort)));

    $total = count($rows);
    $pages = max(1, (int) ceil($total / PER_PAGE));
    $page = min($pages, max(1, (int) ($q['page'] ?? 1)));
    $rows = array_slice($rows, ($page - 1) * PER_PAGE, PER_PAGE, true);
    $hasImages = $s['image'] !== null || ($s['isbn'] !== null && config()['openlibrary_covers']);
    $view = in_array($q['view'] ?? '', ['grid', 'table'], true) ? $q['view'] : ($hasImages ? 'grid' : 'table');
    $state = ['q' => $search, 'f' => $filters, 'sort' => $q['sort'] ?? '', 'dir' => $q['dir'] ?? '', 'view' => $q['view'] ?? ''];
    $link = fn (array $over) => url('c/' . $col['slug'], array_merge($state, ['page' => ''], $over));

    // Facets: counts reflect the other active filters, like the original's "browse by category".
    $aside = '';
    foreach ($s['facets'] as $i) {
        $counts = [];
        foreach ($data['rows'] as $row) {
            if (!$matches($row, $i)) {
                continue;
            }
            $vals = $s['multi'][$i] ?? false ? Schema::split(cell($row, $i)) : [cell($row, $i)];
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
        . '<input type="search" name="q" value="' . h($search) . '" placeholder="Search ' . count($data['rows']) . ' items" aria-label="Search">';
    foreach ($filters as $i => $v) {
        $tools .= '<input type="hidden" name="f[' . (int) $i . ']" value="' . h($v) . '">';
    }
    $tools .= ($q['view'] ?? '') !== '' ? '<input type="hidden" name="view" value="' . h($view) . '">' : '';
    $tools .= '<button>Search</button></form><div class="actions">'
        . '<a href="' . h($link(['view' => $view === 'grid' ? 'table' : 'grid'])) . '">' . ($view === 'grid' ? 'Table' : 'Grid') . ' view</a>'
        . (config()['allow_edit'] ? '<a class="button" href="' . h(url('c/' . $col['slug'] . '/new')) . '">Add item</a>' : '')
        . '<a href="' . h(Sheets::sheetUrl($col)) . '" target="_blank" rel="noopener">Open sheet</a>'
        . '<form method="post" action="' . h(url('c/' . $col['slug'] . '/refresh')) . '">' . csrf_field() . '<button class="link" title="Data is cached for ' . config()['cache_seconds'] . 's">Reload</button></form></div>';

    $active = '';
    foreach ($filters as $i => $v) {
        $f = $filters;
        unset($f[$i]);
        $active .= '<a class="chip" href="' . h($link(['f' => $f])) . '">' . h($h[$i] . ': ' . $v) . ' ×</a>';
    }
    if ($search !== '' || $filters) {
        $active .= ' <span class="count">' . $total . ' found</span> <a href="' . h(url('c/' . $col['slug'], ['view' => $q['view'] ?? ''])) . '">Clear</a>';
    }

    if ($view === 'grid') {
        $items = '<ul class="grid">';
        foreach ($rows as $n => $row) {
            $img = image_for($data, $row);
            $sub = array_values(array_filter(array_map(fn ($i) => cell($row, $i), array_slice(array_diff($s['list'], [$s['title']]), 0, 2))));
            $items .= '<li><a href="' . h(url('c/' . $col['slug'] . '/' . $n)) . '">'
                . '<span class="cover">' . h(mb_substr(cell($row, $s['title']), 0, 1)) . ($img ? '<img src="' . h($img) . '" alt="" loading="lazy">' : '') . '</span>'
                . '<strong>' . h(cell($row, $s['title']) ?: 'Untitled') . '</strong>'
                . ($sub ? '<span>' . h(implode(' · ', $sub)) . '</span>' : '') . '</a></li>';
        }
        $items .= '</ul>';
    } else {
        $items = '<div class="scroll"><table><thead><tr>';
        foreach ($s['list'] as $i) {
            $dir = $sort === $i && !$desc ? 'desc' : '';
            $items .= '<th><a href="' . h($link(['sort' => $i, 'dir' => $dir])) . '">' . h($h[$i]) . ($sort === $i ? ($desc ? ' ↓' : ' ↑') : '') . '</a></th>';
        }
        $items .= '</tr></thead><tbody>';
        foreach ($rows as $n => $row) {
            $items .= '<tr>';
            foreach ($s['list'] as $i) {
                $v = cell($row, $i);
                $items .= '<td>' . ($i === $s['title'] ? '<a href="' . h(url('c/' . $col['slug'] . '/' . $n)) . '">' . h($v ?: 'Untitled') . '</a>' : h(mb_strimwidth($v, 0, 80, '…'))) . '</td>';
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

    layout($data['title'], '<div class="toolbar"><h1>' . h($data['title']) . '</h1>' . $tools . '</div>'
        . ($active ? '<p class="active">' . $active . '</p>' : '')
        . '<div class="browse">' . ($aside ? '<aside>' . $aside . '</aside>' : '') . '<section>' . $items . $pager . '</section></div>',
        [$data['title'] => count(Sheets::collections()) > 1 ? url('c/' . $col['slug']) : null]);
}

function item_page(array $col, array $data, int $n): void
{
    $s = $data['schema'];
    $row = $data['rows'][$n];
    $img = image_for($data, $row);
    $title = cell($row, $s['title']) ?: 'Untitled';
    $dl = '<dl>';
    foreach ($s['visible'] as $i) {
        $v = cell($row, $i);
        if ($v === '' || $i === $s['title']) {
            continue;
        }
        if (in_array($i, $s['facets'], true)) {
            $vals = $s['multi'][$i] ?? false ? Schema::split($v) : [$v];
            $v = implode(' ', array_map(fn ($x) => '<a class="chip" href="' . h(url('c/' . $col['slug'], ['f' => [$i => $x]])) . '">' . h($x) . '</a>', $vals));
        } else {
            $v = show($v);
        }
        $dl .= '<dt>' . h($data['header'][$i]) . '</dt><dd>' . $v . '</dd>';
    }
    $actions = '<p class="actions">'
        . (config()['allow_edit'] ? '<a class="button" href="' . h(url('c/' . $col['slug'] . '/' . $n . '/edit')) . '">Edit</a>' : '')
        . '<a href="' . h(Sheets::sheetUrl($col)) . '#range=A' . $n . '" target="_blank" rel="noopener">Row ' . $n . ' in the sheet</a></p>';
    layout($title, '<article class="item">' . ($img ? '<span class="cover">' . h(mb_substr($title, 0, 1)) . '<img src="' . h($img) . '" alt=""></span>' : '')
        . '<div><h1>' . h($title) . '</h1>' . $dl . '</dl>' . $actions . '</div></article>',
        [$data['title'] => url('c/' . $col['slug']), $title => null]);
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
