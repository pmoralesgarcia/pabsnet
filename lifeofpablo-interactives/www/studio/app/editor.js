// Studio editor: story list, drag-and-drop canvas, layers, inspector, media library, autosave and publishing.
import { BLOCKS, GROUPS, STYLE_FIELDS, newBlock, iconFor, blockSummary, mediaUrl, pickPath } from './blocks.js';
import { renderPage, renderBlock, renderBlocks, themeCss, safeCss, THEMES, FONT_CHOICES, firstImage } from './render.js';

const app = document.getElementById('app');
const BASE = new URL('../', location.href).href; // The site root, as an absolute URL.
const liveUrl = (path) => new URL('../' + path + '/', location.href).href;

/* ---------- Tiny DOM helper ---------- */
function h(tag, attrs, ...kids) {
  const el = document.createElement(tag);
  for (const [k, v] of Object.entries(attrs || {})) {
    if (v == null || v === false) continue;
    if (k.startsWith('on') && typeof v === 'function') el.addEventListener(k.slice(2).toLowerCase(), v);
    else if (k === 'class') el.className = v;
    else if (k === 'html') el.innerHTML = v;
    else if (k === 'value') el.value = v;
    else if (k === 'checked') el.checked = !!v;
    else el.setAttribute(k, v === true ? '' : v);
  }
  for (const kid of kids.flat(Infinity)) if (kid != null && kid !== false) el.append(kid.nodeType ? kid : document.createTextNode(String(kid)));
  return el;
}
const $ = (sel, root = document) => root.querySelector(sel);
/** Phones get one column: the page full screen, with panels in sheets that slide up from a bottom bar. */
const phone = window.matchMedia('(max-width: 760px)');
const $$ = (sel, root = document) => [...root.querySelectorAll(sel)];
const svg = (d, size = 16) => h('span', { class: 'ico', html: `<svg viewBox="0 0 24 24" width="${size}" height="${size}" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${d}</svg>` });
const IC = {
  back: '<path d="M15 18l-6-6 6-6"/>', undo: '<path d="M9 14 4 9l5-5"/><path d="M4 9h10.5a5.5 5.5 0 0 1 0 11H11"/>', redo: '<path d="m15 14 5-5-5-5"/><path d="M20 9H9.5a5.5 5.5 0 0 0 0 11H13"/>',
  desktop: '<rect x="2" y="4" width="20" height="13" rx="2"/><path d="M8 21h8M12 17v4"/>', tablet: '<rect x="5" y="2" width="14" height="20" rx="2"/><path d="M11 18h2"/>', phone: '<rect x="7" y="2" width="10" height="20" rx="2"/><path d="M11 18h2"/>',
  eye: '<path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/>', up: '<path d="m18 15-6-6-6 6"/>', down: '<path d="m6 9 6 6 6-6"/>',
  copy: '<rect x="9" y="9" width="12" height="12" rx="2"/><path d="M5 15V5a2 2 0 0 1 2-2h10"/>', trash: '<path d="M3 6h18M8 6V4h8v2M6 6l1 15h10l1-15"/>', grip: '<circle cx="9" cy="6" r="1"/><circle cx="15" cy="6" r="1"/><circle cx="9" cy="12" r="1"/><circle cx="15" cy="12" r="1"/><circle cx="9" cy="18" r="1"/><circle cx="15" cy="18" r="1"/>',
  plus: '<path d="M12 5v14M5 12h14"/>', x: '<path d="M18 6 6 18M6 6l12 12"/>', upload: '<path d="M12 16V4M7 9l5-5 5 5M4 20h16"/>', link: '<path d="M10 14a5 5 0 0 0 7 0l3-3a5 5 0 0 0-7-7l-1 1"/><path d="M14 10a5 5 0 0 0-7 0l-3 3a5 5 0 0 0 7 7l1-1"/>',
  ext: '<path d="M14 4h6v6M20 4l-9 9M18 14v6H4V6h6"/>', chev: '<path d="m9 6 6 6-6 6"/>', check: '<path d="m5 12 5 5 9-10"/>', clock: '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
};
const btnIcon = (icon, title, onclick, extra = {}) => h('button', { type: 'button', class: 'icon-btn', title, 'aria-label': title, onclick, ...extra }, svg(IC[icon]));
const clone = (o) => JSON.parse(JSON.stringify(o));
const slugify = (s) => String(s || '').toLowerCase().normalize('NFKD').replace(/[̀-ͯ]/g, '').replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 60);
const today = () => new Date().toISOString().slice(0, 10);
function ago(iso) {
  if (!iso) return '';
  const s = (Date.now() - new Date(iso)) / 1000;
  if (s < 60) return 'just now';
  if (s < 3600) return Math.floor(s / 60) + ' min ago';
  if (s < 86400) return Math.floor(s / 3600) + ' h ago';
  return new Date(iso).toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' });
}

/* ---------- API ---------- */
const api = {
  async call(action, { method = 'GET', params = {}, body } = {}) {
    const res = await fetch('api.php?' + new URLSearchParams({ action, ...params }), {
      method, credentials: 'same-origin',
      headers: method === 'POST' ? { 'Content-Type': 'application/json', 'X-CSRF': window.STUDIO.csrf } : {},
      body: body ? JSON.stringify(body) : undefined,
    });
    let data;
    try { data = await res.json(); } catch { data = { error: 'The server sent something unexpected.' }; }
    if (res.status === 401) { location.reload(); }
    if (!res.ok) throw Object.assign(new Error(data.error || 'Something went wrong.'), { status: res.status, data });
    return data;
  },
  get(action, params) { return this.call(action, { params }); },
  post(action, body) { return this.call(action, { method: 'POST', body }); },
  async upload(file, onProgress) {
    file = await shrinkImage(file);
    const media = await new Promise((ok, no) => {
      const x = new XMLHttpRequest();
      x.open('POST', 'api.php?action=upload');
      x.setRequestHeader('X-CSRF', window.STUDIO.csrf);
      x.upload.onprogress = (e) => e.lengthComputable && onProgress?.(e.loaded / e.total);
      x.onload = () => {
        let d; try { d = JSON.parse(x.responseText); } catch { d = { error: x.status === 413 ? 'That file is too big for the server.' : 'The upload failed.' }; }
        x.status < 300 ? ok(d.media) : no(new Error(d.error || 'The upload failed.'));
      };
      x.onerror = () => no(new Error('The upload failed. Check your connection.'));
      const fd = new FormData(); fd.append('file', file); x.send(fd);
    });
    if (media.processing) watchVideo(media);
    return media;
  },
};

/* ---------- Lighter uploads ---------- */
/**
 * Scales big photos down in the browser before they upload, so uploads from a phone are quick.
 * The server does the same again (and strips metadata), so this is only a head start.
 */
async function shrinkImage(file) {
  const max = S.site?.imageMaxPx || 2400;
  if (!/^image\/(jpeg|png|webp|heic|heif)$/i.test(file.type) || !window.createImageBitmap) return file;
  let bmp;
  try { bmp = await createImageBitmap(file, { imageOrientation: 'from-image' }); } catch { return file; }
  const big = Math.max(bmp.width, bmp.height) > max;
  if (!big && file.size < 1.5e6 && !/heic|heif/i.test(file.type)) { bmp.close?.(); return file; }
  const k = big ? max / Math.max(bmp.width, bmp.height) : 1;
  const canvas = Object.assign(document.createElement('canvas'), { width: Math.round(bmp.width * k), height: Math.round(bmp.height * k) });
  const ctx = canvas.getContext('2d');
  ctx.imageSmoothingQuality = 'high';
  ctx.drawImage(bmp, 0, 0, canvas.width, canvas.height);
  bmp.close?.();
  const png = file.type === 'image/png';
  const blob = await new Promise((r) => canvas.toBlob(r, png ? 'image/png' : 'image/jpeg', 0.86));
  if (!blob || (blob.size >= file.size && !big)) return file;
  const name = file.name.replace(/\.[^.]+$/, '') + (png ? '.png' : '.jpg');
  return new File([blob], name, { type: blob.type, lastModified: Date.now() });
}

/* Videos are converted to MP4 on the server after they upload. Check back until each one is done. */
const converting = new Map(); // job id -> media info
function watchVideo(media) {
  converting.set(media.job, media);
  toast(`Converting ${media.name.replace(/-[0-9a-f]{8}\.mp4$/, '')} to MP4 so every browser can play it. Keep working; it shows up when it's ready.`, '', 9000);
  clearTimeout(watchVideo.timer);
  watchVideo.timer = setTimeout(checkVideos, 4000);
}
async function checkVideos() {
  if (!converting.size) return;
  let jobs = [];
  try { jobs = (await api.get('video_jobs')).jobs; } catch { /* try again shortly */ }
  for (const j of jobs) {
    if (!converting.has(j.id) || j.status === 'processing') continue;
    converting.delete(j.id);
    if (j.status === 'failed') { toast(j.error || 'A video could not be converted.', 'error', 12000); continue; }
    toast(`Your video is ready (${sizeLabel(j.size || 0)}).`, 'ok');
    videoReady(j);
  }
  if (converting.size) watchVideo.timer = setTimeout(checkVideos, 5000);
}
/** Shows a finished video on the canvas, and gives blocks that use it the poster frame. */
function videoReady(job) {
  if (!S.post) return;
  let touched = false;
  for (const b of S.post.blocks) {
    if (b.type === 'video' && b.props.src === job.url && !b.props.poster && job.posterUrl) { b.props.poster = job.posterUrl; touched = true; }
    if (b.type === 'hero' && b.props.video === job.url && !b.props.image && job.posterUrl) { b.props.image = job.posterUrl; touched = true; }
  }
  if (touched) commit(null);
  mount();
  renderInspector();
}
/** When a converted video is chosen for a block without a poster, use the frame Studio saved for it. */
function addPosterFor(id, url) {
  const b = id && findBlock(id);
  if (!b || !/-[0-9a-f]{8}\.mp4$/.test(url || '')) return;
  const field = b.type === 'video' ? 'poster' : b.type === 'hero' ? 'image' : null;
  if (!field || b.props[field]) return;
  const poster = url.replace(/\.mp4$/, '-poster.jpg');
  const probe = new Image();
  probe.onload = () => { if (!b.props[field] && findBlock(id)) { setProp(id, [field], poster); if (S.sel === id) renderInspector(); } };
  probe.src = mediaUrl(poster, BASE);
}

/** True (and explains) when the story uses a video that is still converting. */
function waitingForVideo() {
  const json = JSON.stringify(S.post?.blocks || []);
  const busy = [...converting.values()].find((m) => json.includes(m.url));
  if (busy) toast('A video in this story is still converting. Publish when it says it’s ready.', 'error', 7000);
  return !!busy;
}
const sizeLabel = (b) => (b >= 1048576 ? (b / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(b / 1024)) + ' KB');

/* ---------- Toasts and dialogs ---------- */
const toasts = h('div', { class: 'toasts', role: 'status', 'aria-live': 'polite' });
document.body.append(toasts);
function toast(msg, kind = '', ms = 4200) {
  const t = h('div', { class: 'toast ' + kind }, msg);
  toasts.append(t);
  const close = () => { t.classList.add('out'); setTimeout(() => t.remove(), 250); };
  t.addEventListener('click', (e) => { if (!e.target.closest('a')) close(); });
  if (ms) setTimeout(close, ms);
  return { el: t, close };
}
function dialog({ title, body, actions = [], wide = false, onClose }) {
  return new Promise((resolve) => {
    const prev = document.activeElement;
    const done = (v) => { back.remove(); document.removeEventListener('keydown', esc, true); prev?.focus?.(); onClose?.(); resolve(v); };
    const esc = (e) => { if (e.key === 'Escape') { e.stopPropagation(); done(null); } };
    const box = h('div', { class: 'dialog' + (wide ? ' wide' : ''), role: 'dialog', 'aria-modal': 'true', 'aria-label': title },
      h('header', {}, h('h2', {}, title), btnIcon('x', 'Close', () => done(null))),
      h('div', { class: 'dialog-body' }, typeof body === 'function' ? body(done) : body),
      actions.length ? h('footer', {}, actions.map((a) => h('button', { type: 'button', class: 'btn ' + (a.kind || ''), onclick: () => done(a.value) }, a.label))) : null);
    const back = h('div', { class: 'backdrop', onmousedown: (e) => { if (e.target === back) done(null); } }, box);
    document.body.append(back);
    document.addEventListener('keydown', esc, true);
    setTimeout(() => (box.querySelector('[autofocus]') || box.querySelector('footer .btn:last-child') || box.querySelector('button'))?.focus(), 30);
  });
}
const confirmDialog = (title, text, label = 'Delete', kind = 'danger') => dialog({ title, body: h('p', {}, text), actions: [{ label: 'Cancel', value: false }, { label, value: true, kind }] });

/* ---------- State ---------- */
const S = {
  site: null, post: null, rev: 0, sel: null, tab: 'add', device: 'desktop',
  hist: [], fut: [], lastKey: null, lastAt: 0,
  saveTimer: null, saving: null, saveState: 'saved', savePending: false,
  frame: null, fdoc: null, restoreScroll: null, drag: null, open: new Set(), patchTimers: {}, mountTimer: null,
};

