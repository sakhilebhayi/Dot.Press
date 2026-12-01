import test from 'node:test';
import assert from 'node:assert/strict';
import { keyScope } from '../keyScope.js';

// A tiny element stand-in: `matches` and `closest` understand the handful of selectors keyScope uses.
function el(tag, { attrs = {}, cls = [], parent = null } = {}) {
  const node = { tagName: tag.toUpperCase(), attrs, cls, parent };
  const one = (n, sel) => {
    sel = sel.trim();
    let m;
    if ((m = sel.match(/^\[([\w-]+)(?:="([^"]*)")?\]$/))) return m[1] in n.attrs && (m[2] === undefined || n.attrs[m[1]] === m[2]);
    if (sel.startsWith('.')) return n.cls.includes(sel.slice(1));
    return n.tagName === sel.toUpperCase();
  };
  node.matches = (sel) => sel.split(',').some((s) => one(node, s));
  node.closest = (sel) => { for (let n = node; n; n = n.parent) if (n.matches(sel)) return n; return null; };
  return node;
}

const html = el('html');
const body = el('body', { parent: html });
const doc = { body, documentElement: html };
const main = el('main', { attrs: { id: 'ed-stage', tabindex: '-1' }, parent: body });
const viewport = el('div', { attrs: { 'data-keyscope': 'stage', role: 'application' }, parent: main });
const proxy = el('button', { cls: ['es-proxy'], parent: viewport });
const bar = el('div', { attrs: { 'data-es-ui': '', role: 'toolbar' }, parent: viewport });
const fill = el('button', { parent: bar });
const spine = el('div', { attrs: { 'data-keyscope': 'spine' }, parent: body });
const row = el('div', { parent: spine });
const input = el('input', { parent: body });
const share = el('button', { parent: body });

const key = (target, k, mods = {}) => keyScope({ key: k, target, metaKey: false, ctrlKey: false, altKey: false, shiftKey: false, ...mods }, doc);

test('Tab on the slide itself (viewport or an element proxy) stays with the canvas', () => {
  assert.equal(key(viewport, 'Tab'), 'canvas');
  assert.equal(key(proxy, 'Tab'), 'canvas');
  assert.equal(key(proxy, 'Tab', { shiftKey: true }), 'canvas');
});

test('Tab on body, html or the <main> skip target is left to the browser (no keyboard trap)', () => {
  for (const t of [body, html, main]) {
    assert.equal(key(t, 'Tab'), null, t.tagName);
    assert.equal(key(t, 'Tab', { shiftKey: true }), null, t.tagName);
  }
});

test('Tab off the contextual bar moves focus normally, though the bar sits inside the stage', () => {
  assert.equal(key(fill, 'Tab'), null);
  assert.equal(key(fill, 'Tab', { shiftKey: true }), null);
});

test('Tab in the Spine, a form field, a plain button or with no element target is not swallowed', () => {
  assert.equal(key(row, 'Tab'), null);
  assert.equal(key(input, 'Tab'), null);
  assert.equal(key(share, 'Tab'), null);
  assert.equal(key(null, 'Tab'), null);
});

test('other canvas shortcuts keep their scopes', () => {
  assert.equal(key(body, 'Delete'), 'canvas');
  assert.equal(key(main, 'ArrowLeft'), 'canvas');
  assert.equal(key(proxy, 'Delete'), 'canvas');
  assert.equal(key(fill, 'z', { metaKey: true }), 'canvas');
  assert.equal(key(row, 'ArrowDown'), 'spine');
  assert.equal(key(input, 'a'), null);
  assert.equal(key(share, 'Enter'), null);
  assert.equal(key(share, 'z', { ctrlKey: true }), 'canvas');
});
