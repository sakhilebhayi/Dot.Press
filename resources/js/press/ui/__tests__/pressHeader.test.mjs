// Mounts the real PressHeader (with the dot-ui components) in happy-dom: the markup the header prints, the search pill, the team
// switch rows, the phone drawer. Inertia and Ziggy are replaced by small stand-ins; nothing else is mocked.
import test from 'node:test';
import assert from 'node:assert/strict';
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { loadSfc, mountComponent, tick, type, Vue } from '../../../dot-ui/__tests__/harness.mjs';
import { compileScript, parse } from '@vue/compiler-sfc';

const here = dirname(fileURLToPath(import.meta.url));
const uiDir = join(here, '..', '..', '..', 'dot-ui');
const out = join(here, '.compiled');
mkdirSync(out, { recursive: true });

const visits = [];
const state = { props: {} };
writeFileSync(join(out, 'inertia.mjs'), `
import { reactive } from 'vue';
export const page = reactive({ props: {} });
export const visits = globalThis.__visits;
export const usePage = () => page;
export const router = { get: (...a) => globalThis.__visits.push(['get', ...a]), visit: (...a) => globalThis.__visits.push(['visit', ...a]), post: (...a) => globalThis.__visits.push(['post', ...a]), put: (...a) => globalThis.__visits.push(['put', ...a]) };
`);
globalThis.__visits = visits;
const routeApi = { has: () => true, current: (n) => n === 'dashboard' };
globalThis.route = (name) => (name === undefined ? routeApi : `/${name}`);

const header = await loadSfc(join(uiDir, 'DotHeader.vue'));
const search = await loadSfc(join(uiDir, 'DotSearch.vue'));
const switcher = await loadSfc(join(uiDir, 'DotSwitcher.vue'));
const bell = await loadSfc(join(uiDir, 'DotBell.vue'));
// EA-4: the header carries the notification centre (PressNotifications -> DotBell); compile it the same way
{
    const nf = join(here, '..', 'PressNotifications.vue');
    const parsed = parse(readFileSync(nf, 'utf8'), { filename: nf });
    let nc = compileScript(parsed.descriptor, { id: 'PressNotifications', inlineTemplate: true }).content;
    nc = nc.replace("'@/dot-ui/DotBell.vue'", "'./DotBell.mjs'").replace("'@inertiajs/vue3'", "'./inertia.mjs'");
    writeFileSync(join(out, 'PressNotifications.mjs'), nc);
}
// PressHeader imports '@/dot-ui/X.vue' and '@inertiajs/vue3': point them at the compiled copies
const file = join(here, '..', 'PressHeader.vue');
const { descriptor } = parse(readFileSync(file, 'utf8'), { filename: file });
let code = compileScript(descriptor, { id: 'PressHeader', inlineTemplate: true }).content;
code = code.replace("'@/dot-ui/DotHeader.vue'", "'./DotHeader.mjs'").replace("'@/dot-ui/DotSearch.vue'", "'./DotSearch.mjs'").replace("'@/dot-ui/DotSwitcher.vue'", "'./DotSwitcher.mjs'").replace("'@inertiajs/vue3'", "'./inertia.mjs'").replace("'./PressNotifications.vue'", "'./PressNotifications.mjs'");
void [header, search, switcher, bell];
const uiOut = join(uiDir, '__tests__', '.compiled');
for (const n of ['DotHeader', 'DotSearch', 'DotSwitcher', 'DotBell', 'DotDrawer', 'DotNavMenu', 'DotAccountMenu', 'DotMenuItem', 'DotGuest']) {
    writeFileSync(join(out, `${n}.mjs`), readFileSync(join(uiOut, `${n}.mjs`), 'utf8').replace(/from "\.\/(\w+)\.mjs"/g, 'from "./$1.mjs"'));
}
writeFileSync(join(out, 'PressHeader.mjs'), code);
const PressHeader = (await import(pathToFileURL(join(out, 'PressHeader.mjs')).href)).default;
const { page } = await import(pathToFileURL(join(out, 'inertia.mjs')).href);

const user = (teams) => ({ name: 'Naledi Mokoena', email: 'naledi@example.test', current_team: teams[0], all_teams: teams });
function setPage(teams = [{ id: 1, name: 'Mining Co' }]) {
    page.props = { auth: { user: user(teams) }, jetstream: { canCreateTeams: true, hasApiFeatures: true }, dotSwitcher: null };
}

