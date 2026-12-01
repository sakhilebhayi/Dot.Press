/**
 * Which shortcut scope a keydown belongs to in the editor shell ('canvas', 'spine' or null for "leave it to the browser").
 *
 * Tab and Shift+Tab are only taken over (select next / previous element) when focus is genuinely on the slide: the stage
 * viewport itself or an element proxy. Anywhere else, including body, html, the <main> skip target and the contextual bar,
 * Tab is real focus movement, so the browser keeps it (WCAG 2.1.2, no keyboard trap; R3-01).
 *
 *   keyScope(event, doc = globalThis.document) -> 'canvas' | 'spine' | null
 */
export const FORM = 'input, textarea, select, [contenteditable=""], [contenteditable="true"], .ProseMirror';
const STAGE = '[data-keyscope="stage"]';
const isElement = (t) => !!t && typeof t === 'object' && typeof t.closest === 'function' && typeof t.matches === 'function';

/** True when the target is the slide itself: the stage viewport or one of its element proxies. */
export function onSlide(t) {
  return isElement(t) && (t.matches(STAGE) || !!t.closest('.es-proxy'));
}

export function keyScope(e, doc = globalThis.document) {
  const t = e.target;
  if (e.key === 'Tab') return onSlide(t) ? 'canvas' : null;
  if (!isElement(t)) return 'canvas';
  if (t.closest(FORM)) return null;
  if (t.closest('[role="dialog"], [role="menu"], [role="menuitem"], [data-no-shortcuts]')) return null;
  if (t.closest('[data-keyscope="spine"]')) return 'spine';
  if (t.closest(STAGE) || t === doc?.body || t === doc?.documentElement) return 'canvas';
  if (t.closest('button, a, [role="button"], [role="tab"]') && !(e.metaKey || e.ctrlKey || e.altKey)) return null;
  return 'canvas';
}
