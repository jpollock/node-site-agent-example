import { test } from "node:test";
import assert from "node:assert/strict";
import { MANIFEST, sign, makeVerifier, notifyManifestChanged } from "../lib/bridge.mjs";

const SECRET = "test-secret-0123456789abcdef";
const TS = "1766500000";
const NOW = () => Number(TS) * 1000;
const BODY = '{"input":{"question":"What topics are emerging?"},"caller":{"user_id":1,"login":"owner","roles":["administrator"]},"site":"https://site.example"}';
const PING_PATH = "/wpe-app-bridge/v1/manifest-changed";

const headersFor = (path, body, ts = TS) => ({ "x-wpe-bridge-timestamp": ts, "x-wpe-bridge-signature": sign(SECRET, ts, path, body) });

test("manifest declares the ask ability under site-organizer-app", () => {
  assert.equal(MANIFEST.version, 1);
  assert.equal(MANIFEST.namespace, "site-organizer-app");
  assert.equal(MANIFEST.category.label, "Site organizer (app)");
  assert.deepEqual(MANIFEST.abilities.map((a) => a.name), ["site-organizer-app/ask", "site-organizer-app/whoami"]);
  const who = MANIFEST.abilities[1];
  assert.equal(who.label, "Who is calling");
  assert.equal(who.endpoint, "/abilities/whoami");
  assert.equal(who.permission, "manage_options");
  assert.equal(who.timeout, 15);
  assert.deepEqual(who.annotations, { readonly: true, destructive: false, idempotent: true });
  assert.deepEqual(who.input_schema, { type: "object", properties: {}, additionalProperties: false, default: {} });
  const ask = MANIFEST.abilities[0];
  assert.equal(ask.endpoint, "/abilities/ask");
  assert.equal(ask.permission, "manage_options");
  assert.equal(ask.timeout, 45);
  assert.deepEqual(ask.annotations, { readonly: true, destructive: false, idempotent: true });
  assert.deepEqual(ask.input_schema.required, ["question"]);
  assert.equal(ask.input_schema.properties.question.minLength, 3);
  assert.equal(ask.input_schema.properties.question.maxLength, 1000);
  assert.equal(ask.input_schema.additionalProperties, false);
});

test("sign matches the shared golden vector", () => {
  assert.equal(sign(SECRET, TS, "/abilities/ask", BODY), "cac68c3ca72c786913391fd01da4ea0c48ba2d52710548ce9f4bd93572438933");
});

test("verifier accepts a fresh signed call", () => {
  const verify = makeVerifier({ secret: SECRET, now: NOW });
  assert.deepEqual(verify(headersFor("/abilities/ask", BODY), "/abilities/ask", BODY), { ok: true });
});

test("verifier refuses a call with no headers", () => {
  const verify = makeVerifier({ secret: SECRET, now: NOW });
  assert.deepEqual(verify({}, "/abilities/ask", BODY), { ok: false, why: "missing" });
});

test("verifier refuses a tampered body", () => {
  const verify = makeVerifier({ secret: SECRET, now: NOW });
  const h = headersFor("/abilities/ask", BODY);
  assert.deepEqual(verify(h, "/abilities/ask", BODY.replace("emerging", "secret")), { ok: false, why: "bad-signature" });
});

test("verifier refuses a signature made for another path", () => {
  const verify = makeVerifier({ secret: SECRET, now: NOW });
  const h = headersFor("/abilities/ask", BODY);
  assert.deepEqual(verify(h, "/abilities/whoami", BODY), { ok: false, why: "bad-signature" });
});

test("verifier refuses a timestamp 301 s old or 301 s ahead", () => {
  const verify = makeVerifier({ secret: SECRET, now: NOW });
  const old = String(Number(TS) - 301), ahead = String(Number(TS) + 301);
  assert.deepEqual(verify(headersFor("/abilities/ask", BODY, old), "/abilities/ask", BODY), { ok: false, why: "stale" });
  assert.deepEqual(verify(headersFor("/abilities/ask", BODY, ahead), "/abilities/ask", BODY), { ok: false, why: "stale" });
});

test("verifier refuses the same signature twice", () => {
  const verify = makeVerifier({ secret: SECRET, now: NOW });
  const h = headersFor("/abilities/ask", BODY);
  assert.deepEqual(verify(h, "/abilities/ask", BODY), { ok: true });
  assert.deepEqual(verify(h, "/abilities/ask", BODY), { ok: false, why: "replay" });
});

test("verifier refuses everything without a secret", () => {
  const verify = makeVerifier({ secret: "", now: NOW });
  assert.deepEqual(verify(headersFor("/abilities/ask", BODY), "/abilities/ask", BODY), { ok: false, why: "no-secret" });
});

test("manifest-changed ping is a signed empty POST to the site route", async () => {
  const calls = [];
  const fetch = async (url, init) => { calls.push({ url, init }); return new Response("{}", { status: 200 }); };
  const out = await notifyManifestChanged({ siteUrl: "https://site.example/", secret: SECRET, fetch, now: NOW });
  assert.deepEqual(out, { status: 200 });
  assert.equal(calls.length, 1);
  assert.equal(calls[0].url, `https://site.example/?rest_route=${PING_PATH}`);
  assert.equal(calls[0].init.method, "POST");
  assert.ok(!calls[0].init.body, "body is empty");
  assert.equal(calls[0].init.headers["X-WPE-Bridge-Timestamp"], TS);
  assert.equal(calls[0].init.headers["X-WPE-Bridge-Signature"], "33393d2fa0ce31d50ff1647e271979d0722fcd9080f7acba9eec50a59dba4372");
});

test("ping is skipped without a secret or site, and never throws on a network error", async () => {
  const fetch = async () => { throw new Error("connect ECONNREFUSED"); };
  assert.deepEqual(await notifyManifestChanged({ siteUrl: "", secret: SECRET, fetch, now: NOW }), { skipped: true });
  assert.deepEqual(await notifyManifestChanged({ siteUrl: "https://site.example", secret: "", fetch, now: NOW }), { skipped: true });
  const out = await notifyManifestChanged({ siteUrl: "https://site.example", secret: SECRET, fetch, now: NOW });
  assert.match(out.error, /ECONNREFUSED/);
});

test("an uppercased replay of a used signature is refused", () => {
  const verify = makeVerifier({ secret: SECRET, now: NOW });
  const h = headersFor("/abilities/ask", BODY);
  assert.deepEqual(verify(h, "/abilities/ask", BODY), { ok: true });
  const upper = { ...h, "x-wpe-bridge-signature": h["x-wpe-bridge-signature"].toUpperCase() };
  assert.deepEqual(verify(upper, "/abilities/ask", BODY), { ok: false, why: "replay" });
});

test("manifest-changed pings go out at boot and again after the deploy window", async () => {
  const timers = [];
  const sent = [];
  const { scheduleManifestPings } = await import("../lib/bridge.mjs");
  scheduleManifestPings({ notify: async () => { sent.push(Date.now()); return { status: 200 }; }, setTimer: (fn, ms) => timers.push({ fn, ms }), log: () => {} });
  assert.deepEqual(timers.map((t) => t.ms), [0, 240_000]);
  for (const t of timers) await t.fn();
  assert.equal(sent.length, 2);
});
