// Turning evidence into candidate suggestions: the prompt (built from the site profile), and a tolerant parser for
// the model's answer.
import { buildTypes, itemKeys, structureKinds } from "./profile.mjs";

/** One line per allowed suggestion type, from the profile. */
function typeLines(profile) {
  const lines = [];
  const types = [...buildTypes(profile)];
  const done = new Set();
  for (const [type, t] of types) {
    if (done.has(type)) continue;
    const f = t.spec;
    const hint = f.hint ? `${f.hint}, ` : "";
    if (t.op === "primary") lines.push(`- ${type}: item_id, proposed = one existing ${f.label} id (the item's main ${f.label})`);
    else if (t.kind === "terms") lines.push(`- ${type}: item_id, proposed = the full list of ${f.label} slugs for the item (existing slugs only)`);
    else if (t.op === "add" || t.op === "remove") {
      const pair = types.filter(([, x]) => x.field === t.field).map(([n]) => n);
      pair.forEach((n) => done.add(n));
      lines.push(`- ${pair.join(" / ")}: item_id, proposed = the id of the related item to link or unlink${f.hint ? ` (${f.hint})` : ""}`);
    } else if (t.kind === "relation") lines.push(`- ${type}: item_id, proposed = ${f.hint ?? `the id of the ${f.target_type ?? "item"} to link`}, or 0 to clear${f.target_type ? ` (must be a ${f.target_type})` : ""}`);
    else if (t.kind === "text") lines.push(`- ${type}: item_id, proposed = ${hint}plain text, at most ${f.max} characters`);
    else if (t.kind === "date") {
      const fmt = f.format === "period" ? '"YYYY-MM" or "YYYY-Qn"' : '"YYYY-MM-DD"';
      lines.push(`- ${type}: item_id, proposed = ${hint}${fmt}${f.future ? " (must be in the future)" : ""}`);
    }
    done.add(type);
  }
  return lines;
}

export function systemPrompt(profile, siteName) {
  const site = siteName ? `"${siteName}", ${profile.description ?? "a WordPress site"}` : (profile.description ?? "a WordPress site");
  const readOnly = Object.entries(profile.fields).filter(([, f]) => !f.editable).map(([n]) => n);
  const textFields = Object.entries(profile.fields).filter(([, f]) => f.editable && f.kind === "text").map(([n]) => n);
  const linkTypes = [...buildTypes(profile)].filter(([, t]) => t.op === "add" || t.kind === "relation").map(([n]) => n);
  const kinds = structureKinds(profile);
  const grouping = profile.grouping ? profile.fields[profile.grouping].label : null;

  const rules = [
    `- Never suggest changes to content, titles, slugs, status${profile.audience ? ", or who can see an item (audience)" : ""}.`,
    ...(readOnly.length ? [`- These fields are context only, never propose changes to them: ${readOnly.join(", ")}.`] : []),
    ...(profile.audience && linkTypes.length ? [`- Never link (${linkTypes.join(" or ")}) from an item to an item with a more restricted audience (${profile.audience.order.join(" < ")})${profile.audience.grouped ? `, or between two ${profile.audience.grouped} items with different share_key values` : ""}.`] : []),
    ...textFields.map((n) => `- A ${n} must summarize only that item's own text, never wording or facts from other items.`),
    ...(profile.scope.owner_only ? ["- Only suggest for items where author_is_owner is true."] : []),
    "- Don't repeat a suggestion whose key is in the rejected list.",
    `- Every reason must cite evidence from the data given: similar items and their scores${profile.signals.visitors ? ", visitor counts" : ""}, current metadata.`,
    `- Propose at most ${profile.caps.field + profile.caps.structure}, most valuable first. Fewer, stronger suggestions beat many weak ones.`,
  ];

  return `You organize the metadata of ${site}.
You propose changes; a person reviews each one. You never change anything yourself.

Allowed suggestion types (field suggestions):
${typeLines(profile).join("\n")}
Structure suggestions (suggest only, never applied): type "structure", kind one of ${kinds.join(", ")}; items = the item ids involved; title = a short name.${grouping ? ` merge-topics and split-topic are about the ${grouping} field.` : ""}

Rules:
${rules.join("\n")}

Answer with one JSON object and nothing else:
{"summary": "one or two sentences", "suggestions": [{"type": "...", "item_id": 0, "proposed": ..., "reason": "...", "evidence": ["short strings"]} or {"type": "structure", "kind": "...", "items": [0], "title": "...", "reason": "...", "evidence": ["..."]}]}`;
}

export function buildPrompt({ profile, site, items, terms = {}, neighbours, traffic, decided, today }) {
  const keys = itemKeys(profile);
  const slim = items.map((i) => {
    const o = {};
    for (const k of keys) o[k] = i[k];
    o.text = String(i.text ?? "").slice(0, 1500);
    return o;
  });
  const nb = {};
  for (const [id, list] of neighbours ?? []) nb[id] = list;
  const termParts = Object.entries(terms).map(([field, list]) =>
    `${profile.fields[field]?.label ?? field} terms for ${field} (id, slug, name, count):\n${JSON.stringify(list.map((t) => ({ id: t.id, slug: t.slug, name: t.name, count: t.count })))}`);
  const parts = [
    `Today: ${today}`,
    ...termParts,
    `Items:\n${slim.map((o) => JSON.stringify(o)).join("\n")}`,
    `Similar items from knowledge-base search (item id -> [{id, score}]):\n${JSON.stringify(nb)}`,
    ...(profile.signals.visitors ? [`Traffic (visitor counts, highest first):\n${JSON.stringify(traffic?.ranked ?? [])}\nHigh traffic, thin metadata: ${JSON.stringify(traffic?.thin ?? [])}`] : []),
    `Rejected suggestion keys (don't repeat): ${JSON.stringify(decided?.rejected ?? [])}`,
  ];
  return { system: systemPrompt(profile, site?.name), user: parts.join("\n\n") };
}

/** Pulls the JSON object out of the model's answer. Never throws. */
export function parseSuggestions(text) {
  const s = String(text ?? "");
  const fenced = s.match(/```(?:json)?\s*([\s\S]*?)```/i);
  let body = fenced ? fenced[1] : s;
  const start = body.indexOf("{"), end = body.lastIndexOf("}");
  if (start < 0 || end <= start) return { candidates: [], summary: "", parseError: "no JSON object in the answer" };
  body = body.slice(start, end + 1);
  let obj;
  try { obj = JSON.parse(body); } catch (e) { return { candidates: [], summary: "", parseError: `bad JSON: ${e.message}` }; }
  if (!Array.isArray(obj?.suggestions)) return { candidates: [], summary: String(obj?.summary ?? ""), parseError: "suggestions is not a list" };
  return { candidates: obj.suggestions, summary: String(obj.summary ?? "") };
}
