// The site profile: one JSON file that describes the site's content model (which post types, which fields the
// organizer may propose changes to, and the optional audience rules). The plugin loads it, checks it, and sends it
// with the items, so the app and the site never disagree. The same rules are in wordpress/site-organizer.php
// (site_organizer_check_profile and site_organizer_types); keep the two in step.

export const KINDS = ["terms", "relations", "relation", "text", "date"];

/** Fields the organizer must never write, whatever a profile says. */
const RESERVED = new Set(["id", "type", "title", "path", "text", "modified", "audience", "share_key", "author_is_owner", "visitors", "content", "status", "slug", "author", "password"]);
const TYPE_RE = /^[a-z][a-z0-9-]*$/;
const NAME_RE = /^[a-z][a-z0-9_]*$/;

const dash = (name) => name.replace(/_/g, "-");

/**
 * Checks a profile and fills defaults. Returns { profile } or { error }. Pure.
 * The rules here decide what the organizer can ever propose, so anything unclear is an error rather than a guess.
 */
export function checkProfile(raw) {
  const fail = (error) => ({ error });
  if (!raw || typeof raw !== "object") return fail("profile is not an object");
  const p = structuredClone(raw);
  if (typeof p.name !== "string" || !p.name) return fail("profile needs a name");
  if (!Array.isArray(p.content) || !p.content.length) return fail("profile needs at least one content type");
  for (const c of p.content) if (!c || typeof c.post_type !== "string" || !c.post_type) return fail("each content entry needs a post_type");
  if (!p.fields || typeof p.fields !== "object" || Array.isArray(p.fields)) return fail("profile needs fields");

  for (const c of p.content) if (c.body_meta != null && typeof c.body_meta !== "string") return fail("body_meta must be a meta key");
  const audience = p.audience ?? null;
  if (audience !== null) {
    if (typeof audience.meta !== "string" || !Array.isArray(audience.order) || !audience.order.length) return fail("audience needs meta and order");
    audience.default ??= audience.order[0];
    if (!audience.order.includes(audience.default)) return fail("audience default must be in order");
    if (audience.grouped != null && !audience.order.includes(audience.grouped)) return fail("audience grouped must be in order");
    // group_meta (who a grouped item is shared with) stays on the site: the plugin removes it before sending the
    // profile, and sends only a fingerprint per item (share_key). So the app doesn't require it.
  }
  // Keys no field may write: the audience and its reader list, deck-style body meta, and the visitor counter.
  const bodyKeys = p.content.map((c) => c.body_meta).filter(Boolean);
  const forbiddenKeys = new Set([audience?.meta, audience?.group_meta, ...bodyKeys, typeof p.signals?.visitors === "string" ? p.signals.visitors : null].filter(Boolean));
  if (audience && bodyKeys.some((k) => k === audience.meta || k === audience.group_meta)) return fail("body_meta can't be an audience key");
  const primaries = new Set(Object.values(p.fields).map((f) => f?.primary).filter((k) => k != null));

  const storage = new Set();
  for (const [name, f] of Object.entries(p.fields)) {
    if (!NAME_RE.test(name)) return fail(`field name ${name} must be lower case letters, digits and _`);
    if (RESERVED.has(name) || forbiddenKeys.has(name)) return fail(`field ${name} is reserved`);
    if (!f || !KINDS.includes(f.kind)) return fail(`field ${name} has an unknown kind`);
    f.editable = f.editable !== false;
    f.label ??= name.replace(/_/g, " ");
    if (f.kind === "terms") {
      if (typeof f.taxonomy !== "string" || !f.taxonomy) return fail(`terms field ${name} needs a taxonomy`);
      if (f.primary != null && (!NAME_RE.test(f.primary) || RESERVED.has(f.primary) || forbiddenKeys.has(f.primary) || p.fields[f.primary])) return fail(`field ${name} has a bad primary key`);
      if (f.primary == null) delete f.primary;
    } else {
      if (f.source != null && !(f.kind === "text" && f.source === "excerpt")) return fail(`field ${name}: only a text field can use source excerpt`);
      if (f.source == null) delete f.source;
      f.meta ??= name;
      if (typeof f.meta !== "string" || forbiddenKeys.has(f.meta) || RESERVED.has(f.meta) || primaries.has(f.meta) || f.meta.startsWith("_")) return fail(`field ${name} would write a reserved key`);
    }
    if (f.kind === "text") {
      f.max ??= 160;
      if (!Number.isInteger(f.max) || f.max < 1) return fail(`text field ${name} needs a positive max`);
    }
    if (f.kind === "date") {
      f.format ??= "date";
      if (!["date", "period"].includes(f.format)) return fail(`date field ${name} has an unknown format`);
      f.future = f.future === true;
    }
    const key = f.kind === "terms" ? `tax:${f.taxonomy}` : f.source === "excerpt" ? "excerpt" : `meta:${f.meta}`;
    if (storage.has(key)) return fail(`two fields write the same place (${key})`);
    storage.add(key);
  }

  if (p.grouping != null && p.fields[p.grouping]?.kind !== "terms") return fail("grouping must name a terms field");
  if (p.series != null && p.fields[p.series]?.kind !== "relation") return fail("series must name a relation field");
  if (p.grouping == null) delete p.grouping;
  if (p.series == null) delete p.series;
  if (audience && audience.grouped == null) delete audience.grouped;
  p.scope = { owner_only: p.scope?.owner_only === true };
  p.signals = { visitors: typeof p.signals?.visitors === "string" ? p.signals.visitors : null };
  p.caps = { field: Math.min(15, Number(p.caps?.field ?? 15)), structure: Math.min(3, Number(p.caps?.structure ?? 3)) };
  p.audience = audience;

  const types = buildTypes(p);
  if (types.error) return fail(types.error);
  return { profile: p };
}

