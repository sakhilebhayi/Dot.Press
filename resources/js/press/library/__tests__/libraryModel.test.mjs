import test from 'node:test';
import assert from 'node:assert/strict';
import { FILTERS, SORTS, SIZES, relativeTime, sizeLabel, statusBead, emptyCopy, rowMove, pickSelection, footCounts, previewDeck, previewSlide, normalizeTemplates, pinTemplate, templateCategories, landingCopy, templateStandard, matchTemplate, recentTemplates, previewFrames, forYouRow } from '../libraryModel.js';

const NOW = Date.parse('2026-11-07T12:00:00');

test('filters match the API filters and sorts match the API sorts', () => {
  assert.deepEqual(FILTERS.map((f) => f.id), [null, 'mine', 'team', 'shared', 'favourites', 'recent', 'archived']);
  assert.deepEqual(SORTS.map((s) => s.id), ['updated', 'title', 'created']);
  assert.deepEqual(SIZES.map((s) => s.id), ['16:9', '4:3', 'portrait', 'custom']);
});

test('relativeTime reads like a person', () => {
  const at = (s) => relativeTime(s, NOW);
  assert.equal(at('2026-11-07T11:59:40'), 'just now');
  assert.equal(at('2026-11-07T11:55:00'), '5 min ago');
  assert.equal(at('2026-11-07T11:00:00'), '1 hour ago');
  assert.equal(at('2026-11-07T08:00:00'), '4 hours ago');
  assert.equal(at('2026-11-06T09:00:00'), 'yesterday');
  assert.equal(at('2026-11-04T09:00:00'), '3 days ago');
  assert.equal(at('2026-10-20T09:00:00'), '20 Oct');
  assert.equal(at('2025-03-02T09:00:00'), '2 Mar 2025');
  assert.equal(at(null), '');
  assert.equal(at('not a date'), '');
});

test('sizeLabel names the common shapes', () => {
  assert.equal(sizeLabel(1920, 1080), '16:9');
  assert.equal(sizeLabel(1280, 720), '16:9');
  assert.equal(sizeLabel(1440, 1080), '4:3');
  assert.equal(sizeLabel(1080, 1920), 'Portrait');
  assert.equal(sizeLabel(1000, 1000), '1000 x 1000');
});

test('status beads follow the Spine language', () => {
  assert.deepEqual(statusBead('draft'), { state: 'hollow', word: 'draft' });
  assert.deepEqual(statusBead('in_review'), { state: 'issue', word: 'in review' });
  assert.deepEqual(statusBead('approved'), { state: 'solid', word: 'approved' });
  assert.deepEqual(statusBead(undefined), { state: 'hollow', word: 'draft' });
});

test('empty copy is specific to the filter and to a search', () => {
  assert.match(emptyCopy('archived'), /Archived/);
  assert.match(emptyCopy(null, 'budget'), /"budget"/);
  assert.notEqual(emptyCopy('mine'), emptyCopy('team'));
  assert.ok(emptyCopy('unknown').length > 0);
});

test('rowMove: arrows step down the ledger and stop at its ends', () => {
  assert.equal(rowMove(5, 1, 'ArrowDown'), 2);
  assert.equal(rowMove(5, 4, 'ArrowDown'), 4);
  assert.equal(rowMove(5, 0, 'ArrowUp'), 0);
  assert.equal(rowMove(5, 3, 'ArrowUp'), 2);
  assert.equal(rowMove(5, 3, 'Home'), 0);
  assert.equal(rowMove(5, 1, 'End'), 4);
  assert.equal(rowMove(5, 2, 'ArrowLeft'), 2);
  assert.equal(rowMove(5, -1, 'ArrowDown'), 0);
  assert.equal(rowMove(5, 9, 'ArrowUp'), 0);
  assert.equal(rowMove(0, 0, 'ArrowDown'), -1);
});

test('pickSelection only selects rows that are loaded: the address cannot name anything else', () => {
  const rows = [{ id: 7 }, { id: 9 }, { id: 12 }];
  assert.equal(pickSelection(rows, '9', 12), 9);
  assert.equal(pickSelection(rows, 12, null), 12);
  assert.equal(pickSelection(rows, '404', 12), 12); // not loaded: the featured one
  assert.equal(pickSelection(rows, '404', 55), 7); // neither loaded: the first row
  assert.equal(pickSelection(rows, '9abc', null), 7);
  assert.equal(pickSelection(rows, null, null), 7);
  assert.equal(pickSelection([], '9', 9), null);
});

