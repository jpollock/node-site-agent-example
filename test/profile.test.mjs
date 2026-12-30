import { test } from "node:test";
import assert from "node:assert/strict";
import { checkProfile, buildTypes, itemKeys, structureKinds } from "../lib/profile.mjs";
import { validate } from "../lib/suggestions.mjs";
import { buildPrompt } from "../lib/think.mjs";
import { traffic } from "../lib/signals.mjs";
import { hub, basic, rawProfile } from "./profiles.mjs";

const withField = (name, f) => { const p = rawProfile("knowledge-hub"); p.fields[name] = f; return p; };

test("the knowledge-hub profile keeps the original suggestion types", () => {
  assert.deepEqual([...buildTypes(hub).keys()].sort(), ["add-ref", "remove-ref", "set-as-of", "set-dek", "set-expires", "set-primary-topic", "set-series", "set-topics"]);
  assert.equal(buildTypes(hub).get("set-primary-topic").field, "topic_primary");
  assert.deepEqual(structureKinds(hub), ["new-series", "merge-topics", "split-topic", "hub-item"]);
});

test("wordpress-basic types come from field names; read-only fields get none", () => {
  assert.deepEqual([...buildTypes(basic).keys()].sort(), ["add-related", "remove-related", "set-categories", "set-summary", "set-tags"]);
  assert.deepEqual(structureKinds(basic), ["merge-topics", "split-topic", "hub-item"]);
  assert.ok(itemKeys(basic).includes("reviewed"), "read-only fields are still shown as context");
  assert.ok(!itemKeys(basic).includes("audience") && !itemKeys(basic).includes("author_is_owner"));
});

test("profiles that would write the audience, its reader list or a reserved field are refused", () => {
  for (const [name, f] of [["aud2", { kind: "text", meta: "audience" }], ["readers", { kind: "text", meta: "shared_with" }], ["title", { kind: "text" }], ["audience", { kind: "text" }], ["status", { kind: "text", meta: "x" }]]) {
    assert.ok(checkProfile(withField(name, f)).error, name);
  }
});

test("profiles with a bad shape are refused", () => {
  assert.ok(checkProfile(withField("mood", { kind: "feelings" })).error);
  assert.ok(checkProfile(withField("dek2", { kind: "text", meta: "dek" })).error, "same storage twice");
  assert.ok(checkProfile(withField("ref2", { kind: "relations", types: { add: "add-ref" } })).error, "type name used twice");
  assert.ok(checkProfile(withField("bad", { kind: "relation", source: "excerpt" })).error, "excerpt is for text only");
  assert.ok(checkProfile({ ...rawProfile("wordpress-basic"), grouping: "summary" }).error, "grouping must be terms");
  assert.ok(checkProfile({ ...rawProfile("wordpress-basic"), content: [] }).error);
  assert.ok(checkProfile(null).error);
});

test("a profile can lower the caps but not raise them", () => {
  assert.deepEqual(checkProfile({ ...rawProfile("wordpress-basic"), caps: { field: 50, structure: 1 } }).profile.caps, { field: 15, structure: 1 });
});

const basicItems = [
  { id: 1, type: "post", title: "Getting started", author_is_owner: false, modified: "2026-12-01", categories: ["guides"], tags: [], summary: "", related: [], reviewed: "", visitors: 90, text: "How to start." },
  { id: 2, type: "post", title: "Advanced setup", author_is_owner: false, modified: "2026-12-02", categories: ["guides"], tags: ["setup"], summary: "Setup in depth.", related: [1], reviewed: "2026-11-01", visitors: 10, text: "Setup." },
  { id: 3, type: "page", title: "About", author_is_owner: true, modified: "2026-12-03", categories: [], tags: [], summary: "", related: [], reviewed: "", visitors: 5, text: "About us." },
];
const basicTerms = { categories: [{ id: 7, slug: "guides", name: "Guides", count: 2 }, { id: 8, slug: "news", name: "News", count: 0 }], tags: [{ id: 9, slug: "setup", name: "Setup", count: 1 }] };
const s = (o) => ({ reason: "because", evidence: ["e"], ...o });