test('the header prints the logo, nav, search, account and a phone drawer', async () => {
    setPage();
    const m = await mountComponent(PressHeader, {});
    const h = m.host;
    assert.ok(h.querySelector('header.dh'), 'the shared header');
    assert.equal(h.querySelector('a.dh-brand').getAttribute('aria-label'), 'Dot.Press library');
    assert.ok(h.querySelector('img.pr-hdr-logo--light') && h.querySelector('img.pr-hdr-logo--dark'), 'both original logo files');
    assert.equal(h.querySelectorAll('.dh-search .dsr-input').length, 1, 'one search pill');
    assert.equal(h.querySelector('.dsr-input').getAttribute('name'), 'q');
    assert.ok(h.querySelector('.dh-search-btn'), 'the phone search button');
    assert.ok(h.querySelector('.dh-menu-btn'), 'the phone menu button');
    assert.ok(h.querySelector('.dh-drawer .dh-dacct'), 'the drawer carries the account');
    const labels = [...h.querySelectorAll('.dh-nav__list > .dh-nav__item > .dh-nav__link')].map((e) => e.textContent.trim());
    assert.ok(labels.includes('Library') && labels.some((l) => l.startsWith('Team')));
    assert.ok(labels.length <= 7, 'at most seven primary items');
    assert.equal(h.querySelector('[data-dh-theme-set=dark]') !== null, true, 'theme buttons in the account menu');
    assert.equal(h.querySelectorAll('[style]').length, 0, 'no inline style attributes');
    m.unmount();
});

test('search outside the library opens the library with the query', async () => {
    setPage();
    visits.length = 0;
    const m = await mountComponent(PressHeader, {});
    const input = m.host.querySelector('.dsr-input');
    type(input, '  zebra  ');
    await tick();
    m.host.querySelector('form[role=search]').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
    await tick();
    assert.deepEqual(visits.at(-1), ['get', '/dashboard', { q: 'zebra' }]);
    m.unmount();
});

test('with several teams the account menu offers a switch row per team, and the search hint can be dropped', async () => {
    setPage([{ id: 1, name: 'Mining Co' }, { id: 2, name: 'Second Co' }]);
    const m = await mountComponent(PressHeader, { searchHint: null });
    const rows = [...m.host.querySelectorAll('.dh-account .dh-menu__item')].map((e) => e.textContent.trim());
    assert.ok(rows.includes('Switch to Second Co'));
    assert.equal(m.host.querySelector('.dh-search .dsr-kbd'), null, 'no Ctrl K hint in the editor');
    m.unmount();
});

test('a page may supply its own search (the library does)', async () => {
    setPage();
    const m = await mountComponent(PressHeader, {}, { search: () => Vue.h('div', { class: 'own-search' }, 'mine') });
    assert.ok(m.host.querySelector('.dh-search .own-search'));
    assert.equal(m.host.querySelector('.dsr-input'), null);
    m.unmount();
});

// ---- EA-4 E-02: the notification centre --------------------------------------------------------------------------------
function fakeHttp(rows, { failList = false } = {}) {
    const calls = [];
    window.axios = {
        get: async (url, cfg) => {
            calls.push(['get', url, cfg?.params || null]);
            if (url === '/api/notifications/count') return { data: { unread: rows.filter((r) => !r.read).length } };
            if (failList) throw new Error('down');
            return { data: { data: rows.map((r) => ({ ...r })), unread: rows.filter((r) => !r.read).length, current_page: 1, last_page: 1 } };
        },
        post: async (url) => {
            calls.push(['post', url]);
            if (url === '/api/notifications/read-all') { rows.forEach((r) => { r.read = true; }); return { data: { unread: 0 } }; }
            const id = decodeURIComponent(url.split('/')[3]);
            rows.forEach((r) => { if (r.id === id) r.read = true; });
            return { data: { unread: rows.filter((r) => !r.read).length } };
        },
    };
    return calls;
}
const rowsFixture = () => [
    { id: 'a1', kind: 'deck.mention', title: 'Edie mentioned you', excerpt: 'Look at this', deck: { id: 3, title: 'Board pack' }, url: '/decks/3?slide=9', read: false, created_at: new Date().toISOString() },
    { id: 'b2', kind: 'deck.shared', title: 'Olive shared a deck with you', excerpt: null, deck: { id: 4, title: 'Gone deck' }, url: null, read: true, created_at: new Date(Date.now() - 7200000).toISOString() },
];
async function openPanel(host) {
    const root = host.querySelector('[data-dh-bell]');
    root.dispatchEvent(new CustomEvent('dot:menu-open', { bubbles: true }));
    for (let i = 0; i < 5; i++) await tick();
    return root;
}

test('the bell shows the unread count from the shared prop and names it for screen readers', async () => {
    setPage();
    page.props.notifications = { unread: 3 };
    fakeHttp(rowsFixture());
    const m = await mountComponent(PressHeader, {});
    const btn = m.host.querySelector('.dh-bell--panel');
    assert.ok(btn, 'the bell is a panel button');
    assert.equal(btn.getAttribute('aria-label'), 'Notifications, 3 unread');
    assert.equal(m.host.querySelector('.dh-bell .dh-badge').textContent.trim(), '3');
    page.props.notifications = { unread: 0 };
    await tick();
    assert.equal(m.host.querySelector('.dh-bell .dh-badge'), null, 'no badge at zero');
    m.unmount();
});

