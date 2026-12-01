// Rendered accessibility sweep (EA-6): axe-core (WCAG 2.0/2.1/2.2 A+AA) on every page at three widths, light and dark,
// signed out and signed in with the local PressDemoSeeder account, plus horizontal-overflow and keyboard focus checks.
//   node scripts/dev/a11y/sweep.mjs [BASE] [OUTDIR] [--ci]
// --ci: no screenshots, exit 1 on any violation or keyboard trap. CHROME_PATH picks the browser (default: macOS Chrome).
// Run it only against a LOCAL server with the demo seed: it signs in with the seeded demo password.
import puppeteer from 'puppeteer-core';
import { readFileSync, mkdirSync, writeFileSync } from 'node:fs';

const BASE = process.argv[2] || 'http://127.0.0.1:8793';
const OUT = process.argv[3] && !process.argv[3].startsWith('--') ? process.argv[3] : './storage/a11y';
const CI = process.argv.includes('--ci');
mkdirSync(OUT, { recursive: true });
const axeSrc = readFileSync(new URL('../../../node_modules/axe-core/axe.min.js', import.meta.url), 'utf8');
const browser = await puppeteer.launch({ executablePath: process.env.CHROME_PATH || '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome', headless: true, args: ['--no-sandbox'] });

const results = [];
async function scan(page, label) {
  await page.evaluate(axeSrc);
  const r = await page.evaluate(async () => await window.axe.run(document, { runOnly: { type: 'tag', values: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'] }, resultTypes: ['violations'] }));
  const v = r.violations.map((x) => ({ id: x.id, impact: x.impact, nodes: x.nodes.length, sample: x.nodes.slice(0, 3).map((n) => n.target.join(' ')) }));
  results.push({ label, violations: v });
  return v;
}

async function visit(page, path, label, widths = [1440, 768, 390], themes = ['light', 'dark']) {
  for (const theme of themes) {
    await page.emulateMediaFeatures([{ name: 'prefers-color-scheme', value: theme }]);
    for (const w of widths) {
      await page.setViewport({ width: w, height: 900 });
      const resp = await page.goto(BASE + path, { waitUntil: 'networkidle2', timeout: 60000 });
      await new Promise((r) => setTimeout(r, 400));
      const v = await scan(page, `${label} ${w} ${theme} (${resp?.status()})`);
      if (!CI && (w === 1440 || w === 390)) await page.screenshot({ path: `${OUT}/${label.replace(/\W+/g, '_')}-${w}-${theme}.png` });
      const overflow = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1);
      if (overflow) results.push({ label: `${label} ${w} ${theme}`, violations: [{ id: 'horizontal-overflow', impact: 'serious', nodes: 1, sample: [] }] });
      process.stdout.write(`${label} ${w} ${theme}: ${v.length} rule(s)${overflow ? ' +overflow' : ''}\n`);
    }
  }
}

// keyboard: tab through the first stops and measure the focus indicator against its background
async function focusProbe(page, path, label) {
  await page.setViewport({ width: 1440, height: 900 });
  await page.emulateMediaFeatures([{ name: 'prefers-color-scheme', value: 'light' }]);
  await page.goto(BASE + path, { waitUntil: 'networkidle2' });
  const seen = [];
  for (let i = 0; i < 12; i++) {
    await page.keyboard.press('Tab');
    const info = await page.evaluate(() => {
      const el = document.activeElement;
      if (!el || el === document.body) return null;
      const cs = getComputedStyle(el);
      return { tag: el.tagName, name: (el.getAttribute('aria-label') || el.textContent || '').trim().slice(0, 40), outline: `${cs.outlineStyle} ${cs.outlineWidth} ${cs.outlineColor}`, shadow: cs.boxShadow };
    });
    if (info) seen.push(info);
  }
  results.push({ label: `focus ${label}`, focus: seen });
  process.stdout.write(`focus ${label}: ${seen.length} stops, ${seen.filter((s) => s.outline.startsWith('none') && s.shadow === 'none').length} without a visible indicator\n`);
}

// keyboard trap check (WCAG 2.1.2, R3-01): walk 60 Tab stops and fail if focus sits on BODY or MAIN, or does not move, for
// 5 or more presses in a row. One stop on BODY is normal: it is where focus leaves the page before wrapping to the top.
const trapFailures = [];
async function tabWalk(page, path, label, { presses = 60, limit = 5, skipLink = null } = {}) {
  await page.setViewport({ width: 1440, height: 900 });
  await page.emulateMediaFeatures([{ name: 'prefers-color-scheme', value: 'light' }]);
  await page.goto(BASE + path, { waitUntil: 'networkidle2' });
  await new Promise((r) => setTimeout(r, 400));
  if (skipLink) { // start the way a keyboard user does after "Skip to content"
    await page.evaluate((sel) => document.querySelector(sel)?.focus(), skipLink);
    await page.keyboard.press('Enter');
    await new Promise((r) => setTimeout(r, 200));
  }
  let prev = null;
  let run = 0;
  let worst = 0;
  const stops = [];
  for (let i = 0; i < presses; i++) {
    await page.keyboard.press('Tab');
    const info = await page.evaluate(() => {
      const el = document.activeElement;
      if (!el) return { key: 'none', tag: 'NONE', name: '' };
      if (!el.dataset.tabProbe) el.dataset.tabProbe = String((window.__tabProbe = (window.__tabProbe || 0) + 1));
      return { key: el.dataset.tabProbe, tag: el.tagName, name: (el.getAttribute('aria-label') || el.textContent || '').trim().replace(/\s+/g, ' ').slice(0, 40) };
    });
    const stuck = info.tag === 'BODY' || info.tag === 'MAIN' || info.tag === 'HTML' || info.tag === 'NONE' || info.key === prev;
    run = stuck ? run + 1 : 0;
    worst = Math.max(worst, run);
    prev = info.key;
    stops.push(`${info.tag}${info.name ? ` "${info.name}"` : ''}`);
  }
  const distinct = new Set(stops).size;
  results.push({ label: `tabwalk ${label}`, tabwalk: { presses, worst, distinct, stops } });
  process.stdout.write(`tabwalk ${label}: ${presses} presses, ${distinct} distinct stops, longest stuck run ${worst}${worst >= limit ? ' (KEYBOARD TRAP)' : ''}\n`);
  if (worst >= limit) trapFailures.push(label);
}

const page = await browser.newPage();
for (const [p, l] of [['/', 'landing'], ['/privacy-policy', 'privacy'], ['/terms-of-service', 'terms'], ['/cookies', 'cookies'], ['/login', 'login']]) await visit(page, p, l);

// sign in (seeded local demo account; local only)
await page.setViewport({ width: 1440, height: 900 });
await page.goto(BASE + '/login', { waitUntil: 'networkidle2' });
await page.type('input[type=email]', 'owner@demo.test');
await page.type('input[type=password]', 'password');
await Promise.all([page.waitForNavigation({ waitUntil: 'networkidle2' }), page.keyboard.press('Enter')]);
const deckId = await page.evaluate(async () => (await (await fetch('/api/decks', { headers: { Accept: 'application/json' } })).json()).data?.[0]?.id ?? null);
process.stdout.write(`signed in, first deck ${deckId}\n`);

for (const [p, l] of [['/dashboard', 'library'], ['/user/profile', 'profile'], [`/decks/${deckId}`, 'editor'], [`/decks/${deckId}/present`, 'player'], [`/decks/${deckId}/presenter`, 'presenter']]) await visit(page, p, l);
await focusProbe(page, '/dashboard', 'library');
await focusProbe(page, `/decks/${deckId}`, 'editor');
await tabWalk(page, `/decks/${deckId}`, 'editor');
await tabWalk(page, `/decks/${deckId}`, 'editor-skip-link', { skipLink: 'a[href="#ed-stage"]' });

writeFileSync(`${OUT}/results.json`, JSON.stringify(results, null, 1));
const agg = {};
for (const r of results) for (const v of r.violations || []) { agg[v.id] ??= { impact: v.impact, states: 0, nodes: 0, where: new Set() }; agg[v.id].states++; agg[v.id].nodes += v.nodes; agg[v.id].where.add(r.label.split(' ')[0]); }
process.stdout.write('\n== summary\n' + Object.entries(agg).map(([k, a]) => `${k} [${a.impact}] states=${a.states} nodes=${a.nodes} pages=${[...a.where].join(',')}`).join('\n') + '\n');
const scanned = results.filter((r) => r.violations).length;
const bad = Object.keys(agg).length;
process.stdout.write(`states scanned: ${scanned}\n`);
await browser.close();
if (trapFailures.length) process.stdout.write(`Keyboard trap: ${trapFailures.join(', ')}\n`);
if (CI && trapFailures.length) process.exit(1);
if (CI && (bad > 0 || scanned < 50)) { process.stdout.write(bad ? 'Accessibility violations found.\n' : 'Too few page states were scanned.\n'); process.exit(1); }
