// A slide's name follows its headline while the two still match (T7).
//
//   followSlideNames(doc, ops) -> ops, with a `slide.set` title added after any edit to a slide's title element
//                                 whose slide name was that headline's text.
//
// Template and outline slides are named after their headline when they are made. Without this, editing the headline
// left the old words in the slide list. A name that differs from the headline was chosen by someone and is kept.
// The added op rides in the same batch, so one undo puts the headline and the name back together.
import { docText } from './doc.js';

const plain = (d) => docText(d).trim().replace(/\s*\n+\s*/g, ' ');
// Templates store at most 90 characters of the headline, cut with "..." (Compose::slide).
const sameName = (name, text) => name === text || (text.length > 90 && name === `${text.slice(0, 87)}...`);

export function followSlideNames(doc, ops) {
  const extra = [];
  const named = new Set(ops.filter((o) => o.op === 'slide.set' && 'title' in o).map((o) => String(o.id)));
  for (const op of ops) {
    if (op.op !== 'el.set' || !op.p || !('doc' in op.p)) continue;
    const slideId = String(op.slide);
    if (named.has(slideId)) continue;
    const slide = doc.slides.find((s) => s.id === slideId);
    const el = slide?.els.find((e) => e.id === op.id);
    if (!el || el.type !== 'text' || el.role !== 'title' || el.hide) continue;
    const name = String(slide.title || '').trim();
    const before = plain(el.doc);
    const after = plain(op.p.doc).slice(0, 255);
    if (!name || !after || after === before || !sameName(name, before)) continue;
    extra.push({ op: 'slide.set', id: slideId, title: after });
    named.add(slideId);
  }
  return extra.length ? [...ops, ...extra] : ops;
}