/* ---------- Starter templates ---------- */
function mk(type, props = {}, style = {}) {
  const b = newBlock(type);
  Object.assign(b.props, props);
  Object.assign(b.style, style);
  return b;
}
const TEMPLATES = {
  blank: { label: 'Blank page', desc: 'Just a cover. Build the rest yourself.', theme: 'journal', blocks: () => [mk('hero')] },
  essay: {
    label: 'Personal essay', desc: 'A quiet, close-up story: drop cap, pull quote, margin note and a letter.', theme: 'journal',
    blocks: () => [
      mk('hero', { title: 'The summer I learned to stay', subtitle: 'What a small town taught me about slowing down.', align: 'bottom', overlay: 0.45 }),
      mk('text', { body: 'Start with a moment. A smell, a sound, a sentence someone said to you. Put the reader in the room before you tell them why it matters.\n\nThen pull back a little and let them in on what you were thinking.', size: 'large', dropcap: true }, { anim: 'fade' }),
      mk('aside', { label: 'For context', body: 'A small detail that helps, but would slow the story down.' }, { anim: 'fade' }),
      mk('text', { body: 'Keep going. Short paragraphs read well on phones.' }),
      mk('quote', { text: 'The line you want people to remember.', style: 'big' }, { pad: 'l' }),
      mk('mediatext', { body: 'A photo and the memory behind it.' }),
      mk('divider'),
      mk('letter', { greeting: 'To whoever needs this,', body: 'End with something only you could say.' }, { pad: 'l' }),
    ],
  },
  photo: {
    label: 'Photo story', desc: 'Full-screen photos that pin and change as you scroll.', theme: 'night',
    blocks: () => [
      mk('hero', { title: 'Seoul after midnight', subtitle: 'A walk through a city that never quite goes to sleep.', overlay: 0.3 }),
      mk('text', { body: 'Set the scene in two or three sentences. Then let the photos talk.', size: 'large' }),
      mk('scrolly', {}, { anim: 'none' }),
      mk('quote', { text: 'Something a stranger told me at 2 a.m.', cite: 'A taxi driver', style: 'pull' }),
      mk('gallery', {}),
      mk('image', { width: 'full', caption: 'One last look.' }, { pad: 'l' }),
      mk('text', { body: 'Close the loop.' }),
    ],
  },
  trip: {
    label: 'Trip log', desc: 'Map, timeline, numbers and a quiz. Good for travel and projects.', theme: 'ocean',
    blocks: () => [
      mk('hero', { title: 'Down the coast in four days', subtitle: 'San Francisco to Los Angeles, the long way.', height: 'tall' }),
      mk('text', { body: 'Why we went, who came, and what we hoped to find.' }),
      mk('map'),
      mk('stats', {}, { pad: 'l' }),
      mk('timeline'),
      mk('chart'),
      mk('compare', { caption: 'Same spot, ten years apart.' }),
      mk('quiz'),
      mk('details', {}),
    ],
  },
  letter: {
    label: 'Letter', desc: 'A note to one person or a small group. No menu, no fuss.', theme: 'letter', options: { hideNav: true },
    blocks: () => [
      mk('text', { body: 'A sentence or two to set the scene, before the letter itself.', size: 'large' }, { anim: 'fade', pad: 'l' }),
      mk('letter', { greeting: 'Dear Mom,', body: 'Write it the way you would say it.\n\nShort paragraphs. One thought at a time.', signoff: 'Love,', signature: 'Pablo', date: '' }, { pad: 'l' }),
      mk('image', { width: 'column', caption: 'A photo that says the rest.' }, { anim: 'fade' }),
      mk('text', { body: 'P.S. The little thing you almost forgot to say.' }, { anim: 'fade' }),
    ],
  },
  review: {
    label: 'Year in review', desc: 'Big numbers, a timeline of the year and the photos that stuck.', theme: 'newsroom',
    blocks: () => [
      mk('hero', { kicker: 'Year in review', title: 'My 2026, in twelve months', subtitle: 'What I did, where I went, and what I’d do again.', align: 'left', height: 'tall' }),
      mk('stats', { items: [{ value: 12, prefix: '', suffix: '', decimals: 0, label: 'cities' }, { value: 365, prefix: '', suffix: '', decimals: 0, label: 'albums' }, { value: 48, prefix: '', suffix: '', decimals: 0, label: 'posts' }] }, { pad: 'l' }),
      mk('text', { body: 'The short version of the year, in a paragraph.', size: 'large', dropcap: true }),
      mk('timeline', { items: [{ date: 'January', title: 'Where it started', body: 'The first big thing.', image: '' }, { date: 'June', title: 'The middle', body: 'What changed.', image: '' }, { date: 'December', title: 'How it ended', body: 'Where I landed.', image: '' }] }),
      mk('chart', { title: 'Where the year went', data: 'Work, 40\nTravel, 20\nFamily, 25\nMusic, 15', unit: '%', note: '' }),
      mk('gallery', { columns: '3' }),
      mk('quote', { text: 'The one thing I want to remember from this year.', style: 'big' }, { pad: 'l' }),
    ],
  },
  data: {
    label: 'Data story', desc: 'Numbers that explain something, with live data from an API.', theme: 'zine',
    blocks: () => [
      mk('hero', { kicker: 'By the numbers', title: 'What the data says about my city', subtitle: 'One question, a few charts, and what I made of them.', height: 'half', align: 'left' }),
      mk('text', { body: 'Start with the question, and why you asked it.', size: 'large' }),
      mk('live', { show: 'number', path: 'length', label: 'records in the data', title: '' }, { pad: 'l' }),
      mk('chart', { title: 'The main finding', data: 'First, 42\nSecond, 31\nThird, 18\nOther, 9', unit: '', note: 'Source: where the numbers came from.' }),
      mk('text', { body: 'What stands out, in plain words. One idea per paragraph.' }),
      mk('live', { show: 'table', title: 'The data itself', limit: 10 }),
      mk('aside', { label: 'How I did this', body: 'Where the data came from, and anything that might skew it.' }),
      mk('details', { items: [{ title: 'Methods and caveats', body: 'The longer explanation for anyone who wants it.' }] }),
    ],
  },
  thennow: {
    label: 'Then and now', desc: 'Before-and-after sliders for places, projects and people that changed.', theme: 'journal',
    blocks: () => [
      mk('hero', { title: 'Then and now', subtitle: 'Ten years, the same places, a different me.', align: 'bottom', overlay: 0.45 }),
      mk('text', { body: 'What changed, and what didn’t.', size: 'large', dropcap: true }),
      mk('compare', { beforeLabel: 'Then', afterLabel: 'Now', caption: 'Drag to compare.' }),
      mk('mediatext', { body: 'The story behind this place.' }),
      mk('compare', { beforeLabel: 'Then', afterLabel: 'Now', caption: '' }),
      mk('timeline'),
      mk('quote', { text: 'What I’d tell the person in the first photo.', style: 'pull' }, { pad: 'l' }),
    ],
  },
  guide: {
    label: 'Places guide', desc: 'A map of favorite spots, with a photo and a tip for each.', theme: 'ocean',
    blocks: () => [
      mk('hero', { kicker: 'A local’s guide', title: 'My favorite corners of Sacramento', subtitle: 'Where I take friends when they visit.', height: 'tall' }),
      mk('text', { body: 'Who this guide is for, and how to use it.' }),
      mk('map', { lat: 38.5816, lng: -121.4944, zoom: 12, markers: [{ lat: 38.5767, lng: -121.4934, label: 'Coffee' }, { lat: 38.5781, lng: -121.5056, label: 'Old Sacramento' }, { lat: 38.5770, lng: -121.4695, label: 'Dinner' }] }),
      mk('heading', { kicker: 'Stop 1', text: 'Coffee' }),
      mk('mediatext', { body: 'What to order, when to go, and what makes it special.' }),
      mk('heading', { kicker: 'Stop 2', text: 'Old Sacramento' }),
      mk('mediatext', { body: 'Why it’s worth it, even if you think it’s touristy.', side: 'right' }),
      mk('details', { items: [{ title: 'Getting around', body: 'Bikes, buses and where to park.' }, { title: 'When to visit', body: 'The best months and the ones to skip.' }] }),
    ],
  },
  collection: {
    label: 'Collection', desc: 'A searchable shelf of things you own or love, from an API. Like Vinyls.', theme: 'night',
    blocks: () => [
      mk('hero', { kicker: 'The collection', title: 'Books I own', subtitle: 'A shelf you can search.', height: 'half', align: 'left' }),
      mk('live', { show: 'number', path: 'length', label: 'on the shelf' }, { pad: 'l' }),
      mk('live', { show: 'catalog', catTitle: 'title', catBy: 'author', catYear: 'year', catImage: 'cover', catFields: 'publisher: Publisher\ngenre: Genre', catNotes: 'notes', catLink: 'url', catLinkLabel: 'More info', catNoun: 'books', note: 'Paste your list’s API address in this block, then click Load data.' }),
    ],
  },
};

