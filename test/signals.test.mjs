import { test } from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { neighbours, traffic } from "../lib/signals.mjs";
import { hub } from "./profiles.mjs";

const { items } = JSON.parse(readFileSync(new URL("./fixture-items.json", import.meta.url), "utf8"));
const SITE = "https://example.org";

test("neighbours excludes self and maps uri to item", async () => {
  const calls = [];
  const search = async (collectionId, query, topN) => {
    calls.push({ collectionId, query, topN });
    return [
      { id: "entry_11", uri: `${SITE}/entry/metrics-nov/`, score: 2.5 },
      { id: "deck_12", uri: `${SITE}/deck/cache-hit-rate/`, score: 1.5 },
      { id: "page_9", uri: `${SITE}/about/`, score: 1.2 },
    ];
  };
  const map = await neighbours(items, { collectionId: "col_x", search, profile: hub });
  assert.equal(calls.length, items.length);
  assert.equal(calls[0].collectionId, "col_x");
  assert.equal(calls[1].query, "Metrics: November");
  assert.equal(calls[0].query, "Series parent: platform metrics Where the platform metrics series starts.");
  assert.deepEqual(map.get(11), [{ id: 12, score: 1.5 }]);
  assert.deepEqual(map.get(12), [{ id: 11, score: 2.5 }]);
  assert.deepEqual(map.get(10), [{ id: 11, score: 2.5 }, { id: 12, score: 1.5 }]);
});

test("neighbours survives a failed search for one item", async () => {
  const search = async (_c, query) => { if (query.startsWith("Metrics")) throw new Error("503"); return []; };
  const map = await neighbours(items, { collectionId: "col_x", search });
  assert.deepEqual(map.get(11), []);
  assert.equal(map.size, items.length);
});

test("traffic flags thin high-traffic items", () => {
  const t = traffic(items, hub);
  assert.deepEqual(t.ranked.slice(0, 3), [{ id: 12, visitors: 300 }, { id: 11, visitors: 120 }, { id: 10, visitors: 40 }]);
  assert.deepEqual(t.thin.sort(), [11, 12]);
});

test("neighbours makes no search calls without a collection", async () => {
  let calls = 0;
  const map = await neighbours(items, { collectionId: undefined, search: async () => { calls++; return []; }, profile: hub });
  assert.equal(calls, 0);
  assert.equal(map.size, items.length);
});
