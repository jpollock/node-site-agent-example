// The suggestion model: what the agent may propose (from the site profile), and the stable key that lets a rejected
// or applied suggestion be recognised on later runs.
import { createHash } from "node:crypto";
import { buildTypes, structureKinds } from "./profile.mjs";

/** @typedef {{key:string,type:string,item_id:number,field:string,current:any,proposed:any,reason:string,evidence:string[],status:"open"}} FieldSuggestion */
/** @typedef {{key:string,type:"structure",kind:string,items:number[],title:string,reason:string,evidence:string[],status:"open"}} StructureSuggestion */

const sha8 = (s) => createHash("sha1").update(s).digest("hex").slice(0, 8);

/** Link suggestions are keyed by their target; everything else by a hash of the proposed value. */
export function suggestionKey(s, op) {
  if (s.type === "structure") {
    const items = [...(s.items ?? [])].map(Number).sort((a, b) => a - b);
    return `structure:${s.kind}:${sha8(`${s.kind}|${items.join(",")}|${s.title ?? ""}`)}`;
  }
  if (op === "add" || op === "remove") return `${s.type}:${s.item_id}:${Number(s.proposed)}`;
  return `${s.type}:${s.item_id}:${sha8(JSON.stringify(s.proposed))}`;
}

const DATE_RE = /^\d{4}-\d{2}-\d{2}$/;
const PERIOD_RE = /^\d{4}-(\d{2}|Q[1-4])$/;
const sortedSlugs = (a) => [...a].map(String).sort();
const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);

/**
 * Would a link from source to target show the target to people who can't see it? More restricted, or both in the
 * grouped audience with different readers. Unknown audiences count as the most restricted. No audience rules: never.
 */
export function narrower(target, source, audience) {
  if (!audience) return false;
  const rank = (item) => { const r = audience.order.indexOf(item?.audience); return r < 0 ? audience.order.length : r; };
  if (rank(target) > rank(source)) return true;
  return audience.grouped !== undefined && target?.audience === audience.grouped && source?.audience === audience.grouped
    && String(target.share_key ?? "") !== String(source.share_key ?? "");
}

/** The item's live value for a suggestion. Link suggestions use presence of the target. */
function currentValue(t, item, proposed) {
  const v = item[t.field];
  if (t.op === "primary") return Number(v ?? 0);
  if (t.op === "add" || t.op === "remove") return (v ?? []).map(Number).includes(Number(proposed));
  if (t.kind === "terms") return sortedSlugs(v ?? []);
  if (t.kind === "relation") return Number(v ?? 0);
  return String(v ?? "");
}

/** Returns the proposed value in canonical form, or undefined when it's not allowed. */
function checkValue(t, item, proposed, { byId, terms, today }) {
  const f = t.spec;
  if (t.op === "primary") {
    const ids = new Set((terms[t.of] ?? []).map((x) => Number(x.id)));
    return ids.has(Number(proposed)) ? Number(proposed) : undefined;
  }
  switch (t.kind) {
    case "terms": {
      if (!Array.isArray(proposed) || !proposed.length) return undefined;
      const known = new Set((terms[t.field] ?? []).map((x) => String(x.slug)));
      const slugs = sortedSlugs(new Set(proposed.map(String)));
      return slugs.every((s) => known.has(s)) ? slugs : undefined;
    }
    case "relations": {
      const id = Number(proposed);
      return id !== item.id && byId.has(id) ? id : undefined;
    }
    case "relation": {
      const id = Number(proposed);
      if (id === 0) return 0;
      const target = byId.get(id);
      return target && id !== item.id && (!f.target_type || target.type === f.target_type) ? id : undefined;
    }
    case "text": {
      // Plain text only: no markup and no control characters, so nothing applied can carry HTML into a theme.
      const v = typeof proposed === "string" ? proposed.trim() : "";
      return v && v.length <= f.max && !/[<>\u0000-\u001f\u007f]/.test(v) ? v : undefined;
    }
    case "date": {
      if (typeof proposed !== "string" || !(f.format === "period" ? PERIOD_RE : DATE_RE).test(proposed)) return undefined;
      return f.future && !(proposed > today) ? undefined : proposed;
    }
    default: return undefined;
  }
}

/**
 * Keeps only in-scope, new, allowed suggestions; fills key, field, current and status. Pure.
 * Rule order: unknown-type, unknown-item, not-owner, bad-value, no-change, narrower-audience, decided, duplicate, cap.
 */
export function validate(candidates, { profile, items, terms = {}, decided = { rejected: [], applied: [] }, today }) {
  const types = buildTypes(profile);
  const kinds = structureKinds(profile);
  const caps = profile.caps;
  const byId = new Map(items.map((i) => [Number(i.id), i]));
  const done = new Set([...(decided.rejected ?? []), ...(decided.applied ?? [])]);
  const seen = new Set();
  const counts = { field: 0, structure: 0 };
  const kept = [], dropped = [];
  const drop = (suggestion, why) => dropped.push({ suggestion, why });

  for (const c of Array.isArray(candidates) ? candidates : []) {
    if (!c || typeof c !== "object") { drop(c, "unknown-type"); continue; }
    const reason = typeof c.reason === "string" ? c.reason.trim() : "";
    const evidence = Array.isArray(c.evidence) ? c.evidence.map(String).slice(0, 8) : [];
    let out, op;

    if (c.type === "structure") {
      if (!kinds.includes(c.kind)) { drop(c, "unknown-type"); continue; }
      const ids = (Array.isArray(c.items) ? c.items : []).map(Number);
      if (!ids.length || !ids.every((id) => byId.has(id))) { drop(c, "unknown-item"); continue; }
      const title = typeof c.title === "string" ? c.title.trim() : "";
      if (!title || !reason) { drop(c, "bad-value"); continue; }
      out = { type: "structure", kind: c.kind, items: ids, title, reason, evidence, status: "open" };
    } else {
      const t = typeof c.type === "string" ? types.get(c.type) : undefined;
      if (!t) { drop(c, "unknown-type"); continue; }
      op = t.op;
      const item = byId.get(Number(c.item_id));
      if (!item) { drop(c, "unknown-item"); continue; }
      if (profile.scope.owner_only && !item.author_is_owner) { drop(c, "not-owner"); continue; }
      const proposed = checkValue(t, item, c.proposed, { byId, terms, today });
      if (proposed === undefined || !reason) { drop(c, "bad-value"); continue; }
      const current = currentValue(t, item, proposed);
      const unchanged = op === "add" ? current === true : op === "remove" ? current === false : same(current, proposed);
      if (unchanged) { drop(c, "no-change"); continue; }
      const links = op === "add" || (t.kind === "relation" && proposed !== 0);
      if (links && narrower(byId.get(proposed), item, profile.audience)) { drop(c, "narrower-audience"); continue; }
      out = { type: c.type, item_id: item.id, field: t.field, current, proposed, reason, evidence, status: "open" };
    }

    out.key = suggestionKey(out, op);
    if (done.has(out.key)) { drop(c, "decided"); continue; }
    if (seen.has(out.key)) { drop(c, "duplicate"); continue; }
    const bucket = out.type === "structure" ? "structure" : "field";
    if (counts[bucket] >= caps[bucket]) { drop(c, "cap"); continue; }
    seen.add(out.key);
    counts[bucket]++;
    kept.push(out);
  }
  return { kept, dropped };
}