test('footCounts counts the rows loaded, says shown, and never claims a total', () => {
  assert.deepEqual(footCounts([]), { lead: 'Nothing shown yet.', detail: '' });
  const rows = [{ status: 'approved' }, { status: 'draft' }, { status: 'in_review' }, { status: 'draft' }, {}];
  assert.deepEqual(footCounts(rows), { lead: '5 shown', detail: '1 approved, 1 in review, 3 draft' });
  assert.deepEqual(footCounts(rows, true), { lead: '5 shown, more to load', detail: '1 approved, 1 in review, 3 draft' });
  assert.deepEqual(footCounts([{ status: 'draft' }]), { lead: '1 shown', detail: '1 draft' });
});

test('preview helpers fall back sensibly', () => {
  assert.deepEqual(previewDeck({ w: 1280, h: 720 }), { w: 1280, h: 720, theme: undefined });
  assert.equal(previewDeck({}).w, 1920);
  assert.deepEqual(previewSlide({ id: 4, first_slide: 9, preview: { bg: null, els: [{ id: 'a' }] } }), { id: '9', bg: null, els: [{ id: 'a' }] });
  assert.deepEqual(previewSlide({ id: 4 }), { id: '4', bg: null, els: [] });
});

test('normalizeTemplates reads the shape GET /api/templates sends (the id is the key)', () => {
  const res = {
    data: [
      { key: 'executive-summary', name: 'Executive summary', category: 'business', category_name: 'Business and executive', blurb: 'Answer first', narrative: 'Pyramid Principle', slides: 9, theme: 'boardroom', aspect: '16:9' },
      { key: 'lesson', name: 'Lesson', category: 'education', category_name: 'Education and training', slides: 7 },
      { name: 'no key' },
    ],
    categories: [{ id: 'business', name: 'Business and executive', count: 1 }, { id: 'sales', name: 'Sales', count: 0 }, { id: 'education', name: 'Education and training', count: 1 }],
  };
  const list = normalizeTemplates(res);
  assert.equal(list.length, 2);
  assert.equal(list[0].id, 'executive-summary');
  assert.equal(list[0].categoryName, 'Business and executive');
  assert.equal(list[1].blurb, '');
  assert.deepEqual(templateCategories(list, res.categories).map((c) => [c.id, c.count]), [['business', 1], ['education', 1]]);
  assert.deepEqual(normalizeTemplates(null), []);
});

test('T5: templates keep their tags and standard, and search matches every word anywhere a person would look', () => {
  const [exec, lesson] = normalizeTemplates({ data: [
    { key: 'executive-summary', name: 'Executive summary', category: 'business', category_name: 'Business and executive', blurb: 'Answer first', narrative: 'Pyramid Principle', tags: ['board', 'decision'],
      standard: { version: '1.0', jurisdiction: 'ZA', notice: 'A starting point.', sample_data: true, stages: ['manage'] } },
    { key: 'lesson', name: 'Lesson', category: 'education', category_name: 'Education and training', standard: { jurisdiction: 'any', sample_data: false } },
  ] });
  assert.deepEqual(exec.tags, ['board', 'decision']);
  assert.deepEqual(exec.standard, { version: '1.0', place: 'South Africa', notice: 'A starting point.', sample: true, stages: ['manage'] });
  assert.equal(lesson.standard.sample, false);
  assert.equal(lesson.standard.place, 'Any country');
  assert.deepEqual(templateStandard(undefined), { version: '', place: '', notice: '', sample: true, stages: [] });

  assert.ok(matchTemplate(exec, ''));
  assert.ok(matchTemplate(exec, 'pyramid'));
  assert.ok(matchTemplate(exec, '  BOARD   answer '));
  assert.ok(matchTemplate(exec, 'executive business'));
  assert.ok(!matchTemplate(exec, 'board lesson'));
  assert.ok(matchTemplate(lesson, 'education'));
});

test('T5: recently used keeps the server order and drops what is no longer offered', () => {
  const list = normalizeTemplates({ data: [{ key: 'a', name: 'A' }, { key: 'b', name: 'B' }, { key: 'c', name: 'C' }] });
  assert.deepEqual(recentTemplates(list, ['c', 'gone', 'a']).map((t) => t.id), ['c', 'a']);
  assert.deepEqual(recentTemplates(list, null), []);
});

