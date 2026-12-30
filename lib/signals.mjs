// Evidence the agent reasons from: similar items (knowledge-base search) and traffic (Analytics visitor counts).
import { kbSearch } from "./ai.mjs";
import { summaryField } from "./profile.mjs";

export async function pool(items, n, fn) {
  const out = new Array(items.length);
  let i = 0;
  await Promise.all(Array.from({ length: Math.min(n, items.length) }, async () => {
    while (i < items.length) { const k = i++; out[k] = await fn(items[k], k); }
  }));
  return out;
}

export const pathOf = (uri) => { try { return new URL(uri).pathname; } catch { return String(uri ?? ""); } };
export const norm = (p) => (p.endsWith("/") ? p : p + "/");

/** Map<itemId, {id, score}[]>: each item's knowledge-base neighbours among the items, self excluded. */
export async function neighbours(items, { collectionId, search = kbSearch, topN = 8, profile } = {}) {
  const extra = profile ? summaryField(profile) : null;
  const byPath = new Map(items.map((i) => [norm(i.path ?? ""), Number(i.id)]));
  const results = await pool(items, 4, async (item) => {
    const query = [item.title, extra ? item[extra] : ""].filter(Boolean).join(" ").trim();
    let citations = [];
    try { citations = query && collectionId ? await search(collectionId, query, topN) : []; } catch { citations = []; }
    const seen = new Set();
    const list = [];
    for (const c of citations) {
      const id = byPath.get(norm(pathOf(c.uri)));
      if (id === undefined || id === Number(item.id) || seen.has(id)) continue;
      seen.add(id);
      list.push({ id, score: Number(c.score) });
    }
    return [Number(item.id), list];
  });
  return new Map(results);
}

/** Is an editable field thin? Terms: one or none. Text: empty. Relations: none. Other kinds don't count. */
function thinField(f, v) {
  if (!f.editable) return false;
  if (f.kind === "terms") return (v ?? []).length <= 1;
  if (f.kind === "text") return !v;
  if (f.kind === "relations") return !(v ?? []).length;
  return false;
}

/** Visitor counts ranked, and the top-quartile items whose metadata is thin. */
export function traffic(items, profile) {
  const ranked = items.map((i) => ({ id: Number(i.id), visitors: Number(i.visitors) || 0 })).sort((a, b) => b.visitors - a.visitors);
  // The busiest quarter, counting only items someone visited: with no visits, nothing is high traffic.
  const top = ranked.slice(0, Math.ceil(ranked.length / 4)).filter((r) => r.visitors > 0);
  const byId = new Map(items.map((i) => [Number(i.id), i]));
  const fields = Object.entries(profile?.fields ?? {});
  const thin = top
    .filter(({ id }) => { const i = byId.get(id); return fields.some(([name, f]) => thinField(f, i[name])); })
    .map(({ id }) => id);
  return { ranked, thin };
}
