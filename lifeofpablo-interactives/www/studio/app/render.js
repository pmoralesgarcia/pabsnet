// Turns a post into HTML: one block, the story body, or a whole published page.
import { BLOCKS, esc, mediaUrl } from './blocks.js';

export const FONTS = {
  serif: "Charter, 'Bitstream Charter', 'Iowan Old Style', Georgia, Cambria, 'Times New Roman', serif",
  classic: "'Iowan Old Style', 'Palatino Linotype', Palatino, 'Book Antiqua', Georgia, serif",
  sans: "-apple-system, BlinkMacSystemFont, 'Helvetica Neue', 'Segoe UI', Helvetica, Arial, sans-serif",
  mono: "ui-monospace, 'SF Mono', Menlo, Consolas, monospace",
};
export const FONT_CHOICES = [['serif', 'Serif (Charter)'], ['classic', 'Book serif (Palatino)'], ['sans', 'Sans serif'], ['mono', 'Typewriter']];

export const THEMES = {
  journal: { label: 'Journal', bg: '#f6f1e7', fg: '#2b2622', accent: '#b5523b', body: 'serif', head: 'serif' },
  newsroom: { label: 'Newsroom', bg: '#ffffff', fg: '#121212', accent: '#326891', body: 'serif', head: 'serif' },
  letter: { label: 'Letter', bg: '#fbf8f2', fg: '#3a342e', accent: '#7a5c3e', body: 'classic', head: 'classic' },
  night: { label: 'Night', bg: '#101216', fg: '#e9e6e1', accent: '#f2b84b', body: 'serif', head: 'sans' },
  ocean: { label: 'Ocean', bg: '#f1f6f7', fg: '#13282f', accent: '#0f7c8c', body: 'serif', head: 'sans' },
  zine: { label: 'Zine', bg: '#fffdf5', fg: '#111111', accent: '#e4572e', body: 'mono', head: 'sans' },
};

