// Site organizer agent. WP-Cron on the linked WordPress site wakes it with POST /run once a day; it files one
// proposal on the site through the companion plugin. GET / shows this container's last run (no item text, no secrets).
// Ability bridge: GET /.well-known/wp-abilities.json declares the app's abilities; the site's bridge plugin forwards
// calls to POST /abilities/<name>, signed with BRIDGE_SECRET.
import { createServer } from "node:http";
import { timingSafeEqual } from "node:crypto";
import { pathToFileURL } from "node:url";
import { runOnce } from "./lib/run.mjs";
import { ask as askFn } from "./lib/ask.mjs";
import { MANIFEST, makeVerifier, scheduleManifestPings } from "./lib/bridge.mjs";

const MAX_BODY = 65_536;

const esc = (s) => String(s ?? "").replace(/[&<>"']/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" })[c]);

// The status page is public: never echo model output or API bodies, which can quote site content.
const publicStats = (s = {}) => ({ ...s, ...(s?.parseError ? { parseError: "the model's answer could not be read" } : {}) });

// Reads the raw body; resolves null once it passes MAX_BODY (the rest is discarded).
const readBody = (req) => new Promise((resolve, reject) => {
  const chunks = [];
  let size = 0, over = false;
  req.on("data", (c) => { if (over) return; size += c.length; if (size > MAX_BODY) { over = true; chunks.length = 0; } else chunks.push(c); });
  req.on("end", () => resolve(over ? null : Buffer.concat(chunks).toString("utf8")));
  req.on("error", reject);
});

export function makeServer({ run = () => runOnce(), token = process.env.RUN_TOKEN, ask = (q) => askFn(q), verify = makeVerifier() } = {}) {
  const bootedAt = new Date().toISOString();
  let inflight = null;
  let last = null;

  const authorized = (req) => {
    if (!token) return false;
    const got = Buffer.from((req.headers.authorization ?? "").replace(/^Bearer\s+/i, ""));
    const want = Buffer.from(token);
    return got.length === want.length && timingSafeEqual(got, want);
  };
  const send = (res, status, body, type = "application/json") => {
    res.writeHead(status, { "content-type": type, "cache-control": "no-store" });
    res.end(type === "application/json" ? JSON.stringify(body) : body);
  };

  // Reads and verifies a bridge call; returns the parsed body, or null after answering 413/401/400 itself.
  const signedBody = async (req, res, path) => {
    const raw = await readBody(req);
    if (raw === null) { send(res, 413, { error: "request too large" }); return null; }
    const v = verify(req.headers, path, raw);
    if (!v.ok) { console.warn(`${path} refused: ${v.why}`); send(res, 401, { error: "unauthorized" }); return null; }
    try { return JSON.parse(raw) ?? {}; } catch { send(res, 400, { error: "body is not JSON" }); return null; }
  };

  const whoamiRoute = async (req, res) => {
    const body = await signedBody(req, res, "/abilities/whoami");
    if (body) send(res, 200, { caller: body.caller ?? null, site: body.site ?? null });
  };

  const askRoute = async (req, res) => {
    const body = await signedBody(req, res, "/abilities/ask");
    if (!body) return;
    const question = body?.input?.question;
    if (typeof question !== "string" || question.trim().length < 3 || question.length > 1000) return send(res, 400, { error: "question must be 3 to 1000 characters" });
    try {
      const t0 = Date.now();
      const out = await ask(question);
      console.log(`ask answered in ${Date.now() - t0} ms`);
      return send(res, 200, out);
    } catch (e) {
      console.error("ask failed", e?.message ?? e);
      return send(res, 502, { error: "ask failed" });
    }
  };

  return createServer((req, res) => {
    const path = new URL(req.url, "http://localhost").pathname;
    if (req.method === "GET" && path === "/.well-known/wp-abilities.json") return send(res, 200, MANIFEST);
    if (req.method === "POST" && path === "/abilities/ask") {
      return void askRoute(req, res).catch((e) => { console.error("ask route", e?.message ?? e); if (!res.headersSent) send(res, 500, { error: "error" }); });
    }
    if (req.method === "POST" && path === "/abilities/whoami") {
      return void whoamiRoute(req, res).catch((e) => { console.error("whoami route", e?.message ?? e); if (!res.headersSent) send(res, 500, { error: "error" }); });
    }
    if (req.method === "GET" && path === "/health") return send(res, 200, { ok: true, bootedAt, running: Boolean(inflight) });
    if (req.method === "POST" && path === "/run") {
      if (!authorized(req)) return send(res, 401, { error: "unauthorized" });
      if (inflight) return send(res, 409, { error: "a run is already in progress" });
      inflight = Promise.resolve()
        .then(() => run())
        .then((r) => { last = r; console.log(`run ${r?.run_id} done: ${r?.error ?? `${r?.suggestions?.length ?? 0} suggestions, proposal ${r?.proposalId}`}`); })
        .catch((e) => { last = { error: String(e?.message ?? e) }; console.error("run failed", e); })
        .finally(() => { inflight = null; });
      return send(res, 202, { started: true });
    }
    if (req.method === "GET" && path === "/") {
      const r = last;
      const body = r
        ? `<p>Last run ${esc(r.run_date)} (${esc(r.run_id)}), finished ${esc(r.finishedAt)}.</p>
           <p>${r.error ? "<b>The run failed.</b> Details are in the app log." : `${esc(r.suggestions?.length ?? 0)} suggestions filed as proposal ${esc(r.proposalId)}${r.emailed ? ", email sent" : ""}.`}</p>
           <pre>${esc(JSON.stringify(publicStats(r.stats), null, 2))}</pre>`
        : `<p>No run since this container started (${esc(bootedAt)}).</p>`;
      return send(res, 200, `<!doctype html><meta charset="utf-8"><title>Site organizer</title><body style="font:15px system-ui;max-width:720px;margin:2rem auto"><h1>Site organizer</h1>${body}<p>Proposals live on the WordPress site; review them with an AI assistant connected to its abilities, or in wp-admin.</p>`, "text/html; charset=utf-8");
    }
    send(res, 404, { error: "not found" });
  });
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
  const port = Number(process.env.PORT || 8080);
  makeServer().listen(port, () => {
    console.log(`site-organizer listening on ${port}`);
    // Tell the site's bridge the manifest may have changed (the platform would do this on deploy).
    scheduleManifestPings();
  });
}
