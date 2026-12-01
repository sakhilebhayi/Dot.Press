// The stylesheet rules behind R3-03 (the header search pill's focus ring) and R3-07 (square checkboxes). The rendered
// check is the a11y sweep; this pins the rules so a later edit cannot quietly undo them.
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const css = join(dirname(fileURLToPath(import.meta.url)), '..', '..', '..', '..', 'css', 'press');
const read = (f) => readFileSync(join(css, f), 'utf8');
const rule = (src, selector) => {
  const at = src.indexOf(`${selector} {`);
  assert.ok(at >= 0, `rule ${selector} exists`);
  return src.slice(at, src.indexOf('}', at));
};

test('R3-03: the search pill takes the shared ink-edged focus ring, above the package rule', () => {
  const r = rule(read('dotui.css'), ':root .dsr .dsr-input:focus-visible');
  assert.match(r, /outline:\s*2px solid var\(--focus\)/);
  assert.match(r, /outline-offset:\s*2px/);
  assert.match(r, /box-shadow:\s*var\(--focus-ring\)/);
});

test('R3-07: a checkbox is square with a tick, not a round bead, and keeps the focus ring', () => {
  const src = read('account.css');
  const box = rule(src, '.pr-checkbox');
  assert.match(box, /border-radius:\s*var\(--r-1\)/);
  assert.doesNotMatch(box, /50%/);
  assert.doesNotMatch(rule(src, '.pr-checkbox::after'), /border-radius/);
  assert.match(rule(src, '.pr .pr-checkbox:focus-visible'), /box-shadow:\s*var\(--focus-ring\)/);
});
