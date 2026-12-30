// The app's only way into the site: the companion plugin's two agent abilities, over core's Abilities REST route,
// authenticated as the agent user (role site_organizer: read the items, write only proposals) with an
// application password.

export const siteUrl = () => (process.env.WP_SITE_URL || "").replace(/\/+$/, "");

function authHeader() {
  const u = process.env.WP_AGENT_USER, p = process.env.WP_AGENT_APP_PASSWORD;
  if (!u || !p) throw new Error("WP_AGENT_USER and WP_AGENT_APP_PASSWORD must be set");
  return "Basic " + Buffer.from(`${u}:${p.replace(/\s+/g, "")}`).toString("base64");
}

async function run(name, { method, input, fetch = globalThis.fetch }) {
  if (!siteUrl()) throw new Error("WP_SITE_URL is not set");
  // ?rest_route= works whatever the permalink setting, and gets past sign-in guards that only watch /wp-json/.
  const url = `${siteUrl()}/?rest_route=/wp-abilities/v1/abilities/${name}/run`;
  const res = await fetch(url, {
    method,
    headers: { authorization: authHeader(), accept: "application/json", ...(method === "POST" ? { "content-type": "application/json" } : {}) },
    body: method === "POST" ? JSON.stringify({ input }) : undefined,
    signal: AbortSignal.timeout(90_000),
  });
  const text = await res.text();
  let body;
  try { body = text ? JSON.parse(text) : null; } catch { body = null; }
  if (!res.ok || body === null) {
    const err = new Error(`${name}: ${res.status} ${body?.code ?? ""} ${body?.message ?? text.slice(0, 160)}`.replace(/\s+/g, " ").trim());
    err.status = res.status;
    err.code = body?.code;
    throw err;
  }
  return body;
}

export const listItems = ({ fetch } = {}) => run("site-organizer/list-items", { method: "GET", fetch });
export const submitProposal = (proposal, { fetch } = {}) => run("site-organizer/submit-proposal", { method: "POST", input: proposal, fetch });
