/* Story runtime: scroll reveals, scrollytelling, counters, before/after sliders, quizzes and maps.
   Story.init(root) is safe to call again on new or replaced content (the Studio editor does this). */
(function () {
  'use strict';
  var doc = document.documentElement;
  var editor = doc.classList.contains('is-editor');
  var reduce = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches;
  var seen = new WeakSet();
  var once = function (el) { if (seen.has(el)) return false; seen.add(el); return true; };

  function countUp(el) {
    var to = parseFloat(el.getAttribute('data-count')) || 0;
    var dec = parseInt(el.getAttribute('data-decimals'), 10) || 0;
    var fmt = function (v) { return v.toLocaleString('en-US', { minimumFractionDigits: dec, maximumFractionDigits: dec }); };
    if (editor || reduce) { el.textContent = fmt(to); return; }
    var start = null, dur = 1600;
    el.textContent = fmt(0);
    requestAnimationFrame(function step(t) {
      if (start === null) start = t;
      var k = Math.min(1, (t - start) / dur);
      el.textContent = fmt(to * (1 - Math.pow(1 - k, 3)));
      if (k < 1) requestAnimationFrame(step);
    });
  }

  var revealer = 'IntersectionObserver' in window ? new IntersectionObserver(function (entries) {
    entries.forEach(function (e) {
      if (!e.isIntersecting) return;
      e.target.classList.add('is-in');
      revealer.unobserve(e.target);
      if (e.target.classList.contains('s-stats')) e.target.querySelectorAll('[data-count]').forEach(countUp);
    });
  }, { rootMargin: '0px 0px -10% 0px', threshold: 0.01 }) : null;

  function reveal(root) {
    root.querySelectorAll('[data-anim], [data-in], .s-chart, .s-stats').forEach(function (el) {
      if (!once(el)) return;
      if (!revealer || editor) { el.classList.add('is-in'); return; }
      if (el.classList.contains('s-stats') && !reduce) el.querySelectorAll('[data-count]').forEach(function (n) { n.textContent = '0'; });
      revealer.observe(el);
    });
  }

  function scrolly(root) {
    root.querySelectorAll('.s-scrolly').forEach(function (box) {
      if (!once(box) || !revealer) return;
      var figs = box.querySelectorAll('.s-scrolly__media figure');
      var steps = box.querySelectorAll('.s-step');
      var io = new IntersectionObserver(function (entries) {
        entries.forEach(function (e) {
          if (!e.isIntersecting) return;
          steps.forEach(function (s) { s.classList.toggle('is-active', s === e.target); });
          var f = e.target.getAttribute('data-fig');
          figs.forEach(function (fig) { fig.classList.toggle('is-active', fig.getAttribute('data-fig') === f); });
        });
      }, { rootMargin: '-48% 0px -48% 0px' });
      steps.forEach(function (s) { io.observe(s); });
    });
  }

  function compare(root) {
    root.querySelectorAll('.s-compare').forEach(function (box) {
      if (!once(box)) return;
      var input = box.querySelector('input[type=range]');
      if (!input) return;
      input.addEventListener('input', function () { box.style.setProperty('--pos', input.value + '%'); });
    });
  }

  var leaflet = null;
  function loadLeaflet() {
    if (leaflet) return leaflet;
    leaflet = new Promise(function (ok, no) {
      var css = document.createElement('link');
      css.rel = 'stylesheet';
      css.href = 'https://unpkg.com/leaflet@1.9.4/dist/leaflet.css';
      css.integrity = 'sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=';
      css.crossOrigin = '';
      document.head.appendChild(css);
      var js = document.createElement('script');
      js.src = 'https://unpkg.com/leaflet@1.9.4/dist/leaflet.js';
      js.integrity = 'sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=';
      js.crossOrigin = '';
      js.onload = function () { ok(window.L); };
      js.onerror = no;
      document.head.appendChild(js);
    });
    return leaflet;
  }

  function maps(root) {
    var els = Array.prototype.filter.call(root.querySelectorAll('[data-map]'), once);
    if (!els.length) return;
    loadLeaflet().then(function (L) {
      els.forEach(function (el) {
        var d; try { d = JSON.parse(el.getAttribute('data-map')); } catch (e) { return; }
        var map = L.map(el, { scrollWheelZoom: false }).setView([d.lat, d.lng], d.zoom);
        L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19, attribution: '&copy; OpenStreetMap contributors' }).addTo(map);
        (d.markers || []).forEach(function (m) {
          var mk = L.circleMarker([m.lat, m.lng], { radius: 8, weight: 2, color: '#fff', fillColor: getComputedStyle(el).getPropertyValue('--s-accent').trim() || '#b5523b', fillOpacity: 1 }).addTo(map);
          if (m.label) mk.bindTooltip(m.label, { permanent: (d.markers || []).length <= 4, direction: 'top', offset: [0, -8] });
        });
      });
    }).catch(function () { els.forEach(function (el) { el.textContent = 'The map could not load.'; }); });
  }

  /* Live data blocks set to update on every visit. The rules match liveHtml() in studio/app/blocks.js. */
  var escHtml = function (s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); };
  var safeHref = function (h) { h = String(h || '').trim(); return /^(https?:|mailto:|#|\/)/i.test(h) ? h : '#'; };
  var inlineMd = function (s) {
    return s.replace(/`([^`]+)`/g, '<code>$1</code>').replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>')
      .replace(/(^|[^*])\*([^*\s][^*]*)\*/g, '$1<em>$2</em>')
      .replace(/\[([^\]]+)\]\(([^)\s]+)\)/g, function (_, t, h) { return '<a href="' + escHtml(safeHref(h.replace(/&amp;/g, '&'))) + '">' + t + '</a>'; });
  };
  var pick = function (data, path) {
    return String(path || '').split('.').map(function (k) { return k.trim(); }).filter(Boolean).reduce(function (o, k) { return o == null ? o : o[k]; }, data);
  };
  var asText = function (v) { return v == null ? '' : typeof v === 'object' ? JSON.stringify(v) : String(v); };
  var numOr = function (v, d) { return isFinite(+v) && v !== '' && v != null ? +v : d; };
  function liveHtml(p, data) {
    var value = pick(data, p.path);
    var limit = Math.max(1, Math.min(200, numOr(p.limit, 10)));
    if (p.show === 'number') {
      var n = typeof value === 'number' ? value : parseFloat(asText(value));
      if (!isFinite(n)) return '<p class="s-live__empty">No number found there.</p>';
      var d = Math.max(0, Math.min(4, numOr(p.decimals, 0)));
      return '<div class="s-stats"><div class="s-stat"><p class="s-stat__num">' + escHtml(p.prefix) + '<span>' + n.toLocaleString('en-US', { minimumFractionDigits: d, maximumFractionDigits: d }) + '</span>' + escHtml(p.suffix) + '</p>' + (p.label ? '<p class="s-stat__label">' + escHtml(p.label) + '</p>' : '') + '</div></div>';
    }
    var rows = (Array.isArray(value) ? value : value == null ? [] : [value]).slice(0, limit);
    if (!rows.length) return '<p class="s-live__empty">Nothing to show.</p>';
    if (p.show === 'table') {
      var first = rows.filter(function (r) { return r && typeof r === 'object'; })[0] || {};
      var cols = String(p.columns || '').split(',').map(function (c) { return c.trim(); }).filter(Boolean);
      var keys = cols.length ? cols : Object.keys(first).slice(0, 6);
      if (!keys.length) return '<ul class="s-live__list">' + rows.map(function (r) { return '<li>' + escHtml(asText(r)) + '</li>'; }).join('') + '</ul>';
      return '<div class="s-live__scroll"><table class="s-live__table"><thead><tr>' + keys.map(function (k) { return '<th>' + escHtml(k) + '</th>'; }).join('') + '</tr></thead><tbody>' +
        rows.map(function (r) { return '<tr>' + keys.map(function (k) { return '<td>' + escHtml(asText(pick(r, k))) + '</td>'; }).join('') + '</tr>'; }).join('') + '</tbody></table></div>';
    }
    var tpl = p.template || '{{.}}';
    return '<ul class="s-live__list">' + rows.map(function (r) {
      var line = String(tpl).replace(/\{\{\s*([\w.-]+)\s*\}\}/g, function (_, k) { return asText(k === '.' ? r : pick(r, k)); });
      return '<li>' + inlineMd(escHtml(line)) + '</li>';
    }).join('') + '</ul>';
  }
  function live(root) {
    if (editor || !window.fetch) return;
    root.querySelectorAll('[data-live]').forEach(function (el) {
      if (!once(el)) return;
      var p; try { p = JSON.parse(el.getAttribute('data-live')); } catch (e) { return; }
      if (!/^https:\/\//i.test(p.url || '')) return;
      var body = el.querySelector('.s-live__body');
      el.classList.add('is-loading');
      fetch(p.url, { headers: { Accept: 'application/json' }, credentials: 'omit' })
        .then(function (r) { if (!r.ok) throw new Error(r.status); return r.json(); })
        .then(function (data) { body.innerHTML = liveHtml(p, data); })
        .catch(function () { /* Keep the copy saved when the story was published. */ })
        .then(function () { el.classList.remove('is-loading'); });
    });
  }

  /* Photo storage sometimes answers "busy, try again" (503). Ask again up to three times instead of leaving a gap. */
  var tries = new WeakMap();
  function retryPhoto(img) {
    var n = tries.get(img) || 0;
    if (n > 2) return;
    tries.set(img, n + 1);
    setTimeout(function () { if (img.srcset) img.srcset = img.srcset; img.src = img.src; }, [800, 2500, 6000][n]);
  }
  document.addEventListener('error', function (e) { if (e.target && e.target.tagName === 'IMG' && e.target.src) retryPhoto(e.target); }, true);
  [].forEach.call(document.images, function (img) { if (img.complete && img.currentSrc && !img.naturalWidth) retryPhoto(img); });

  /* Photo rows need each photo's shape. The page knows most of them; measure the rest as they load. */
  function photoRows(root) {
    root.querySelectorAll('.s-gallery--rows figure > a > img, .s-gallery--rows figure > img').forEach(function (img) {
      if (!once(img)) return;
      var fit = function () {
        var fig = img.closest('figure'), r = img.naturalWidth / img.naturalHeight;
        if (r && Math.abs(r - parseFloat(fig.style.getPropertyValue('--r'))) > .02) fig.style.setProperty('--r', r.toFixed(3));
      };
      if (img.complete) fit(); else img.addEventListener('load', fit, { once: true });
    });
  }

  /* Full-screen photos: every link marked data-zoom, in page order. Arrow keys, swipe, Escape and Back all work. */
  var box;
  function zoomPhotos() {
    if (editor || box || !document.querySelector('a[data-zoom]') || !window.HTMLDialogElement) return;
    box = document.createElement('dialog');
    box.className = 's-box';
    box.setAttribute('aria-label', 'Photo');
    box.innerHTML = '<img class="s-box__img" alt=""><p class="s-box__count" aria-live="polite"></p><a class="s-box__full" target="_blank" rel="noopener">Full size ↗</a>'
      + '<button type="button" class="s-box__close" aria-label="Close">×</button><button type="button" class="s-box__prev" aria-label="Previous photo">‹</button><button type="button" class="s-box__next" aria-label="Next photo">›</button>';
    document.body.appendChild(box);
    var part = function (n) { return box.querySelector('.s-box__' + n); };
    var links = [], at = 0, x0 = null;
    var show = function (n) {
      at = (n + links.length) % links.length;
      var a = links[at], thumb = a.querySelector('img'), img = part('img').cloneNode(false);
      img.removeAttribute('src'); img.removeAttribute('srcset');
      img.sizes = '100vw';
      if (thumb.srcset) img.srcset = thumb.srcset;
      img.src = a.href; img.alt = thumb.alt;
      img.style.backgroundImage = 'url("' + (thumb.currentSrc || a.href) + '")'; // The small copy shows until the big one arrives.
      img.width = thumb.naturalWidth || 3; img.height = thumb.naturalHeight || 2;
      part('img').replaceWith(img);
      part('count').textContent = (at + 1) + ' of ' + links.length;
      part('full').hidden = !a.dataset.full;
      if (a.dataset.full) part('full').href = a.dataset.full;
      [1, -1].forEach(function (d) {
        var next = links[(at + d + links.length) % links.length], pre = new Image();
        pre.sizes = '100vw'; if (next.querySelector('img').srcset) pre.srcset = next.querySelector('img').srcset; pre.src = next.href;
      });
    };
    var close = function () { if (history.state && history.state.photo) history.back(); else box.close(); };
    document.addEventListener('click', function (e) {
      var a = e.target.closest && e.target.closest('a[data-zoom]');
      if (!a || e.metaKey || e.ctrlKey || e.shiftKey) return;
      e.preventDefault();
      links = [].slice.call(document.querySelectorAll('a[data-zoom]'));
      box.classList.toggle('is-single', links.length < 2);
      show(links.indexOf(a));
      box.showModal();
      doc.classList.add('s-box-open');
      history.pushState({ photo: true }, '');
    });
    window.addEventListener('popstate', function () { if (box.open) box.close(); });
    box.addEventListener('close', function () {
      doc.classList.remove('s-box-open');
      if (links[at]) { links[at].scrollIntoView({ block: 'nearest' }); links[at].focus({ preventScroll: true }); }
    });
    box.addEventListener('cancel', function (e) { e.preventDefault(); close(); });
    box.addEventListener('keydown', function (e) {
      if (e.key === 'ArrowRight') show(at + 1);
      if (e.key === 'ArrowLeft') show(at - 1);
    });
    box.addEventListener('click', function (e) {
      if (e.target.closest('.s-box__next')) show(at + 1);
      else if (e.target.closest('.s-box__prev')) show(at - 1);
      else if (e.target === box || e.target.closest('.s-box__close')) close();
    });
    box.addEventListener('touchstart', function (e) { x0 = e.touches.length === 1 ? e.touches[0].clientX : null; }, { passive: true });
    box.addEventListener('touchend', function (e) {
      if (x0 === null) return;
      var d = e.changedTouches[0].clientX - x0; x0 = null;
      if (Math.abs(d) > 45 && !(window.visualViewport && visualViewport.scale > 1.05)) show(at + (d < 0 ? 1 : -1));
    }, { passive: true });
  }

  /* Catalog (a Live data style): search, sort, and a detail card for each item at #item-… */
  function catalogs(root) {
    root.querySelectorAll('[data-catalog]').forEach(function (cat) {
      if (!once(cat)) return;
      var grid = cat.querySelector('.s-cat__grid');
      var items = [].slice.call(grid.children);
      var search = cat.querySelector('[data-cat-search]');
      var sort = cat.querySelector('[data-cat-sort]');
      var count = cat.querySelector('[data-cat-count]');
      var none = cat.querySelector('.s-cat__none');
      var apply = function () {
        var q = (search.value || '').trim().toLowerCase().split(/\s+/).filter(Boolean);
        var by = sort.value;
        var key = function (li) { return li.getAttribute('data-' + (by === 'by' ? 'by' : 'title')) || ''; };
        var year = function (li) { return parseInt(li.getAttribute('data-year'), 10) || 0; };
        items.sort(function (a, b) {
          if (by === 'new' || by === 'old') {
            var ya = year(a), yb = year(b);
            if (!ya !== !yb) return ya ? -1 : 1; // Items without a year go last either way.
            var d = by === 'new' ? yb - ya : ya - yb; if (d) return d;
          }
          return key(a).localeCompare(key(b), undefined, { numeric: true, sensitivity: 'base' });
        });
        var shown = 0;
        items.forEach(function (li) {
          var hay = li.getAttribute('data-search') || '';
          var ok = q.every(function (w) { return hay.indexOf(w) !== -1; });
          li.hidden = !ok; if (ok) shown++;
          grid.appendChild(li);
        });
        count.textContent = shown;
        none.hidden = shown > 0;
      };
      search.addEventListener('input', apply);
      sort.addEventListener('change', apply);
      if (editor) return;
      var lastFocus = null;
      var open = function (id, push) {
        var card = id && cat.querySelector('#' + CSS.escape(id));
        cat.querySelectorAll('.s-cat__detail.is-open').forEach(function (d) { d.classList.remove('is-open'); });
        document.documentElement.classList.toggle('s-cat-open', !!card);
        if (!card) { if (lastFocus) lastFocus.focus({ preventScroll: true }); return; }
        card.classList.add('is-open');
        var block = card.closest('[data-anim]'); if (block) block.classList.add('is-in'); // A fixed card can't show inside a faded or moved section.
        if (push) history.pushState({ cat: id }, '', '#' + id);
        var close = card.querySelector('.s-cat__close'); if (close) close.focus({ preventScroll: true });
      };
      cat.addEventListener('click', function (e) {
        var a = e.target.closest('a');
        if (a && a.closest('.s-cat__item')) { e.preventDefault(); lastFocus = a; open(a.getAttribute('href').slice(1), true); return; }
        var closing = a && a.classList.contains('s-cat__close');
        var backdrop = e.target.classList && e.target.classList.contains('s-cat__detail');
        if (closing || backdrop) { e.preventDefault(); if (history.state && history.state.cat) history.back(); else { history.replaceState(null, '', location.pathname + location.search); open(null); } }
      });
      window.addEventListener('popstate', function () { open(location.hash.slice(1), false); });
      document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && cat.querySelector('.s-cat__detail.is-open')) { var c = cat.querySelector('.s-cat__detail.is-open .s-cat__close'); if (c) c.click(); }
      });
      if (/^#item-/.test(location.hash)) open(location.hash.slice(1), false);
    });
  }

  document.addEventListener('click', function (e) {
    var btn = e.target.closest && e.target.closest('.s-quiz__opts button');
    if (!btn) return;
    var quiz = btn.closest('.s-quiz');
    var right = quiz.getAttribute('data-answer');
    quiz.querySelectorAll('.s-quiz__opts button').forEach(function (b) {
      b.disabled = true;
      if (b.getAttribute('data-n') === right) b.classList.add('is-right');
    });
    if (btn.getAttribute('data-n') !== right) btn.classList.add('is-wrong');
    var ex = quiz.querySelector('.s-quiz__explain');
    if (ex && ex.textContent.trim()) ex.hidden = false;
  });

  /* An "Edit in Studio" button, only for someone signed in to Studio. The studio_hint cookie means
     most visitors never trigger the check. */
  function editButton() {
    if (editor || doc.classList.contains('is-preview') || !/(^|;\s*)studio_hint=1/.test(document.cookie) || !window.fetch) return;
    fetch('/studio/whoami.php?path=' + encodeURIComponent(location.pathname), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (me) {
        if (!me.authed) return;
        var a = document.createElement('a');
        a.className = 's-edit';
        a.href = '/' + (me.edit || me.studio);
        a.innerHTML = '<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 20h4L19 9l-4-4L4 16v4z"/><path d="m14 6 4 4"/></svg>';
        a.appendChild(document.createTextNode(me.edit ? 'Edit in Studio' : 'Open Studio'));
        document.body.appendChild(a);
      })
      .catch(function () {});
  }

  /* Webmentions: shows replies and mentions from the page's webmention endpoint at the end of the
     story, and a form to send one. Reads the endpoint's public "?target=" API (like webmention.io). */
  function mentions() {
    var link = document.querySelector('link[rel="webmention"]');
    var canonical = document.querySelector('link[rel="canonical"]');
    var article = document.querySelector('article.h-entry');
    if (editor || !link || !canonical || !article || !window.fetch || document.querySelector('.s-mentions')) return;
    var endpoint = link.href;
    var target = canonical.href;
    var box = document.createElement('section');
    box.className = 's-col s-mentions';
    box.setAttribute('aria-label', 'Mentions');
    var form = '<form class="s-mentions__form" method="post" action="' + escHtml(endpoint) + '">'
      + '<label for="s-wm-source">Wrote about this story? Send the link to your post.</label>'
      + '<div><input id="s-wm-source" type="url" name="source" required placeholder="https://your-site.com/post">'
      + '<input type="hidden" name="target" value="' + escHtml(target) + '"><button type="submit">Send</button></div></form>';
    box.innerHTML = form;
    var foot = article.querySelector('.s-endnote');
    article.insertBefore(box, foot || null);
    box.querySelector('form').addEventListener('submit', function (e) {
      e.preventDefault();
      var f = e.target, btn = f.querySelector('button');
      btn.disabled = true; btn.textContent = 'Sending…';
      // The endpoint is on another site, so its answer can't be read here; it checks the link itself.
      fetch(endpoint, { method: 'POST', mode: 'no-cors', body: new URLSearchParams(new FormData(f)) })
        .then(function () { f.innerHTML = '<p>Thanks! It shows up here once your post is checked for a link to this page.</p>'; })
        .catch(function () { btn.disabled = false; btn.textContent = 'Send'; });
    });
    fetch(endpoint + (endpoint.indexOf('?') < 0 ? '?' : '&') + 'target=' + encodeURIComponent(target))
      .then(function (r) { return r.ok ? r.json() : { children: [] }; })
      .then(function (d) {
        var items = (d.children || []).filter(function (m) { return m && /^https?:\/\//.test(m.url || ''); });
        if (!items.length) return;
        var html = '<h2 class="s-mentions__title">' + items.length + (items.length === 1 ? ' mention' : ' mentions') + '</h2><ol class="s-mentions__list">';
        items.slice(0, 50).forEach(function (m) {
          var a = m.author || {};
          var name = a.name || (m.url.replace(/^https?:\/\//, '').split('/')[0]);
          var when = m.published || m['wm-received'];
          var date = when && !isNaN(Date.parse(when)) ? new Date(when).toLocaleDateString(document.documentElement.lang || 'en', { year: 'numeric', month: 'short', day: 'numeric' }) : '';
          var text = m.content && m.content.text ? String(m.content.text) : (m.name || '');
          if (text.length > 280) text = text.slice(0, 277) + '…';
          html += '<li class="s-mention">'
            + (/^https:\/\//.test(a.photo || '') ? '<img src="' + escHtml(a.photo) + '" alt="" loading="lazy" referrerpolicy="no-referrer">' : '<span class="s-mention__initial" aria-hidden="true">' + escHtml(name.charAt(0).toUpperCase()) + '</span>')
            + '<div><p class="s-mention__by">' + (/^https?:\/\//.test(a.url || '') ? '<a href="' + escHtml(a.url) + '" rel="nofollow ugc">' + escHtml(name) + '</a>' : escHtml(name))
            + ' <a class="s-mention__date" href="' + escHtml(m.url) + '" rel="nofollow ugc">' + escHtml(date || 'link') + '</a></p>'
            + (text ? '<p class="s-mention__text">' + escHtml(text) + '</p>' : '') + '</div></li>';
        });
        box.insertAdjacentHTML('afterbegin', html + '</ol>');
      })
      .catch(function () {});
  }

  var Story = window.Story = {
    init: function (root) {
      root = root || document;
      reveal(root); scrolly(root); compare(root); maps(root); live(root); catalogs(root); photoRows(root); zoomPhotos();
    },
  };
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', function () { Story.init(); editButton(); mentions(); });
  else { Story.init(); editButton(); mentions(); }
})();
