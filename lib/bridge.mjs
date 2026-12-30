// The app's half of the ability bridge. The app declares its capabilities in a public manifest;
// a generic must-use plugin on the linked site (bridge/wpe-app-bridge.php) registers them as WordPress abilities and
// forwards calls here, signed with a shared secret. Signature, both directions:
//   hex(HMAC-SHA256(secret, timestamp + "\n" + path + "\n" + hex(sha256(body))))
import { createHash, createHmac, timingSafeEqual } from "node:crypto";

export const MANIFEST = Object.freeze({
  version: 1,
  namespace: "site-organizer-app",
  category: { label: "Site organizer (app)", description: "Capabilities served by the site organizer app." },
  abilities: [
    {
      name: "site-organizer-app/ask",
      label: "Ask the organizer",
      description: "Answers questions about the site's structure: how items are grouped and linked, gaps, clusters, similar items, traffic, and past proposals and decisions.",
      endpoint: "/abilities/ask",
      permission: "manage_options",
      annotations: { readonly: true, destructive: false, idempotent: true },
      input_schema: {
        type: "object",
        properties: { question: { type: "string", minLength: 3, maxLength: 1000 } },
        required: ["question"],
        additionalProperties: false,
      },
      output_schema: { type: "object" },
      timeout: 45,
    },
    {
      name: "site-organizer-app/whoami",
      label: "Who is calling",
      description: "Returns the caller and site the organizer app received with this call. A check of the bridge, declared only in the app's manifest.",
      endpoint: "/abilities/whoami",
      permission: "manage_options",
      annotations: { readonly: true, destructive: false, idempotent: true },
      input_schema: { type: "object", properties: {}, additionalProperties: false, default: {} },
      output_schema: { type: "object" },
      timeout: 15,
    },
  ],
});

const PING_PATH = "/wpe-app-bridge/v1/manifest-changed";

export function sign(secret, timestamp, path, body) {
  const bodyHash = createHash("sha256").update(body ?? "").digest("hex");
  return createHmac("sha256", secret).update(`${timestamp}\n${path}\n${bodyHash}`).digest("hex");
}

/** Returns verify(headers, path, rawBody) → { ok: true } | { ok: false, why }. Replays are remembered per container. */
export function makeVerifier({ secret = process.env.BRIDGE_SECRET, now = () => Date.now(), skewSeconds = 300 } = {}) {
  const seen = new Map(); // signature → expiry (ms)
  return (headers, path, rawBody) => {
    if (!secret) return { ok: false, why: "no-secret" };
    const ts = String(headers?.["x-wpe-bridge-timestamp"] ?? "");
    const raw = String(headers?.["x-wpe-bridge-signature"] ?? "");
    if (!ts || !raw) return { ok: false, why: "missing" };
    if (!/^[0-9a-fA-F]{64}$/.test(raw)) return { ok: false, why: "bad-signature" };
    const got = raw.toLowerCase(); // one canonical form, so a case change can't dodge the replay check
    const nowMs = now();
    if (!/^\d+$/.test(ts) || Math.abs(nowMs / 1000 - Number(ts)) > skewSeconds) return { ok: false, why: "stale" };
    const want = Buffer.from(sign(secret, ts, path, rawBody));
    const have = Buffer.from(got);
    if (have.length !== want.length || !timingSafeEqual(have, want)) return { ok: false, why: "bad-signature" };
    for (const [sig, exp] of seen) if (exp <= nowMs) seen.delete(sig);
    if (seen.has(got)) return { ok: false, why: "replay" };
    seen.set(got, nowMs + 2 * skewSeconds * 1000);
    return { ok: true };
  };
}

/**
 * Pings at boot and again after the Headless gateway's switch-over window (about 3 minutes after a deploy), so the
 * site's refetch reaches the new container. Without the second ping a new ability could wait for the hourly refresh.
 */
export function scheduleManifestPings({ notify = () => notifyManifestChanged(), setTimer = (fn, ms) => setTimeout(fn, ms).unref?.(), delays = [0, 240_000], log = console.log } = {}) {
  for (const ms of delays) setTimer(async () => log(`manifest-changed ping (+${ms / 1000}s): ${JSON.stringify(await notify())}`), ms);
}

/** Tells the site the manifest may have changed (sent on boot; the platform would do this on deploy). Never throws. */
export async function notifyManifestChanged({ siteUrl = process.env.WP_SITE_URL, secret = process.env.BRIDGE_SECRET, fetch = globalThis.fetch, now = () => Date.now() } = {}) {
  const site = String(siteUrl ?? "").replace(/\/+$/, "");
  if (!site || !secret) return { skipped: true };
  const ts = String(Math.floor(now() / 1000));
  try {
    const res = await fetch(`${site}/?rest_route=${PING_PATH}`, {
      method: "POST",
      headers: { "X-WPE-Bridge-Timestamp": ts, "X-WPE-Bridge-Signature": sign(secret, ts, PING_PATH, "") },
      signal: AbortSignal.timeout(20_000),
    });
    return { status: res.status };
  } catch (e) {
    return { error: String(e?.message ?? e).slice(0, 200) };
  }
}
