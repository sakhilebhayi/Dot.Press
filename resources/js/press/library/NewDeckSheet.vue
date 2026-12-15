<script setup>
// The New flow, a sheet from the right: Blank, From an outline, Import a PowerPoint file, Templates (only when the
// templates route answers with items). Every tile and label here comes from the server or from the person.
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, shallowRef } from 'vue';
import { router } from '@inertiajs/vue3';
import axios from 'axios';
import { createApi } from '../editor/ui/transport.js';
import { newId } from '../editor/core/doc.js';
import Ico from '../editor/ui/Ico.vue';
import LazyThumb from '../editor/ui/LazyThumb.vue';
import { SIZES, forYouRow, matchTemplate, normalizeTemplates, pinTemplate, previewFrames, recentTemplates, templateCategories } from './libraryModel.js';
import { SlideView } from '../render/index.js';
import TemplateThumb from './TemplateThumb.vue';
import { buildOps, modeLabel, moveBeat, normalizeImport, normalizeOutline, outlineToDeck, titleFromBrief } from './outlineModel.js';

const props = defineProps({
    themes: { type: Array, default: () => [] },
    ai: { type: Object, default: () => ({ mode: 'local' }) },
    pick: { type: String, default: '' },
});
const emit = defineEmits(['close']);

const api = createApi(axios.create({ withCredentials: true, headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' } }));
const box = ref(null);
const tab = ref('blank');
const templates = ref([]);
const tplCategories = ref([]);
const tplFilter = ref('all');
const picked = ref(null);
const tplQuery = ref('');
const recentKeys = ref([]);
const visibleTemplates = computed(() => templates.value.filter((t) => (tplFilter.value === 'all' || t.category === tplFilter.value) && matchTemplate(t, tplQuery.value)));
const searching = computed(() => tplQuery.value.trim() !== '');
// Both rows hide while searching or filtering, and when a process step suggested a template: that one leads.
const browsing = computed(() => !searching.value && tplFilter.value === 'all' && !picked.value);
const recent = computed(() => (browsing.value ? recentTemplates(templates.value, recentKeys.value) : []));
const forYouData = ref(null);
const forYou = computed(() => (browsing.value ? forYouRow(templates.value, forYouData.value) : null));
const tplChips = computed(() => templateCategories(templates.value, tplCategories.value));
const busy = ref(false);
const error = ref('');
let opener = null;

// ---- shared choices ----------------------------------------------------------------------------------
const size = reactive({ id: '16:9', w: 1920, h: 1080 });
const themeId = ref(props.themes[0]?.id || null);
const theme = computed(() => props.themes.find((t) => t.id === themeId.value) || null);
const customOk = computed(() => size.id !== 'custom' || (size.w >= 320 && size.w <= 7680 && size.h >= 320 && size.h <= 7680));
function deckBody(title) {
    const body = { title, size: size.id };
    if (size.id === 'custom') { body.w = Math.round(size.w); body.h = Math.round(size.h); }
    if (theme.value) body.theme = theme.value;
    return body;
}
function applySize(id) {
    const s = SIZES.find((x) => x.id === id);
    if (s && s.id !== 'custom') { size.w = s.w; size.h = s.h; }
}
const open = (id) => router.visit(route('press.editor', { deck: id }));
const swatch = (t) => [t.c?.bg, t.c?.surface, t.c?.accent, t.c?.accent2, t.c?.ink].filter(Boolean);
function fail(e, notFound) {
    busy.value = false;
    error.value = e?.status === 404 && notFound ? notFound : e?.network ? 'The server could not be reached. Check your connection and try again.' : e?.message || 'Something went wrong.';
}

// ---- blank -------------------------------------------------------------------------------------------
const blankTitle = ref('');
async function createBlank() {
    if (busy.value || !customOk.value) return;
    busy.value = true; error.value = '';
    try {
        const deck = await api.post('/api/decks', deckBody(blankTitle.value.trim() || 'Untitled presentation'));
        open(deck.id);
    } catch (e) { fail(e); }
}

// ---- outline -----------------------------------------------------------------------------------------
const FRAMEWORKS = [
    { id: 'auto', label: 'Let the writer choose' },
    { id: 'problem-solution-ask', label: 'Problem, solution, ask' },
    { id: 'situation-complication-resolution', label: 'Situation, complication, resolution' },
    { id: 'pitch', label: 'Pitch: hook, problem, solution, proof, ask' },
    { id: 'status-update', label: 'Status update: done, next, blocked' },
    { id: 'teach', label: 'Teach: context, idea, example, practice' },
];
const brief = reactive({ text: '', source: '', framework: 'auto' });
const step = ref('brief'); // brief | review
const outline = ref(null); // {mode, modeLabel, beats}
const regen = ref(null);
const briefOk = computed(() => brief.text.trim().length >= 12);
const slideCount = computed(() => outline.value?.beats.reduce((n, b) => n + b.slides.length, 0) || 0);
const announced = computed(() => modeLabel(outline.value?.mode || props.ai.mode));

async function fetchOutline(extra = {}) {
    const body = { brief: brief.text.trim(), source: brief.source.trim() || undefined, framework: brief.framework === 'auto' ? undefined : brief.framework, ...extra };
    if (body.source === undefined) delete body.source;
    const res = await api.post('/api/ai/outline', body);
    const out = normalizeOutline(res);
    if (!out) throw Object.assign(new Error('The outline writer answered with something that is not an outline.'), { status: 502 });
    return out;
}
async function draftOutline() {
    if (busy.value || !briefOk.value) return;
    busy.value = true; error.value = '';
    try {
        outline.value = await fetchOutline();
        step.value = 'review';
        busy.value = false;
        await nextTick();
        box.value?.querySelector('.ns-beat input')?.focus();
    } catch (e) { fail(e, 'The outline could not be made right now. Try again, or start from a blank presentation.'); }
}
async function regenerateBeat(beat) {
    if (regen.value) return;
    regen.value = beat.id; error.value = '';
    try {
        const out = await fetchOutline();
        const fresh = out.beats.find((b) => b.beat === beat.beat);
        if (!fresh) throw new Error('That section did not come back in the new draft. Your version is kept.');
        outline.value = { ...outline.value, beats: outline.value.beats.map((b) => (b.id === beat.id ? { ...fresh, id: beat.id, label: beat.label } : b)) };
    } catch (e) { fail(e, 'The outline could not be made right now. Try again in a moment.'); }
    regen.value = null;
}
const mutateBeats = (fn) => { outline.value = { ...outline.value, beats: fn(outline.value.beats) }; };
const renameBeat = (id, label) => mutateBeats((bs) => bs.map((b) => (b.id === id ? { ...b, label } : b)));
const removeBeat = (id) => mutateBeats((bs) => bs.filter((b) => b.id !== id));
const shiftBeat = (id, dir) => mutateBeats((bs) => moveBeat(bs, id, dir));
const setSlide = (bid, sid, title) => mutateBeats((bs) => bs.map((b) => (b.id === bid ? { ...b, slides: b.slides.map((s) => (s.id === sid ? { ...s, title } : s)) } : b)));
const removeSlide = (bid, sid) => mutateBeats((bs) => bs.map((b) => (b.id === bid ? { ...b, slides: b.slides.filter((s) => s.id !== sid) } : b)));
let extra = 0;
function addSlide(bid) { mutateBeats((bs) => bs.map((b) => (b.id === bid ? { ...b, slides: [...b.slides, { id: `n${++extra}`, title: '', points: [], notes: '' }] } : b))); }

const makeId = (taken, prefix) => newId([...taken], prefix);
async function generateDeck() {
    if (busy.value || !outline.value) return;
    const beats = outline.value.beats.map((b) => ({ ...b, slides: b.slides.filter((s) => s.title.trim()).map((s) => ({ ...s, title: s.title.trim() })) })).filter((b) => b.slides.length);
    if (!beats.length) { error.value = 'Keep at least one slide with a claim in it.'; return; }
    busy.value = true; error.value = '';
    try {
        const deck = await api.post('/api/decks', deckBody(titleFromBrief(brief.text)));
        const plan = outlineToDeck(beats, { w: deck.w, h: deck.h }, { makeId });
        for (const chunk of buildOps(deck.slides?.[0]?.id ?? null, plan.sections, plan.slides, { makeId })) {
            await api.post(`/api/decks/${deck.id}/ops`, { client: `outline-${deck.id}`, key: crypto.randomUUID?.() || `k${Date.now()}${Math.random()}`, ops: chunk });
        }
        open(deck.id);
    } catch (e) { fail(e); }
}

// ---- import ------------------------------------------------------------------------------------------
const file = ref(null);
const importTitle = ref('');
const imported = ref(null); // {deckId, notes}
const picker = ref(null);
const over = ref(false);
function pick(f) {
    error.value = '';
    if (!f) { file.value = null; return; }
    if (!/\.pptx$/i.test(f.name)) { error.value = 'Choose a .pptx file. Older .ppt files need to be saved as .pptx first.'; return; }
    if (f.size > 100 * 1024 * 1024) { error.value = 'That file is over 100 MB.'; return; }
    file.value = f;
}
async function importPptx() {
    if (busy.value || !file.value) return;
    busy.value = true; error.value = '';
    try {
        const form = new FormData();
        form.append('file', file.value);
        if (importTitle.value.trim()) form.append('title', importTitle.value.trim());
        const res = await api.post('/api/imports/pptx', form, { headers: { 'Content-Type': 'multipart/form-data' }, timeout: 120000 });
        const out = normalizeImport(res);
        busy.value = false;
        if (!out.deckId) { error.value = 'The import finished but did not say which presentation it made.'; return; }
        if (!out.notes.length) { open(out.deckId); return; }
        imported.value = out;
    } catch (e) { fail(e, 'The PowerPoint file could not be imported. Try again, or save it as .pptx from PowerPoint first.'); }
}

// ---- templates ----------------------------------------------------------------------------------------
async function loadTemplates() {
    try {
        const res = await api.get('/api/templates');
        const pinned = pinTemplate(normalizeTemplates(res), props.pick);
        templates.value = pinned.list;
        picked.value = pinned.picked;
        tplCategories.value = Array.isArray(res?.categories) ? res.categories : [];
        recentKeys.value = Array.isArray(res?.recent) ? res.recent : [];
        forYouData.value = res?.for_you || null;
    } catch { templates.value = []; }
    // A link that named a template lands on the Templates tab, with that template first and focused. It only shows it.
    if (props.pick && templates.value.length) {
        tab.value = 'templates';
        await nextTick();
        (box.value?.querySelector('.ns-tpl.is-picked') || box.value?.querySelector('.ns-tpls--all .ns-tpl'))?.focus();
    }
}
// T5: a template is seen as the deck it makes before anything is made. Every slide, drawn with the template's theme.
const previewing = ref(null);
const pv = shallowRef(null); // {deck, frames} | null while loading
const pvError = ref('');
let pvOpener = null;
async function openPreview(t) {
    pvOpener = document.activeElement;
    previewing.value = t; pv.value = null; pvError.value = ''; error.value = '';
    await nextTick();
    box.value?.querySelector('.ns-pv-back')?.focus();
    try {
        const res = await api.get(`/api/templates/${encodeURIComponent(t.id)}/slides`);
        if (previewing.value?.id === t.id) pv.value = previewFrames(res);
    } catch { if (previewing.value?.id === t.id) pvError.value = 'The slides could not be drawn right now. You can still use the template.'; }
}
async function closePreview() {
    previewing.value = null; pv.value = null;
    await nextTick();
    (pvOpener?.isConnected ? pvOpener : box.value?.querySelector('.ns-tpl.is-picked') || box.value?.querySelector('.ns-tpl'))?.focus();
}

async function useTemplate(t) {
    if (busy.value) return;
    busy.value = true; error.value = '';
    try {
        const body = { title: t.name, template: t.id, size: t.aspect === '4:3' ? '4:3' : t.aspect === '9:16' ? 'portrait' : '16:9' };
        const deck = await api.post('/api/decks', body);
        open(deck.id);
    } catch (e) { fail(e); }
}

const tabs = computed(() => [
    { id: 'blank', label: 'Blank' },
    { id: 'outline', label: 'From an outline' },
    { id: 'import', label: 'Import PowerPoint' },
    ...(templates.value.length ? [{ id: 'templates', label: 'Templates' }] : []),
]);
function go(id) { tab.value = id; error.value = ''; previewing.value = null; }
function onTabKey(e) {
    const btns = [...box.value.querySelectorAll('[role="tab"]')];
    const i = btns.indexOf(document.activeElement);
    const n = { ArrowRight: i + 1, ArrowLeft: i - 1, Home: 0, End: btns.length - 1 }[e.key];
    if (n === undefined) return;
    e.preventDefault();
    const t = btns[(n + btns.length) % btns.length];
    t.focus(); t.click();
}
function close() { emit('close'); nextTick(() => opener?.focus?.()); }
function onKey(e) {
    if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); if (previewing.value) closePreview(); else close(); return; }
    if (e.key === 'Tab') {
        const els = [...box.value.querySelectorAll('button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), a[href], [tabindex="0"]')].filter((el) => el.offsetParent !== null);
        if (!els.length) return;
        const first = els[0]; const last = els[els.length - 1];
        if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
        else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
    }
}
onMounted(async () => {
    opener = document.activeElement;
    document.documentElement.style.overflow = 'hidden';
    await nextTick();
    box.value?.querySelector('input[type="text"]')?.focus();
    loadTemplates();
});
onBeforeUnmount(() => { document.documentElement.style.overflow = ''; });
</script>

<template>
    <Teleport to="body">
        <div class="pr ns-back" @pointerdown.self="close">
            <aside ref="box" class="ns" role="dialog" aria-modal="true" aria-labelledby="ns-title" data-no-shortcuts @keydown="onKey">
                <header class="ns-head">
                    <h2 id="ns-title" class="pr-title">New presentation</h2>
                    <button type="button" class="pr-btn pr-btn--ghost pr-btn--icon" aria-label="Close" @click="close"><Ico name="close" /></button>
                </header>
                <div class="ns-tabs" role="tablist" aria-label="How to start" @keydown="onTabKey">
                    <button v-for="t in tabs" :key="t.id" type="button" role="tab" class="ns-tab" :class="{ 'is-on': tab === t.id }" :aria-selected="tab === t.id" :tabindex="tab === t.id ? 0 : -1" @click="go(t.id)">{{ t.label }}</button>
                </div>

                <div class="ns-body pr-scroll">
                    <p v-if="error" class="ns-error" role="alert"><span class="pr-bead pr-bead--bad pr-bead--sm" aria-hidden="true"></span>{{ error }}</p>

                    <!-- blank -->
                    <form v-if="tab === 'blank'" class="ns-form" role="tabpanel" @submit.prevent="createBlank">
                        <div>
                            <label class="pr-label" for="ns-title-in">Title</label>
                            <input id="ns-title-in" v-model="blankTitle" type="text" class="pr-field" maxlength="255" placeholder="Untitled presentation" autocomplete="off" />
                        </div>
                        <fieldset class="ns-set">
                            <legend class="pr-label">Slide size</legend>
                            <div class="ns-sizes">
                                <label v-for="s in SIZES" :key="s.id" class="ns-size" :class="{ 'is-on': size.id === s.id }">
                                    <input v-model="size.id" type="radio" name="size" :value="s.id" class="pr-sr" @change="applySize(s.id)" />
                                    <span class="ns-shape" :style="{ aspectRatio: `${s.w} / ${s.h}` }" aria-hidden="true"></span>
                                    <span class="ns-size-t">{{ s.label }}</span>
                                    <span class="ns-size-n pr-state">{{ s.note }}</span>
                                </label>
                            </div>
                            <div v-if="size.id === 'custom'" class="ns-custom">
                                <label class="ns-num"><span class="pr-label">Width</span><input v-model.number="size.w" type="number" min="320" max="7680" class="pr-field" /></label>
                                <label class="ns-num"><span class="pr-label">Height</span><input v-model.number="size.h" type="number" min="320" max="7680" class="pr-field" /></label>
                                <p class="pr-hint">Between 320 and 7680, in slide units.</p>
                            </div>
                        </fieldset>
                        <fieldset v-if="themes.length" class="ns-set">
                            <legend class="pr-label">Theme</legend>
                            <div class="ns-themes">
                                <label v-for="t in themes" :key="t.id" class="ns-theme" :class="{ 'is-on': themeId === t.id }">
                                    <input v-model="themeId" type="radio" name="theme" :value="t.id" class="pr-sr" />
                                    <span class="ns-swatch" aria-hidden="true"><i v-for="(c, i) in swatch(t)" :key="i" :style="{ background: c }"></i></span>
                                    <span class="ns-theme-n">{{ t.name }}</span>
                                </label>
                            </div>
                        </fieldset>
                        <button type="submit" class="pr-btn pr-btn--primary ns-go" :disabled="busy || !customOk">{{ busy ? 'Making it' : 'Create presentation' }}</button>
                    </form>

                    <!-- outline: brief -->
                    <form v-else-if="tab === 'outline' && step === 'brief'" class="ns-form" role="tabpanel" @submit.prevent="draftOutline">
                        <p class="ns-mode"><span class="pr-chip">{{ modeLabel(ai.mode) }}</span><span class="pr-hint">{{ ai.mode === 'ai' ? 'Your brief is sent to the AI model to draft the outline.' : 'The outline is drafted by rules on this server. Nothing is sent to an AI model.' }}</span></p>
                        <div>
                            <label class="pr-label" for="ns-brief">What is the presentation for?</label>
                            <textarea id="ns-brief" v-model="brief.text" class="pr-field" rows="4" maxlength="4000" placeholder="Explain to the board why churn doubled in Q3 and what we will do about it" />
                            <p class="pr-hint">A sentence or two: who is listening and what you want from them.</p>
                        </div>
                        <div>
                            <label class="pr-label" for="ns-source">Source text <span class="pr-muted">(optional)</span></label>
                            <textarea id="ns-source" v-model="brief.source" class="pr-field" rows="5" maxlength="20000" placeholder="Paste notes, a report or an article to draw the claims from" />
                        </div>
                        <div>
                            <label class="pr-label" for="ns-fw">Narrative</label>
                            <select id="ns-fw" v-model="brief.framework" class="pr-field"><option v-for="f in FRAMEWORKS" :key="f.id" :value="f.id">{{ f.label }}</option></select>
                        </div>
                        <details class="ns-more">
                            <summary>Size and theme</summary>
                            <div class="ns-inline">
                                <label class="ns-num"><span class="pr-label">Size</span><select v-model="size.id" class="pr-field" @change="applySize(size.id)"><option v-for="s in SIZES.filter((x) => x.id !== 'custom')" :key="s.id" :value="s.id">{{ s.label }} {{ s.note }}</option></select></label>
                                <label v-if="themes.length" class="ns-num"><span class="pr-label">Theme</span><select v-model="themeId" class="pr-field"><option v-for="t in themes" :key="t.id" :value="t.id">{{ t.name }}</option></select></label>
                            </div>
                        </details>
                        <button type="submit" class="pr-btn pr-btn--primary ns-go" :disabled="busy || !briefOk">{{ busy ? 'Drafting' : 'Draft the outline' }}</button>
                    </form>

                    <!-- outline: review -->
                    <div v-else-if="tab === 'outline'" class="ns-form" role="tabpanel">
                        <p class="ns-mode"><span class="pr-chip">{{ announced }}</span><span class="pr-hint">Edit the claims, then make the presentation. {{ slideCount }} {{ slideCount === 1 ? 'slide' : 'slides' }} in {{ outline.beats.length }} {{ outline.beats.length === 1 ? 'section' : 'sections' }}.</span></p>
                        <ol class="ns-beats">
                            <li v-for="(b, bi) in outline.beats" :key="b.id" class="ns-beat" :aria-busy="regen === b.id">
                                <div class="ns-beat-h">
                                    <span class="ns-beat-n pr-state">{{ bi + 1 }}</span>
                                    <input :value="b.label" type="text" class="pr-field ns-beat-in" maxlength="120" :aria-label="`Section ${bi + 1} name`" @input="renameBeat(b.id, $event.target.value)" />
                                    <div class="ns-beat-tools">
                                        <button type="button" class="pr-btn pr-btn--ghost pr-btn--icon pr-btn--sm" :disabled="bi === 0" :aria-label="`Move ${b.label} up`" @click="shiftBeat(b.id, -1)"><Ico name="chevronUp" size="sm" /></button>
                                        <button type="button" class="pr-btn pr-btn--ghost pr-btn--icon pr-btn--sm" :disabled="bi === outline.beats.length - 1" :aria-label="`Move ${b.label} down`" @click="shiftBeat(b.id, 1)"><Ico name="chevronDown" size="sm" /></button>
                                        <button v-if="outline.mode === 'ai'" type="button" class="pr-btn pr-btn--ghost pr-btn--icon pr-btn--sm" :disabled="!!regen" :aria-label="`Write ${b.label} again`" data-tip="Write again" @click="regenerateBeat(b)"><Ico name="refresh" size="sm" /></button>
                                        <button type="button" class="pr-btn pr-btn--ghost pr-btn--icon pr-btn--sm" :aria-label="`Delete ${b.label}`" @click="removeBeat(b.id)"><Ico name="trash" size="sm" /></button>
                                    </div>
                                </div>
                                <ul class="ns-claims">
                                    <li v-for="s in b.slides" :key="s.id" class="ns-claim">
                                        <span class="pr-bead pr-bead--sm" aria-hidden="true"></span>
                                        <span class="ns-claim-f">
                                            <input :value="s.title" type="text" class="pr-field" maxlength="200" aria-label="Claim" placeholder="Say what is true" @input="setSlide(b.id, s.id, $event.target.value)" />
                                            <span v-if="s.need && s.title === b.label" class="ns-need pr-small pr-muted">Placeholder. {{ s.need }} Write the claim, or delete the slide.</span>
                                        </span>
                                        <button type="button" class="pr-btn pr-btn--ghost pr-btn--icon pr-btn--sm" aria-label="Delete this slide" @click="removeSlide(b.id, s.id)"><Ico name="close" size="sm" /></button>
                                    </li>
                                </ul>
                                <button type="button" class="pr-btn pr-btn--ghost pr-btn--sm ns-add" @click="addSlide(b.id)"><Ico name="plus" size="sm" />Add a slide</button>
                            </li>
                        </ol>
                        <p v-if="!outline.beats.length" class="pr-muted">Nothing on this line yet. Go back and draft it again.</p>
                        <div class="ns-foot">
                            <button type="button" class="pr-btn" :disabled="busy" @click="step = 'brief'">Back</button>
                            <button v-if="outline.mode === 'ai'" type="button" class="pr-btn" :disabled="busy" @click="draftOutline"><Ico name="refresh" size="sm" />Write it all again</button>
                            <button v-else type="button" class="pr-btn" :disabled="busy" data-tip="Local rules give the same draft every time" @click="draftOutline"><Ico name="refresh" size="sm" />Reset my edits</button>
                            <button type="button" class="pr-btn pr-btn--primary ns-grow" :disabled="busy || !slideCount" @click="generateDeck">{{ busy ? 'Making it' : `Make ${slideCount} ${slideCount === 1 ? 'slide' : 'slides'}` }}</button>
                        </div>
                    </div>

                    <!-- import -->
                    <div v-else-if="tab === 'import'" class="ns-form" role="tabpanel">
                        <template v-if="!imported">
                            <div class="ns-drop" :class="{ 'is-over': over, 'has-file': file }" @dragover.prevent="over = true" @dragleave="over = false" @drop.prevent="over = false; pick($event.dataTransfer.files[0])">
                                <input ref="picker" type="file" accept=".pptx,application/vnd.openxmlformats-officedocument.presentationml.presentation" class="pr-sr" aria-label="PowerPoint file" @change="pick($event.target.files[0])" />
                                <Ico name="upload" size="lg" />
                                <p v-if="!file" class="ns-drop-t">Drop a .pptx file here</p>
                                <p v-else class="ns-drop-t">{{ file.name }}</p>
                                <p class="pr-hint">{{ file ? `${(file.size / 1048576).toFixed(1)} MB` : 'or' }}</p>
                                <button type="button" class="pr-btn" @click="picker.click()">{{ file ? 'Choose another' : 'Choose a file' }}</button>
                            </div>
                            <div>
                                <label class="pr-label" for="ns-imp-title">Title <span class="pr-muted">(optional, defaults to the file name)</span></label>
                                <input id="ns-imp-title" v-model="importTitle" type="text" class="pr-field" maxlength="255" autocomplete="off" />
                            </div>
                            <p class="pr-hint">Text, pictures, shapes, tables and charts are converted. What could not be converted is listed when it finishes.</p>
                            <button type="button" class="pr-btn pr-btn--primary ns-go" :disabled="busy || !file" @click="importPptx">{{ busy ? 'Converting' : 'Import' }}</button>
                        </template>
                        <template v-else>
                            <h3 class="pr-title ns-rep-t">Imported, with notes</h3>
                            <p class="pr-hint">These things could not be converted exactly. The rest came across.</p>
                            <ul class="ns-report">
                                <li v-for="(n, i) in imported.notes" :key="i" class="ns-report-i"><span class="pr-bead pr-bead--sm" :class="n.kind === 'skipped' ? 'pr-bead--warn' : ''" aria-hidden="true"></span><span>{{ n.text }}</span></li>
                            </ul>
                            <button type="button" class="pr-btn pr-btn--primary ns-go" @click="open(imported.deckId)">Open the presentation</button>
                        </template>
                    </div>

                    <!-- templates: the preview of one (T5) -->
                    <div v-else-if="tab === 'templates' && previewing" class="ns-form ns-pv" role="tabpanel" aria-labelledby="ns-pv-title">
                        <div>
                            <button type="button" class="pr-btn pr-btn--ghost pr-btn--sm ns-pv-back" @click="closePreview"><Ico name="chevronLeft" size="sm" />All templates</button>
                        </div>
                        <header class="ns-pv-head">
                            <p class="pr-state pr-muted">{{ previewing.categoryName || 'Template' }} · {{ previewing.slides }} {{ previewing.slides === 1 ? 'slide' : 'slides' }}<template v-if="pv?.sections"> in {{ pv.sections }} {{ pv.sections === 1 ? 'section' : 'sections' }}</template><template v-if="previewing.standard.place"> · {{ previewing.standard.place }}</template><template v-if="previewing.standard.version"> · Version {{ previewing.standard.version }}</template></p>
                            <h3 id="ns-pv-title" class="pr-title">{{ previewing.name }}</h3>
                            <p v-if="previewing.blurb" class="ns-pv-blurb">{{ previewing.blurb }}</p>
                            <p v-if="previewing.narrative" class="pr-small pr-muted">Its line: {{ previewing.narrative }}</p>
                        </header>
                        <p v-if="previewing.standard.sample || previewing.standard.notice" class="ns-pv-note"><span class="pr-bead pr-bead--sm" aria-hidden="true"></span><span>{{ [previewing.standard.sample ? 'It comes with sample words and figures. Replace them with your own before you present it.' : '', previewing.standard.notice].filter(Boolean).join(' ') }}</span></p>

                        <p v-if="pvError" class="pr-small pr-muted" role="status">{{ pvError }}</p>
                        <p v-else-if="!pv" class="pr-small pr-muted" role="status" aria-live="polite">Drawing the slides…</p>
                        <ol v-else class="ns-pv-slides" :aria-label="`The ${pv.frames.length} slides of ${previewing.name}`">
                            <li v-for="f in pv.frames" :key="f.n" class="ns-pv-slide">
                                <p v-if="f.section" class="ns-pv-sec pr-state">{{ f.section }}</p>
                                <div class="ns-pv-frame">
                                    <span class="ns-pv-n pr-state" aria-hidden="true">{{ f.n }}</span>
                                    <span class="ns-tpl-thumb" :style="{ aspectRatio: `${pv.deck.w} / ${pv.deck.h}` }"><SlideView :slide="f.slide" :deck="pv.deck" mode="thumb" /></span>
                                </div>
                                <p class="ns-pv-title pr-small"><span class="pr-sr">Slide {{ f.n }}: </span>{{ f.title || 'Untitled slide' }}</p>
                            </li>
                        </ol>

                        <div class="ns-foot">
                            <button type="button" class="pr-btn" :disabled="busy" @click="closePreview">Back</button>
                            <button type="button" class="pr-btn pr-btn--primary ns-grow" :disabled="busy" @click="useTemplate(previewing)">{{ busy ? 'Making it' : 'Use this template' }}</button>
                        </div>
                    </div>

                    <!-- templates -->
                    <div v-else-if="tab === 'templates'" class="ns-form" role="tabpanel">
                        <div class="ns-find">
                            <label class="pr-label" for="ns-tpl-q">Find a template</label>
                            <input id="ns-tpl-q" v-model="tplQuery" type="search" class="dsr-filter" maxlength="100" placeholder="Pitch, board, lesson…" autocomplete="off" />
                            <p class="pr-hint" role="status" aria-live="polite">{{ !searching ? '' : visibleTemplates.length === 0 ? 'No template matches.' : visibleTemplates.length === 1 ? '1 template matches.' : `${visibleTemplates.length} templates match.` }}</p>
                        </div>
                        <div class="ns-chips" role="group" aria-label="Template category">
                            <button type="button" class="ns-chip" :class="{ 'is-on': tplFilter === 'all' }" :aria-pressed="tplFilter === 'all'" @click="tplFilter = 'all'">All <span class="pr-state">{{ templates.length }}</span></button>
                            <button v-for="c in tplChips" :key="c.id" type="button" class="ns-chip" :class="{ 'is-on': tplFilter === c.id }" :aria-pressed="tplFilter === c.id" @click="tplFilter = c.id">{{ c.name }} <span class="pr-state">{{ c.count }}</span></button>
                        </div>

                        <section v-if="forYou" class="ns-tplset" aria-labelledby="ns-foryou">
                            <h3 id="ns-foryou" class="ns-tplset-h pr-state">For your business</h3>
                            <p class="pr-small pr-muted ns-tplwhy">{{ forYou.reason }}</p>
                            <ul class="ns-tpls">
                                <li v-for="t in forYou.templates" :key="`f-${t.id}`">
                                    <button type="button" class="ns-tpl" :disabled="busy" :aria-label="`Preview the template ${t.name}, ${t.slides} slides`" @click="openPreview(t)">
                                        <TemplateThumb :template-id="t.id" />
                                        <span class="ns-tpl-n">{{ t.name }}</span>
                                        <span class="ns-tpl-b pr-small pr-muted">{{ t.blurb }}</span>
                                        <span v-if="t.slides" class="pr-state pr-muted">{{ t.slides }} slides</span>
                                    </button>
                                </li>
                            </ul>
                        </section>

                        <section v-if="recent.length" class="ns-tplset" aria-labelledby="ns-recent">
                            <h3 id="ns-recent" class="ns-tplset-h pr-state">Recently used</h3>
                            <ul class="ns-tpls">
                                <li v-for="t in recent" :key="`r-${t.id}`">
                                    <button type="button" class="ns-tpl" :disabled="busy" :aria-label="`Preview the template ${t.name}, ${t.slides} slides`" @click="openPreview(t)">
                                        <TemplateThumb :template-id="t.id" />
                                        <span class="ns-tpl-n">{{ t.name }}</span>
                                        <span v-if="t.slides" class="pr-state pr-muted">{{ t.slides }} slides</span>
                                    </button>
                                </li>
                            </ul>
                        </section>

                        <p v-if="picked && tplFilter === 'all' && !searching" class="pr-small pr-muted">The first template is the one suggested for the step you came from. Look at it, or any other, then start.</p>
                        <section class="ns-tplset" :aria-label="recent.length || forYou ? 'Every template' : undefined">
                            <h3 v-if="recent.length || forYou" class="ns-tplset-h pr-state">Every template</h3>
                            <ul v-if="visibleTemplates.length" class="ns-tpls ns-tpls--all">
                                <li v-for="t in visibleTemplates" :key="t.id">
                                    <button type="button" class="ns-tpl" :class="{ 'is-picked': picked && t.id === picked.id }" :disabled="busy" :aria-label="`Preview the template ${t.name}, ${t.slides} slides`" @click="openPreview(t)">
                                        <TemplateThumb :template-id="t.id" />
                                        <span v-if="picked && t.id === picked.id" class="ns-tpl-pick pr-state">Suggested</span>
                                        <span class="ns-tpl-n">{{ t.name }}</span>
                                        <span class="ns-tpl-b pr-small pr-muted">{{ t.blurb }}</span>
                                        <span v-if="t.slides" class="pr-state pr-muted">{{ t.slides }} slides</span>
                                    </button>
                                </li>
                            </ul>
                            <div v-else class="ns-tplnone">
                                <p class="pr-muted">No template matches “{{ tplQuery.trim().slice(0, 40) }}”<template v-if="tplFilter !== 'all'"> in this category</template>. Try a shorter word, or draft it from an outline.</p>
                                <button type="button" class="pr-btn pr-btn--sm" @click="tplQuery = ''; tplFilter = 'all'">Clear the search</button>
                            </div>
                        </section>
                    </div>
                </div>
            </aside>
        </div>
    </Teleport>
</template>
