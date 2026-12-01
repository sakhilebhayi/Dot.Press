<script setup>
// EA-4 E-02: the notification centre in the Dot.Press header (library, account pages and editor).
//   - the bell: the shared dot-ui DotBell in its panel form (dot-nav.js opens and closes it: Escape, outside click, one
//     menu at a time). Its badge is the unread count from the Inertia shared prop `notifications.unread`.
//   - the list is fetched only when the panel opens (GET /api/notifications); "Show older" pages through it.
//   - opening a notification marks it read, then goes to its deck (and slide). "Mark all read" clears the lot.
//   - the count refreshes at most every two minutes while the tab is visible (GET /api/notifications/count), never faster
//     than every 60 s, so a long editing session still sees new mentions without the page reloading.
// Unread rows carry an ink dot and a heavier title; amber stays reserved for "here" and focus (The Spine).
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import DotBell from '@/dot-ui/DotBell.vue';

const PANEL_ID = 'pr-notifications-panel';
const POLL_MS = 120000;

const page = usePage();
const unread = ref(Number(page.props.notifications?.unread || 0));
watch(() => page.props.notifications?.unread, (n) => { if (n !== undefined && n !== null) unread.value = Number(n) || 0; });

const items = ref([]);
const nextPage = ref(null);
const state = ref('idle'); // idle | loading | ready | error
const loadingMore = ref(false);
const status = ref(''); // polite live-region text for screen readers
const heading = ref(null);
const bell = ref(null);
const markBtn = ref(null);

const http = () => window.axios;

function setUnread(n) {
    if (Number.isFinite(Number(n))) unread.value = Math.max(0, Math.trunc(Number(n)));
}

async function load(pageNo = 1) {
    if (pageNo === 1) state.value = 'loading';
    else loadingMore.value = true;
    try {
        const { data } = await http().get('/api/notifications', { params: { page: pageNo, per_page: 15 } });
        items.value = pageNo === 1 ? data.data : [...items.value, ...data.data];
        nextPage.value = data.current_page < data.last_page ? data.current_page + 1 : null;
        setUnread(data.unread);
        state.value = 'ready';
    } catch {
        if (pageNo === 1) state.value = 'error';
        else status.value = 'Older notifications could not be loaded. Try again.';
    } finally {
        loadingMore.value = false;
    }
}

async function markRead(item) {
    if (item.read) return;
    item.read = true;
    setUnread(unread.value - 1);
    try {
        const { data } = await http().post(`/api/notifications/${encodeURIComponent(item.id)}/read`);
        setUnread(data.unread);
    } catch {
        // the visit still happens; the next open of the panel shows the true state
    }
}

async function open(item, e) {
    if (e && (e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || e.button !== 0)) {
        markRead(item);
        return; // a new tab or window: let the browser follow the link
    }
    e?.preventDefault();
    await markRead(item);
    if (item.url) router.visit(item.url);
}

// R3-04: "Mark all read" removes itself once nothing is unread. If it had focus, focus moves to the panel heading (so it
// never drops to the page body) and the live region says what happened.
function keepFocusInPanel(hadFocus) {
    if (!hadFocus) return;
    nextTick(() => {
        if (markBtn.value && document.contains(markBtn.value)) markBtn.value.focus();
        else heading.value?.focus();
    });
}

async function markAll() {
    const hadFocus = !!markBtn.value && document.activeElement === markBtn.value;
    const before = items.value.map((i) => i.read);
    items.value.forEach((i) => { i.read = true; });
    setUnread(0);
    try {
        const { data } = await http().post('/api/notifications/read-all');
        setUnread(data.unread);
        status.value = 'All notifications marked as read.';
    } catch {
        items.value.forEach((i, n) => { i.read = before[n]; });
        status.value = 'Could not mark them as read. Try again.';
        refreshCount();
    }
    keepFocusInPanel(hadFocus);
}

async function refreshCount() {
    try {
        const { data } = await http().get('/api/notifications/count');
        setUnread(data.unread);
    } catch {
        // keep the last known count
    }
}

const when = (iso) => {
    if (!iso) return '';
    const t = new Date(iso).getTime();
    const s = Math.max(0, Math.round((Date.now() - t) / 1000));
    if (s < 60) return 'Just now';
    if (s < 3600) return `${Math.floor(s / 60)} min ago`;
    if (s < 86400) return `${Math.floor(s / 3600)} h ago`;
    if (s < 7 * 86400) return `${Math.floor(s / 86400)} d ago`;
    return new Date(iso).toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: new Date(iso).getFullYear() === new Date().getFullYear() ? undefined : 'numeric' });
};
const fullDate = (iso) => (iso ? new Date(iso).toLocaleString() : '');

