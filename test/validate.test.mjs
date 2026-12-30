import { test } from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { validate } from "../lib/suggestions.mjs";
import { hub } from "./profiles.mjs";

const { items, terms } = JSON.parse(readFileSync(new URL("./fixture-items.json", import.meta.url), "utf8"));
const ctx = (over = {}) => ({ profile: hub, items, terms, decided: { rejected: [], applied: [] }, today: "2026-12-23", ...over });
const s = (o) => ({ reason: "because", evidence: ["e"], ...o });
const why = (cands, c = ctx()) => validate(cands, c).dropped.map((d) => d.why);

const INTERNAL = 12, SHARED = 13, PERSONAL = 14, OTHER = 15, PARENT = 10, CHILD = 11;

test("drops unknown type", () => {
  assert.deepEqual(why([s({ type: "set-audience", item_id: INTERNAL, proposed: "internal" }), s({ type: "structure", kind: "rewrite", items: [INTERNAL], title: "x" })]), ["unknown-type", "unknown-type"]);
});

test("drops unknown item", () => {
  assert.deepEqual(why([s({ type: "set-dek", item_id: 999, proposed: "x" })]), ["unknown-item"]);
});

test("drops not-owner", () => {
  assert.deepEqual(why([s({ type: "set-dek", item_id: OTHER, proposed: "A summary." })]), ["not-owner"]);
});

test("drops bad dek length", () => {
  assert.deepEqual(why([s({ type: "set-dek", item_id: CHILD, proposed: "x".repeat(161) }), s({ type: "set-dek", item_id: CHILD, proposed: "" })]), ["bad-value", "bad-value"]);
});

test("drops bad as_of", () => {
  assert.deepEqual(why([s({ type: "set-as-of", item_id: INTERNAL, proposed: "Nov 2026" })]), ["bad-value"]);
  assert.deepEqual(why([s({ type: "set-as-of", item_id: INTERNAL, proposed: "2026-Q4" })]), []);
});

test("drops past expires", () => {
  assert.deepEqual(why([s({ type: "set-expires", item_id: INTERNAL, proposed: "2026-12-01" })]), ["bad-value"]);
  assert.deepEqual(why([s({ type: "set-expires", item_id: INTERNAL, proposed: "2027-03-01" })]), []);
});

test("drops unknown topic", () => {
  assert.deepEqual(why([s({ type: "set-topics", item_id: INTERNAL, proposed: ["caching", "made-up"] }), s({ type: "set-primary-topic", item_id: INTERNAL, proposed: 99 })]), ["bad-value", "bad-value"]);
});

test("drops series to deck", () => {
  assert.deepEqual(why([s({ type: "set-series", item_id: CHILD, proposed: INTERNAL })]), ["bad-value"]);
});

test("drops no-change add-ref", () => {
  assert.deepEqual(why([s({ type: "add-ref", item_id: CHILD, proposed: INTERNAL }), s({ type: "remove-ref", item_id: CHILD, proposed: PARENT }), s({ type: "set-series", item_id: CHILD, proposed: PARENT })]), ["no-change", "no-change", "no-change"]);
});

test("drops ref to narrower audience", () => {
  const { kept, dropped } = validate([s({ type: "add-ref", item_id: INTERNAL, proposed: PERSONAL })], ctx());
  assert.equal(kept.length, 0);
  assert.equal(dropped[0].why, "narrower-audience");
  assert.deepEqual(why([s({ type: "add-ref", item_id: INTERNAL, proposed: SHARED })]), ["narrower-audience"]);
  assert.deepEqual(why([s({ type: "add-ref", item_id: PERSONAL, proposed: INTERNAL })]), []);
});

test("drops decided key", () => {
  const c = ctx({ decided: { rejected: ["add-ref:12:10"], applied: ["remove-ref:11:12"] } });
  assert.deepEqual(why([s({ type: "add-ref", item_id: INTERNAL, proposed: PARENT }), s({ type: "remove-ref", item_id: CHILD, proposed: INTERNAL })], c), ["decided", "decided"]);
});

test("drops duplicate", () => {
  assert.deepEqual(why([s({ type: "add-ref", item_id: INTERNAL, proposed: PARENT }), s({ type: "add-ref", item_id: INTERNAL, proposed: PARENT })]), ["duplicate"]);
});

test("caps at 15 field and 3 structure", () => {
  const field = Array.from({ length: 17 }, (_, i) => s({ type: "set-dek", item_id: CHILD, proposed: `Summary ${i}` }));
  const structure = Array.from({ length: 4 }, (_, i) => s({ type: "structure", kind: "hub-item", items: [INTERNAL], title: `Hub ${i}` }));
  const { kept, dropped } = validate([...field, ...structure], ctx());
  assert.equal(kept.filter((k) => k.type !== "structure").length, 15);
  assert.equal(kept.filter((k) => k.type === "structure").length, 3);
  assert.deepEqual(dropped.map((d) => d.why), ["cap", "cap", "cap"]);
  assert.equal(kept[0].proposed, "Summary 0");
});

test("fills current from item", () => {
  const { kept } = validate([
    s({ type: "set-dek", item_id: CHILD, proposed: "November platform numbers." }),
    s({ type: "add-ref", item_id: INTERNAL, proposed: PARENT }),
    s({ type: "remove-ref", item_id: CHILD, proposed: INTERNAL }),
    s({ type: "set-topics", item_id: INTERNAL, proposed: ["caching", "platform"] }),
  ], ctx());
  assert.deepEqual(kept.map((k) => [k.field, k.current, k.status]), [["dek", "", "open"], ["refs", false, "open"], ["refs", true, "open"], ["topics", ["caching"], "open"]]);
  assert.equal(kept[1].key, "add-ref:12:10");
  assert.deepEqual(kept[3].proposed, ["caching", "platform"]);
});

test("drops ref between shared items with different share groups", () => {
  const two = [
    { ...items.find((i) => i.id === SHARED), id: 901, share_key: "group-a" },
    { ...items.find((i) => i.id === SHARED), id: 902, share_key: "group-b" },
    { ...items.find((i) => i.id === SHARED), id: 903, share_key: "group-a" },
  ];
  const c = ctx({ items: [...items, ...two] });
  assert.deepEqual(why([s({ type: "add-ref", item_id: 901, proposed: 902 })], c), ["narrower-audience"]);
  assert.deepEqual(why([s({ type: "add-ref", item_id: 901, proposed: 903 })], c), []);
});
