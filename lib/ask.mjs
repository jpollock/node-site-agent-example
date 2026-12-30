// site-organizer-app/ask: answers an admin's question about the site's structure. Read-only: it reads the items through
// the companion plugin's list-items ability (as the agent user), searches the knowledge base with the question, and
// asks the model. It never proposes or changes anything. Reached only through the bridge (signed by the site).
import { listItems } from "./wp.mjs";
import { kbSearch, chat } from "./ai.mjs";
import { pathOf, norm } from "./signals.mjs";
import { checkProfile, itemKeys } from "./profile.mjs";

const system = (profile, siteName) => `You help the owner of ${siteName ? `"${siteName}", ` : ""}${profile.description ?? "a WordPress site"}, understand its structure:
how items are grouped and linked (${Object.keys(profile.fields).join(", ")}), gaps, clusters of similar items, stale or undated items${profile.signals.visitors ? ", traffic" : ""}, and what earlier organizer proposals decided.
Answer only from the data given. Say plainly when the data doesn't answer the question.
Cite every item you mention as [#id] using its id from the data. Keep the answer under 250 words, plain text, no headings.
You can't change anything; if a change would help, say what you would propose.`;

// No body text: dozens of items × 4,000 characters would put the answer at risk of the bridge's 45-second timeout.
// No share_key or author_is_owner either: they matter for proposing, not for answering.
const askKeys = (profile) => itemKeys(profile).filter((k) => k !== "share_key" && k !== "author_is_owner");
const pick = (o, keys) => Object.fromEntries(keys.filter((k) => o[k] !== undefined).map((k) => [k, o[k]]));

const defaults = {
  listItems: () => listItems(),
  search: (collectionId, query, topN) => kbSearch(collectionId, query, topN),
  chat: (system, user, opts) => chat(system, user, opts),
};

export async function ask(question, { deps = {} } = {}) {
  const d = { ...defaults, ...deps };
  const { items = [], terms = {}, decided = { rejected: [], applied: [] }, site = {}, profile: raw } = await d.listItems();
  const { profile, error } = checkProfile(raw);
  if (error) throw new Error(`the site's profile is not usable: ${error}`);
  const keys = askKeys(profile);
  const byPath = new Map(items.map((i) => [norm(i.path ?? ""), Number(i.id)]));
  let citations = [];
  try { citations = process.env.KB_COLLECTION_ID ? await d.search(process.env.KB_COLLECTION_ID, question, 8) : []; } catch { citations = []; }
  const hits = [];
  for (const c of citations ?? []) {
    const id = byPath.get(norm(pathOf(c.uri)));
    if (id === undefined || hits.some((h) => h.id === id)) continue;
    hits.push({ id, title: c.title, score: Number(c.score), snippet: (c.snippets ?? []).join(" … ").slice(0, 600) });
  }
  const applied = decided.applied ?? [], rejected = decided.rejected ?? [];
  const user = [
    `Question: ${question}`,
    ...Object.entries(terms).map(([field, list]) => `Terms for ${field}: ${JSON.stringify(list)}`),
    `Items: ${JSON.stringify(items.map((i) => pick(i, keys)))}`,
    `Knowledge-base matches for the question: ${JSON.stringify(hits)}`,
    `Past organizer decisions: applied (${applied.length}) ${JSON.stringify(applied)}; rejected (${rejected.length}) ${JSON.stringify(rejected)}`,
  ].join("\n\n");
  const answer = String((await d.chat(system(profile, site.name), user, { maxTokens: 1500 })) ?? "").trim() || "The organizer has no answer to that from the site's data.";

  const titles = new Map(items.map((i) => [Number(i.id), i.title]));
  const cited = [];
  for (const m of answer.matchAll(/\[#(\d+)\]/g)) {
    const id = Number(m[1]);
    if (titles.has(id) && !cited.some((c) => c.id === id)) cited.push({ id, title: titles.get(id) });
    if (cited.length === 10) break;
  }
  return { answer, items: cited };
}