test('T5: For your business names the stage and why, and hides when there is nothing to show', () => {
  const list = normalizeTemplates({ data: [{ key: 'a', name: 'A' }, { key: 'b', name: 'B' }] });
  const row = forYouRow(list, { company: 'Thandi Bakery', stage: 'manage', stage_name: 'Manage', level: 3, level_name: 'Running', about: 'Running the business well every day.', templates: ['b', 'gone', 'a'] });
  assert.deepEqual(row.templates.map((t) => t.id), ['b', 'a']);
  assert.equal(row.reason, 'Thandi Bakery is in the Manage stage on InfoDot, level 3: Running. These templates are made for running the business well every day.');
  assert.equal(forYouRow(list, { company: '', stage_name: 'Grow', about: '', templates: ['a'] }).reason, 'Your company is in the Grow stage on InfoDot.');
  assert.equal(forYouRow(list, null), null);
  assert.equal(forYouRow(list, { stage_name: 'Start', templates: ['gone'] }), null);
});

test('T5: preview frames are every slide, numbered, each section named once where it starts', () => {
  const { deck, frames, sections } = previewFrames({ w: 1920, h: 1080, theme_data: { id: 't' },
    sections: [{ id: 's1', title: 'Why' }, { id: 's2', title: 'How' }],
    slides: [{ title: 'Cover' }, { title: 'One', section_id: 's1' }, { title: 'Two', section_id: 's1' }, { title: 'Three', section_id: 's2' }, { title: 'Odd', section_id: 'nope' }] });
  assert.deepEqual(deck, { w: 1920, h: 1080, theme: { id: 't' } });
  assert.deepEqual(frames.map((f) => [f.n, f.title, f.section]), [[1, 'Cover', ''], [2, 'One', 'Why'], [3, 'Two', ''], [4, 'Three', 'How'], [5, 'Odd', '']]);
  assert.equal(frames[0].slide.id, 'p0');
  assert.equal(sections, 2);
  assert.deepEqual(previewFrames(null).frames, []);
});

test('landingCopy states where the person was last, welcomes them by name and names their company', () => {
  const landing = { firstName: 'Thandi', company: 'Acme Mining', primary: { kind: 'new' } };
  const c = landingCopy(landing, { title: 'Q3 review', last_opened_at: '2026-11-01T10:00:00Z' });
  assert.equal(c.headline, 'You were last in Q3 review.');
  assert.equal(c.welcome, 'Welcome, Thandi.');
  assert.equal(c.support, 'These are the presentations Acme Mining makes.');
  assert.equal(landingCopy(landing, { title: 'Fresh', last_opened_at: null }).headline, 'Newest in the library: Fresh.');
  assert.equal(landingCopy(landing, null).headline, 'Nothing on this line yet.');
  assert.doesNotMatch(c.welcome + c.support + c.nothing, /\d/, 'the fixed words carry no figures');
});

test('landingCopy survives a missing name or company', () => {
  const bare = landingCopy({ firstName: '  ', company: null, primary: null });
  assert.equal(bare.welcome, 'Welcome.');
  assert.match(bare.support, /your team/);
  assert.match(bare.nothing, /^Nothing to open yet\./);
  assert.equal(landingCopy().welcome, 'Welcome.');
  assert.equal(landingCopy({}, { title: '  ', last_opened_at: 'x' }).headline, 'You were last in an untitled presentation.');
});

test('pinTemplate puts a template named by a link first and never invents one', () => {
  const list = [{ id: 'executive-summary' }, { id: 'company-announcement' }, { id: 'lesson' }];
  const pinned = pinTemplate(list, 'company-announcement');
  assert.deepEqual(pinned.list.map((t) => t.id), ['company-announcement', 'executive-summary', 'lesson']);
  assert.equal(pinned.picked.id, 'company-announcement');
  for (const key of ['nope', '', '  ', null, undefined, 42]) {
    const none = pinTemplate(list, key);
    assert.equal(none.picked, null);
    assert.strictEqual(none.list, list, 'an unknown key leaves the list as it was');
  }
  assert.equal(pinTemplate(list, ' lesson ').picked.id, 'lesson');
});