/* ---------- Router ---------- */
async function route() {
  const m = location.hash.match(/^#\/edit\/([a-z0-9]{12})$/);
  try {
    if (!S.site) S.site = (await api.get('bootstrap')).config;
    if (m) await openEditor(m[1]);
    else if (location.hash === '#/settings') await renderSettings();
    else await renderDashboard();
  } catch (err) {
    app.replaceChildren(h('div', { class: 'boot' }, h('p', {}, err.message), h('a', { class: 'btn', href: '#/' }, 'Back to stories')));
  }
}
window.addEventListener('hashchange', async () => {
  if (S.post && !(await flush())) toast('Your last changes may not be saved.', 'error');
  route();
});
window.addEventListener('beforeunload', (e) => { if (S.post && S.saveState !== 'saved') { e.preventDefault(); e.returnValue = ''; } });
// Don't let a file dropped outside a drop zone replace the page.
window.addEventListener('dragover', (e) => { if (e.dataTransfer?.types?.includes('Files')) e.preventDefault(); });
window.addEventListener('drop', (e) => { if (e.dataTransfer?.types?.includes('Files')) e.preventDefault(); });

/* ---------- Dashboard ---------- */
async function renderDashboard() {
  S.post = null; S.sel = null; S.fdoc = null;
  document.title = 'Studio';
  const grid = h('div', { class: 'cards' }, h('p', { class: 'muted' }, 'Loading stories…'));
  app.replaceChildren(
    h('header', { class: 'dash-top' },
      h('div', { class: 'brand' }, S.site.avatar ? h('img', { src: S.site.avatar, alt: '' }) : null, h('span', {}, 'Studio')),
      h('div', { class: 'grow' }),
      h('a', { class: 'btn ghost', href: BASE, target: '_blank', rel: 'noopener' }, 'View site'),
      h('a', { class: 'btn ghost', href: '#/settings' }, 'Settings'),
      S.site.who && S.site.who !== 'password' ? h('span', { class: 'muted small who' }, S.site.who) : null,
      h('button', { class: 'btn ghost sign-out', type: 'button', onclick: () => $('#logout').submit() }, 'Sign out'),
      h('button', { class: 'btn primary', type: 'button', onclick: newStory }, svg(IC.plus), 'New story')),
    h('main', { class: 'dash' },
      h('div', { class: 'dash-head' }, h('h1', {}, 'Stories'), h('p', { class: 'muted' }, 'Interactive posts for ', h('a', { href: S.site.siteUrl, target: '_blank', rel: 'noopener' }, S.site.siteUrl.replace(/^https?:\/\//, '')))),
      grid));
  const { posts } = await api.get('list');
  if (!posts.length) {
    grid.replaceChildren(h('div', { class: 'empty' }, h('h2', {}, 'No stories yet'), h('p', {}, 'Start from a template. Every block can be moved, changed or removed later.'), h('button', { class: 'btn primary', type: 'button', onclick: newStory }, 'Make your first story')));
    return;
  }
  grid.replaceChildren(...posts.map(card));
}

function statusOf(p) {
  if (!p.published) return ['Draft', 'draft'];
  return p.published.rev === p.rev ? ['Published', 'live'] : ['Changes not published', 'changed'];
}

function card(p) {
  const [label, cls] = statusOf(p);
  const thumb = mediaUrl(p.thumb || p.cover, BASE);
  const open = () => { location.hash = '#/edit/' + p.id; };
  return h('article', { class: 'card' },
    h('button', { class: 'card-thumb', type: 'button', onclick: open, 'aria-label': 'Edit ' + (p.title || 'Untitled') }, thumb ? h('img', { src: thumb, alt: '', loading: 'lazy' }) : h('span', {}, (p.title || '?').trim().charAt(0).toUpperCase())),
    h('div', { class: 'card-body' },
      h('span', { class: 'pill ' + cls }, label),
      p.published && p.published.visibility && p.published.visibility !== 'public' ? h('span', { class: 'pill vis' }, VISIBILITY[p.published.visibility][0]) : null,
      h('h3', {}, h('a', { href: '#/edit/' + p.id }, p.title || 'Untitled story')),
      h('p', { class: 'muted small' }, p.path ? '/' + p.path : 'No web address yet', ' · ', p.blocks + ' blocks · edited ' + ago(p.updated))),
    h('div', { class: 'card-actions' },
      p.published ? h('a', { class: 'btn small ghost', href: liveUrl(p.published.path), target: '_blank', rel: 'noopener' }, 'View') : null,
      p.published ? h('button', { class: 'btn small ghost', type: 'button', onclick: () => shareDialog(p) }, 'Share') : null,
      p.published ? h('button', { class: 'btn small ghost', type: 'button', onclick: async () => { if (await unpublish(p)) renderDashboard(); } }, 'Unpublish') : null,
      h('button', { class: 'btn small ghost', type: 'button', onclick: async () => { await api.post('duplicate', { id: p.id }); toast('Copied.'); renderDashboard(); } }, 'Duplicate'),
      h('button', { class: 'btn small ghost danger-text', type: 'button', onclick: async () => {
        if (!(await confirmDialog('Delete this story?', `“${p.title || 'Untitled'}” will be removed${p.published ? ' and taken offline' : ''}. A copy stays in the studio's revisions folder on the server.`))) return;
        await api.post('delete', { id: p.id }); toast('Deleted.'); renderDashboard();
      } }, 'Delete')));
}

/* ---------- Settings ---------- */
const SETTING_LABELS = { site_name: 'Site name', author: 'Your name', avatar: 'Your photo', home: 'Home page', webmention: 'Webmention endpoint', lang: 'Language' };

async function renderSettings() {
  S.post = null; S.sel = null; S.fdoc = null;
  document.title = 'Settings · Studio';
  const main = h('main', { class: 'dash settings' }, h('p', { class: 'muted' }, 'Loading settings…'));
  app.replaceChildren(
    h('header', { class: 'dash-top' },
      h('a', { class: 'icon-btn', href: '#/', title: 'All stories', 'aria-label': 'All stories' }, svg(IC.back, 18)),
      h('div', { class: 'brand' }, h('span', {}, 'Settings')),
      h('div', { class: 'grow' }),
      h('button', { class: 'btn ghost', type: 'button', onclick: () => $('#logout').submit() }, 'Sign out'),
      h('a', { class: 'btn ghost', href: '#/' }, 'Stories')),
    main);
  const view = await api.get('settings');
  const v = clone(view.values);
  const locked = new Set(view.locked);
  const lockNote = (k) => (locked.has(k) ? h('p', { class: 'field-help' }, `Set on the server (STUDIO_${k.toUpperCase()}), so it can't be changed here.`) : null);
  const input = (k, extra = {}) => h('input', { id: 's-' + k, value: v[k] ?? '', disabled: locked.has(k) || null, oninput: (e) => { v[k] = e.target.value; }, ...extra });
  const field = (k, help, extra) => h('div', { class: 'field' }, h('label', { for: 's-' + k }, SETTING_LABELS[k]), input(k, extra), help ? h('p', { class: 'field-help' }, help) : null, lockNote(k));

  const navBox = h('div', { class: 'nav-rows' });
  const drawNav = () => navBox.replaceChildren(
    ...v.nav.map((item, i) => h('div', { class: 'nav-row' },
      h('input', { value: item[0], placeholder: 'Blog', 'aria-label': `Link ${i + 1} name`, oninput: (e) => { v.nav[i][0] = e.target.value; } }),
      h('input', { value: item[1], placeholder: 'https://lifeofpablo.com/blog', 'aria-label': `Link ${i + 1} address`, oninput: (e) => { v.nav[i][1] = e.target.value; } }),
      btnIcon('up', 'Move up', () => { if (i) { [v.nav[i - 1], v.nav[i]] = [v.nav[i], v.nav[i - 1]]; drawNav(); } }),
      btnIcon('x', 'Remove link', () => { v.nav.splice(i, 1); drawNav(); }))),
    v.nav.length < 8 ? h('button', { type: 'button', class: 'btn small', onclick: () => { v.nav.push(['', '']); drawNav(); } }, svg(IC.plus), 'Add a link') : null);
  drawNav();

  const saveBtn = h('button', { type: 'button', class: 'btn primary', onclick: async () => {
    saveBtn.disabled = true;
    try {
      const r = await api.post('settings', { values: v });
      S.site = r.config;
      toast(h('span', {}, 'Saved. Stories pick this up when they’re published again. ', h('a', { href: '#', onclick: (e) => { e.preventDefault(); republishAll(); } }, 'Republish them now')), 'ok', 9000);
    } catch (err) { toast(err.message, 'error', 7000); }
    finally { saveBtn.disabled = false; }
  } }, 'Save settings');

  const info = view.info;
  main.replaceChildren(
    h('div', { class: 'dash-head' }, h('h1', {}, 'Settings'), h('p', { class: 'muted' }, 'How your stories are signed, linked and shown.')),
    group('About you', [
      field('site_name', 'Shown in Studio and in browser tabs.'),
      field('author', 'The byline on new stories, and the name in the menu.'),
      field('avatar', 'A square photo, used in the menu and on the homepage.', { placeholder: 'https://static.lifeofpablo.com/pabs-cropped.jpg' }),
      field('lang', 'The language code for your pages, like en or es.', { placeholder: 'en' }),
    ]),
    group('Menu and links', [
      field('home', 'Where your name and photo in the menu link to.', { placeholder: 'https://lifeofpablo.com/' }),
      h('div', { class: 'field' }, h('label', {}, 'Menu links'), navBox, h('p', { class: 'field-help' }, 'Shown at the top of every story and the homepage. Up to 8.')),
      field('webmention', 'Where replies and mentions of your stories go. Leave empty to turn it off.', { placeholder: 'https://indieauth.lifeofpablo.com/webmention.php' }),
    ]),
    h('div', { class: 'settings-save' }, saveBtn),
    group('Published stories', [
      h('p', { class: 'small' }, 'Menu links, your name and the webmention address are written into each page when it’s published. After changing them, republish to update every live story.'),
      h('button', { type: 'button', class: 'btn', onclick: (e) => republishAll(e.currentTarget) }, 'Republish all stories'),
    ]),
    group('API keys for Live data', [
      h('p', { class: 'small' }, 'For APIs that need a key. Studio keeps keys on the server and adds them when it fetches; they never appear in a story or reach your browser again. Each key only goes to the host you enter.'),
      secretsBox(),
    ]),
    group('How Studio is set up', [
      h('dl', { class: 'facts' },
        h('dt', {}, 'Stories live at'), h('dd', {}, h('a', { href: info.siteUrl, target: '_blank', rel: 'noopener' }, info.siteUrl)),
        h('dt', {}, 'Sign-in'), h('dd', {}, info.signIn.join(' and ') || 'None set up'),
        info.who && info.who !== 'password' ? [h('dt', {}, 'Signed in as'), h('dd', {}, info.who)] : null,
        h('dt', {}, 'Uploads go to'), h('dd', {}, info.media),
        h('dt', {}, 'Largest upload'), h('dd', {}, info.maxUploadMb + ' MB')),
      h('p', { class: 'field-help' }, 'These come from the server’s STUDIO_ settings (see studio/README.md).'),
    ]));
}

/* API keys: listed by name; the key itself is write-only. */
function secretsBox() {
  const box = h('div', { class: 'secrets' }, h('p', { class: 'muted small' }, 'Loading…'));
  const draw = (list) => {
    S.secrets = list;
    const mode = h('select', { name: 'mode', 'aria-label': 'How the API wants the key', onchange: (e) => { const q = e.target.value === 'query'; form.elements.field.placeholder = q ? 'api_key' : 'Authorization'; form.elements.format.hidden = q; } },
      h('option', { value: 'header' }, 'In a header'), h('option', { value: 'query' }, 'In the address (?api_key=…)'));
    const form = h('form', { class: 'secret-form', onsubmit: async (e) => {
      e.preventDefault();
      const f = e.target.elements;
      try { draw((await api.post('secret_add', { name: f.name.value, host: f.host.value, mode: f.mode.value, field: f.field.value, format: f.format.value, value: f.value.value })).secrets); toast('Key saved.', 'ok'); }
      catch (err) { toast(err.message, 'error', 7000); }
    } },
      h('div', { class: 'secret-grid' },
        h('input', { name: 'name', placeholder: 'Name, like OpenWeather', 'aria-label': 'Key name', required: true }),
        h('input', { name: 'host', placeholder: 'API host, like api.openweathermap.org', 'aria-label': 'API host', required: true, autocapitalize: 'off', spellcheck: 'false' }),
        mode,
        h('input', { name: 'field', placeholder: 'Authorization', 'aria-label': 'Header or parameter name', required: true, autocapitalize: 'off', spellcheck: 'false' }),
        h('input', { name: 'format', value: 'Bearer {key}', 'aria-label': 'Header value, with {key} where the key goes', title: 'Header value, with {key} where the key goes', autocapitalize: 'off', spellcheck: 'false' }),
        h('input', { name: 'value', type: 'password', placeholder: 'The key', 'aria-label': 'The key', required: true, autocomplete: 'off' })),
      h('button', { type: 'submit', class: 'btn small primary' }, 'Save key'));
    box.replaceChildren(
      list.length ? h('ul', { class: 'secret-list' }, list.map((k) => h('li', {},
        h('div', {}, h('strong', {}, k.name), h('span', { class: 'muted small' }, ` · ${k.host} · ${k.mode === 'query' ? `?${k.field}=` : `${k.field} header`} · ${k.hint}`)),
        h('button', { type: 'button', class: 'btn small ghost danger-text', onclick: async () => {
          if (!(await confirmDialog('Delete this key?', `Live data blocks using “${k.name}” will keep their saved data, but won't update until you choose another key.`))) return;
          try { draw((await api.post('secret_delete', { id: k.id })).secrets); } catch (err) { toast(err.message, 'error'); }
        } }, 'Delete')))) : h('p', { class: 'muted small' }, 'No keys yet.'),
      form);
  };
  api.get('secrets').then((r) => draw(r.secrets)).catch((err) => box.replaceChildren(h('p', { class: 'bad' }, err.message)));
  return box;
}

/** Rebuilds every live story whose draft matches what's published, with the current settings. */
async function republishAll(btn) {
  if (btn) btn.disabled = true;
  const t = toast('Republishing…', '', 0);
  let done = 0; const skipped = [];
  try {
    const { posts } = await api.get('list');
    const live = posts.filter((p) => p.published);
    for (const p of live) {
      if (p.published.rev !== p.rev) { skipped.push(p.title || 'Untitled'); continue; }
      t.el.textContent = `Republishing ${done + 1} of ${live.length}…`;
      const { post } = await api.get('get', { id: p.id });
      await api.post('publish', { id: post.id, rev: post.rev, html: renderPage(post, S.site, { mode: 'publish' }) });
      done++;
    }
    toast(`Republished ${done} ${done === 1 ? 'story' : 'stories'}.` + (skipped.length ? ` Skipped ${skipped.length} with unpublished changes: ${skipped.join(', ')}.` : ''), 'ok', 9000);
  } catch (err) { toast(err.message, 'error', 7000); }
  finally { t.close(); if (btn) btn.disabled = false; }
}

async function newStory() {
  const pick = await dialog({
    title: 'Start a new story', wide: true,
    body: (done) => h('div', { class: 'templates' }, Object.entries(TEMPLATES).map(([key, t]) => {
      const th = THEMES[t.theme];
      return h('button', { type: 'button', class: 'template', onclick: () => done(key) },
        h('span', { class: 'template-swatch', style: `background:${th.bg};color:${th.fg};border-color:${th.accent}` }, h('b', { style: `color:${th.accent}` }, 'Aa'), h('i', {}, th.label)),
        h('strong', {}, t.label), h('span', { class: 'muted small' }, t.desc));
    })),
  });
  if (!pick) return;
  const t = TEMPLATES[pick];
  const { post } = await api.post('create', { post: { title: 'Untitled story', description: '', kicker: '', date: today(), author: S.site.author, theme: { preset: t.theme, ...THEMES[t.theme] }, ...(t.options || {}), blocks: t.blocks() } });
  location.hash = '#/edit/' + post.id;
}

/* ---------- Editor shell ---------- */
async function openEditor(id) {
  const { post } = await api.get('get', { id });
  Object.assign(S, { post, rev: post.rev, sel: null, hist: [], fut: [], saveState: 'saved', tab: S.tab === 'post' ? 'add' : S.tab, restoreScroll: null });
  post.theme ||= { preset: 'journal', ...THEMES.journal };
  post.blocks ||= [];
  document.title = (post.title || 'Untitled') + ' · Studio';

  S.frame = h('iframe', { class: 'frame', title: 'Story canvas', onload: onFrameLoad });
  app.replaceChildren(h('div', { class: 'ed device-' + S.device },
    h('header', { class: 'ed-top' },
      h('a', { class: 'icon-btn', href: '#/', title: 'All stories', 'aria-label': 'All stories' }, svg(IC.back, 18)),
      h('input', { id: 'top-title', class: 'top-title', value: post.title, 'aria-label': 'Story title', placeholder: 'Untitled story', oninput: (e) => setMeta('title', e.target.value) }),
      h('span', { id: 'save-state', class: 'save-state' }),
      h('div', { class: 'grow' }),
      h('div', { class: 'seg', role: 'group', 'aria-label': 'Undo and redo' }, btnIcon('undo', 'Undo (⌘Z)', undo, { id: 'undo' }), btnIcon('redo', 'Redo (⇧⌘Z)', redo, { id: 'redo' })),
      h('div', { class: 'seg', role: 'group', 'aria-label': 'Screen size' }, ['desktop', 'tablet', 'phone'].map((d) => btnIcon(d, d[0].toUpperCase() + d.slice(1), () => setDevice(d), { 'data-device': d, 'aria-pressed': String(S.device === d) }))),
      h('button', { class: 'btn ghost', type: 'button', onclick: preview }, svg(IC.eye), 'Preview'),
      h('button', { id: 'unpublish', class: 'btn ghost danger-text', type: 'button', onclick: () => unpublish(), hidden: !post.published }, 'Unpublish'),
      h('button', { id: 'publish', class: 'btn primary', type: 'button', onclick: publish }, 'Publish')),
    h('aside', { class: 'ed-left sheet', 'aria-label': 'Blocks and story settings' },
      sheetHead('left'),
      h('div', { class: 'tabs', role: 'tablist' }, [['add', 'Add'], ['layers', 'Layers'], ['post', 'Story']].map(([k, l]) => h('button', { type: 'button', role: 'tab', 'data-tab': k, 'aria-selected': String(S.tab === k), onclick: () => setTab(k) }, l))),
      h('div', { id: 'left', class: 'panel' })),
    h('main', { class: 'ed-canvas', onclick: (e) => { if (e.target.classList.contains('ed-canvas') || e.target.classList.contains('frame-wrap')) select(null); } }, h('div', { class: 'frame-wrap' }, S.frame)),
    h('aside', { class: 'ed-right sheet', 'aria-label': 'Block settings' }, sheetHead('right'), h('div', { id: 'inspector', class: 'panel' })),
    h('div', { class: 'ed-scrim', onclick: closeSheet }),
    h('nav', { class: 'ed-bar', 'aria-label': 'Editor' },
      [['add', 'Add', IC.plus], ['layers', 'Layers', '<path d="m12 3 9 5-9 5-9-5 9-5z"/><path d="m3 13 9 5 9-5"/>'], ['edit', 'Edit', '<path d="M4 20h4L19 9l-4-4L4 16v4z"/><path d="m14 6 4 4"/>'], ['post', 'Story', '<path d="M5 4h10l4 4v12H5z"/><path d="M9 12h6M9 16h6"/>']].map(([k, label, d]) =>
        h('button', { type: 'button', 'data-sheet': k, 'aria-pressed': 'false', onclick: () => (S.sheet === k ? closeSheet() : openSheet(k)) }, svg(d, 20), h('span', {}, label))),
      h('button', { type: 'button', onclick: preview }, svg(IC.eye, 20), h('span', {}, 'Preview')))));
  S.sheet = null;

  renderLeft(); renderInspector(); showSave(); updatePublishBtn(); updateHistoryBtns();
  mount();
}

const SHEET_TITLES = { add: 'Add a block', layers: 'Layers', post: 'Story settings', edit: 'Edit block' };
function sheetHead(side) {
  return h('div', { class: 'sheet-head' },
    h('span', { class: 'sheet-grab', 'aria-hidden': 'true' }),
    h('h2', { class: 'sheet-title', 'data-side': side }),
    btnIcon('x', 'Close', closeSheet));
}
/** On phones, shows one panel as a sheet: add, layers or post (the left panel's tabs), or edit (the inspector). */
function openSheet(k) {
  if (!phone.matches) { if (k !== 'edit') setTab(k); return; }
  if (k !== 'edit') setTab(k);
  S.sheet = k;
  const ed = $('.ed');
  if (ed) ed.dataset.sheet = k;
  $$('.sheet-title').forEach((t) => { t.textContent = t.dataset.side === 'right' ? SHEET_TITLES.edit : SHEET_TITLES[S.tab]; });
  $$('.ed-bar [data-sheet]').forEach((b) => b.setAttribute('aria-pressed', String(b.dataset.sheet === k)));
  // Room under the page, so even the last block can scroll up above the sheet.
  S.fdoc?.documentElement.classList.toggle('ed-sheet-pad', k === 'edit');
  if (k === 'edit' && S.sel) setTimeout(() => scrollFrameTo(S.sel), 60);
}
function closeSheet() {
  S.sheet = null;
  S.fdoc?.documentElement.classList.remove('ed-sheet-pad');
  const ed = $('.ed');
  if (ed) ed.dataset.sheet = '';
  $$('.ed-bar [data-sheet]').forEach((b) => b.setAttribute('aria-pressed', 'false'));
}
phone.addEventListener('change', () => { if (!phone.matches) closeSheet(); });

function setTab(k) { S.tab = k; renderLeft(); }
function setDevice(d) {
  S.device = d;
  $('.ed').className = 'ed device-' + d;
  $$('[data-device]').forEach((b) => b.setAttribute('aria-pressed', String(b.dataset.device === d)));
}

/* ---------- Canvas ---------- */
const FRAME_CSS = `
[data-bid]{position:relative}
[data-bid]::after{content:'';position:absolute;inset:0;pointer-events:none;border:2px solid transparent;z-index:60;transition:border-color .12s}
[data-bid]:hover::after{border-color:rgba(64,120,255,.45)}
[data-bid].ed-sel::after{border-color:#4078ff}
.s-b-aside{height:auto!important}
.ed-tools{position:absolute;top:10px;right:10px;z-index:70;display:flex;align-items:center;gap:2px;padding:3px;background:#17181c;color:#fff;border-radius:8px;box-shadow:0 4px 18px rgba(0,0,0,.3);font:500 12px/1 -apple-system,system-ui,sans-serif}
.ed-tools .ed-name{padding:0 8px 0 6px;opacity:.75;letter-spacing:.02em;white-space:nowrap}
.ed-tools button{all:unset;display:grid;place-items:center;width:28px;height:28px;border-radius:6px;cursor:pointer}
.ed-tools button:hover,.ed-tools button:focus-visible{background:rgba(255,255,255,.14)}
.ed-tools [data-ed=drag]{cursor:grab}
.ed-drop{position:absolute;left:12px;right:12px;height:4px;margin-top:-2px;border-radius:4px;background:#4078ff;box-shadow:0 0 0 3px rgba(64,120,255,.25);z-index:100;pointer-events:none}
.ed-empty{margin:40px auto;max-width:640px;padding:70px 24px;border:2px dashed rgba(127,127,127,.4);border-radius:12px;text-align:center;font:500 15px/1.5 -apple-system,system-ui,sans-serif;opacity:.7}
.is-dragging [data-bid]::after{border-color:transparent!important}
.ed-sheet-pad body{padding-bottom:62vh}
@media (pointer:coarse){.ed-tools{top:8px;right:8px;gap:4px;padding:4px}.ed-tools button{width:40px;height:40px}.ed-tools [data-ed=drag],.ed-tools .ed-name{display:none}[data-bid]:hover::after{border-color:transparent}[data-bid].ed-sel::after{border-color:#4078ff}}
`;
const toolIcon = (d) => `<svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">${d}</svg>`;

function editCtx() { return { mode: 'edit', base: BASE }; }

function mount() {
  S.restoreScroll = S.frame.contentWindow?.scrollY || S.restoreScroll || 0;
  S.frame.srcdoc = renderPage(S.post, S.site, { mode: 'edit', base: BASE });
}
function mountSoon() { clearTimeout(S.mountTimer); S.mountTimer = setTimeout(mount, 350); }

function onFrameLoad() {
  const doc = S.frame.contentDocument;
  if (!doc?.body) return;
  S.fdoc = doc;
  doc.head.append(Object.assign(doc.createElement('style'), { textContent: FRAME_CSS }));
  if (S.sheet === 'edit') doc.documentElement.classList.add('ed-sheet-pad');
  doc.addEventListener('click', onFrameClick, true);
  doc.addEventListener('dblclick', (e) => { if (e.target.closest('[data-bid]')) setTimeout(() => $('#inspector .field input, #inspector .field textarea')?.focus(), 0); });
  doc.addEventListener('dragstart', onFrameDragStart);
  doc.addEventListener('dragover', onFrameDragOver);
  doc.addEventListener('dragleave', (e) => { if (!e.relatedTarget) hideDrop(); });
  doc.addEventListener('drop', onFrameDrop);
  doc.addEventListener('dragend', endDrag);
  doc.addEventListener('keydown', onKey);
  doc.addEventListener('submit', (e) => e.preventDefault(), true);
  ensureEmpty();
  markSelection();
  if (S.restoreScroll) { S.frame.contentWindow.scrollTo(0, S.restoreScroll); S.restoreScroll = null; }
}

function ensureEmpty() {
  const story = S.fdoc?.querySelector('.s-story');
  if (!story) return;
  story.querySelector('.ed-empty')?.remove();
  if (!S.post.blocks.length) story.append(Object.assign(S.fdoc.createElement('div'), { className: 'ed-empty', textContent: 'Drag a block here from the left, or click one to add it.' }));
}

function rebuildStory() {
  const doc = S.fdoc;
  if (!doc) return;
  const needMasthead = S.post.blocks[0]?.type !== 'hero';
  if (needMasthead !== !!doc.querySelector('.s-masthead')) return mount();
  const story = doc.querySelector('.s-story');
  story.innerHTML = renderBlocks(S.post.blocks, editCtx());
  ensureEmpty();
  S.frame.contentWindow.Story?.init(story);
  markSelection();
}

function patchBlock(id, now = false) {
  clearTimeout(S.patchTimers[id]);
  const run = () => {
    const doc = S.fdoc, block = findBlock(id);
    const el = doc?.querySelector(`[data-bid="${CSS.escape(id)}"]`);
    if (!el || !block) return rebuildStory();
    const tpl = doc.createElement('template');
    tpl.innerHTML = renderBlock(block, editCtx());
    const node = tpl.content.firstElementChild;
    el.replaceWith(node);
    S.frame.contentWindow.Story?.init(node);
    markSelection();
  };
  now ? run() : (S.patchTimers[id] = setTimeout(run, 120));
}

function markSelection() {
  const doc = S.fdoc;
  if (!doc) return;
  doc.querySelectorAll('.ed-sel').forEach((el) => el.classList.remove('ed-sel'));
  doc.querySelectorAll('.ed-tools').forEach((el) => el.remove());
  if (!S.sel) return;
  const el = doc.querySelector(`[data-bid="${CSS.escape(S.sel)}"]`);
  if (!el) return;
  el.classList.add('ed-sel');
  const b = findBlock(S.sel);
  const tools = doc.createElement('div');
  tools.className = 'ed-tools';
  tools.innerHTML = `<button data-ed="drag" draggable="true" title="Drag to move">${toolIcon(IC.grip)}</button><span class="ed-name"></span>`
    + `<button data-ed="up" title="Move up (⌥↑)">${toolIcon(IC.up)}</button><button data-ed="down" title="Move down (⌥↓)">${toolIcon(IC.down)}</button>`
    + `<button data-ed="dup" title="Duplicate (⌘D)">${toolIcon(IC.copy)}</button><button data-ed="del" title="Delete (⌫)">${toolIcon(IC.trash)}</button>`;
  tools.querySelector('.ed-name').textContent = BLOCKS[b?.type]?.label || '';
  el.append(tools);
}

function onFrameClick(e) {
  const tool = e.target.closest('[data-ed]');
  if (tool) {
    e.preventDefault(); e.stopPropagation();
    const id = S.sel;
    ({ up: () => moveBy(id, -1), down: () => moveBy(id, 1), dup: () => duplicateBlock(id), del: () => removeBlock(id) })[tool.dataset.ed]?.();
    return;
  }
  if (e.target.closest('a')) e.preventDefault();
  const b = e.target.closest('[data-bid]');
  select(b ? b.dataset.bid : null);
  if (phone.matches) (b ? openSheet('edit') : closeSheet());
}

function scrollFrameTo(id) {
  const el = S.fdoc?.querySelector(`[data-bid="${CSS.escape(id)}"]`);
  if (!el) return;
  const r = el.getBoundingClientRect();
  // On phones the edit sheet covers the lower part of the page, so only the top ~40% is visible.
  const vh = S.frame.contentWindow.innerHeight * (phone.matches && S.sheet === 'edit' ? 0.4 : 1);
  if (r.top < 0 || r.top > vh - 80) S.frame.contentWindow.scrollTo({ top: S.frame.contentWindow.scrollY + r.top - (phone.matches ? 12 : 40), behavior: 'smooth' });
}

/* ---------- Drag and drop ---------- */
const hasFiles = (e) => e.dataTransfer?.types?.includes('Files');

function startDrag(e, drag) {
  S.drag = drag;
  e.dataTransfer.effectAllowed = drag.kind === 'new' ? 'copy' : 'move';
  e.dataTransfer.setData('text/plain', drag.type || drag.id);
  S.fdoc?.documentElement.classList.add('is-dragging');
  document.body.classList.add('is-dragging');
}
function endDrag() {
  S.drag = null;
  hideDrop();
  S.fdoc?.documentElement.classList.remove('is-dragging');
  document.body.classList.remove('is-dragging');
  $$('.layer.drop-before, .layers.drop-end').forEach((el) => el.classList.remove('drop-before', 'drop-end'));
}
document.addEventListener('dragend', endDrag);

function onFrameDragStart(e) {
  if (e.target.closest?.('[data-ed="drag"]') && S.sel) {
    startDrag(e, { kind: 'move', id: S.sel });
    const el = S.fdoc.querySelector(`[data-bid="${CSS.escape(S.sel)}"]`);
    if (el && e.dataTransfer.setDragImage) e.dataTransfer.setDragImage(e.target, 14, 14);
  } else if (!hasFiles(e)) {
    e.preventDefault(); // Don't drag images and links out of the canvas.
  }
}

function dropSpot(y) {
  const doc = S.fdoc;
  const els = [...doc.querySelectorAll('.s-story > [data-bid]')];
  for (let i = 0; i < els.length; i++) {
    const r = els[i].getBoundingClientRect();
    if (y < r.top + Math.min(r.height / 2, 300)) return { index: i, y: r.top };
  }
  const last = els.at(-1), story = doc.querySelector('.s-story');
  return { index: els.length, y: last ? last.getBoundingClientRect().bottom : story.getBoundingClientRect().top + 20 };
}

function onFrameDragOver(e) {
  if (!S.drag && !hasFiles(e)) return;
  e.preventDefault();
  e.dataTransfer.dropEffect = S.drag?.kind === 'move' ? 'move' : 'copy';
  const doc = S.fdoc, win = S.frame.contentWindow;
  const { y } = dropSpot(e.clientY);
  let line = doc.querySelector('.ed-drop');
  if (!line) { line = doc.createElement('div'); line.className = 'ed-drop'; doc.body.append(line); }
  line.style.top = y + win.scrollY + 'px';
  if (e.clientY < 70) win.scrollBy(0, -18);
  else if (e.clientY > win.innerHeight - 70) win.scrollBy(0, 18);
}
function hideDrop() { S.fdoc?.querySelectorAll('.ed-drop').forEach((el) => el.remove()); }

function onFrameDrop(e) {
  if (!S.drag && !hasFiles(e)) return;
  e.preventDefault();
  const { index } = dropSpot(e.clientY);
  dropAt(e, index);
}

function dropAt(e, index) {
  const drag = S.drag;
  endDrag();
  if (hasFiles(e) && e.dataTransfer.files.length) return addFiles([...e.dataTransfer.files], index);
  if (!drag) return;
  if (drag.kind === 'new') insertBlock(newBlock(drag.type), index);
  else moveBlock(drag.id, index);
}

async function addFiles(files, index) {
  const kinds = files.map((f) => (f.type.startsWith('image/') ? 'image' : f.type.startsWith('video/') ? 'video' : f.type.startsWith('audio/') ? 'audio' : null));
  if (kinds.some((k) => !k)) return toast('Drop photos, videos or audio files.', 'error');
  const t = toast(`Uploading ${files.length} file${files.length > 1 ? 's' : ''}…`, '', 0);
  try {
    const done = [];
    for (const [n, f] of files.entries()) {
      done.push(await api.upload(f, (p) => { t.el.textContent = `Uploading ${n + 1} of ${files.length}… ${Math.round(p * 100)}%`; }));
    }
    t.close();
    const images = done.filter((m) => m.kind === 'image');
    const blocks = [];
    if (images.length > 1) blocks.push(mk('gallery', { items: images.map((m) => ({ src: m.url, alt: '', caption: '' })), columns: images.length === 2 ? '2' : images.length === 4 ? '2' : '3' }));
    else if (images.length === 1) blocks.push(mk('image', { src: images[0].url }));
    done.filter((m) => m.kind === 'video').forEach((m) => blocks.push(mk('video', { src: m.url })));
    done.filter((m) => m.kind === 'audio').forEach((m) => blocks.push(mk('audio', { src: m.url, title: 'Listen' })));
    commit();
    S.post.blocks.splice(index, 0, ...blocks);
    afterStructure(blocks[0]?.id);
    toast(images.length ? 'Added. Remember to write alt text for each photo.' : 'Added.', 'ok');
  } catch (err) { t.close(); toast(err.message, 'error'); }
}

/* ---------- Changes and history ---------- */
const findBlock = (id) => S.post.blocks.find((b) => b.id === id);
const indexOf = (id) => S.post.blocks.findIndex((b) => b.id === id);

function commit(key = null) {
  const now = Date.now();
  if (!(key && key === S.lastKey && now - S.lastAt < 1200)) {
    S.hist.push(JSON.stringify(S.post));
    if (S.hist.length > 200) S.hist.shift();
    S.fut = [];
  }
  S.lastKey = key; S.lastAt = now;
  markDirty();
  updateHistoryBtns();
}

function afterStructure(selectId) {
  rebuildStory();
  if (selectId !== undefined) select(selectId, true);
  else { renderLayersIfOpen(); renderInspector(); }
}

function insertBlock(block, index = S.post.blocks.length) {
  commit();
  S.post.blocks.splice(index, 0, block);
  afterStructure(block.id);
}
function moveBlock(id, to) {
  const from = indexOf(id);
  if (from < 0) return;
  if (to > from) to--;
  if (to === from) return;
  commit();
  const [b] = S.post.blocks.splice(from, 1);
  S.post.blocks.splice(to, 0, b);
  afterStructure(id);
}
const moveBy = (id, d) => { const i = indexOf(id); if (i < 0) return; const to = i + d; if (to < 0 || to >= S.post.blocks.length) return; moveBlock(id, d > 0 ? to + 1 : to); };
function duplicateBlock(id) {
  const i = indexOf(id);
  if (i < 0) return;
  const copy = clone(S.post.blocks[i]);
  copy.id = newBlock(copy.type).id;
  insertBlock(copy, i + 1);
}
function removeBlock(id) {
  const i = indexOf(id);
  if (i < 0) return;
  commit();
  const [gone] = S.post.blocks.splice(i, 1);
  const next = S.post.blocks[i] || S.post.blocks[i - 1];
  afterStructure(next ? next.id : null);
  const t = toast(h('span', {}, `${BLOCKS[gone.type]?.label || 'Block'} deleted. `, h('a', { href: '#', onclick: (e) => { e.preventDefault(); undo(); t.close(); } }, 'Undo')), '', 6000);
}

function getPath(obj, path) { return path.reduce((o, k) => (o == null ? o : o[k]), obj); }
function setPath(obj, path, value) {
  const last = path.at(-1);
  const parent = path.slice(0, -1).reduce((o, k) => (o[k] ??= typeof k === 'number' ? {} : {}), obj);
  parent[last] = value;
}

function setProp(id, path, value, { structural = false } = {}) {
  const b = findBlock(id);
  if (!b) return;
  commit(structural ? null : `p:${id}:${path.join('.')}`);
  setPath(b.props, path, value);
  patchBlock(id, structural);
  updateLayerRow(id);
  if (structural) renderInspector();
}
function setStyle(id, key, value) {
  const b = findBlock(id);
  if (!b) return;
  commit(`s:${id}:${key}`);
  b.style[key] = value;
  patchBlock(id);
}
function setMeta(key, value) {
  commit(`m:${key}`);
  S.post[key] = value;
  if (key === 'title') {
    document.title = (value || 'Untitled') + ' · Studio';
    const top = $('#top-title'); if (top && top !== document.activeElement) top.value = value;
    const side = $('#f-title'); if (side && side !== document.activeElement) side.value = value;
  }
  if (key === 'theme') { const st = S.fdoc?.getElementById('s-theme'); if (st) st.textContent = themeCss(value); }
  if (key === 'css') { const st = S.fdoc?.getElementById('s-custom'); if (st) st.textContent = safeCss(value); }
  if ((['title', 'description', 'kicker'].includes(key) && S.post.blocks[0]?.type !== 'hero') || ['hideNav', 'hideFooter'].includes(key)) mountSoon();
}

function undo() { step(S.hist, S.fut); }
function redo() { step(S.fut, S.hist); }
function step(from, to) {
  if (!from.length) return;
  to.push(JSON.stringify(S.post));
  S.post = JSON.parse(from.pop());
  S.lastKey = null;
  if (S.sel && !findBlock(S.sel)) S.sel = null;
  mount();
  renderLeft(); renderInspector(); updateHistoryBtns();
  $('#top-title').value = S.post.title || '';
  markDirty();
}
function updateHistoryBtns() {
  const u = $('#undo'), r = $('#redo');
  if (u) u.disabled = !S.hist.length;
  if (r) r.disabled = !S.fut.length;
}

/* ---------- Selection ---------- */
function select(id, scroll = false) {
  S.sel = id;
  markSelection();
  renderInspector();
  $$('.layer').forEach((el) => el.classList.toggle('is-sel', el.dataset.id === id));
  if (S.tab === 'layers') renderLeft();
  if (id && scroll) scrollFrameTo(id);
}

/* ---------- Saving ---------- */
function markDirty() {
  S.saveState = 'dirty';
  showSave();
  updatePublishBtn();
  clearTimeout(S.saveTimer);
  S.saveTimer = setTimeout(save, 1200);
}
function showSave() {
  const el = $('#save-state');
  if (!el) return;
  const text = { saved: 'Saved', dirty: 'Unsaved changes', saving: 'Saving…', error: 'Not saved, retrying' }[S.saveState];
  el.textContent = text;
  el.className = 'save-state ' + S.saveState;
}
function save() {
  clearTimeout(S.saveTimer);
  if (S.saving) { S.savePending = true; return S.saving; }
  if (!S.post || (S.saveState !== 'dirty' && S.saveState !== 'error')) return Promise.resolve();
  const post = clone(S.post);
  post.thumb = post.cover || firstImage(post);
  const id = post.id;
  S.saveState = 'saving'; showSave();
  S.saving = (async () => {
    try {
      const r = await api.post('save', { post, rev: S.rev });
      if (S.post?.id !== id) return;
      S.rev = r.rev; S.post.rev = r.rev; S.post.updated = r.updated;
      if (S.saveState === 'saving') S.saveState = 'saved';
    } catch (err) {
      if (err.status === 409) { S.saveState = 'error'; conflict(err.data.post); }
      else { S.saveState = 'error'; S.saveTimer = setTimeout(save, 5000); toast(err.message, 'error'); }
    } finally {
      S.saving = null; showSave(); updatePublishBtn();
      if (S.savePending) { S.savePending = false; if (S.saveState === 'dirty') save(); }
    }
  })();
  return S.saving;
}
async function flush() {
  for (let n = 0; n < 4 && S.post && S.saveState !== 'saved'; n++) {
    if (S.saving) await S.saving;
    else if (S.saveState === 'dirty' || S.saveState === 'error') await save();
    if (S.saveState === 'error') return false;
  }
  return !S.post || S.saveState === 'saved';
}
async function conflict(server) {
  clearTimeout(S.saveTimer);
  const choice = await dialog({
    title: 'This story changed somewhere else',
    body: h('p', {}, 'It was saved from another tab or window after you opened it here. Which version do you want to keep?'),
    actions: [{ label: 'Load the other version', value: 'theirs' }, { label: 'Keep mine', value: 'mine', kind: 'primary' }],
  });
  if (choice === 'theirs') {
    S.post = server; S.rev = server.rev; S.hist = []; S.fut = []; S.sel = null; S.saveState = 'saved';
    mount(); renderLeft(); renderInspector(); showSave(); updateHistoryBtns(); $('#top-title').value = server.title || '';
  } else {
    S.rev = server.rev; S.post.published = server.published; S.saveState = 'dirty'; save();
  }
}

/* ---------- Publishing ---------- */
function updatePublishBtn() {
  const b = $('#publish');
  if (!b || !S.post) return;
  const p = S.post.published;
  const synced = p && p.rev === S.rev && S.saveState === 'saved';
  b.replaceChildren(...(synced ? [svg(IC.check), 'Published'] : [p ? 'Publish changes' : 'Publish']));
  b.classList.toggle('is-live', !!synced);
  const off = $('#unpublish');
  if (off) off.hidden = !p;
}
async function publish() {
  if (S.post.published && S.post.published.rev === S.rev && S.saveState === 'saved') return publishedMenu();
  return publishNow();
}
/** Photos readers would miss without a description: [{ id, path, src, label }]. Cover photos are decoration, so they're skipped. */
function photosWithoutAlt() {
  const out = [];
  const check = (b, path, src, alt, label) => { if (src && !String(alt || '').trim()) out.push({ id: b.id, path, src, label }); };
  for (const b of S.post.blocks) {
    const p = b.props || {};
    if (b.type === 'image' || b.type === 'mediatext') check(b, ['alt'], p.src, p.alt, BLOCKS[b.type].label);
    if (b.type === 'gallery') (p.items || []).forEach((it, i) => check(b, ['items', i, 'alt'], it.src, it.alt, `Gallery, photo ${i + 1}`));
    if (b.type === 'scrolly') (p.steps || []).forEach((st, i) => check(b, ['steps', i, 'alt'], st.image, st.alt, `Scrollytelling, step ${i + 1}`));
  }
  return out;
}

/** Offers to describe photos before publishing. Resolves false to stop publishing. */
async function describePhotos() {
  const missing = photosWithoutAlt();
  if (!missing.length) return true;
  const values = missing.map(() => '');
  const r = await dialog({
    title: missing.length === 1 ? 'One photo has no description' : `${missing.length} photos have no description`, wide: true,
    body: h('div', { class: 'alt-check' },
      h('p', { class: 'small' }, 'People using screen readers hear this instead of seeing the photo, and it shows if a photo fails to load. Say what matters in it, in a sentence.'),
      missing.map((m, i) => h('div', { class: 'alt-row' },
        h('img', { src: mediaUrl(m.src, BASE), alt: '', loading: 'lazy' }),
        h('div', { class: 'field' }, h('label', { for: 'alt-' + i }, m.label), h('input', { id: 'alt-' + i, placeholder: 'A red tram crossing a bridge at dusk', oninput: (e) => { values[i] = e.target.value; } }))))),
    actions: [{ label: 'Cancel', value: null }, { label: 'Publish anyway', value: 'skip', kind: 'ghost' }, { label: 'Save and publish', value: 'save', kind: 'primary' }],
  });
  if (!r) return false;
  if (r === 'save') missing.forEach((m, i) => { if (values[i].trim()) setProp(m.id, m.path, values[i].trim()); });
  if (S.sel) renderInspector();
  return true;
}

async function publishNow() {
  if (waitingForVideo()) return;
  if (!(await describePhotos())) return;
  if (!S.post.path) {
    setTab('post');
    setTimeout(() => $('#f-path')?.focus(), 50);
    return toast('Choose a web address for this story first.');
  }
  const b = $('#publish');
  b.disabled = true; b.textContent = 'Publishing…';
  try {
    await refreshLiveData();
    if (!(await flush())) throw new Error('Could not save your changes first.');
    const html = renderPage(S.post, S.site, { mode: 'publish' });
    const r = await api.post('publish', { id: S.post.id, rev: S.rev, html });
    S.post.published = r.published;
    toast(h('span', {}, 'Published. ', h('a', { href: liveUrl(r.published.path), target: '_blank', rel: 'noopener' }, 'View it')), 'ok', 7000);
    if (S.tab === 'post') renderLeft();
  } catch (err) { toast(err.message, 'error', 7000); }
  finally { b.disabled = false; updatePublishBtn(); }
}
async function publishedMenu() {
  const url = liveUrl(S.post.published.path);
  const r = await dialog({
    title: 'This story is live',
    body: h('div', {}, h('p', {}, h('a', { href: url, target: '_blank', rel: 'noopener' }, url)), h('p', { class: 'muted small' }, 'Published ' + ago(S.post.published.at) + '. Changes you make are saved as a draft until you publish again. Use Publish again after a design or template change to rebuild the page.')),
    actions: [{ label: 'Unpublish', value: 'off', kind: 'danger-text ghost' }, { label: 'Publish again', value: 'again' }, { label: 'Open', value: 'open' }, { label: 'Share…', value: 'share', kind: 'primary' }],
  });
  if (r === 'open') window.open(url, '_blank', 'noopener');
  if (r === 'copy') { await navigator.clipboard?.writeText(url); toast('Link copied.'); }
  if (r === 'off') unpublish();
  if (r === 'again') publishNow();
  if (r === 'share') shareDialog();
}
/* ---------- Visibility and sharing ---------- */
const VISIBILITY = {
  public: ['Public', 'On the homepage, in the feed and in search engines.'],
  unlisted: ['Unlisted', 'Anyone with the link can read it. It isn’t listed anywhere, and search engines are asked to skip it.'],
  private: ['Private', 'Only you, while signed in, and people you give a private link to.'],
};
const visibilityOf = (p) => (VISIBILITY[p?.visibility] ? p.visibility : 'public');

function visibilityField(p) {
  const v = visibilityOf(p);
  const live = p.published && (p.published.visibility || 'public');
  return h('div', { class: 'field' },
    h('label', {}, 'Who can see it'),
    h('div', { class: 'vis-choices', role: 'radiogroup', 'aria-label': 'Who can see it' }, Object.entries(VISIBILITY).map(([k, [label, help]]) =>
      h('button', { type: 'button', role: 'radio', 'aria-checked': String(v === k), class: 'vis-choice' + (v === k ? ' is-on' : ''), onclick: () => { setMeta('visibility', k); renderLeft(); } },
        h('strong', {}, label), h('span', {}, help)))),
    live && live !== v ? h('p', { class: 'field-help warn' }, `The live page is still ${VISIBILITY[live][0].toLowerCase()} until you publish again.`) : null);
}

/** Share a published story: copy the link, send it, and (for private stories) manage private links. */
async function shareDialog(p = S.post) {
  if (!p?.published) return toast('Publish the story first, then share it.');
  const full = p.blocks ? p : (await api.get('get', { id: p.id })).post;
  const url = liveUrl(full.published.path);
  const vis = full.published.visibility || 'public';
  const title = full.title || 'A story';
  const copy = async (text, what = 'Link') => {
    try { await navigator.clipboard.writeText(text); return toast(`${what} copied.`, 'ok'); } catch { /* try the older way */ }
    const tmp = Object.assign(document.createElement('textarea'), { value: text, readOnly: true });
    tmp.style.cssText = 'position:fixed;opacity:0;top:0;left:0';
    document.body.append(tmp); tmp.select();
    let ok = false; try { ok = document.execCommand('copy'); } catch { /* not allowed */ }
    tmp.remove();
    toast(ok ? `${what} copied.` : 'Your browser didn’t allow copying. Select the link and copy it.', ok ? 'ok' : 'error');
  };
  const keysBox = h('div', { class: 'share-keys' });
  const drawKeys = (keys) => keysBox.replaceChildren(
    ...(keys || []).map((k) => {
      const link = `${url}?key=${k.key}`;
      return h('div', { class: 'share-key' },
        h('div', {}, h('strong', {}, k.label), h('span', { class: 'muted small' }, ' · made ' + ago(k.created))),
        h('div', { class: 'share-row' },
          h('input', { value: link, readonly: true, 'aria-label': k.label + ' link', onfocus: (e) => e.target.select() }),
          h('button', { type: 'button', class: 'btn small', onclick: () => copy(link) }, 'Copy'),
          h('button', { type: 'button', class: 'btn small ghost danger-text', onclick: async () => {
            if (!(await confirmDialog('Turn off this private link?', `Anyone using “${k.label}” won’t be able to open the story any more.`, 'Turn off'))) return;
            try { drawKeys((await api.post('share_revoke', { id: full.id, key: k.key })).shareKeys); } catch (err) { toast(err.message, 'error'); }
          } }, 'Turn off')));
    }),
    h('form', { class: 'share-row', onsubmit: async (e) => {
      e.preventDefault();
      const label = e.target.elements.label.value.trim() || 'Private link';
      try { const r = await api.post('share_key', { id: full.id, label }); full.shareKeys = r.shareKeys; drawKeys(r.shareKeys); e.target.reset(); copy(`${url}?key=${r.shareKeys.at(-1).key}`, 'New private link'); }
      catch (err) { toast(err.message, 'error'); }
    } }, h('input', { name: 'label', placeholder: 'Who it’s for, like Mom or Workshop group', 'aria-label': 'Who the private link is for' }), h('button', { type: 'submit', class: 'btn small primary' }, 'Make a private link')));
  if (vis === 'private') drawKeys(full.shareKeys);
  const text = `${title} ${url}`;
  const mastodon = () => {
    const saved = localStorage.getItem('studio-mastodon') || '';
    const server = (prompt('Your Mastodon server (like mastodon.social):', saved) || '').trim().replace(/^https?:\/\//, '').replace(/\/.*$/, '');
    if (!/^[a-z0-9.-]+\.[a-z]{2,}$/i.test(server)) return;
    localStorage.setItem('studio-mastodon', server);
    window.open(`https://${server}/share?text=${encodeURIComponent(text)}`, '_blank', 'noopener');
  };
  return dialog({
    title: 'Share “' + title + '”', wide: true,
    body: h('div', { class: 'share' },
      h('p', { class: 'share-vis' }, h('span', { class: 'pill ' + (vis === 'public' ? 'live' : 'draft') }, VISIBILITY[vis][0]), ' ', VISIBILITY[vis][1]),
      vis === 'private' ? null : [
        h('div', { class: 'share-row' }, h('input', { value: url, readonly: true, 'aria-label': 'Link', onfocus: (e) => e.target.select() }), h('button', { type: 'button', class: 'btn primary', onclick: () => copy(url) }, 'Copy link')),
        h('div', { class: 'share-buttons' },
          navigator.share ? h('button', { type: 'button', class: 'btn', onclick: () => navigator.share({ title, url }).catch(() => {}) }, 'Share…') : null,
          h('a', { class: 'btn', href: `mailto:?subject=${encodeURIComponent(title)}&body=${encodeURIComponent(url)}` }, 'Email'),
          h('a', { class: 'btn', href: `https://bsky.app/intent/compose?text=${encodeURIComponent(text)}`, target: '_blank', rel: 'noopener' }, 'Bluesky'),
          h('button', { type: 'button', class: 'btn', onclick: mastodon }, 'Mastodon')),
      ],
      vis === 'private' ? [
        h('p', { class: 'small' }, 'You can open ', h('a', { href: url, target: '_blank', rel: 'noopener' }, url.replace(/^https?:\/\//, '')), ' while signed in. To let someone else read it, make a private link for them. Turn a link off any time.'),
        keysBox,
      ] : null),
    actions: [{ label: 'Done', value: true, kind: 'primary' }],
  });
}

/** Takes a story's page down. Works from the editor (no argument) or a dashboard card. */
async function unpublish(p = S.post) {
  if (!p?.published) return false;
  if (!(await confirmDialog('Unpublish this story?', `The page at /${p.published.path}/ will stop working and drop off the homepage. The story stays in Studio as a draft, so you can publish it again any time.`, 'Unpublish'))) return false;
  try {
    await api.post('unpublish', { id: p.id });
    p.published = null;
    toast('Unpublished. It\'s a draft again.');
    if (S.post && S.post.id === p.id) { S.post.published = null; updatePublishBtn(); if (S.tab === 'post') renderLeft(); }
    return true;
  } catch (err) { toast(err.message, 'error'); return false; }
}
function preview() {
  const w = window.open('', '_blank');
  if (!w) return toast('Your browser blocked the preview window. Allow pop-ups for this site.', 'error');
  w.document.open();
  w.document.write(renderPage(S.post, S.site, { mode: 'preview', base: BASE }));
  w.document.close();
}

/* ---------- Left panel: Add, Layers, Story ---------- */
function renderLeft() {
  $$('[data-tab]').forEach((t) => t.setAttribute('aria-selected', String(t.dataset.tab === S.tab)));
  const left = $('#left');
  if (!left) return;
  const scroll = left.scrollTop;
  left.replaceChildren(S.tab === 'add' ? addPanel() : S.tab === 'layers' ? layersPanel() : storyPanel());
  left.scrollTop = scroll;
}
function renderLayersIfOpen() { if (S.tab === 'layers') renderLeft(); }

function addPanel() {
  const at = () => (S.sel ? indexOf(S.sel) + 1 : S.post.blocks.length);
  return h('div', { class: 'add' },
    h('p', { class: 'hint' }, phone.matches ? 'Tap a block to add it below the one you selected.' : 'Drag a block onto the page, or click to add it below the selected one. You can also drop photos straight onto the page.'),
    GROUPS.map((g) => h('section', {},
      h('h3', { class: 'group' }, g),
      h('div', { class: 'tiles' }, Object.entries(BLOCKS).filter(([, d]) => d.group === g).map(([type, d]) =>
        h('button', { type: 'button', class: 'tile', draggable: 'true', title: d.desc, ondragstart: (e) => startDrag(e, { kind: 'new', type }), onclick: () => { insertBlock(newBlock(type), at()); if (phone.matches) openSheet('edit'); } },
          h('span', { class: 'tile-ico', html: iconFor(type) }), h('span', {}, d.label)))))));
}

function layersPanel() {
  const list = h('ol', { class: 'layers', 'aria-label': 'Blocks on the page' });
  const spot = (y) => {
    const rows = $$('.layer', list);
    for (let i = 0; i < rows.length; i++) { const r = rows[i].getBoundingClientRect(); if (y < r.top + r.height / 2) return i; }
    return rows.length;
  };
  list.addEventListener('dragover', (e) => {
    if (!S.drag && !hasFiles(e)) return;
    e.preventDefault();
    const i = spot(e.clientY), rows = $$('.layer', list);
    rows.forEach((r, n) => r.classList.toggle('drop-before', n === i));
    list.classList.toggle('drop-end', i === rows.length);
  });
  list.addEventListener('dragleave', (e) => { if (!list.contains(e.relatedTarget)) { $$('.drop-before', list).forEach((r) => r.classList.remove('drop-before')); list.classList.remove('drop-end'); } });
  list.addEventListener('drop', (e) => { if (!S.drag && !hasFiles(e)) return; e.preventDefault(); dropAt(e, spot(e.clientY)); });

  S.post.blocks.forEach((b, i) => list.append(h('li', { class: 'layer' + (b.id === S.sel ? ' is-sel' : ''), 'data-id': b.id, draggable: 'true', ondragstart: (e) => startDrag(e, { kind: 'move', id: b.id }) },
    h('span', { class: 'layer-grip' }, svg(IC.grip, 14)),
    h('button', { type: 'button', class: 'layer-main', onclick: () => { select(b.id, true); if (phone.matches) openSheet('edit'); } },
      h('span', { class: 'layer-ico', html: iconFor(b.type) }),
      h('span', { class: 'layer-text' }, h('strong', {}, BLOCKS[b.type]?.label || b.type), h('span', { class: 'layer-sum' }, blockSummary(b)))),
    h('span', { class: 'layer-acts' }, btnIcon('up', 'Move up', () => moveBy(b.id, -1), { disabled: i === 0 }), btnIcon('down', 'Move down', () => moveBy(b.id, 1), { disabled: i === S.post.blocks.length - 1 }), btnIcon('copy', 'Duplicate', () => duplicateBlock(b.id)), btnIcon('trash', 'Delete', () => removeBlock(b.id))))));
  return h('div', {}, S.post.blocks.length ? list : h('p', { class: 'hint' }, 'No blocks yet. Add some from the Add tab.'), h('p', { class: 'hint small' }, 'Drag rows to reorder. Shortcuts: ⌥↑ ⌥↓ move, ⌘D duplicate, ⌫ delete, Esc deselect.'));
}
function updateLayerRow(id) {
  const row = $(`.layer[data-id="${CSS.escape(id)}"] .layer-sum`);
  if (row) row.textContent = blockSummary(findBlock(id));
}

function storyPanel() {
  const p = S.post;
  const theme = p.theme || {};
  const setTheme = (patch) => setMeta('theme', { ...S.post.theme, ...patch });
  const pathMsg = h('p', { class: 'field-help', id: 'path-msg' });
  let pathTimer;
  const checkPath = (v) => {
    clearTimeout(pathTimer);
    if (!v) { pathMsg.textContent = 'Needed before you can publish.'; pathMsg.className = 'field-help'; return; }
    pathTimer = setTimeout(async () => {
      const r = await api.get('check_path', { path: v, id: p.id }).catch(() => null);
      if (!r || S.post?.path !== v) return;
      pathMsg.className = 'field-help ' + (r.ok ? 'ok' : 'bad');
      pathMsg.textContent = r.ok ? liveUrl(v) : r.problem;
    }, 300);
  };
  const suggested = 'blog/' + (slugify(p.title) || 'my-story');
  const pathInput = h('input', { id: 'f-path', value: p.path || '', placeholder: suggested, spellcheck: 'false', autocapitalize: 'off', oninput: (e) => { const v = e.target.value.trim().toLowerCase(); setMeta('path', v); checkPath(v); } });
  checkPath(p.path || '');

  const pub = p.published;
  return h('div', { class: 'story-panel' },
    group('About', [
      row('Title', h('input', { id: 'f-title', value: p.title || '', oninput: (e) => setMeta('title', e.target.value) })),
      row('Summary', h('textarea', { rows: 3, value: p.description || '', placeholder: 'One or two sentences for search results and link previews.', oninput: (e) => setMeta('description', e.target.value) })),
      row('Kicker', h('input', { value: p.kicker || '', placeholder: 'Shown above the title when there is no cover', oninput: (e) => setMeta('kicker', e.target.value) })),
      row('Author', h('input', { value: p.author || '', placeholder: S.site.author, oninput: (e) => setMeta('author', e.target.value) })),
      row('Date', h('input', { type: 'date', value: p.date || '', oninput: (e) => setMeta('date', e.target.value) })),
      row('Social image', mediaField({ kind: 'image' }, p.cover || '', (v) => setMeta('cover', v)), 'Shown when the link is shared. Uses the first photo if empty.'),
    ]),
    group('Web address', [
      h('div', { class: 'field' },
        h('label', { for: 'f-path' }, 'Address'),
        h('div', { class: 'path-row' }, h('span', { class: 'path-prefix' }, S.site.siteUrl.replace(/^https?:\/\//, '')), pathInput),
        pathMsg,
        !p.path ? h('button', { type: 'button', class: 'btn small', onclick: () => { pathInput.value = suggested; setMeta('path', suggested); checkPath(suggested); } }, 'Use ' + suggested) : null),
      visibilityField(p),
      (p.visibility || 'public') === 'public' ? h('div', { class: 'field toggle-field' }, h('label', { class: 'switch' }, h('input', { type: 'checkbox', checked: !p.unlisted, onchange: (e) => setMeta('unlisted', !e.target.checked) }), h('span', { class: 'track' }), h('span', {}, 'List on the homepage, feed and API')), h('p', { class: 'field-help' }, 'Turn off for pages like an about page. It stays public and searchable.')) : null,
      pub ? h('p', { class: 'small' }, 'Live at ', h('a', { href: liveUrl(pub.path), target: '_blank', rel: 'noopener' }, '/' + pub.path), ' since ' + ago(pub.at) + '. ', h('a', { href: '#', onclick: (e) => { e.preventDefault(); shareDialog(); } }, 'Share'), ' · ', h('a', { href: '#', onclick: (e) => { e.preventDefault(); unpublish(); } }, 'Unpublish')) : h('p', { class: 'muted small' }, 'Not published yet.'),
    ]),
    group('Look', [
      h('div', { class: 'themes' }, Object.entries(THEMES).map(([k, t]) => h('button', { type: 'button', class: 'theme' + (theme.preset === k ? ' is-on' : ''), style: `background:${t.bg};color:${t.fg}`, 'aria-pressed': String(theme.preset === k), onclick: () => { setTheme({ preset: k, ...t }); renderLeft(); } }, h('b', { style: `color:${t.accent}` }, 'Aa'), h('span', {}, t.label)))),
      row('Body font', selectEl(FONT_CHOICES, theme.body || 'serif', (v) => setTheme({ body: v, preset: '' }))),
      row('Heading font', selectEl(FONT_CHOICES, theme.head || 'serif', (v) => setTheme({ head: v, preset: '' }))),
      h('div', { class: 'field toggle-field' }, h('label', { class: 'switch' }, h('input', { type: 'checkbox', checked: !p.hideNav, onchange: (e) => setMeta('hideNav', !e.target.checked) }), h('span', { class: 'track' }), h('span', {}, 'Show the site menu')), h('p', { class: 'field-help' }, 'Your name and the menu links at the top.')),
      h('div', { class: 'field toggle-field' }, h('label', { class: 'switch' }, h('input', { type: 'checkbox', checked: !p.hideFooter, onchange: (e) => setMeta('hideFooter', !e.target.checked) }), h('span', { class: 'track' }), h('span', {}, 'Show the footer')), h('p', { class: 'field-help' }, 'Your name and the date at the end. Hidden, it stays in the page for IndieWeb readers.')),
      h('div', { class: 'color-trio' },
        colorField('Page', theme.bg, (v) => setTheme({ bg: v, preset: '' }), false),
        colorField('Text', theme.fg, (v) => setTheme({ fg: v, preset: '' }), false),
        colorField('Accent', theme.accent, (v) => setTheme({ accent: v, preset: '' }), false)),
    ]),
    group('Custom code', [
      row('CSS', h('textarea', { rows: 6, class: 'code', spellcheck: 'false', value: p.css || '', placeholder: '.s-hero h1 { letter-spacing: -.03em; }', oninput: (e) => setMeta('css', e.target.value) }), 'Applies to this story only, and shows up live on the canvas.'),
      row('In <head>', h('textarea', { rows: 4, class: 'code', spellcheck: 'false', value: p.headCode || '', placeholder: '<link rel="stylesheet" href="https://…">', oninput: (e) => setMeta('headCode', e.target.value) })),
      row('Before </body>', h('textarea', { rows: 5, class: 'code', spellcheck: 'false', value: p.bodyCode || '', placeholder: '<script>…</script>', oninput: (e) => setMeta('bodyCode', e.target.value) }), 'Runs in Preview and on the published page, not in the editor. Story.init(element) re-runs the built-in effects on new content.'),
    ]),
    group('History', [h('button', { type: 'button', class: 'btn small', onclick: showRevisions }, svg(IC.clock), 'Earlier versions…')]),
  );
}

async function showRevisions() {
  await flush();
  const { revisions } = await api.get('revisions', { id: S.post.id });
  const pick = await dialog({
    title: 'Earlier versions',
    body: (done) => revisions.length ? h('ul', { class: 'revs' }, revisions.map((r) => h('li', {}, h('span', {}, new Date(r.ts * 1000).toLocaleString(), h('span', { class: 'muted small' }, ` · ${r.title || 'Untitled'} · ${r.blocks} blocks`)), h('button', { type: 'button', class: 'btn small', onclick: () => done(r.ts) }, 'Restore'))))
      : h('p', { class: 'muted' }, 'Versions are kept every few minutes while you work. None yet.'),
  });
  if (!pick) return;
  const { post } = await api.get('revision', { id: S.post.id, ts: pick });
  commit();
  const keep = { id: S.post.id, rev: S.post.rev, published: S.post.published, created: S.post.created };
  S.post = { ...post, ...keep };
  S.sel = null;
  mount(); renderLeft(); renderInspector(); $('#top-title').value = S.post.title || '';
  toast('Restored. Undo brings back what you had.', 'ok');
}

/* ---------- Inspector ---------- */
function renderInspector() {
  const box = $('#inspector');
  if (!box) return;
  const scroll = box.scrollTop;
  const b = S.sel && findBlock(S.sel);
  if (!b) {
    box.replaceChildren(h('div', { class: 'inspector-empty' },
      h('h2', {}, 'Nothing selected'),
      h('p', {}, 'Click a block on the page to change its words, photos and style.'),
      h('ul', { class: 'tips' },
        h('li', {}, 'Start with a ', h('b', {}, 'Cover'), ' and a few short paragraphs. Pace matters more than effects.'),
        h('li', {}, h('b', {}, 'Scrollytelling'), ' pins a photo while text cards scroll past.'),
        h('li', {}, 'A ', h('b', {}, 'Letter'), ' or ', h('b', {}, 'Margin note'), ' keeps a story personal.'),
        h('li', {}, 'Check the ', h('b', {}, 'phone'), ' view. Most people will read it there.'))));
    return;
  }
  const def = BLOCKS[b.type];
  box.replaceChildren(
    h('header', { class: 'insp-head' },
      h('span', { class: 'insp-ico', html: iconFor(b.type) }),
      h('div', {}, h('h2', {}, def.label), h('p', { class: 'muted small' }, def.desc)),
      h('div', { class: 'grow' }),
      btnIcon('copy', 'Duplicate', () => duplicateBlock(b.id)), btnIcon('trash', 'Delete', () => removeBlock(b.id))),
    h('div', { class: 'insp-fields' }, def.fields.map((f) => buildField(f, b.props[f.key], (v, opts) => setProp(b.id, [f.key], v, opts), `${b.id}|${f.key}`, (sub, v) => setProp(b.id, [f.key, ...sub], v)))),
    h('details', { class: 'insp-style', open: S.open.has('style') ? true : null, ontoggle: (e) => (e.target.open ? S.open.add('style') : S.open.delete('style')) },
      h('summary', {}, 'Style and motion'),
      STYLE_FIELDS.map((f) => buildField(f, b.style[f.key], (v) => setStyle(b.id, f.key, v), `${b.id}|style|${f.key}`))));
  box.scrollTop = scroll;
}

/* ---------- Form fields ---------- */
function row(label, control, help) {
  const id = control.id || 'f' + Math.random().toString(36).slice(2, 8);
  if (control.matches?.('input, textarea, select')) control.id = id;
  return h('div', { class: 'field' }, h('label', { for: id }, label), control, help ? h('p', { class: 'field-help' }, help) : null);
}
function group(title, kids) { return h('section', { class: 'group-box' }, h('h3', { class: 'group' }, title), kids); }
function selectEl(options, value, onchange) {
  return h('select', { onchange: (e) => onchange(e.target.value) }, options.map(([v, l]) => h('option', { value: v, selected: String(v) === String(value) ? true : null }, l)));
}
function colorField(label, value, set, clearable = true) {
  const valid = (v) => /^#[0-9a-f]{6}$/i.test(v || '');
  const text = h('input', { class: 'hex', value: value || '', placeholder: 'Default', spellcheck: 'false', 'aria-label': label + ' hex', oninput: (e) => { const v = e.target.value.trim(); if (valid(v)) { pick.value = v; set(v); } else if (!v && clearable) set(''); } });
  const pick = h('input', { type: 'color', value: valid(value) ? value : '#ffffff', 'aria-label': label, oninput: (e) => { text.value = e.target.value; set(e.target.value); } });
  return h('div', { class: 'field color-field' }, h('label', {}, label), h('div', { class: 'color-row' }, pick, text, clearable ? btnIcon('x', 'Use default', () => { text.value = ''; set(''); }) : null));
}

function buildField(f, value, set, key, setAt) {
  const id = 'f-' + key.replace(/[^a-z0-9]/gi, '-');
  const label = h('label', { for: id }, f.label);
  const help = f.help ? h('p', { class: 'field-help' }, f.help) : f.markdown ? h('p', { class: 'field-help' }, '**bold**  *italic*  [link](https://…)  - list. Blank line = new paragraph.') : null;
  let control;
  switch (f.type) {
    case 'textarea':
      control = h('textarea', { id, rows: f.rows || 4, value: value ?? '', class: f.code ? 'code' : null, spellcheck: f.code ? 'false' : null, oninput: (e) => set(e.target.value) });
      break;
    case 'number':
      control = h('input', { id, type: 'number', value: value ?? '', step: f.step || '1', min: f.min ?? null, max: f.max ?? null, oninput: (e) => set(e.target.value === '' ? '' : Number(e.target.value)) });
      break;
    case 'select':
      control = selectEl(f.options, value, set); control.id = id;
      break;
    case 'toggle':
      return h('div', { class: 'field toggle-field' }, h('label', { class: 'switch' }, h('input', { type: 'checkbox', checked: !!value, onchange: (e) => set(e.target.checked) }), h('span', { class: 'track' }), h('span', {}, f.label)));
    case 'color':
      return colorField(f.label, value, set);
    case 'range': {
      const out = h('output', {}, String(value ?? f.min));
      control = h('div', { class: 'range-row' }, h('input', { id, type: 'range', min: f.min, max: f.max, step: f.step, value: value ?? f.min, oninput: (e) => { out.textContent = e.target.value; set(Number(e.target.value)); } }), out);
      break;
    }
    case 'media':
      control = mediaField(f, value, set);
      break;
    case 'list':
      return listField(f, value || [], set, key, setAt);
    case 'fetch':
      return liveDataField(S.sel);
    case 'secret': {
      const sel = h('select', { id, onchange: (e) => set(e.target.value) }, h('option', { value: '' }, 'None'));
      const fill = (list) => sel.replaceChildren(h('option', { value: '' }, 'None'), ...list.map((k) => h('option', { value: k.id, selected: k.id === value ? true : null }, `${k.name} (${k.host})`)));
      if (S.secrets) fill(S.secrets); else api.get('secrets').then((r) => { S.secrets = r.secrets; fill(r.secrets); }).catch(() => {});
      return h('div', { class: 'field' }, label, sel, h('p', { class: 'field-help' }, 'Add keys on the Settings page. With a key, the data updates when you publish (and overnight), never in readers’ browsers.'));
    }
    default:
      control = h('input', { id, value: value ?? '', placeholder: f.placeholder || null, oninput: (e) => set(e.target.value) });
  }
  return h('div', { class: 'field' }, label, control, help);
}

/* ---------- Live data ---------- */
/** What the data looks like, so it's clear what to put in "Where the data is" and {{fields}}. */
function describeData(p) {
  if (p.data === null || p.data === undefined) return 'Not loaded yet.';
  const at = pickPath(p.data, p.path);
  const kind = (v) => (Array.isArray(v) ? `a list of ${v.length}` : v === null ? 'empty' : typeof v === 'object' ? 'an object' : typeof v);
  const sample = Array.isArray(at) ? at.find((x) => x && typeof x === 'object') : at;
  const fields = sample && typeof sample === 'object' ? Object.keys(sample).slice(0, 12) : [];
  const top = p.data && typeof p.data === 'object' && !Array.isArray(p.data) ? Object.keys(p.data).slice(0, 12) : [];
  return [
    `Loaded ${ago(p.fetchedAt)}. ${p.path ? `“${p.path}” is` : 'The answer is'} ${at === undefined ? 'not there' : kind(at)}.`,
    fields.length ? ` Fields: ${fields.join(', ')}.` : '',
    !p.path && top.length ? ` Top level: ${top.join(', ')}.` : '',
  ].join('');
}

async function loadLiveData(id, { quiet = false } = {}) {
  const b = findBlock(id);
  if (!b || !b.props.url) { if (!quiet) toast('Paste an API address first.'); return false; }
  try {
    const r = await api.post('fetch_data', { url: b.props.url, secret: b.props.secret || '' });
    commit(null);
    b.props.data = r.data; b.props.fetchedAt = r.at;
    patchBlock(id, true);
    if (S.sel === id) renderInspector();
    if (!quiet) toast('Data loaded.', 'ok');
    return true;
  } catch (err) { toast((quiet ? 'Couldn’t update live data: ' : '') + err.message, 'error', 7000); return false; }
}

function liveDataField(id) {
  const b = findBlock(id);
  const status = h('p', { class: 'field-help live-status' }, describeData(b.props));
  return h('div', { class: 'field' }, h('label', {}, 'Data'),
    h('div', { class: 'live-row' },
      h('button', { type: 'button', class: 'btn small', onclick: async (e) => { e.target.disabled = true; e.target.textContent = 'Loading…'; await loadLiveData(id); e.target.disabled = false; e.target.textContent = 'Load data'; } }, 'Load data'),
      b.props.data != null ? h('button', { type: 'button', class: 'btn small ghost', onclick: () => dialog({ title: 'The data Studio saved', wide: true, body: h('pre', { class: 'live-json' }, JSON.stringify(b.props.data, null, 2).slice(0, 20000)), actions: [{ label: 'Close', value: true }] }) }, 'See it') : null),
    status);
}

/** Before publishing, refresh every Live data block that has an address. */
async function refreshLiveData() {
  const ids = S.post.blocks.filter((b) => b.type === 'live' && b.props.url).map((b) => b.id);
  for (const id of ids) await loadLiveData(id, { quiet: true });
}

function mediaField(f, value, set) {
  const kind = f.kind || 'image';
  const wrap = h('div', { class: 'media-field' });
  const draw = (v) => {
    const url = mediaUrl(v, BASE);
    const isImg = url && (kind === 'image' || /\.(jpe?g|png|gif|webp|avif)$/i.test(url));
    const name = v ? String(v).split('/').pop() : '';
    wrap.replaceChildren(
      h('div', { class: 'media-thumb' + (v ? '' : ' empty') }, isImg ? h('img', { src: url, alt: '' }) : v ? h('span', { class: 'small' }, name) : h('span', { class: 'small muted' }, kind === 'image' ? 'No photo' : 'Nothing yet')),
      h('div', { class: 'media-acts' },
        h('button', { type: 'button', class: 'btn small', onclick: async () => { const u = await mediaLibrary(kind); if (u != null) { set(u); draw(u); if (kind === 'video') addPosterFor(S.sel, u); } } }, v ? 'Change…' : 'Choose…'),
        v ? h('button', { type: 'button', class: 'btn small ghost', onclick: () => { set(''); draw(''); } }, 'Remove') : null),
      h('input', { class: 'media-url', value: v || '', placeholder: kind === 'video' ? 'Or paste a YouTube, Vimeo or video link' : 'Or paste a link', 'aria-label': f.label + ' link', onchange: (e) => { set(e.target.value.trim()); draw(e.target.value.trim()); } }));
  };
  draw(value);
  wrap.addEventListener('dragover', (e) => { if (hasFiles(e)) { e.preventDefault(); wrap.classList.add('drop'); } });
  wrap.addEventListener('dragleave', () => wrap.classList.remove('drop'));
  wrap.addEventListener('drop', async (e) => {
    if (!hasFiles(e)) return;
    e.preventDefault(); e.stopPropagation(); wrap.classList.remove('drop');
    const t = toast('Uploading…', '', 0);
    try { const m = await api.upload(e.dataTransfer.files[0], (p) => { t.el.textContent = `Uploading… ${Math.round(p * 100)}%`; }); set(m.url); draw(m.url); }
    catch (err) { toast(err.message, 'error'); } finally { t.close(); }
  });
  return wrap;
}

function listField(f, items, set, key, setAt) {
  const box = h('div', { class: 'field list-field' }, h('div', { class: 'list-head' }, h('label', {}, f.label), h('span', { class: 'muted small' }, items.length)));
  const change = (next) => set(next, { structural: true });
  items.forEach((item, i) => {
    const openKey = `${key}|${i}`;
    const summary = String(item.title || item.label || item.caption || item.date || item.body || item.alt || (item.value != null ? item.value : '') || '').replace(/[*_`#\[\]()]/g, '').slice(0, 40);
    box.append(h('details', { class: 'list-item', open: S.open.has(openKey) ? true : null, ontoggle: (e) => (e.target.open ? S.open.add(openKey) : S.open.delete(openKey)) },
      h('summary', {}, h('span', { class: 'list-n' }, i + 1), h('span', { class: 'list-sum' }, summary || `${f.itemLabel || 'Item'} ${i + 1}`),
        h('span', { class: 'list-acts', onclick: (e) => e.preventDefault() },
          btnIcon('up', 'Move up', () => { if (i) { const n = clone(items); [n[i - 1], n[i]] = [n[i], n[i - 1]]; change(n); } }, { disabled: i === 0 }),
          btnIcon('down', 'Move down', () => { if (i < items.length - 1) { const n = clone(items); [n[i + 1], n[i]] = [n[i], n[i + 1]]; change(n); } }, { disabled: i === items.length - 1 }),
          btnIcon('copy', 'Duplicate', () => { const n = clone(items); n.splice(i + 1, 0, clone(item)); S.open.add(`${key}|${i + 1}`); change(n); }),
          btnIcon('trash', 'Remove', () => { const n = clone(items); n.splice(i, 1); change(n); }))),
      h('div', { class: 'list-body' }, f.fields.map((sf) => buildField(sf, item[sf.key], (v) => setAt([i, sf.key], v), `${key}|${i}|${sf.key}`)))));
  });
  box.append(h('button', { type: 'button', class: 'btn small add-item', onclick: () => {
    const blank = Object.fromEntries(f.fields.map((sf) => [sf.key, sf.type === 'number' ? '' : '']));
    S.open.add(`${key}|${items.length}`);
    change([...clone(items), blank]);
  } }, svg(IC.plus), 'Add ' + (f.itemLabel || 'item').toLowerCase()));
  if (f.fields.some((sf) => sf.type === 'media' && (sf.kind || 'image') === 'image')) {
    box.append(h('button', { type: 'button', class: 'btn small ghost add-item', onclick: () => bulkAdd(f, items, change, key) }, svg(IC.upload), 'Add several photos…'));
  }
  return box;
}

async function bulkAdd(f, items, change) {
  const mediaKey = f.fields.find((sf) => sf.type === 'media').key;
  const input = h('input', { type: 'file', accept: 'image/*', multiple: true });
  input.onchange = async () => {
    const files = [...input.files];
    if (!files.length) return;
    const t = toast('Uploading…', '', 0);
    try {
      const added = [];
      for (const [n, file] of files.entries()) {
        const m = await api.upload(file, (p) => { t.el.textContent = `Uploading ${n + 1} of ${files.length}… ${Math.round(p * 100)}%`; });
        added.push({ ...Object.fromEntries(f.fields.map((sf) => [sf.key, ''])), [mediaKey]: m.url, ...(m.w && m.h ? { w: m.w, h: m.h } : {}) });
      }
      // A list with no photos yet is still the starter placeholder, so replace it.
      const keep = items.some((it) => it[mediaKey]) ? clone(items) : [];
      change([...keep, ...added]);
      toast(`Added ${added.length} photo${added.length > 1 ? 's' : ''}.`, 'ok');
    } catch (err) { toast(err.message, 'error'); } finally { t.close(); }
  };
  input.click();
}

/* ---------- Media library ---------- */
async function mediaLibrary(kind = 'image') {
  let filter = kind, items = [];
  const grid = h('div', { class: 'lib-grid' }, h('p', { class: 'muted' }, 'Loading…'));
  const status = h('p', { class: 'muted small lib-status' });
  let choose;
  const draw = () => {
    const shown = items.filter((m) => filter === 'all' || m.kind === filter);
    grid.replaceChildren(...(shown.length ? shown.map((m) => h('div', { class: 'lib-item' },
      h('button', { type: 'button', class: 'lib-pick', title: m.name, onclick: () => choose(m.url) },
        m.kind === 'image' ? h('img', { src: mediaUrl(m.url, BASE), alt: '', loading: 'lazy' }) : h('span', { class: 'lib-file' + (m.processing ? ' is-busy' : '') }, m.kind === 'video' ? '▶' : '♪', h('small', {}, m.name)),
        h('span', { class: 'lib-meta' }, m.processing ? 'Converting to MP4…' : m.error ? 'Couldn’t convert' : [m.w ? `${m.w}×${m.h} · ` : '', sizeLabel(m.size)])),
      h('button', { type: 'button', class: 'lib-del', title: 'Delete file', 'aria-label': 'Delete ' + m.name, onclick: async () => {
        if (!(await confirmDialog('Delete this file?', `${m.name} will be removed from ${S.site.mediaStorage === 's3' ? 'the bucket' : 'the server'}. Stories that use it will show a gap.`))) return;
        try { await api.post('media_delete', { name: m.name }); items = items.filter((x) => x !== m); draw(); } catch (err) { toast(err.message, 'error'); }
      } }, svg(IC.x, 12)))) : [h('p', { class: 'muted' }, 'Nothing here yet. Upload or drop files above.')]));
  };
  const uploadFiles = async (files) => {
    for (const [n, file] of [...files].entries()) {
      try {
        const m = await api.upload(file, (p) => { status.textContent = `Uploading ${n + 1} of ${files.length}… ${Math.round(p * 100)}%`; });
        items.unshift(m); draw();
      } catch (err) { toast(`${file.name}: ${err.message}`, 'error'); }
    }
    status.textContent = '';
  };
  const accept = { image: 'image/*', video: 'video/*', audio: 'audio/*' }[kind] || '';
  const fileInput = h('input', { type: 'file', multiple: true, accept, hidden: true, onchange: (e) => uploadFiles(e.target.files) });
  const drop = h('div', { class: 'lib-drop' }, svg(IC.upload, 22), h('span', {}, 'Drop files here or '), h('button', { type: 'button', class: 'linkish', onclick: () => fileInput.click() }, 'browse'), fileInput);
  drop.addEventListener('dragover', (e) => { if (hasFiles(e)) { e.preventDefault(); drop.classList.add('drop'); } });
  drop.addEventListener('dragleave', () => drop.classList.remove('drop'));
  drop.addEventListener('drop', (e) => { e.preventDefault(); drop.classList.remove('drop'); uploadFiles(e.dataTransfer.files); });
  const tabs = h('div', { class: 'seg lib-tabs' }, [['all', 'All'], ['image', 'Photos'], ['video', 'Video'], ['audio', 'Audio']].map(([k, l]) => h('button', { type: 'button', class: 'seg-btn', 'aria-pressed': String(k === filter), onclick: (e) => { filter = k; $$('.lib-tabs button').forEach((b) => b.setAttribute('aria-pressed', String(b === e.currentTarget))); draw(); } }, l)));
  api.get('media').then((r) => { items = r.media; draw(); }).catch((err) => grid.replaceChildren(h('p', { class: 'bad' }, err.message)));
  return dialog({
    title: 'Media library', wide: true,
    body: (done) => { choose = done; return h('div', { class: 'lib' }, drop, status, tabs, grid, S.site.mediaStorage === 's3' ? null : h('p', { class: 'lib-warn' }, h('strong', {}, 'Uploads aren’t going to Backblaze B2. '), 'They’re saved in www/media on this computer. To use the bucket, set STUDIO_MEDIA_STORAGE=s3, STUDIO_S3_KEY_ID and STUDIO_S3_SECRET in lifeofpablo-interactives/.env and restart run-local.sh.'), h('p', { class: 'muted small lib-where' }, (S.site.mediaStorage === 's3' ? 'Files are stored in your Backblaze B2 bucket.' : 'Files are stored on this server, in the media folder.') + ` Photos are scaled to ${S.site.imageMaxPx || 2400} px and saved smaller; videos are converted to MP4 (up to ${S.site.maxVideoMb || 600} MB each).`)); },
  });
}

/* ---------- Keyboard ---------- */
function onKey(e) {
  const mod = e.metaKey || e.ctrlKey;
  const t = e.target;
  const typing = t && (t.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(t.tagName));
  if (!S.post || document.querySelector('.backdrop')) return;
  if (mod && e.key.toLowerCase() === 's') { e.preventDefault(); flush().then((ok) => ok && toast('Saved.')); return; }
  if (typing) return;
  if (mod && e.key.toLowerCase() === 'z') { e.preventDefault(); e.shiftKey ? redo() : undo(); }
  else if (mod && e.key.toLowerCase() === 'y') { e.preventDefault(); redo(); }
  else if (!S.sel) return;
  else if (mod && e.key.toLowerCase() === 'd') { e.preventDefault(); duplicateBlock(S.sel); }
  else if (e.key === 'Delete' || e.key === 'Backspace') { e.preventDefault(); removeBlock(S.sel); }
  else if (e.key === 'Escape') select(null);
  else if (e.altKey && e.key === 'ArrowUp') { e.preventDefault(); moveBy(S.sel, -1); }
  else if (e.altKey && e.key === 'ArrowDown') { e.preventDefault(); moveBy(S.sel, 1); }
}
document.addEventListener('keydown', onKey);

route();