test("validate with wordpress-basic: any author, no audience rules, read-only fields refused", () => {
  const { kept, dropped } = validate([
    s({ type: "set-summary", item_id: 1, proposed: "Start here." }),
    s({ type: "add-related", item_id: 3, proposed: 2 }),
    s({ type: "set-categories", item_id: 3, proposed: ["news"] }),
    s({ type: "set-reviewed", item_id: 1, proposed: "2026-12-30" }),
    s({ type: "set-tags", item_id: 1, proposed: ["made-up"] }),
    s({ type: "set-summary", item_id: 2, proposed: "x".repeat(301) }),
    s({ type: "structure", kind: "new-series", items: [1, 2], title: "A series" }),
  ], { profile: basic, items: basicItems, terms: basicTerms, today: "2026-12-30" });
  assert.deepEqual(kept.map((k) => k.key.split(":")[0]), ["set-summary", "add-related", "set-categories"]);
  assert.deepEqual(kept.map((k) => k.field), ["summary", "related", "categories"]);
  assert.equal(kept[1].key, "add-related:3:2");
  assert.deepEqual(dropped.map((d) => d.why), ["unknown-type", "bad-value", "bad-value", "unknown-type"]);
});

test("the wordpress-basic prompt names its own fields and no audience or owner rules", () => {
  const { system, user } = buildPrompt({ profile: basic, site: { name: "Example Blog" }, items: basicItems, terms: basicTerms, neighbours: new Map(), traffic: { ranked: [], thin: [] }, decided: { rejected: [] }, today: "2026-12-30" });
  for (const t of ["set-summary", "add-related / remove-related", "set-categories", "at most 300 characters", "reviewed", "Example Blog", "category"]) assert.ok(system.includes(t), t);
  for (const t of ["audience", "author_is_owner", "new-series", "set-reviewed", "dek"]) assert.ok(!system.includes(t), t);
  assert.ok(user.includes('"summary":"Setup in depth."'));
});

test("traffic thinness follows the profile's editable fields", () => {
  const t = traffic(basicItems, basic);
  assert.deepEqual(t.thin, [1]);
});

test("with no visits, no item counts as high traffic", () => {
  assert.deepEqual(traffic(basicItems.map((i) => ({ ...i, visitors: 0 })), basic).thin, []);
});

test("a field can't write a body field, the visitor counter, a primary key or a hidden meta key", () => {
  assert.ok(checkProfile(withField("body", { kind: "text", meta: "slides_html" })).error, "body_meta");
  assert.ok(checkProfile(withField("hits", { kind: "text", meta: "wpe_analytics_visitor_count" })).error, "visitors");
  assert.ok(checkProfile(withField("prim", { kind: "relation", meta: "topic_primary" })).error, "primary key");
  assert.ok(checkProfile(withField("hidden", { kind: "text", meta: "_edit_lock" })).error, "underscore meta");
  const p = rawProfile("knowledge-hub"); p.content[1].body_meta = "shared_with";
  assert.ok(checkProfile(p).error, "body_meta can't read the reader list");
});

test("null means absent for optional keys, as in the plugin", () => {
  const { profile, error } = checkProfile({ ...rawProfile("wordpress-basic"), series: null, grouping: null });
  assert.equal(error, undefined);
  assert.deepEqual(structureKinds(profile), ["hub-item"]);
});

test("a text suggestion with markup or a line break is dropped", () => {
  const { kept, dropped } = validate([
    s({ type: "set-summary", item_id: 1, proposed: "Start <script>x</script> here." }),
    s({ type: "set-summary", item_id: 1, proposed: "Two\nlines." }),
    s({ type: "set-summary", item_id: 1, proposed: "Plain & simple." }),
  ], { profile: basic, items: basicItems, terms: basicTerms, today: "2026-12-30" });
  assert.deepEqual(dropped.map((d) => d.why), ["bad-value", "bad-value"]);
  assert.equal(kept[0].proposed, "Plain & simple.");
});
