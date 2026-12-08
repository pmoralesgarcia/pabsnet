// Builds a story's published page with the same renderer the editor uses.
// Usage: node render.mjs <post.json> <site.json>   (prints the HTML)
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname, join } from 'node:path';

const here = dirname(fileURLToPath(import.meta.url));
const { renderPage } = await import(join(here, '../app/render.js'));
const [postFile, siteFile] = process.argv.slice(2);
const post = JSON.parse(readFileSync(postFile, 'utf8'));
const site = JSON.parse(readFileSync(siteFile, 'utf8'));
process.stdout.write(renderPage(post, site, { mode: 'publish' }));