const hasUnread = computed(() => unread.value > 0 || items.value.some((i) => !i.read));

// ---- open: fetch the list when the panel opens (dot-nav.js dispatches dot:menu-open on the bell's root) --------------
function onMenuOpen(e) {
    if (e.target?.querySelector?.(`#${PANEL_ID}`)) load(1);
}

let timer = null;
let lastPoll = Date.now();
function poll() {
    if (document.visibilityState === 'hidden' || Date.now() - lastPoll < 60000) return;
    lastPoll = Date.now();
    refreshCount();
}
function onVisible() {
    if (document.visibilityState === 'visible') poll();
}
// R3-05: the panel is a labelled region, not a menu. The shared DotBell (dot-ui, synced, not edited here) prints
// aria-haspopup="true", which promises a menu; the button keeps aria-expanded and aria-controls and loses that. The
// attribute is static in DotBell's template, so Vue never puts it back. (The same fix is due upstream in dot-ui.)
function regionSemantics() {
    bell.value?.$el?.querySelector?.('[data-dh-menu-trigger]')?.removeAttribute('aria-haspopup');
}

onMounted(() => {
    regionSemantics();
    document.addEventListener('dot:menu-open', onMenuOpen);
    document.addEventListener('visibilitychange', onVisible);
    timer = window.setInterval(poll, POLL_MS);
});
onBeforeUnmount(() => {
    document.removeEventListener('dot:menu-open', onMenuOpen);
    document.removeEventListener('visibilitychange', onVisible);
    if (timer) window.clearInterval(timer);
});

defineExpose({ load, refreshCount });
</script>

<template>
    <DotBell ref="bell" :id="PANEL_ID" :count="unread" label="Notifications" panel-label="Notifications" class="pr-bell">
        <div class="dh-panel__head">
            <h2 ref="heading" class="dh-panel__title" tabindex="-1">Notifications</h2>
            <button v-if="hasUnread && state === 'ready' && items.length" ref="markBtn" type="button" class="dh-mark" @click="markAll">Mark all read</button>
        </div>

        <p v-if="state === 'loading' || state === 'idle'" class="dh-panel__empty pr-bell__state" role="status">Loading notifications…</p>
        <div v-else-if="state === 'error'" class="dh-panel__empty pr-bell__state">
            <p class="pr-bell__msg">Notifications could not be loaded.</p>
            <button type="button" class="dh-mark" @click="load(1)">Try again</button>
        </div>
        <p v-else-if="!items.length" class="dh-panel__empty pr-bell__state">
            Nothing yet. Mentions, review requests and decks shared with you arrive here.
        </p>

        <ul v-else class="dh-panel__list pr-bell__list">
            <li v-for="item in items" :key="item.id" class="pr-bell__row" :data-read="item.read ? '' : null">
                <a v-if="item.url" class="pr-bell__item" :href="item.url" @click="open(item, $event)">
                    <span class="pr-bell__dot" aria-hidden="true"></span>
                    <span class="pr-bell__body">
                        <span class="pr-bell__title"><span v-if="!item.read" class="pr-sr">Unread: </span>{{ item.title }}</span>
                        <span v-if="item.deck?.title" class="pr-bell__deck">{{ item.deck.title }}</span>
                        <span v-if="item.excerpt" class="pr-bell__excerpt">“{{ item.excerpt }}”</span>
                        <span class="pr-bell__meta"><time :datetime="item.created_at" :title="fullDate(item.created_at)">{{ when(item.created_at) }}</time></span>
                    </span>
                </a>
                <div v-else class="pr-bell__item pr-bell__item--gone">
                    <span class="pr-bell__dot" aria-hidden="true"></span>
                    <span class="pr-bell__body">
                        <span class="pr-bell__title"><span v-if="!item.read" class="pr-sr">Unread: </span>{{ item.title }}</span>
                        <span v-if="item.deck?.title" class="pr-bell__deck">{{ item.deck.title }}</span>
                        <span class="pr-bell__meta"><time :datetime="item.created_at" :title="fullDate(item.created_at)">{{ when(item.created_at) }}</time> · No longer available to you</span>
                    </span>
                </div>
            </li>
        </ul>

        <div v-if="state === 'ready' && nextPage" class="dh-panel__foot pr-bell__foot">
            <button type="button" class="dh-mark" :disabled="loadingMore" @click="load(nextPage)">{{ loadingMore ? 'Loading…' : 'Show older' }}</button>
        </div>
        <p class="pr-sr" role="status" aria-live="polite">{{ status }}</p>
    </DotBell>
</template>
