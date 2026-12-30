import { test } from "node:test";
import assert from "node:assert/strict";
import { makeServer } from "../server.mjs";
import { MANIFEST, makeVerifier, sign } from "../lib/bridge.mjs";

const SECRET = "test-secret-0123456789abcdef";

async function start({ ask } = {}) {
  const calls = [];
  const fakeAsk = ask ?? (async (q) => { calls.push(q); return { answer: `answer to ${q}`, items: [{ id: 11, title: "Metrics: November" }] }; });
  const server = makeServer({ run: async () => ({}), token: "run-token", ask: fakeAsk, verify: makeVerifier({ secret: SECRET }) });
  await new Promise((r) => server.listen(0, r));
  const base = `http://127.0.0.1:${server.address().port}`;
  return { base, calls, close: () => new Promise((r) => server.close(r)) };
}

const signed = (path, body, extra = {}) => {
  const ts = String(Math.floor(Date.now() / 1000));
  return { "content-type": "application/json", "X-WPE-Bridge-Timestamp": ts, "X-WPE-Bridge-Signature": sign(SECRET, ts, path, body), ...extra };
};
const askBody = (question) => JSON.stringify({ input: { question }, caller: { user_id: 1, login: "owner", roles: ["administrator"] }, site: "https://example.org" });

test("GET /.well-known/wp-abilities.json serves the manifest without auth", async () => {
  const s = await start();
  try {
    const res = await fetch(`${s.base}/.well-known/wp-abilities.json`);
    assert.equal(res.status, 200);
    assert.deepEqual(await res.json(), JSON.parse(JSON.stringify(MANIFEST)));
  } finally { await s.close(); }
});

test("unsigned POST /abilities/ask is 401 and ask is never called", async () => {
  const s = await start();
  try {
    const res = await fetch(`${s.base}/abilities/ask`, { method: "POST", headers: { "content-type": "application/json" }, body: askBody("Hello there") });
    assert.equal(res.status, 401);
    assert.deepEqual(await res.json(), { error: "unauthorized" });
    assert.equal(s.calls.length, 0);
  } finally { await s.close(); }
});

test("tampered body is 401", async () => {
  const s = await start();
  try {
    const res = await fetch(`${s.base}/abilities/ask`, { method: "POST", headers: signed("/abilities/ask", askBody("Hello there")), body: askBody("Something else") });
    assert.equal(res.status, 401);
    assert.equal(s.calls.length, 0);
  } finally { await s.close(); }
});

test("signed POST returns ask's answer as JSON", async () => {
  const s = await start();
  try {
    const body = askBody("What is emerging?");
    const res = await fetch(`${s.base}/abilities/ask`, { method: "POST", headers: signed("/abilities/ask", body), body });
    assert.equal(res.status, 200);
    assert.deepEqual(await res.json(), { answer: "answer to What is emerging?", items: [{ id: 11, title: "Metrics: November" }] });
    assert.deepEqual(s.calls, ["What is emerging?"]);
  } finally { await s.close(); }
});

test("signed question shorter than 3 or longer than 1000 characters is 400", async () => {
  const s = await start();
  try {
    for (const q of ["hi", "x".repeat(1001)]) {
      const body = askBody(q);
      const res = await fetch(`${s.base}/abilities/ask`, { method: "POST", headers: signed("/abilities/ask", body), body });
      assert.equal(res.status, 400, `question of ${q.length}`);
    }
    assert.equal(s.calls.length, 0);
  } finally { await s.close(); }
});

test("signed body over 64 KB is 413", async () => {
  const s = await start();
  try {
    const body = JSON.stringify({ input: { question: "Hello there" }, pad: "x".repeat(70_000) });
    const res = await fetch(`${s.base}/abilities/ask`, { method: "POST", headers: signed("/abilities/ask", body), body });
    assert.equal(res.status, 413);
    assert.equal(s.calls.length, 0);
  } finally { await s.close(); }
});

test("ask failure is 502 with no error detail", async () => {
  const s = await start({ ask: async () => { throw new Error("secret upstream text"); } });
  try {
    const body = askBody("What is emerging?");
    const res = await fetch(`${s.base}/abilities/ask`, { method: "POST", headers: signed("/abilities/ask", body), body });
    assert.equal(res.status, 502);
    const text = await res.text();
    assert.deepEqual(JSON.parse(text), { error: "ask failed" });
    assert.ok(!text.includes("upstream"));
  } finally { await s.close(); }
});

test("existing routes still work", async () => {
  const s = await start();
  try {
    assert.equal((await fetch(`${s.base}/health`)).status, 200);
    assert.equal((await fetch(`${s.base}/run`, { method: "POST" })).status, 401);
  } finally { await s.close(); }
});

test("signed POST /abilities/whoami echoes the caller and site", async () => {
  const s = await start();
  try {
    const body = JSON.stringify({ input: [], caller: { user_id: 1, login: "owner", roles: ["administrator"] }, site: "https://example.org" });
    const res = await fetch(`${s.base}/abilities/whoami`, { method: "POST", headers: signed("/abilities/whoami", body), body });
    assert.equal(res.status, 200);
    assert.deepEqual(await res.json(), { caller: { user_id: 1, login: "owner", roles: ["administrator"] }, site: "https://example.org" });
    assert.equal(s.calls.length, 0);
  } finally { await s.close(); }
});

test("unsigned POST /abilities/whoami is 401", async () => {
  const s = await start();
  try {
    const body = JSON.stringify({ input: [], caller: { user_id: 1 }, site: "x" });
    const res = await fetch(`${s.base}/abilities/whoami`, { method: "POST", headers: { "content-type": "application/json" }, body });
    assert.equal(res.status, 401);
  } finally { await s.close(); }
});
