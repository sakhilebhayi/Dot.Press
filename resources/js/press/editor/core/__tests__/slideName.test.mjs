import test from 'node:test';
import assert from 'node:assert/strict';
import { createStore } from '../store.js';
import { createDoc, textDoc } from '../doc.js';
import { S, T, mulberry32 } from './helpers.mjs';

// T7 (Press walk): a template slide is named after its headline. Editing the headline left the old name in the slide
// list ("We are hiring a [job title]"). The name now follows the headline while the two still match; a name the
// person gave the slide is theirs and stays.
function mk(slides) {
  const doc = createDoc({ deck: { id: 'd1', slide_order: slides.map((s) => s.id) }, slides });
  return createStore({ doc, rng: mulberry32(3) });
}
const headline = (text) => T('t', 0, 0, 100, 20, { role: 'title', doc: textDoc(text) });
const edit = (store, text, el = 't') => store.dispatch([{ op: 'el.set', slide: 's1', id: el, p: { doc: textDoc(text) } }], { label: 'Text' });
const name = (store) => store.getState().doc.slides[0].title;

test('the slide name follows its headline while they match, and undo puts both back', () => {
  const store = mk([S('s1', [headline('We are hiring a [job title]')], { title: 'We are hiring a [job title]' })]);
  edit(store, 'We are hiring a site supervisor');
  assert.equal(name(store), 'We are hiring a site supervisor');
  edit(store, 'We are hiring a\nsite supervisor');
  assert.equal(name(store), 'We are hiring a site supervisor', 'a line break reads as a space, as in the slide list');
  store.undo();
  store.undo();
  assert.equal(name(store), 'We are hiring a [job title]');
});

test('a name the person chose stays when the headline changes', () => {
  const store = mk([S('s1', [headline('We are hiring a [job title]')], { title: 'Opening slide' })]);
  edit(store, 'We are hiring a site supervisor');
  assert.equal(name(store), 'Opening slide');
});

test('a template name cut at 90 characters still counts as matching', () => {
  const long = 'Our team grew from four people to forty in three years, and every one of them still answers the phone';
  const cut = long.slice(0, 87) + '...';
  const store = mk([S('s1', [headline(long)], { title: cut })]);
  edit(store, 'Our team grew to forty people');
  assert.equal(name(store), 'Our team grew to forty people');
});

test('only the title element moves the name, and an empty headline leaves it alone', () => {
  const store = mk([S('s1', [headline('Pay and growth'), T('b', 0, 30, 100, 20, { role: 'body', doc: textDoc('Pay and growth') })], { title: 'Pay and growth' })]);
  edit(store, 'Something else', 'b');
  assert.equal(name(store), 'Pay and growth');
  edit(store, '');
  assert.equal(name(store), 'Pay and growth');
});
