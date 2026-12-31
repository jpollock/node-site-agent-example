// One organizer run: read the site, gather evidence, ask the model, keep only what's allowed, file one proposal.
import { randomBytes } from "node:crypto";
import { listItems, submitProposal } from "./wp.mjs";
import { neighbours, traffic } from "./signals.mjs";
import { buildPrompt, parseSuggestions } from "./think.mjs";
import { chat } from "./ai.mjs";
import { validate } from "./suggestions.mjs";
import { checkProfile } from "./profile.mjs";

const defaults = {
  listItems: () => listItems(),
  submitProposal: (p) => submitProposal(p),
  neighbours: (items, opts) => neighbours(items, opts),
  chat: (system, user) => chat(system, user, { withMeta: true }),
};

export async function runOnce({ dryRun = false, now = new Date(), deps = {} } = {}) {
  const d = { ...defaults, ...deps };
  const run_date = now.toISOString().slice(0, 10);
  const result = { run_id: `${run_date}-${randomBytes(2).toString("hex")}`, run_date, startedAt: now.toISOString(), summary: "", stats: {}, suggestions: [] };
  try {
    const { items = [], terms = {}, decided = { rejected: [], applied: [] }, site = {}, profile: raw } = await d.listItems();
    const { profile, error } = checkProfile(raw);
    if (error) throw new Error(`the site's profile is not usable: ${error}`);
    const nb = await d.neighbours(items, { collectionId: process.env.KB_COLLECTION_ID, profile });
    const tr = traffic(items, profile);
    const { system, user } = buildPrompt({ profile, site, items, terms, neighbours: nb, traffic: tr, decided, today: run_date });
    // An answer that can't be read gets one more try: the model's output varies from run to run.
    let parsed, attempts = 0;
    while (attempts < 2) {
      attempts++;
      const reply = await d.chat(system, user);
      const text = typeof reply === "string" ? reply : reply?.text;
      parsed = parseSuggestions(text);
      if (parsed.parseError && reply?.finish === "length") parsed.parseError = `the answer was cut off at the token limit (${parsed.parseError})`;
      if (!parsed.parseError) break;
    }
    const { candidates, summary, parseError } = parsed;
    const { kept, dropped } = validate(candidates, { profile, items, terms, decided, today: run_date });

    const byWhy = {};
    for (const x of dropped) byWhy[x.why] = (byWhy[x.why] ?? 0) + 1;
    result.summary = summary;
    result.suggestions = kept;
    result.stats = { items: items.length, with_neighbours: [...nb.values()].filter((l) => l.length).length, candidates: candidates.length, kept: kept.length, dropped: byWhy, attempts, ...(parseError ? { parseError } : {}) };
    if (dryRun) return result;

    const out = await d.submitProposal({ run_id: result.run_id, run_date, summary, stats: result.stats, suggestions: kept });
    result.proposalId = out?.id;
    result.emailed = out?.emailed;
  } catch (e) {
    result.error = e.code === "site_organizer_duplicate_run" ? "already ran today" : String(e.message ?? e).slice(0, 300);
  }
  result.finishedAt = new Date().toISOString();
  return result;
}