test('opening the panel fetches the list once: title, deck, time and a link, or none for a lost deck', async () => {
    setPage();
    page.props.notifications = { unread: 1 };
    const calls = fakeHttp(rowsFixture());
    const m = await mountComponent(PressHeader, {});
    assert.equal(calls.length, 0, 'nothing is fetched before the panel opens');
    await openPanel(m.host);
    assert.deepEqual(calls[0].slice(0, 2), ['get', '/api/notifications']);
    const rows = m.host.querySelectorAll('.pr-bell__row');
    assert.equal(rows.length, 2);
    const link = rows[0].querySelector('a.pr-bell__item');
    assert.equal(link.getAttribute('href'), '/decks/3?slide=9');
    assert.ok(rows[0].textContent.includes('Edie mentioned you') && rows[0].textContent.includes('Board pack'));
    assert.ok(rows[0].querySelector('time[datetime]'));
    assert.equal(rows[1].querySelector('a'), null, 'a deck the person lost has no link');
    assert.ok(rows[1].textContent.includes('No longer available'));
    assert.ok(m.host.querySelector('.dh-mark'), 'mark all read is offered while something is unread');
    m.unmount();
});

test('opening a notification marks it read and goes to its deck; mark all read clears the count', async () => {
    setPage();
    page.props.notifications = { unread: 1 };
    const fixture = rowsFixture();
    fixture.push({ ...fixture[0], id: 'c3', title: 'Third', url: '/decks/5' });
    const calls = fakeHttp(fixture);
    visits.length = 0;
    const m = await mountComponent(PressHeader, {});
    await openPanel(m.host);
    m.host.querySelector('a.pr-bell__item').dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true, button: 0 }));
    for (let i = 0; i < 5; i++) await tick();
    assert.ok(calls.some((c) => c[0] === 'post' && c[1] === '/api/notifications/a1/read'));
    assert.deepEqual(visits.at(-1), ['visit', '/decks/3?slide=9']);

    m.host.querySelector('.dh-panel__head .dh-mark').dispatchEvent(new MouseEvent('click', { bubbles: true }));
    for (let i = 0; i < 5; i++) await tick();
    assert.ok(calls.some((c) => c[1] === '/api/notifications/read-all'));
    assert.equal(m.host.querySelector('.dh-bell .dh-badge'), null);
    assert.equal(m.host.querySelectorAll('.pr-bell__row[data-read]').length, 3);
    m.unmount();
});

test('an empty list and a failed load both say so in words', async () => {
    setPage();
    page.props.notifications = { unread: 0 };
    fakeHttp([]);
    let m = await mountComponent(PressHeader, {});
    await openPanel(m.host);
    assert.ok(m.host.querySelector('.pr-bell').textContent.includes('Nothing yet'));
    m.unmount();

    fakeHttp([], { failList: true });
    m = await mountComponent(PressHeader, {});
    await openPanel(m.host);
    assert.ok(m.host.querySelector('.pr-bell').textContent.includes('could not be loaded'));
    assert.ok([...m.host.querySelectorAll('.pr-bell .dh-mark')].some((b) => b.textContent.includes('Try again')));
    m.unmount();
});

test('R3-05: the bell promises a region it controls, not a menu', async () => {
    setPage();
    page.props.notifications = { unread: 1 };
    fakeHttp(rowsFixture());
    const m = await mountComponent(PressHeader, {});
    const btn = m.host.querySelector('.dh-bell--panel');
    assert.equal(btn.hasAttribute('aria-haspopup'), false);
    assert.equal(btn.getAttribute('aria-expanded'), 'false');
    const panel = m.host.querySelector(`#${btn.getAttribute('aria-controls')}`);
    assert.ok(panel, 'aria-controls names the panel');
    assert.equal(panel.getAttribute('role'), 'region');
    assert.equal(panel.querySelector('[role="menu"], [role="menuitem"]'), null);
    page.props.notifications = { unread: 4 };
    await tick();
    assert.equal(btn.getAttribute('aria-label'), 'Notifications, 4 unread', 're-rendered');
    assert.equal(btn.hasAttribute('aria-haspopup'), false, 'and the attribute does not come back');
    m.unmount();
});

test('R3-04: "Mark all read" hands focus to the panel heading as it goes, and says what happened', async () => {
    setPage();
    page.props.notifications = { unread: 1 };
    fakeHttp(rowsFixture());
    const m = await mountComponent(PressHeader, {});
    await openPanel(m.host);
    const mark = m.host.querySelector('.dh-panel__head .dh-mark');
    mark.focus();
    assert.equal(document.activeElement, mark);
    mark.dispatchEvent(new MouseEvent('click', { bubbles: true }));
    for (let i = 0; i < 6; i++) await tick();
    assert.equal(m.host.querySelector('.dh-panel__head .dh-mark'), null, 'the button is gone once nothing is unread');
    const heading = m.host.querySelector('.dh-panel__title');
    assert.equal(document.activeElement, heading, 'focus is on the panel heading, not the page body');
    assert.equal(heading.getAttribute('tabindex'), '-1');
    assert.ok([...m.host.querySelectorAll('.pr-bell [role="status"]')].some((s) => s.textContent.includes('All notifications marked as read.')));
    m.unmount();
});
