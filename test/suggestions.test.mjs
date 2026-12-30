import { test } from "node:test";
import assert from "node:assert/strict";
import { suggestionKey } from "../lib/suggestions.mjs";

test("suggestionKey is stable", () => {
  const s = { type: "set-dek", item_id: 11, proposed: "November platform numbers." };
  assert.equal(suggestionKey(s), suggestionKey({ ...s }));
  assert.notEqual(suggestionKey(s), suggestionKey({ ...s, proposed: "Something else." }));
  assert.match(suggestionKey(s), /^set-dek:11:[0-9a-f]{8}$/);
});

test("link keys use the target id", () => {
  assert.equal(suggestionKey({ type: "add-ref", item_id: 12, proposed: 34 }, "add"), "add-ref:12:34");
  assert.equal(suggestionKey({ type: "remove-ref", item_id: 12, proposed: 34 }, "remove"), "remove-ref:12:34");
});

test("structure key ignores item order", () => {
  const a = suggestionKey({ type: "structure", kind: "merge-topics", items: [3, 1], title: "Merge" });
  const b = suggestionKey({ type: "structure", kind: "merge-topics", items: [1, 3], title: "Merge" });
  assert.equal(a, b);
  assert.match(a, /^structure:merge-topics:[0-9a-f]{8}$/);
});
