<script setup>
// DotSearch: the Dot header search pill. Same markup and classes as blade/search.blade.php (.dsr-*), presentation only.
// It owns no search logic: it emits what the person typed and the host does the searching. Behaviour is the Blade
// script's (js/dot-search.js): opens on focus, closes on outside click or Escape (Escape also blurs), Ctrl/Cmd+K
// focuses the box when a `hint` is given.
// Props mirror the Blade component: name, placeholder, modelValue (value), action, method, label, hint, id, formAttributes
// (the Blade's `form-attributes`: an object of attributes for the <form>, the host's values win).
// hiddenFields: { name: value } (a value may be an array: name[]) rendered as hidden inputs inside the form.
// Slots: `results`, the host's dropdown rows, rendered inside .dsr-panel (when absent there is no panel and no combobox);
// `extra-hidden`, raw markup rendered inside the form (after the hidden fields).
import { computed, onBeforeUnmount, onMounted, ref, useSlots } from 'vue';

const props = defineProps({
    modelValue: { type: String, default: '' },
    name: { type: String, default: 'search' },
    placeholder: { type: String, default: 'Search' },
    action: { type: String, default: null },
    method: { type: String, default: 'get' },
    label: { type: String, default: 'Search' },
    hint: { type: String, default: null },
    // 0.6.0: a hint also binds Ctrl/Cmd+K unless hintKey is false (a platform that owns the key itself)
    hintKey: { type: Boolean, default: true },
    // 0.6.0: the rows are driven from the keyboard by js/dot-search-results.js (the Blade's `results-nav` / `enter-first`)
    resultsNav: { type: Boolean, default: false },
    enterFirst: { type: Boolean, default: false },
    id: { type: String, default: null },
    formAttributes: { type: Object, default: () => ({}) },
    hiddenFields: { type: Object, default: () => ({}) },
    // 0.5.0, as the Blade's `loading`, `loading-text`, `escape-clears` (docs/SEARCH.md "Loading")
    loading: { type: Boolean, default: false },
    loadingText: { type: String, default: null },
    escapeClears: { type: Boolean, default: false },
    // 0.7.0, as the Blade's `page`, `form`, `go`: the pill placed in a page; no <form> of its own (the arrow submits the
    // surrounding form); no arrow, for a live filter
    page: { type: Boolean, default: false },
    form: { type: Boolean, default: true },
    go: { type: Boolean, default: true },
});
const emit = defineEmits(['update:modelValue', 'submit', 'focus', 'close']);

defineOptions({ inheritAttrs: false });

const slots = useSlots();
const root = ref(null);
const input = ref(null);
const open = ref(false);
const closed = ref(false); // Escape was pressed: the panel stays shut until the next focus
// "dsr-<name>", as in the Blade: the same on every render. Pass `id` when two searches with one name share a page.
const inputId = computed(() => props.id || `dsr-${String(props.name).replace(/[^A-Za-z0-9_-]+/g, '-').replace(/^-+|-+$/g, '') || 'search'}`);
const listId = computed(() => `${inputId.value}-list`);
const hasResults = computed(() => !!slots.results || !!props.loadingText);
const hidden = computed(() => Object.entries(props.hiddenFields || {}).flatMap(([n, v]) => (Array.isArray(v) ? v.map((x) => [`${n}[]`, x]) : [[n, v]])));

function onFocus(e) {
    closed.value = false;
    open.value = true;
    emit('focus', e);
}
function close() {
    if (open.value) emit('close');
    open.value = false;
}
function onKeydown(e) {
    if (e.key === 'Escape') {
        // InfoDot: Escape also empties the box (opt in with `escapeClears`)
        if (props.escapeClears && input.value && input.value.value !== '') emit('update:modelValue', '');
        closed.value = true;
        close();
        input.value?.blur();
    }
}
function onFocusout(e) {
    if (e.relatedTarget && root.value && !root.value.contains(e.relatedTarget)) close();
}
function onDocClick(e) {
    if (root.value && !root.value.contains(e.target)) close();
}
function onWindowKey(e) {
    if (props.hint && props.hintKey && (e.ctrlKey || e.metaKey) && !e.altKey && (e.key === 'k' || e.key === 'K')) {
        e.preventDefault();
        input.value?.focus();
    }
}
function onSubmit(e) {
    emit('submit', props.modelValue, e);
    // With an action the browser submits the GET form; without one the host handles it.
    if (!props.action) e.preventDefault();
}

onMounted(() => {
    document.addEventListener('click', onDocClick);
    window.addEventListener('keydown', onWindowKey);
});
onBeforeUnmount(() => {
    document.removeEventListener('click', onDocClick);
    window.removeEventListener('keydown', onWindowKey);
});

defineExpose({ focus: () => input.value?.focus(), blur: () => input.value?.blur(), input });
</script>

<template>
    <div ref="root" class="dsr" :class="{ 'is-open': open, 'dsr--nohint': !hint, 'dsr--page': page, 'dsr--nogo': !go }" data-dsr :data-dsr-shortcut="hint && hintKey ? '' : null" :data-dsr-nav="resultsNav ? '' : null" :data-dsr-enter-first="resultsNav && enterFirst ? '' : null" :data-dsr-loading="loading ? '' : null" :data-dsr-escape-clear="escapeClears ? '' : null" :data-closed="closed ? '' : null" @keydown="onKeydown" @focusout="onFocusout">
        <label :for="inputId" class="dsr-sr">{{ label }}</label>
        <component :is="form ? 'form' : 'div'" v-bind="form ? { role: 'search', method, action: action || null, ...formAttributes } : { class: 'dsr-form' }" @submit="form ? onSubmit($event) : null">
            <template v-if="form">
                <input v-for="(h, i) in hidden" :key="`${h[0]}-${i}`" type="hidden" :name="h[0]" :value="h[1]" />
                <slot name="extra-hidden" />
            </template>
            <input
                v-bind="$attrs"
                :id="inputId"
                ref="input"
                class="dsr-input"
                type="search"
                :name="name"
                :value="modelValue"
                :placeholder="placeholder"
                autocomplete="off"
                :role="hasResults ? 'combobox' : null"
                :aria-autocomplete="hasResults ? 'list' : null"
                :aria-controls="hasResults ? listId : null"
                :aria-expanded="hasResults ? String(open && !closed) : null"
                :aria-busy="loading ? 'true' : null"
                @input="emit('update:modelValue', $event.target.value)"
                @focus="onFocus"
            />
            <kbd v-if="hint" class="dsr-kbd" aria-hidden="true">{{ hint }}</kbd>
            <button v-if="go" type="submit" class="dsr-go" :aria-label="label"><span class="dsr-arrow" aria-hidden="true"></span></button>
        </component>
        <div v-if="hasResults" :id="listId" class="dsr-panel" role="listbox" aria-label="Suggestions" tabindex="-1"><slot name="results" /><p v-if="loadingText" class="dsr-foot dsr-loading" aria-live="polite">{{ loadingText }}</p></div>
    </div>
</template>
