import { test } from "node:test";
import assert from "node:assert/strict";
import { fakeSite } from "./fake-site.mjs";
import { listItems, submitProposal } from "../lib/wp.mjs";
import { runOnce } from "../lib/run.mjs";
import { makeServer } from "../server.mjs";

const SITE = "https://example.org";
const NOW = new Date("2026-12-23T13:00:05Z");

function env(site) {
  process.env.WP_SITE_URL = SITE;
  process.env.WP_AGENT_USER = site.user;
  process.env.WP_AGENT_APP_PASSWORD = site.appPassword;
  process.env.KB_COLLECTION_ID = "col_test";
}

const modelAnswer = JSON.stringify({
  summary: "Link the metrics entry to its parent; summarise November.",
  suggestions: [
    { type: "set-dek", item_id: 11, proposed: "November platform numbers.", reason: "No dek; 120 visitors", evidence: ["visitors 120"] },
    { type: "add-ref", item_id: 12, proposed: 10, reason: "Similar (score 1.4)", evidence: ["kb score 1.4"] },
    { type: "add-ref", item_id: 12, proposed: 14, reason: "Similar", evidence: [] }, // personal target: dropped
    { type: "set-audience", item_id: 12, proposed: "personal", reason: "x", evidence: [] }, // out of scope: dropped
  ],
});

const deps = (site, chatText = modelAnswer) => ({
  listItems: () => listItems({ fetch: site.fetch }),
  submitProposal: (p) => submitProposal(p, { fetch: site.fetch }),
  neighbours: async (items) => new Map(items.map((i) => [i.id, []])),
  chat: async () => chatText,
});

test("wp client sends basic auth on the ability routes", async () => {
  const site = fakeSite(); env(site);
  const data = await listItems({ fetch: site.fetch });
  assert.equal(data.items.length, 6);
  assert.equal(site.calls[0].route, "/wp-abilities/v1/abilities/site-organizer/list-items/run");
  process.env.WP_AGENT_APP_PASSWORD = "wrong";
  await assert.rejects(() => listItems({ fetch: site.fetch }), (e) => e.status === 401 && e.code === "rest_forbidden");
});

test("runOnce files one proposal with validated suggestions", async () => {
  const site = fakeSite(); env(site);
  const r = await runOnce({ now: NOW, deps: deps(site) });
  assert.equal(r.error, undefined);
  assert.equal(site.submitted.length, 1);
  const p = site.submitted[0];
  assert.equal(p.run_date, "2026-12-23");
  assert.match(p.run_id, /^2026-12-23-[0-9a-f]{4}$/);
  assert.equal(p.suggestions.length, 2);
  for (const s of p.suggestions) { assert.ok(s.key); assert.ok("current" in s); assert.equal(s.status, "open"); }
  assert.deepEqual(p.stats.dropped, { "narrower-audience": 1, "unknown-type": 1 });
  assert.equal(p.stats.items, 6);
  assert.equal(r.proposalId, 901);
});

test("runOnce with empty model output files an empty proposal", async () => {
  const site = fakeSite(); env(site);
  const r = await runOnce({ now: NOW, deps: deps(site, "Sorry, I can't help with that.") });
  assert.equal(site.submitted.length, 1);
  assert.equal(site.submitted[0].suggestions.length, 0);
  assert.ok(site.submitted[0].stats.parseError);
  assert.equal(r.error, undefined);
});

test("second run same day is refused", async () => {
  const site = fakeSite({ duplicateDates: ["2026-12-23"] }); env(site);
  const r = await runOnce({ now: NOW, deps: deps(site) });
  assert.equal(r.error, "already ran today");
  assert.equal(site.submitted.length, 0);
});

test("dry run never submits", async () => {
  const site = fakeSite(); env(site);
  const r = await runOnce({ dryRun: true, now: NOW, deps: deps(site) });
  assert.equal(site.submitted.length, 0);
  assert.equal(r.suggestions.length, 2);
  assert.equal(r.proposalId, undefined);
});

test("runOnce reports a failed read instead of throwing", async () => {
  const site = fakeSite(); env(site);
  process.env.WP_AGENT_APP_PASSWORD = "wrong";
  const r = await runOnce({ now: NOW, deps: deps(site) });
  assert.match(r.error, /401/);
});

async function withServer(opts, fn) {
  const server = makeServer(opts);
  await new Promise((res) => server.listen(0, res));
  const base = `http://127.0.0.1:${server.address().port}`;
  try { await fn(base); } finally { await new Promise((res) => server.close(res)); }
}

test("POST /run without token is 401", async () => {
  await withServer({ token: "secret-token", run: async () => ({}) }, async (base) => {
    assert.equal((await fetch(`${base}/run`, { method: "POST" })).status, 401);
    assert.equal((await fetch(`${base}/run`, { method: "POST", headers: { authorization: "Bearer nope" } })).status, 401);
  });
});

test("POST /run with token is 202", async () => {
  let ran = 0;
  await withServer({ token: "secret-token", run: async () => { ran++; return { run_id: "x" }; } }, async (base) => {
    const res = await fetch(`${base}/run`, { method: "POST", headers: { authorization: "Bearer secret-token" } });
    assert.equal(res.status, 202);
    await new Promise((r) => setTimeout(r, 10));
    assert.equal(ran, 1);
  });
});

test("second POST /run while running is 409", async () => {
  let release;
  const gate = new Promise((r) => { release = r; });
  await withServer({ token: "secret-token", run: () => gate.then(() => ({ run_id: "x" })) }, async (base) => {
    const h = { method: "POST", headers: { authorization: "Bearer secret-token" } };
    assert.equal((await fetch(`${base}/run`, h)).status, 202);
    assert.equal((await fetch(`${base}/run`, h)).status, 409);
    release();
  });
});

test("GET /health is 200 and GET / shows no secrets", async () => {
  await withServer({ token: "secret-token", run: async () => ({}) }, async (base) => {
    assert.equal((await fetch(`${base}/health`)).status, 200);
    const html = await (await fetch(`${base}/`)).text();
    assert.ok(!html.includes("secret-token"));
  });
});

test("status page never shows parse error or API error text", async () => {
  const leaky = "Confidential deck body fragment";
  await withServer({ token: "secret-token", run: async () => ({ run_id: "r1", run_date: "2026-12-23", error: `AI API POST /v1/chat: 500 ${leaky}`, stats: { items: 3, parseError: `bad JSON: Unexpected token in "${leaky}"` } }) }, async (base) => {
    await fetch(`${base}/run`, { method: "POST", headers: { authorization: "Bearer secret-token" } });
    await new Promise((r) => setTimeout(r, 20));
    const html = await (await fetch(`${base}/`)).text();
    assert.ok(!html.includes(leaky), "status page leaked model or API text");
    assert.match(html, /error/i);
  });
});
