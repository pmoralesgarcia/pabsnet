/* Pabs Theme. YOURLS's own scripts still add, edit, delete, share and sort; this only arranges the page. */
(function () {
  'use strict';
  var root = document.documentElement;
  var dark = matchMedia('(prefers-color-scheme: dark)');

  /* ---- Light, dark or system ---- */
  function applyMode(mode) {
    root.dataset.mode = mode;
    root.dataset.theme = mode === 'system' ? (dark.matches ? 'dark' : 'light') : mode;
    document.querySelectorAll('[data-set-mode]').forEach(function (b) {
      b.setAttribute('aria-pressed', String(b.dataset.setMode === mode));
    });
  }
  dark.addEventListener('change', function () { applyMode(root.dataset.mode); });
  // Another tab changed it
  addEventListener('storage', function (e) { if (e.key === 'pabs-theme') applyMode(e.newValue || 'system'); });

  /* ---- Search box and filters: the same form fields, moved above the list and grouped ---- */
  function el(tag, cls, kids) {
    var n = document.createElement(tag);
    if (cls) n.className = cls;
    (kids || []).forEach(function (k) { if (k) n.append(k); });
    return n;
  }
  function search() {
    var box = document.getElementById('filter_form');
    var table = document.getElementById('main_table');
    var options = document.getElementById('filter_options');
    if (!box || !table || !options) return;
    var get = function (name) { return options.querySelector('[name="' + name + '"]'); };
    var text = get('search'), submit = document.getElementById('submit-sort'), clear = document.getElementById('submit-clear-filter');
    var names = ['search_in', 'sort_by', 'sort_order', 'date_filter', 'date_first', 'date_second', 'click_filter', 'click_limit', 'perpage'];
    if (!text || !submit || !clear || !names.every(get)) return; // unknown form: leave it as it is

    text.type = 'search';
    text.placeholder = 'Search links';
    var group = function (title, fields) {
      return el('fieldset', '', [el('legend', '', [title])].concat(fields));
    };
    var panel = el('div', 'pt-filters', [
      group('Search in', [get('search_in')]),
      group('Sort by', [get('sort_by'), get('sort_order')]),
      group('Created', [get('date_filter'), get('date_first'), document.getElementById('date_and'), get('date_second')]),
      group('Clicks', [get('click_filter'), get('click_limit')]),
      group('Rows per page', [get('perpage')]),
      el('div', 'pt-apply', [])
    ]);
    panel.id = 'pt-filters';
    panel.hidden = true;
    var apply = el('input', 'button primary');
    apply.type = 'submit';
    apply.value = 'Apply';
    panel.lastChild.append(apply);

    var toggle = el('button', 'button', [el('span', 'pt-i pt-i-filter'), 'Filters']);
    toggle.type = 'button';
    toggle.setAttribute('aria-controls', 'pt-filters');
    toggle.setAttribute('aria-expanded', 'false');
    toggle.addEventListener('click', function () {
      panel.hidden = !panel.hidden;
      toggle.setAttribute('aria-expanded', String(!panel.hidden));
    });

    var q = new URLSearchParams(location.search);
    var filtered = !!(q.get('date_first') || q.get('click_limit') || (q.get('search_in') || 'all') !== 'all');
    if (filtered) toggle.classList.add('pt-on');
    clear.hidden = !(filtered || q.get('search') || q.get('sort_by'));

    options.replaceChildren(el('div', 'pt-search', [text, submit, toggle, clear]), panel);
    table.before(box);
  }

  /* ---- Copy buttons. YOURLS redraws a row's cells after an edit, so they are put back when missing ---- */
  function copyButtons(table) {
    table.querySelectorAll('tbody td.keyword').forEach(function (cell) {
      var link = cell.querySelector('a');
      if (!link || cell.querySelector('.pt-copy')) return;
      var b = el('button', 'pt-copy', [el('span', 'pt-i pt-i-copy')]);
      b.type = 'button';
      b.title = 'Copy';
      b.setAttribute('aria-label', 'Copy ' + link.href);
      cell.append(b);
    });
  }
  function copy(text) {
    if (navigator.clipboard && isSecureContext) return navigator.clipboard.writeText(text);
    var t = el('textarea', 'pt-sr');
    t.value = text;
    document.body.append(t);
    t.select();
    var ok = document.execCommand('copy');
    t.remove();
    return ok ? Promise.resolve() : Promise.reject(new Error('copy'));
  }

  function closeMenus(except) {
    document.querySelectorAll('details.pt-pop[open]').forEach(function (d) { if (d !== except) d.open = false; });
  }

  document.addEventListener('click', function (e) {
    var t = e.target.closest ? e.target : e.target.parentElement;
    if (!t) return;
    closeMenus(t.closest('details.pt-pop'));

    var mode = t.closest('[data-set-mode]');
    if (mode) {
      try { localStorage.setItem('pabs-theme', mode.dataset.setMode); } catch (err) { /* private browsing */ }
      applyMode(mode.dataset.setMode);
      closeMenus();
    }
    var c = t.closest('.pt-copy');
    if (c) {
      copy(c.parentElement.querySelector('a').href).then(
        function () { feedback('Copied', 'success', 1200); },
        function () { feedback('Could not copy. Select the link and copy it yourself.', 'fail'); });
    }
    if (t.closest('.pt-row .button')) {
      closeMenus();
      if (t.closest('.button_share')) document.getElementById('shareboxes').scrollIntoView({ block: 'center' });
    }
  });
  document.addEventListener('keydown', function (e) {
    if (e.key !== 'Escape') return;
    var open = document.querySelector('details.pt-pop[open]');
    if (open) { open.open = false; open.querySelector('summary').focus(); }
  });

  document.addEventListener('DOMContentLoaded', function () {
    applyMode(root.dataset.mode || 'system');

    // Which page is this?
    var ctx = document.body.classList[0] || '';
    var key = /^plugin/.test(ctx) ? 'plugins' : ctx === 'tools' ? 'tools' : /^(index|bookmark|infos)$/.test(ctx) ? 'admin' : '';
    document.querySelectorAll('#admin_menu_' + key + '_link > a, .pt-tab-' + key).forEach(function (a) { a.setAttribute('aria-current', 'page'); });
    document.querySelectorAll('.admin_menu_sublevel a, .pt-sub a').forEach(function (a) { if (a.href === location.href) a.setAttribute('aria-current', 'page'); });

    // Submenus open on hover; touch and keyboard get a button
    document.querySelectorAll('#admin_menu > li > ul').forEach(function (ul) {
      var li = ul.parentElement;
      var b = el('button', 'pt-sub-toggle', [el('span', 'pt-i pt-i-down')]);
      b.type = 'button';
      b.setAttribute('aria-label', 'More ' + li.querySelector('a').textContent);
      b.setAttribute('aria-expanded', 'false');
      var set = function (on) { li.classList.toggle('pt-open', on); b.setAttribute('aria-expanded', String(on)); };
      b.addEventListener('click', function () { set(!li.classList.contains('pt-open')); });
      document.addEventListener('click', function (e) { if (!li.contains(e.target)) set(false); });
      li.addEventListener('keydown', function (e) { if (e.key === 'Escape') { set(false); b.focus(); } });
      ul.before(b);
    });

    var table = document.querySelector('body.index #main_table, body.bookmark #main_table');
    if (table) {
      copyButtons(table);
      new MutationObserver(function () { copyButtons(table); }).observe(table, { childList: true, subtree: true });
    }
  });

  window.pabsTheme = { search: search };
})();
