// Block library: what each block is called, the fields the inspector shows, and how it renders.
// The same render code builds the editor canvas, the draft preview and the published page.

export const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

/** Resolves a stored media reference ("media/x.jpg" or an http(s) URL) for a page at `base`. */
export function mediaUrl(src, base = '') {
  src = String(src ?? '').trim();
  if (!src) return '';
  if (/^https?:\/\//i.test(src)) return src;
  if (/^media\/[\w.-]+$/.test(src)) return base + src;
  if (src.startsWith('/') && !src.startsWith('//')) return src;
  return '';
}

function safeHref(href) {
  href = String(href ?? '').trim();
  if (/^(https?:|mailto:|#|\/|\.\/|\.\.\/)/i.test(href) || /^[\w-]+(\/[\w-]*)*\/?$/.test(href)) return href;
  return '#';
}

/** Inline markdown on already-escaped text: **bold**, *italic*, `code`, [link](url). */
function inline(s) {
  return s
    .replace(/`([^`]+)`/g, '<code>$1</code>')
    .replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>')
    .replace(/(^|[^*])\*([^*\s][^*]*)\*/g, '$1<em>$2</em>')
    .replace(/\[([^\]]+)\]\(([^)\s]+)\)/g, (_, t, h) => `<a href="${esc(safeHref(h.replace(/&amp;/g, '&')))}">${t}</a>`);
}

/** Small markdown: paragraphs, "- " lists, "## " subheads, and inline styles. */
export function md(text) {
  const blocks = String(text ?? '').replace(/\r/g, '').split(/\n{2,}/).map((b) => b.trim()).filter(Boolean);
  return blocks.map((b) => {
    const lines = b.split('\n');
    if (lines.every((l) => /^[-*] /.test(l))) return `<ul>${lines.map((l) => `<li>${inline(esc(l.slice(2)))}</li>`).join('')}</ul>`;
    if (lines.every((l) => /^\d+\. /.test(l))) return `<ol>${lines.map((l) => `<li>${inline(esc(l.replace(/^\d+\. /, '')))}</li>`).join('')}</ol>`;
    if (/^#{2,3} /.test(b)) return `<h3>${inline(esc(b.replace(/^#+ /, '')))}</h3>`;
    return `<p>${lines.map((l) => inline(esc(l))).join('<br>')}</p>`;
  }).join('');
}

const num = (v, d = 0) => (Number.isFinite(+v) && v !== '' ? +v : d);
/** The smaller copies Studio saved for a photo whose name ends "-w<width>". Matches image_widths() in lib.php. */
export const imageWidths = (w) => [800, 1600].filter((v) => w >= v * 1.25);
/** srcset and sizes for a photo uploaded with smaller copies, so phones download a smaller file. */
function srcset(url, sizes) {
  const m = /^(.*-w(\d{3,5}))\.(jpg|png|webp)$/.exec(url || '');
  if (!m) return '';
  const w = +m[2];
  const set = imageWidths(w).map((v) => `${m[1]}-${v}.${m[3]} ${v}w`).concat(`${url} ${w}w`).join(', ');
  return ` srcset="${esc(set)}" sizes="${esc(sizes)}"`;
}
const WIDE = '(max-width: 760px) 100vw, 1200px';
const img = (src, alt, ctx, cls = '', extra = '', sizes = WIDE) => {
  const url = mediaUrl(src, ctx.base);
  if (url) return `<img src="${esc(url)}"${srcset(url, sizes)} alt="${esc(alt)}"${cls ? ` class="${cls}"` : ''} loading="lazy" decoding="async"${extra}>`;
  // Empty slots only show while editing; published pages leave them out.
  return ctx.mode === 'publish' ? '' : `<div class="s-placeholder${cls ? ' ' + cls : ''}">Add an image</div>`;
};
/** Wraps a photo in a link that story.js opens full screen (without JavaScript it just opens the photo). */
const zoomable = (on, src, ctx, html, it = {}) => {
  const url = mediaUrl(src, ctx.base);
  if (!on || !url || ctx.mode === 'edit') return html;
  const full = mediaUrl(it.full, ctx.base);
  return `<a class="s-zoom" href="${esc(url)}" data-zoom${full ? ` data-full="${esc(full)}"` : ''}>${html}</a>`;
};
/** A photo's shape (width / height), when known; story.js measures the rest as they load. */
const shape = (it) => (num(it.w) > 0 && num(it.h) > 0 ? Math.round((it.w / it.h) * 1000) / 1000 : 1.5);
const caption = (p) => (p.caption || p.credit ? `<figcaption>${p.caption ? inline(esc(p.caption)) : ''}${p.credit ? ` <span class="s-credit">${esc(p.credit)}</span>` : ''}</figcaption>` : '');
const widthCls = (w) => ({ column: 's-col', wide: 's-wide', full: 's-full' }[w] || 's-col');

function videoEmbed(src) {
  const s = String(src ?? '');
  let m = s.match(/(?:youtube\.com\/(?:watch\?v=|embed\/|shorts\/)|youtu\.be\/)([\w-]{11})/);
  if (m) return `https://www.youtube-nocookie.com/embed/${m[1]}?rel=0`;
  m = s.match(/vimeo\.com\/(?:video\/)?(\d+)/);
  if (m) return `https://player.vimeo.com/video/${m[1]}?dnt=1`;
  return null;
}

/* ---------- Live data ----------
   The same rules live in assets/story/story.js, which redraws "every visit" blocks in the browser.
   Keep the two in step. */

/** Follows a dotted path like "data.items.0" into JSON. */
export function pickPath(data, path) {
  return String(path || '').split('.').map((k) => k.trim()).filter(Boolean).reduce((o, k) => (o == null ? o : o[k]), data);
}
const asText = (v) => (v == null ? '' : typeof v === 'object' ? JSON.stringify(v) : String(v));
const fill = (tpl, item) => String(tpl || '').replace(/\{\{\s*([\w.-]+)\s*\}\}/g, (_, k) => asText(k === '.' ? item : pickPath(item, k)));

/** The inside of a Live data block, built from already-fetched JSON. */
export function liveHtml(p, data) {
  const value = pickPath(data, p.path);
  const limit = Math.max(1, Math.min(200, num(p.limit, 10)));
  if (p.show === 'number') {
    const n = typeof value === 'number' ? value : parseFloat(asText(value));
    if (!Number.isFinite(n)) return '<p class="s-live__empty">No number found there.</p>';
    const d = Math.max(0, Math.min(4, num(p.decimals, 0)));
    return `<div class="s-stats"><div class="s-stat"><p class="s-stat__num">${esc(p.prefix)}<span data-count="${n}" data-decimals="${d}">${n.toLocaleString('en-US', { minimumFractionDigits: d, maximumFractionDigits: d })}</span>${esc(p.suffix)}</p>${p.label ? `<p class="s-stat__label">${esc(p.label)}</p>` : ''}</div></div>`;
  }
  if (p.show === 'catalog') return catalogHtml(p, Array.isArray(value) ? value : value == null ? [] : [value]);
  const rows = (Array.isArray(value) ? value : value == null ? [] : [value]).slice(0, limit);
  if (!rows.length) return '<p class="s-live__empty">Nothing to show.</p>';
  if (p.show === 'table') {
    const first = rows.find((r) => r && typeof r === 'object') || {};
    const cols = String(p.columns || '').split(',').map((c) => c.trim()).filter(Boolean);
    const keys = cols.length ? cols : Object.keys(first).slice(0, 6);
    if (!keys.length) return `<ul class="s-live__list">${rows.map((r) => `<li>${esc(asText(r))}</li>`).join('')}</ul>`;
    return `<div class="s-live__scroll"><table class="s-live__table"><thead><tr>${keys.map((k) => `<th>${esc(k)}</th>`).join('')}</tr></thead><tbody>${rows.map((r) => `<tr>${keys.map((k) => `<td>${esc(asText(pickPath(r, k)))}</td>`).join('')}</tr>`).join('')}</tbody></table></div>`;
  }
  const tpl = p.template || '{{.}}';
  return `<ul class="s-live__list">${rows.map((r) => `<li>${inline(esc(fill(tpl, r)))}</li>`).join('')}</ul>`;
}

/** A searchable, sortable grid of covers. Each item opens a detail card at #slug, which works without JavaScript. */
function catalogHtml(p, items) {
  const get = (it, k) => asText(k ? pickPath(it, k) : '').replace(/\s+/g, ' ').trim();
  const details = String(p.catFields || '').split('\n').map((l) => l.split(':')).filter((x) => x[0].trim()).map(([k, ...rest]) => [k.trim(), (rest.join(':').trim() || k.trim())]);
  const used = new Set();
  const slug = (s) => {
    const base = (String(s).toLowerCase().normalize('NFKD').replace(/[\u0300-\u036f]/g, '').replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 60)) || 'item';
    let out = base, n = 2;
    while (used.has(out)) out = `${base}-${n++}`;
    used.add(out);
    return out;
  };
  const noun = p.catNoun || 'items';
  const cards = [], panels = [];
  items.filter((it) => it && typeof it === 'object')
    .sort((a, b) => (get(a, p.catTitle) || '').localeCompare(get(b, p.catTitle) || '', 'en', { numeric: true, sensitivity: 'base' }))
    .forEach((it) => {
    const title = get(it, p.catTitle) || 'Untitled', by = get(it, p.catBy), img = get(it, p.catImage);
    const year = /^0*$/.test(get(it, p.catYear)) ? '' : get(it, p.catYear);
    const id = 'item-' + slug(`${by} ${title}`);
    const search = [title, by, year, ...details.map(([k]) => get(it, k))].join(' ').toLowerCase();
    const cover = /^https?:\/\//i.test(img) ? `<img class="s-cat__cover" src="${esc(img)}" alt="" loading="lazy" decoding="async">` : `<span class="s-cat__cover s-cat__cover--none" aria-hidden="true">${esc(title.charAt(0))}</span>`;
    cards.push(`<li class="s-cat__item" data-title="${esc(title.toLowerCase())}" data-by="${esc(by.toLowerCase())}" data-year="${esc(year)}" data-search="${esc(search)}"><a href="#${id}">${cover}<strong class="s-cat__title">${esc(title)}</strong><span class="s-cat__by">${esc(by)}</span>${year ? `<span class="s-cat__year">${esc(year)}</span>` : ''}</a></li>`);
    const meta = [year ? ['Year', year] : null, ...details.map(([k, label]) => [label, get(it, k)])].filter((m) => m && m[1]);
    const notes = asText(p.catNotes ? pickPath(it, p.catNotes) : '').replace(/[ \t]+/g, ' ').replace(/\n{3,}/g, '\n\n').trim(), link = get(it, p.catLink);
    panels.push(`<article class="s-cat__detail" id="${id}" role="dialog" aria-label="${esc(title)}"><div class="s-cat__card"><a class="s-cat__close" href="#" aria-label="Close">×</a><div class="s-cat__art">${/^https?:\/\//i.test(img) ? `<img class="s-cat__cover" src="${esc(img)}" alt="Cover of ${esc(title)}" loading="lazy" decoding="async">` : cover}</div><div class="s-cat__info"><h3>${esc(title)}</h3>${by ? `<p class="s-cat__dby">by ${esc(by)}</p>` : ''}${meta.length ? `<dl class="s-cat__meta">${meta.map(([l, v]) => `<div><dt>${esc(l)}</dt><dd>${esc(v)}</dd></div>`).join('')}</dl>` : ''}${notes ? `<p class="s-cat__notes">${esc(notes)}</p>` : ''}${/^https?:\/\//i.test(link) ? `<p><a class="s-cat__link" href="${esc(link)}" target="_blank" rel="noopener">${esc(p.catLinkLabel || 'More info')} ↗</a></p>` : ''}</div></div></article>`);
  });
  if (!cards.length) return '<p class="s-live__empty">Nothing to show.</p>';
  return `<div class="s-cat" data-catalog><div class="s-cat__controls"><label class="s-cat__search"><span class="s-visually-hidden">Search</span><input type="search" placeholder="Search titles, artists, genres…" data-cat-search></label><label class="s-cat__sort"><span class="s-visually-hidden">Sort</span><select data-cat-sort><option value="title">Title (A–Z)</option><option value="by">${esc(p.catBy ? p.catBy.charAt(0).toUpperCase() + p.catBy.slice(1).replace(/_/g, ' ') : 'Name')} (A–Z)</option><option value="new">Year (newest)</option><option value="old">Year (oldest)</option></select></label><p class="s-cat__count" aria-live="polite"><b data-cat-count>${cards.length}</b> ${esc(noun)}</p></div><ul class="s-cat__grid">${cards.join('')}</ul><p class="s-cat__none" hidden>No ${esc(noun)} match that.</p>${panels.join('')}</div>`;
}

/* ---------- Field helpers for the inspector ---------- */
const F = {
  text: (key, label, extra = {}) => ({ key, label, type: 'text', ...extra }),
  area: (key, label, extra = {}) => ({ key, label, type: 'textarea', ...extra }),
  md: (key, label, extra = {}) => ({ key, label, type: 'textarea', markdown: true, ...extra }),
  num: (key, label, extra = {}) => ({ key, label, type: 'number', ...extra }),
  select: (key, label, options, extra = {}) => ({ key, label, type: 'select', options, ...extra }),
  toggle: (key, label, extra = {}) => ({ key, label, type: 'toggle', ...extra }),
  color: (key, label, extra = {}) => ({ key, label, type: 'color', ...extra }),
  range: (key, label, min, max, step, extra = {}) => ({ key, label, type: 'range', min, max, step, ...extra }),
  media: (key, label, kind = 'image', extra = {}) => ({ key, label, type: 'media', kind, ...extra }),
  list: (key, label, fields, extra = {}) => ({ key, label, type: 'list', fields, ...extra }),
  fetch: (key, label, extra = {}) => ({ key, label, type: 'fetch', ...extra }),
  secret: (key, label, extra = {}) => ({ key, label, type: 'secret', ...extra }),
};
const WIDTHS = [['column', 'Text column'], ['wide', 'Wide'], ['full', 'Full bleed']];

export const ANIMATIONS = [['none', 'None'], ['fade', 'Fade in'], ['fade-up', 'Rise up'], ['zoom', 'Zoom in'], ['slide-left', 'Slide from left'], ['slide-right', 'Slide from right'], ['blur', 'Blur in']];
export const STYLE_FIELDS = [
  F.select('anim', 'Scroll animation', ANIMATIONS),
  F.color('bg', 'Background'),
  F.color('fg', 'Text color'),
  F.select('pad', 'Spacing', [['none', 'None'], ['s', 'Small'], ['m', 'Medium'], ['l', 'Large'], ['xl', 'Extra large']]),
  F.text('anchor', 'Anchor', { placeholder: 'chapter-2', help: 'Link to this spot with #chapter-2' }),
];

/* ---------- Icons (16px strokes) ---------- */
const i = (d) => `<svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${d}</svg>`;
const ICONS = {
  hero: i('<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M7 13h10M9 16h6"/>'),
  heading: i('<path d="M6 5v14M18 5v14M6 12h12"/>'),
  text: i('<path d="M4 6h16M4 10h16M4 14h16M4 18h10"/>'),
  quote: i('<path d="M7 7h4v4c0 3-2 5-4 6M15 7h4v4c0 3-2 5-4 6"/>'),
  image: i('<rect x="3" y="5" width="18" height="14" rx="2"/><circle cx="9" cy="10" r="1.6"/><path d="m21 16-5-5-8 8"/>'),
  gallery: i('<rect x="3" y="3" width="8" height="8" rx="1"/><rect x="13" y="3" width="8" height="8" rx="1"/><rect x="3" y="13" width="8" height="8" rx="1"/><rect x="13" y="13" width="8" height="8" rx="1"/>'),
  mediatext: i('<rect x="3" y="6" width="9" height="12" rx="1.5"/><path d="M15 8h6M15 12h6M15 16h4"/>'),
  scrolly: i('<rect x="3" y="3" width="9" height="18" rx="1.5"/><rect x="14" y="5" width="7" height="5" rx="1"/><rect x="14" y="14" width="7" height="5" rx="1"/>'),
  stats: i('<path d="M5 20V10M12 20V4M19 20v-7"/>'),
  chart: i('<path d="M4 6h10M4 12h16M4 18h7"/>'),
  compare: i('<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M12 3v18"/><path d="m9 10-2 2 2 2M15 10l2 2-2 2"/>'),
  timeline: i('<path d="M7 3v18"/><circle cx="7" cy="7" r="2"/><circle cx="7" cy="16" r="2"/><path d="M12 7h8M12 16h6"/>'),
  video: i('<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m10 9 5 3-5 3z"/>'),
  audio: i('<path d="M9 18V6l10-2v12"/><circle cx="6.5" cy="18" r="2.5"/><circle cx="16.5" cy="16" r="2.5"/>'),
  map: i('<path d="M12 21s-6-5.6-6-11a6 6 0 0 1 12 0c0 5.4-6 11-6 11z"/><circle cx="12" cy="10" r="2.2"/>'),
  live: i('<path d="M4 18V9M9 18V5M14 18v-7M19 18V3"/><path d="M3 21h18"/>'),
  quiz: i('<circle cx="12" cy="12" r="9"/><path d="M9.5 9.5a2.5 2.5 0 1 1 3.5 2.3c-.6.3-1 .9-1 1.6M12 17h.01"/>'),
  details: i('<path d="M5 7h14M5 12h14M5 17h14"/><path d="m16 5 2 2-2 2"/>'),
  letter: i('<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/>'),
  aside: i('<path d="M4 4h10l6 6v10H4z"/><path d="M14 4v6h6M8 14h8M8 17h5"/>'),
  divider: i('<path d="M3 12h18"/><path d="M8 7h8M8 17h8" opacity=".4"/>'),
  html: i('<path d="m8 8-4 4 4 4M16 8l4 4-4 4M14 5l-4 14"/>'),
};

/* ---------- The blocks ---------- */
export const BLOCKS = {
  hero: {
    label: 'Cover', group: 'Story', desc: 'Full-screen opener with a photo or looping video',
    style: { pad: 'none', anim: 'none' },
    defaults: () => ({ kicker: '', title: 'A headline that pulls people in', subtitle: 'One sentence that tells readers why this story matters.', byline: '', image: '', video: '', overlay: 0.35, height: 'full', align: 'center' }),
    fields: [
      F.text('kicker', 'Kicker', { placeholder: 'Travel · Korea' }), F.area('title', 'Headline', { rows: 2 }), F.area('subtitle', 'Dek', { rows: 3 }),
      F.text('byline', 'Byline', { placeholder: 'By Pablo Morales' }), F.media('image', 'Background photo'), F.media('video', 'Background video (loops, muted)', 'video'),
      F.range('overlay', 'Darken photo', 0, 0.9, 0.05), F.select('height', 'Height', [['full', 'Full screen'], ['tall', 'Three quarters'], ['half', 'Half screen']]),
      F.select('align', 'Text position', [['center', 'Center'], ['left', 'Left'], ['bottom', 'Bottom left']]),
    ],
    render: (p, ctx) => {
      const video = mediaUrl(p.video, ctx.base), image = mediaUrl(p.image, ctx.base);
      const media = video
        ? `<video class="s-hero__media" src="${esc(video)}"${image ? ` poster="${esc(image)}"` : ''} autoplay muted loop playsinline></video>`
        : image ? `<img class="s-hero__media" src="${esc(image)}"${srcset(image, '100vw')} alt="" fetchpriority="high">` : '';
      return `<div class="s-hero s-hero--${esc(p.height)} s-hero--${esc(p.align)}">${media}<div class="s-hero__shade" style="opacity:${num(p.overlay, 0.35)}"></div>
<div class="s-hero__text">${p.kicker ? `<p class="s-kicker">${esc(p.kicker)}</p>` : ''}<h1 class="p-name">${esc(p.title)}</h1>${p.subtitle ? `<p class="s-hero__dek p-summary">${inline(esc(p.subtitle))}</p>` : ''}${p.byline ? `<p class="s-byline">${esc(p.byline)}</p>` : ''}</div>
${p.height === 'full' ? '<span class="s-hero__cue" aria-hidden="true"></span>' : ''}</div>`;
    },
  },

  heading: {
    label: 'Heading', group: 'Text', desc: 'Section title, with an optional kicker',
    defaults: () => ({ kicker: '', text: 'Chapter one', level: 'h2', align: 'left' }),
    fields: [F.text('kicker', 'Kicker'), F.text('text', 'Heading'), F.select('level', 'Size', [['h2', 'Large'], ['h3', 'Small']]), F.select('align', 'Align', [['left', 'Left'], ['center', 'Center']])],
    render: (p) => `<div class="s-col s-heading s-align-${esc(p.align)}">${p.kicker ? `<p class="s-kicker">${esc(p.kicker)}</p>` : ''}<${p.level === 'h3' ? 'h3' : 'h2'}>${inline(esc(p.text))}</${p.level === 'h3' ? 'h3' : 'h2'}></div>`,
  },

  text: {
    label: 'Text', group: 'Text', desc: 'Paragraphs, with **bold**, *italic* and [links](url)',
    defaults: () => ({ body: 'Start writing here. Leave a blank line between paragraphs.\n\nUse **bold**, *italic* and [links](https://lifeofpablo.com).', size: 'normal', dropcap: false }),
    fields: [F.md('body', 'Text', { rows: 10 }), F.select('size', 'Size', [['normal', 'Normal'], ['large', 'Large lede']]), F.toggle('dropcap', 'Drop cap')],
    render: (p) => `<div class="s-col s-prose s-text--${esc(p.size)}${p.dropcap ? ' s-dropcap' : ''}">${md(p.body)}</div>`,
  },

  quote: {
    label: 'Quote', group: 'Text', desc: 'Pull quote or block quote',
    defaults: () => ({ text: 'A line worth pulling out of the story.', cite: '', style: 'pull' }),
    fields: [F.area('text', 'Quote', { rows: 4 }), F.text('cite', 'Who said it'), F.select('style', 'Style', [['pull', 'Pull quote'], ['big', 'Big and centered'], ['block', 'Block quote']])],
    render: (p) => `<figure class="${p.style === 'big' ? 's-wide' : 's-col'} s-quote s-quote--${esc(p.style)}"><blockquote><p>${inline(esc(p.text))}</p></blockquote>${p.cite ? `<figcaption>${esc(p.cite)}</figcaption>` : ''}</figure>`,
  },

  image: {
    label: 'Photo', group: 'Media', desc: 'One photo with a caption',
    defaults: () => ({ src: '', alt: '', caption: '', credit: '', width: 'wide', zoom: false }),
    fields: [F.media('src', 'Photo'), F.text('alt', 'Alt text', { help: 'Describe the photo for people who can\'t see it.' }), F.text('caption', 'Caption'), F.text('credit', 'Credit'), F.select('width', 'Width', WIDTHS), F.toggle('zoom', 'Open full screen when clicked')],
    render: (p, ctx) => `<figure class="${widthCls(p.width)} s-figure">${zoomable(p.zoom, p.src, ctx, img(p.src, p.alt, ctx, '', num(p.w) > 0 && num(p.h) > 0 ? ` width="${num(p.w)}" height="${num(p.h)}"` : '', p.width === 'full' ? '100vw' : WIDE), p)}${caption(p)}</figure>`,
  },

  gallery: {
    label: 'Gallery', group: 'Media', desc: 'A grid of photos',
    defaults: () => ({ items: [{ src: '', alt: '', caption: '' }, { src: '', alt: '', caption: '' }, { src: '', alt: '', caption: '' }], layout: 'grid', columns: '3', crop: true, zoom: true, caption: '', width: 'wide' }),
    fields: [F.list('items', 'Photos', [F.media('src', 'Photo'), F.text('alt', 'Alt text'), F.text('caption', 'Caption')], { itemLabel: 'Photo' }), F.select('layout', 'Layout', [['grid', 'Even grid'], ['rows', 'Rows (whole photos, any shape)']]), F.select('columns', 'Columns (grid)', [['2', '2'], ['3', '3'], ['4', '4']]), F.toggle('crop', 'Crop to squares (grid)'), F.toggle('zoom', 'Open photos full screen when clicked'), F.text('caption', 'Caption for the set'), F.select('width', 'Width', WIDTHS)],
    render: (p, ctx) => {
      const rows = p.layout === 'rows', cols = num(p.columns, 3);
      const sizes = (it) => (rows ? `(max-width: 640px) ${Math.round(shape(it) * 31)}vw, ${Math.round(shape(it) * 360)}px` : `(max-width: 760px) ${cols > 2 ? 50 : 100}vw, ${Math.round(1200 / cols)}px`);
      const photo = (it) => `<figure${rows ? ` style="--r:${shape(it)}"` : ''}>${zoomable(p.zoom, it.src, ctx, img(it.src, it.alt, ctx, '', '', sizes(it)), it)}${it.caption ? `<figcaption>${esc(it.caption)}</figcaption>` : ''}</figure>`;
      return `<figure class="${widthCls(p.width)} s-gallery${rows ? ' s-gallery--rows' : p.crop ? ' s-gallery--crop' : ''}" style="--cols:${cols}"><div class="s-gallery__grid">${(p.items || []).map(photo).join('')}</div>${caption(p)}</figure>`;
    },
  },

  mediatext: {
    label: 'Photo + text', group: 'Media', desc: 'Side by side, stacks on phones',
    defaults: () => ({ src: '', alt: '', caption: '', body: 'Tell the story behind this photo.', side: 'left' }),
    fields: [F.media('src', 'Photo'), F.text('alt', 'Alt text'), F.text('caption', 'Caption'), F.md('body', 'Text', { rows: 7 }), F.select('side', 'Photo side', [['left', 'Left'], ['right', 'Right']])],
    render: (p, ctx) => `<div class="s-wide s-mediatext s-mediatext--${esc(p.side)}"><figure class="s-figure">${img(p.src, p.alt, ctx, '', '', '(max-width: 760px) 100vw, 600px')}${caption(p)}</figure><div class="s-prose">${md(p.body)}</div></div>`,
  },

  scrolly: {
    label: 'Scrollytelling', group: 'Interactive', desc: 'Photos stay pinned while text scrolls past',
    style: { pad: 'none' },
    defaults: () => ({ layout: 'overlay', fit: 'cover', steps: [{ image: '', alt: '', body: 'The first thing readers see as the photo pins in place.' }, { image: '', alt: '', body: 'Each card swaps the photo behind it.' }, { image: '', alt: '', body: 'Keep each card to a sentence or two.' }] }),
    fields: [F.list('steps', 'Steps', [F.media('image', 'Photo (leave empty to keep the last one)'), F.text('alt', 'Alt text'), F.md('body', 'Text', { rows: 4 })], { itemLabel: 'Step' }), F.select('layout', 'Layout', [['overlay', 'Cards over the photo'], ['left', 'Photo left, text right'], ['right', 'Text left, photo right']]), F.select('fit', 'Photo fit', [['cover', 'Fill the screen'], ['contain', 'Show the whole photo']])],
    render: (p, ctx) => {
      let fig = -1;
      const figs = [], steps = [];
      (p.steps || []).forEach((s, n) => {
        if (mediaUrl(s.image, ctx.base) || fig === -1) { fig++; figs.push(`<figure data-fig="${fig}"${fig === 0 ? ' class="is-active"' : ''}>${img(s.image, s.alt, ctx, '', '', '100vw')}</figure>`); }
        steps.push(`<div class="s-step${n === 0 ? ' is-active' : ''}" data-fig="${fig}"><div class="s-step__card s-prose">${md(s.body)}</div></div>`);
      });
      return `<div class="s-scrolly s-scrolly--${esc(p.layout)} s-fit-${esc(p.fit)}"><div class="s-scrolly__media">${figs.join('')}</div><div class="s-scrolly__steps">${steps.join('')}</div></div>`;
    },
  },

  stats: {
    label: 'Big numbers', group: 'Interactive', desc: 'Numbers that count up as they scroll in',
    defaults: () => ({ items: [{ value: 1200, prefix: '', suffix: '', decimals: 0, label: 'miles driven' }, { value: 14, prefix: '', suffix: '', decimals: 0, label: 'cities' }, { value: 3, prefix: '', suffix: '', decimals: 0, label: 'flat tires' }] }),
    fields: [F.list('items', 'Numbers', [F.num('value', 'Number'), F.text('prefix', 'Before', { placeholder: '$' }), F.text('suffix', 'After', { placeholder: '%' }), F.num('decimals', 'Decimals', { min: 0, max: 3 }), F.text('label', 'Label')], { itemLabel: 'Number' })],
    render: (p) => `<div class="s-wide s-stats">${(p.items || []).map((s) => `<div class="s-stat"><p class="s-stat__num">${esc(s.prefix)}<span data-count="${num(s.value)}" data-decimals="${num(s.decimals)}">${num(s.value).toLocaleString('en-US', { minimumFractionDigits: num(s.decimals), maximumFractionDigits: num(s.decimals) })}</span>${esc(s.suffix)}</p><p class="s-stat__label">${esc(s.label)}</p></div>`).join('')}</div>`,
  },

  chart: {
    label: 'Bar chart', group: 'Interactive', desc: 'Bars that grow when they scroll in',
    defaults: () => ({ title: 'Where the time went', data: 'Driving, 31\nEating, 18\nSleeping, 42\nGetting lost, 9', unit: ' hrs', note: '' }),
    fields: [F.text('title', 'Title'), F.area('data', 'Data', { rows: 6, help: 'One bar per line: Label, number' }), F.text('unit', 'Unit after numbers', { placeholder: ' hrs' }), F.text('note', 'Source or note')],
    render: (p) => {
      const rows = String(p.data || '').split('\n').map((l) => l.split(/,(?=[^,]*$)/)).filter((r) => r.length === 2 && r[1].trim() !== '').map(([l, v]) => [l.trim(), parseFloat(v)]).filter((r) => Number.isFinite(r[1]));
      const max = Math.max(1, ...rows.map((r) => Math.abs(r[1])));
      return `<figure class="s-col s-chart">${p.title ? `<figcaption class="s-chart__title">${esc(p.title)}</figcaption>` : ''}<div class="s-chart__rows" role="list">${rows.map(([l, v]) => `<div class="s-chart__row" role="listitem"><span class="s-chart__label">${esc(l)}</span><span class="s-chart__track"><span class="s-chart__bar" style="--v:${(Math.abs(v) / max * 100).toFixed(2)}%"></span></span><span class="s-chart__value">${esc(v.toLocaleString('en-US'))}${esc(p.unit)}</span></div>`).join('')}</div>${p.note ? `<p class="s-note">${inline(esc(p.note))}</p>` : ''}</figure>`;
    },
  },

  compare: {
    label: 'Before / after', group: 'Interactive', desc: 'Drag a slider between two photos',
    defaults: () => ({ before: '', after: '', beforeLabel: 'Before', afterLabel: 'After', start: 50, caption: '', width: 'wide' }),
    fields: [F.media('before', 'Before photo'), F.media('after', 'After photo'), F.text('beforeLabel', 'Before label'), F.text('afterLabel', 'After label'), F.range('start', 'Slider starts at', 5, 95, 5), F.text('caption', 'Caption'), F.select('width', 'Width', WIDTHS)],
    render: (p, ctx) => `<figure class="${widthCls(p.width)} s-figure"><div class="s-compare" style="--pos:${num(p.start, 50)}%">${img(p.before, p.beforeLabel, ctx, 's-compare__before')}<div class="s-compare__after">${img(p.after, p.afterLabel, ctx)}</div><span class="s-compare__line" aria-hidden="true"></span>${p.beforeLabel ? `<span class="s-compare__tag s-compare__tag--l">${esc(p.beforeLabel)}</span>` : ''}${p.afterLabel ? `<span class="s-compare__tag s-compare__tag--r">${esc(p.afterLabel)}</span>` : ''}<input type="range" min="0" max="100" value="${num(p.start, 50)}" aria-label="Slide to compare ${esc(p.beforeLabel)} and ${esc(p.afterLabel)}"></div>${caption(p)}</figure>`,
  },

  timeline: {
    label: 'Timeline', group: 'Interactive', desc: 'Dated moments that reveal one by one',
    defaults: () => ({ items: [{ date: 'June 2024', title: 'It started', body: 'What happened first.', image: '' }, { date: 'August 2024', title: 'Then this', body: 'What happened next.', image: '' }] }),
    fields: [F.list('items', 'Moments', [F.text('date', 'Date'), F.text('title', 'Title'), F.md('body', 'Text', { rows: 3 }), F.media('image', 'Photo (optional)')], { itemLabel: 'Moment' })],
    render: (p, ctx) => `<ol class="s-col s-timeline">${(p.items || []).map((it) => `<li data-in><p class="s-timeline__date">${esc(it.date)}</p>${it.title ? `<h3>${esc(it.title)}</h3>` : ''}<div class="s-prose">${md(it.body)}</div>${mediaUrl(it.image, ctx.base) ? img(it.image, it.title, ctx) : ''}</li>`).join('')}</ol>`,
  },

  video: {
    label: 'Video', group: 'Media', desc: 'Upload, YouTube or Vimeo; or a silent looping clip',
    defaults: () => ({ src: '', poster: '', mode: 'player', caption: '', credit: '', width: 'wide' }),
    fields: [F.media('src', 'Video file or YouTube / Vimeo link', 'video'), F.media('poster', 'Poster photo'), F.select('mode', 'Plays as', [['player', 'Player with controls'], ['ambient', 'Silent loop, plays on its own']]), F.text('caption', 'Caption'), F.text('credit', 'Credit'), F.select('width', 'Width', WIDTHS)],
    render: (p, ctx) => {
      const embed = videoEmbed(p.src), url = mediaUrl(p.src, ctx.base), poster = mediaUrl(p.poster, ctx.base);
      const media = embed ? `<div class="s-embed"><iframe src="${esc(embed)}" title="${esc(p.caption || 'Video')}" loading="lazy" allow="autoplay; encrypted-media; picture-in-picture; fullscreen" allowfullscreen></iframe></div>`
        : url ? `<video src="${esc(url)}"${poster ? ` poster="${esc(poster)}"` : ''} ${p.mode === 'ambient' ? 'autoplay muted loop playsinline' : 'controls playsinline preload="metadata"'}></video>`
        : ctx.mode === 'publish' ? '' : '<div class="s-placeholder">Add a video</div>';
      return `<figure class="${widthCls(p.width)} s-figure s-video">${media}${caption(p)}</figure>`;
    },
  },

  audio: {
    label: 'Audio', group: 'Media', desc: 'A sound clip or voice memo',
    defaults: () => ({ src: '', title: 'Listen', caption: '' }),
    fields: [F.media('src', 'Audio file', 'audio'), F.text('title', 'Title'), F.text('caption', 'Caption')],
    render: (p, ctx) => {
      const url = mediaUrl(p.src, ctx.base);
      return `<figure class="s-col s-audio"><p class="s-audio__title">${esc(p.title)}</p>${url ? `<audio controls preload="metadata" src="${esc(url)}"></audio>` : ctx.mode === 'publish' ? '' : '<div class="s-placeholder">Add an audio file</div>'}${caption(p)}</figure>`;
    },
  },

  map: {
    label: 'Map', group: 'Interactive', desc: 'A map with pins (OpenStreetMap)',
    defaults: () => ({ lat: 37.7749, lng: -122.4194, zoom: 11, height: 'm', markers: [{ lat: 37.7694, lng: -122.4862, label: 'Golden Gate Park' }], caption: '', width: 'wide' }),
    fields: [F.num('lat', 'Center latitude', { step: 'any' }), F.num('lng', 'Center longitude', { step: 'any' }), F.range('zoom', 'Zoom', 2, 18, 1), F.list('markers', 'Pins', [F.num('lat', 'Latitude', { step: 'any' }), F.num('lng', 'Longitude', { step: 'any' }), F.text('label', 'Label')], { itemLabel: 'Pin' }), F.select('height', 'Height', [['s', 'Short'], ['m', 'Medium'], ['l', 'Tall']]), F.text('caption', 'Caption'), F.select('width', 'Width', WIDTHS)],
    render: (p) => {
      const data = { lat: num(p.lat), lng: num(p.lng), zoom: num(p.zoom, 11), markers: (p.markers || []).filter((m) => m.lat !== '' && m.lng !== '').map((m) => ({ lat: num(m.lat), lng: num(m.lng), label: String(m.label || '') })) };
      return `<figure class="${widthCls(p.width)} s-figure"><div class="s-map s-map--${esc(p.height)}" data-map="${esc(JSON.stringify(data))}" role="img" aria-label="${esc(p.caption || 'Map')}"></div>${caption(p)}</figure>`;
    },
  },

  live: {
    label: 'Live data', group: 'Interactive', desc: 'Pull numbers or lists from an API',
    defaults: () => ({ url: '', path: '', show: 'list', template: '**{{name}}**', columns: '', limit: 10, label: '', prefix: '', suffix: '', decimals: 0,
      catTitle: 'title', catBy: 'artist', catYear: 'year', catImage: 'image', catLink: '', catLinkLabel: 'More info', catNotes: 'notes', catFields: '', catNoun: 'items', secret: '',
      title: '', note: '', refresh: 'publish', data: null, fetchedAt: '' }),
    fields: [
      F.text('url', 'API address', { placeholder: 'https://api.example.com/items.json', help: 'Any https:// address that returns JSON. Studio saves a copy of the data with the story.' }),
      F.secret('secret', 'API key'),
      F.fetch('data', 'Data'),
      F.text('path', 'Where the data is', { placeholder: 'results or data.items.0.price', help: 'Leave empty if the whole answer is the list or the number.' }),
      F.select('show', 'Show it as', [['list', 'List'], ['table', 'Table'], ['number', 'Big number'], ['catalog', 'Catalog (covers, search, details)']]),
      F.area('template', 'Each item (list)', { rows: 3, code: true, help: 'Use {{field}} for values, like **{{name}}**: {{score}} or [{{title}}]({{url}}).' }),
      F.text('columns', 'Columns (table)', { placeholder: 'name, city, score', help: 'Leave empty to use the first six fields.' }),
      F.num('limit', 'How many items', { min: 1, max: 200 }),
      F.text('label', 'Label (big number)', { placeholder: 'people signed up' }),
      F.text('prefix', 'Before the number', { placeholder: '$' }), F.text('suffix', 'After the number', { placeholder: '%' }),
      F.num('decimals', 'Decimals', { min: 0, max: 4 }),
      F.text('catTitle', 'Catalog: title field', { placeholder: 'title' }), F.text('catBy', 'Catalog: by field', { placeholder: 'artist' }),
      F.text('catYear', 'Catalog: year field', { placeholder: 'year' }), F.text('catImage', 'Catalog: picture field', { placeholder: 'thumbnail_url' }),
      F.area('catFields', 'Catalog: details', { rows: 4, code: true, placeholder: 'label: Label\ngenre: Genre', help: 'One per line, as field: Label. Shown when someone opens an item.' }),
      F.text('catNotes', 'Catalog: notes field', { placeholder: 'notes' }), F.text('catLink', 'Catalog: link field', { placeholder: 'info_url' }), F.text('catLinkLabel', 'Catalog: link text', { placeholder: 'View on Discogs' }),
      F.text('catNoun', 'Catalog: what to call them', { placeholder: 'vinyls' }),
      F.text('title', 'Title above it'), F.text('note', 'Source note', { placeholder: 'Data: City of Sacramento' }),
      F.select('refresh', 'Update the data', [['publish', 'When I publish'], ['visit', 'Every time someone opens the page']], { help: 'Every visit needs an API that allows browser requests (CORS). Visitors can see the address, so keep keys out of it.' }),
    ],
    render: (p, ctx) => {
      // Blocks that use an API key only update on the server, so the key never reaches the page.
      const live = p.refresh === 'visit' && !p.secret && p.show !== 'catalog' && ctx.mode !== 'edit' && /^https:\/\//i.test(p.url || '');
      const cfg = live ? ` data-live="${esc(JSON.stringify({ url: p.url, path: p.path, show: p.show, template: p.template, columns: p.columns, limit: p.limit, prefix: p.prefix, suffix: p.suffix, decimals: p.decimals, label: p.label }))}"` : '';
      const hasData = p.data !== null && p.data !== undefined;
      if (!hasData && !live && ctx.mode === 'publish') return '';
      const body = hasData ? liveHtml(p, p.data) : ctx.mode === 'edit' ? '<p class="s-placeholder">Paste an API address, then click Load data.</p>' : '';
      return `<div class="${p.show === 'table' || p.show === 'catalog' ? 's-wide' : 's-col'} s-live"${cfg}>${p.title ? `<h3 class="s-live__title">${esc(p.title)}</h3>` : ''}<div class="s-live__body">${body}</div>${p.note ? `<p class="s-live__note">${inline(esc(p.note))}</p>` : ''}</div>`;
    },
  },

  quiz: {
    label: 'Quiz', group: 'Interactive', desc: 'Ask readers a question, reveal the answer',
    defaults: () => ({ question: 'How many hours did the drive take?', options: '4 hours\n7 hours\n11 hours', answer: 3, explain: 'Traffic outside Fresno added four.' }),
    fields: [F.text('question', 'Question'), F.area('options', 'Choices', { rows: 4, help: 'One choice per line' }), F.num('answer', 'Right choice (1 = first line)', { min: 1 }), F.md('explain', 'Shown after answering', { rows: 3 })],
    render: (p) => {
      const opts = String(p.options || '').split('\n').map((o) => o.trim()).filter(Boolean);
      return `<div class="s-col"><div class="s-quiz" data-answer="${num(p.answer, 1) - 1}"><p class="s-quiz__q">${esc(p.question)}</p><div class="s-quiz__opts">${opts.map((o, n) => `<button type="button" data-n="${n}">${esc(o)}</button>`).join('')}</div><div class="s-quiz__explain s-prose" hidden>${md(p.explain)}</div></div></div>`;
    },
  },

  letter: {
    label: 'Letter', group: 'Text', desc: 'A personal note on paper, signed by you',
    defaults: () => ({ greeting: 'Dear reader,', body: 'Some things are easier to say in a letter.\n\nWrite this part the way you would talk to one person.', signoff: 'With love,', signature: 'Pablo', date: '' }),
    fields: [F.text('greeting', 'Greeting'), F.md('body', 'Letter', { rows: 8 }), F.text('signoff', 'Sign-off'), F.text('signature', 'Signature'), F.text('date', 'Date or place', { placeholder: 'Seoul, October 2024' })],
    render: (p) => `<div class="s-col"><div class="s-letter">${p.date ? `<p class="s-letter__date">${esc(p.date)}</p>` : ''}${p.greeting ? `<p class="s-letter__greet">${esc(p.greeting)}</p>` : ''}<div class="s-prose">${md(p.body)}</div>${p.signoff ? `<p class="s-letter__off">${esc(p.signoff)}</p>` : ''}${p.signature ? `<p class="s-letter__sig">${esc(p.signature)}</p>` : ''}</div></div>`,
  },

  aside: {
    label: 'Margin note', group: 'Text', desc: 'A quiet aside, like a note in the margin',
    defaults: () => ({ label: 'A note', body: 'Something small I want you to know, off to the side.' }),
    fields: [F.text('label', 'Label'), F.md('body', 'Note', { rows: 4 })],
    render: (p) => `<aside class="s-col s-margin">${p.label ? `<p class="s-margin__label">${esc(p.label)}</p>` : ''}<div class="s-prose">${md(p.body)}</div></aside>`,
  },

  details: {
    label: 'Expandable', group: 'Text', desc: 'Click-to-open sections for extra detail',
    defaults: () => ({ items: [{ title: 'Why did we go?', body: 'The longer answer lives here.' }] }),
    fields: [F.list('items', 'Sections', [F.text('title', 'Title'), F.md('body', 'Text', { rows: 4 })], { itemLabel: 'Section' })],
    render: (p) => `<div class="s-col s-details">${(p.items || []).map((it) => `<details><summary>${esc(it.title)}</summary><div class="s-prose">${md(it.body)}</div></details>`).join('')}</div>`,
  },

  divider: {
    label: 'Divider', group: 'Layout', desc: 'A line, dots, or empty space',
    style: { pad: 'm' },
    defaults: () => ({ kind: 'dots' }),
    fields: [F.select('kind', 'Style', [['dots', 'Three dots'], ['line', 'Line'], ['space', 'Empty space']])],
    render: (p) => `<div class="s-col s-divider s-divider--${esc(p.kind)}" role="separator"></div>`,
  },

  html: {
    label: 'Custom HTML', group: 'Layout', desc: 'Embeds, iframes or your own code',
    defaults: () => ({ code: '<p style="text-align:center">Your HTML here</p>', width: 'column' }),
    fields: [F.area('code', 'HTML', { rows: 12, code: true, help: 'Scripts run on the published page and in Preview, not in the editor.' }), F.select('width', 'Width', WIDTHS)],
    render: (p, ctx) => `<div class="${widthCls(p.width)} s-html">${ctx.mode === 'edit' ? String(p.code || '').replace(/<script\b[\s\S]*?<\/script>/gi, '<p class="s-placeholder">Script runs in Preview</p>') : String(p.code || '')}</div>`,
  },
};

export const GROUPS = ['Story', 'Text', 'Media', 'Interactive', 'Layout'];
export const iconFor = (type) => ICONS[type] || ICONS.text;

export function newBlock(type) {
  const def = BLOCKS[type];
  return { id: 'b' + Math.random().toString(36).slice(2, 10), type, props: def.defaults(), style: { anim: 'fade-up', bg: '', fg: '', pad: 'm', anchor: '', ...(def.style || {}) } };
}

/** A short line describing a block, for the layers list. */
export function blockSummary(b) {
  const p = b.props || {};
  const text = p.title || p.text || p.question || p.body || p.caption || p.alt || p.code || (p.items && p.items[0] && (p.items[0].title || p.items[0].label || p.items[0].caption)) || (p.steps && p.steps[0] && p.steps[0].body) || '';
  return String(text).replace(/[*_`#>\[\]()]/g, '').replace(/<[^>]+>/g, '').replace(/\s+/g, ' ').trim().slice(0, 60);
}