/**
 * The suggestion types a profile allows: Map<type, {field, op, kind, spec, of?}>. Only editable fields get types.
 * field is the key the suggestion changes on the item (for a primary term, the primary key, e.g. topic_primary).
 */
export function buildTypes(p) {
  const types = new Map();
  const add = (type, entry) => {
    if (!TYPE_RE.test(type) || type === "structure") return `bad suggestion type ${type}`;
    if (types.has(type)) return `suggestion type ${type} is used twice`;
    types.set(type, entry);
    return null;
  };
  for (const [name, f] of Object.entries(p.fields)) {
    if (f.editable === false) continue;
    const t = f.types ?? {};
    let err = null;
    if (f.kind === "terms") {
      err = add(t.set ?? `set-${dash(name)}`, { field: name, op: "set", kind: "terms", spec: f });
      if (!err && f.primary) err = add(t.primary ?? `set-primary-${dash(name)}`, { field: f.primary, op: "primary", kind: "terms", spec: f, of: name });
    } else if (f.kind === "relations") {
      err = add(t.add ?? `add-${dash(name)}`, { field: name, op: "add", kind: "relations", spec: f })
        ?? add(t.remove ?? `remove-${dash(name)}`, { field: name, op: "remove", kind: "relations", spec: f });
    } else {
      err = add(t.set ?? `set-${dash(name)}`, { field: name, op: "set", kind: f.kind, spec: f });
    }
    if (err) return { error: err };
  }
  return types;
}

/** The item keys the prompt shows the model, in order. */
export function itemKeys(p) {
  const keys = ["id", "type", "title"];
  if (p.audience) keys.push("audience", "share_key");
  if (p.scope.owner_only) keys.push("author_is_owner");
  keys.push("modified");
  for (const [name, f] of Object.entries(p.fields)) {
    keys.push(name);
    if (f.kind === "terms" && f.primary) keys.push(f.primary);
  }
  if (p.signals.visitors) keys.push("visitors");
  return keys;
}

/** The first text field: what knowledge-base searches add to the title, and what "thin" checks look at. */
export const summaryField = (p) => Object.entries(p.fields).find(([, f]) => f.kind === "text")?.[0] ?? null;

/** Structure ideas the profile supports. new-series needs a series field; merge and split need a grouping field. */
export function structureKinds(p) {
  const kinds = [];
  if (p.series) kinds.push("new-series");
  if (p.grouping) kinds.push("merge-topics", "split-topic");
  kinds.push("hub-item");
  return kinds;
}
