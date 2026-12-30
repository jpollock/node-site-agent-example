import { test } from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { fakeSite } from "./fake-site.mjs";
import { listItems } from "../lib/wp.mjs";
import { ask } from "../lib/ask.mjs";

const SITE = "https://example.org";
const fixture = JSON.parse(readFileSync(new URL("./fixture-items.json", import.meta.url), "utf8"));
const title = (id) => fixture.items.find((i) => i.id === id).title;

function setup({ chatText = "Nothing stands out.", decided } = {}) {
  const site = fakeSite(decided ? { decided } : {});
  process.env.WP_SITE_URL = SITE;
  process.env.WP_AGENT_USER = site.user;
  process.env.WP_AGENT_APP_PASSWORD = site.appPassword;
  process.env.KB_COLLECTION_ID = "col_test";
  const seen = { chat: [], search: [] };
  const deps = {
    listItems: () => listItems({ fetch: site.fetch }),
    search: async (collectionId, query, topN) => {
      seen.search.push({ collectionId, query, topN });
      return [{ id: "doc_1", title: "Cache hit-rate deck", uri: `${SITE}/deck/cache-hit-rate/`, type: "deck", snippets: ["churn rose in Q3"], score: 1.2 }];
    },
    chat: async (system, user, opts) => { seen.chat.push({ system, user, opts }); return chatText; },
  };
  return { site, seen, deps };
}

test("ask grounds the prompt in the question, items, KB hits and decisions", async () => {
  const { seen, deps } = setup({ decided: { rejected: ["set-dek:12"], applied: ["add-ref:11:10", "set-dek:11"] } });
  await ask("What new topics are emerging?", { deps });
  assert.equal(seen.search.length, 1);
  assert.equal(seen.search[0].collectionId, "col_test");
  assert.equal(seen.search[0].query, "What new topics are emerging?");
  const { user } = seen.chat[0];
  assert.ok(user.includes("What new topics are emerging?"), "question");
  assert.ok(user.includes(title(10)), "an item title");
  assert.match(user, /\{"id":12,[^}]*"snippet":"churn rose in Q3"/, "KB hit mapped to item 12");
  assert.ok(user.includes("set-dek:12") && user.includes("add-ref:11:10"), "decided keys");
  for (const item of fixture.items) assert.ok(!user.includes(item.text), `no body text of item ${item.id}`);
});

test("returned items are only real item ids cited in the answer", async () => {
  const { deps } = setup({ chatText: "Start with [#11], then [#999] and [#11] again." });
  const out = await ask("Which items need work?", { deps });
  assert.equal(out.answer, "Start with [#11], then [#999] and [#11] again.");
  assert.deepEqual(out.items, [{ id: 11, title: title(11) }]);
});

test("ask reads the site only through list-items", async () => {
  const { site, deps } = setup();
  await ask("What is thin?", { deps });
  assert.ok(site.calls.length >= 1);
  assert.ok(site.calls.every((c) => c.route.endsWith("/site-organizer/list-items/run") && c.method === "GET"));
  assert.equal(site.submitted.length, 0);
});

test("ask asks the model for at most 1500 tokens", async () => {
  const { seen, deps } = setup();
  await ask("Any gaps?", { deps });
  assert.equal(seen.chat[0].opts.maxTokens, 1500);
});

test("an empty model reply still gives an answer", async () => {
  const { deps } = setup({ chatText: "   " });
  const out = await ask("Anything new?", { deps });
  assert.ok(out.answer.length > 0);
  assert.deepEqual(out.items, []);
});
