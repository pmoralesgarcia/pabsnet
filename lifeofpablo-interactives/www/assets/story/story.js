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

  var Story = window.Story = {
    init: function (root) {
      root = root || document;
      reveal(root); scrolly(root); compare(root); maps(root); live(root);
    },
  };
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', function () { Story.init(); });
  else Story.init();
})();
