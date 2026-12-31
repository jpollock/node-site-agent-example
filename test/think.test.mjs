import { test } from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { buildPrompt, parseSuggestions } from "../lib/think.mjs";
import { hub } from "./profiles.mjs";

const { items, terms } = JSON.parse(readFileSync(new URL("./fixture-items.json", import.meta.url), "utf8"));
const input = () => ({
  profile: hub, site: { name: "Example Hub" },
  items, terms,
  neighbours: new Map([[11, [{ id: 12, score: 1.5 }]]]),
  traffic: { ranked: [{ id: 12, visitors: 300 }], thin: [12] },
  decided: { rejected: ["add-ref:12:10"], applied: [] },
  today: "2026-12-23",
});

test("parseSuggestions reads fenced JSON", () => {
  const text = 'Here you go:\n```json\n{"summary":"Two ideas","suggestions":[{"type":"set-dek","item_id":11,"proposed":"x","reason":"r","evidence":[]}]}\n```\nDone.';
  const out = parseSuggestions(text);
  assert.equal(out.summary, "Two ideas");
  assert.equal(out.candidates.length, 1);
  assert.equal(out.parseError, undefined);
});

test("parseSuggestions reads a bare object", () => {
  const out = parseSuggestions('{"summary":"s","suggestions":[]}');
  assert.deepEqual(out.candidates, []);
  assert.equal(out.summary, "s");
});

test("parseSuggestions tolerates junk", () => {
  for (const junk of ["I think you should add more topics.", "", '{"summary": "cut off', '{"summary":"s","suggestions":"nope"}']) {
    const out = parseSuggestions(junk);
    assert.deepEqual(out.candidates, [], junk);
    assert.ok(out.parseError, junk);
  }
});

test("buildPrompt never includes shared_with", () => {
  const { system, user } = buildPrompt(input());
  assert.ok(!user.includes("someone@example.invalid"));
  assert.ok(!system.includes("someone@example.invalid"));
});

test("buildPrompt carries scope rules, items, signals and rejected keys", () => {
  const { system, user } = buildPrompt(input());
  for (const t of ["set-topics", "add-ref", "structure", "audience", "JSON"]) assert.ok(system.includes(t), t);
  assert.ok(user.includes('"id":11'));
  assert.ok(user.includes("add-ref:12:10"));
  assert.ok(user.includes("caching"));
  assert.ok(user.includes('"visitors":300'));
});

test("buildPrompt trims item text to 1500 characters", () => {
  const long = [{ ...items[0], text: "y".repeat(5000) }];
  const { user } = buildPrompt({ ...input(), items: long });
  assert.ok(!user.includes("y".repeat(1501)));
  assert.ok(user.includes("y".repeat(1500)));
});

test("prompt caps suggestions at 18 and keeps deks to the item's own text", () => {
  const { system } = buildPrompt({ profile: hub, items: [], terms: {}, neighbours: new Map(), traffic: { ranked: [], thin: [] }, decided: { rejected: [] }, today: "2026-12-23" });
  assert.match(system, /at most 18/);
  assert.doesNotMatch(system, /at most 25/);
  assert.match(system, /dek must summarize only that item's own text/i);
});

test("chat asks for 32000 tokens by default (room for reasoning and the answer)", async () => {
  const { chat } = await import("../lib/ai.mjs");
  process.env.AI_API_KEY ??= "test-key";
  let sent;
  const fetch = async (_u, init) => { sent = JSON.parse(init.body); return new Response(JSON.stringify({ choices: [{ message: { content: "ok" } }] }), { status: 200 }); };
  await chat("s", "u", { fetch });
  assert.equal(sent.max_tokens, 32000);
});