export function themeCss(theme = {}) {
  const t = { ...THEMES.journal, ...theme };
  const hex = (v, d) => (/^#[0-9a-f]{3,8}$/i.test(v || '') ? v : d);
  return `:root{--s-bg:${hex(t.bg, '#fff')};--s-fg:${hex(t.fg, '#111')};--s-accent:${hex(t.accent, '#b5523b')};--s-body:${FONTS[t.body] || FONTS.serif};--s-head:${FONTS[t.head] || FONTS.serif}}`;
}

/** Custom CSS can't close its own <style> tag. */
export const safeCss = (css) => String(css || '').replace(/<\/style/gi, '<\\/style');

export function renderBlock(block, ctx) {
  const def = BLOCKS[block.type];
  if (!def) return '';
  const s = block.style || {};
  const color = (v) => (/^#[0-9a-f]{3,8}$/i.test(v || '') ? v : '');
  const vars = [color(s.bg) && `--b-bg:${color(s.bg)}`, color(s.fg) && `--b-fg:${color(s.fg)}`].filter(Boolean).join(';');
  const anim = s.anim && s.anim !== 'none' ? ` data-anim="${esc(s.anim)}"` : '';
  const id = s.anchor ? ` id="${esc(String(s.anchor).toLowerCase().replace(/[^a-z0-9-]+/g, '-'))}"` : '';
  const bid = ctx.mode === 'edit' ? ` data-bid="${esc(block.id)}"` : '';
  let inner;
  try { inner = def.render(block.props || {}, ctx); } catch (err) { inner = `<p class="s-placeholder">This block could not be drawn: ${esc(err.message)}</p>`; }
  return `<section class="s-block s-b-${block.type} s-pad-${esc(s.pad || 'm')}${vars ? ' s-has-bg' : ''}"${id}${bid}${anim}${vars ? ` style="${vars}"` : ''}>${inner}</section>`;
}

export const renderBlocks = (blocks, ctx) => (blocks || []).map((b) => renderBlock(b, ctx)).join('\n');

/** How many "../" a page at `path` needs to reach the site root. */
export const baseFor = (path) => '../'.repeat(String(path || '').split('/').filter(Boolean).length);

function formatDate(d, lang) {
  if (!/^\d{4}-\d{2}-\d{2}$/.test(d || '')) return '';
  return new Date(d + 'T12:00:00').toLocaleDateString(lang || 'en', { year: 'numeric', month: 'long', day: 'numeric' });
}

/**
 * A full HTML page.
 * mode: 'edit' (editor canvas), 'preview' (draft preview), or 'publish' (the static file).
 */
export function renderPage(post, site, { mode = 'publish', base = baseFor(post.path) } = {}) {
  const ctx = { mode, base };
  const title = post.title || 'Untitled story';
  const desc = post.description || '';
  const siteUrl = site.siteUrl || '';
  const url = post.path ? siteUrl + post.path + '/' : '';
  const cover = mediaUrl(post.cover || firstImage(post), '');
  const coverAbs = cover && !/^https?:/.test(cover) ? siteUrl + cover : cover;
  const date = formatDate(post.date, site.lang);
  const hasHero = (post.blocks || [])[0]?.type === 'hero';
  const nav = (site.nav || []).map(([label, href]) => `<a href="${esc(href)}">${esc(label)}</a>`).join('');
  const author = post.author || site.author || '';
  // public, unlisted (link only) or private (signed in, or a private link).
  // A public story can also stay off the homepage, feed and API (`unlisted: true`), like an about page.
  const visibility = ['public', 'unlisted', 'private'].includes(post.visibility) ? post.visibility : 'public';

  return `<!doctype html>
<html lang="${esc(post.lang || site.lang || 'en')}" class="${mode === 'edit' ? 'is-editor' : mode === 'preview' ? 'is-preview' : ''}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>${esc(title)}</title>
${desc ? `<meta name="description" content="${esc(desc)}">` : ''}
${mode === 'publish' ? `${url ? `<link rel="canonical" href="${esc(url)}">` : ''}
<meta property="og:type" content="article">
<meta property="og:title" content="${esc(title)}">
${desc ? `<meta property="og:description" content="${esc(desc)}">` : ''}
${url ? `<meta property="og:url" content="${esc(url)}">` : ''}
${coverAbs ? `<meta property="og:image" content="${esc(coverAbs)}"><meta name="twitter:card" content="summary_large_image">` : ''}
${site.webmention && visibility !== 'private' ? `<link rel="webmention" href="${esc(site.webmention)}">` : ''}
${siteUrl && visibility !== 'private' ? `<link rel="alternate" type="application/rss+xml" title="${esc(site.siteName || 'Stories')}" href="${esc(siteUrl)}feed.xml">` : ''}
<meta property="article:published_time" content="${esc(post.date || (post.created || '').slice(0, 10))}">
${visibility !== 'public' || post.unlisted ? '<meta name="studio:unlisted" content="true">' : ''}
${visibility !== 'public' ? '<meta name="robots" content="noindex">' : ''}
<meta name="generator" content="lifeofpablo Studio">` : '<meta name="robots" content="noindex">'}
<link rel="stylesheet" href="${esc(base)}assets/story/story.css">
<style id="s-theme">${themeCss(post.theme)}</style>
<style id="s-custom">${safeCss(post.css)}</style>
${mode === 'edit' ? '' : String(post.headCode || '')}
<script>document.documentElement.classList.add('js')</script>
</head>
<body class="story">
${post.hideNav ? '' : `<nav class="s-nav${hasHero ? ' s-nav--over' : ''}"><a class="s-nav__home" href="${esc(site.home || '/')}">${site.avatar ? `<img src="${esc(site.avatar)}" alt="">` : ''}<span>${esc(site.author || '')}</span></a><span class="s-nav__links">${nav}</span></nav>`}
<article class="h-entry">
${hasHero ? '' : `<header class="s-col s-masthead">${post.kicker ? `<p class="s-kicker">${esc(post.kicker)}</p>` : ''}<h1 class="p-name">${esc(title)}</h1>${desc ? `<p class="s-masthead__dek p-summary">${esc(desc)}</p>` : ''}</header>`}
<div class="s-story e-content">
${renderBlocks(post.blocks, ctx)}
</div>
<footer class="s-col s-endnote"${post.hideFooter ? ' hidden' : ''}>
<p><span class="p-author h-card">${site.avatar ? `<img class="u-photo" src="${esc(site.avatar)}" alt="">` : ''}<a class="p-name u-url" href="${esc(site.home || '/')}">${esc(author)}</a></span>${date ? ` · <time class="dt-published" datetime="${esc(post.date)}">${esc(date)}</time>` : ''}</p>
${url ? `<a class="u-url" href="${esc(url)}" hidden>Permalink</a>` : ''}
</footer>
</article>
<script src="${esc(base)}assets/story/story.js" defer></script>
${mode === 'edit' ? '' : String(post.bodyCode || '')}
</body>
</html>
`;
}

export function firstImage(post) {
  for (const b of post.blocks || []) {
    if (!['hero', 'image', 'gallery', 'mediatext', 'scrolly', 'compare'].includes(b.type)) continue;
    const p = b.props || {};
    const src = p.image || p.src || p.before || (p.items || [])[0]?.src || (p.steps || [])[0]?.image;
    if (src && !/\.(mp4|webm|mov|mp3|m4a|ogg|wav)$/i.test(src)) return src;
  }
  return '';
}
