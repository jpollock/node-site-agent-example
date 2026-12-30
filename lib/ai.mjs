// WP Engine AI API: knowledge-base search and chat completions. The key is an AI API key made in the WP Engine
// User Portal with Full access (chat plus knowledge-base search).

const gateway = () => (process.env.GATEWAY_URL || "https://api.ai.wpengine.com").replace(/\/+$/, "").replace(/\/v1$/, "");
export const MODEL = () => process.env.MODEL || "anthropic/claude-sonnet-5-5";

export async function ai(method, path, body, { fetch = globalThis.fetch } = {}) {
  const key = process.env.AI_API_KEY;
  if (!key) throw new Error("AI_API_KEY is not set");
  const res = await fetch(gateway() + path, {
    method,
    headers: { authorization: `Bearer ${key}`, "content-type": "application/json", accept: "application/json" },
    body: body === undefined ? undefined : JSON.stringify(body),
    signal: AbortSignal.timeout(120_000),
  });
  const text = await res.text();
  if (!res.ok) {
    const err = new Error(`AI API ${method} ${path}: ${res.status} ${text.slice(0, 300)}`);
    err.status = res.status;
    throw err;
  }
  return text ? JSON.parse(text) : null;
}

/** POST /v1/kb/collections/{id}/search -> citations [{id, title, uri, type, snippets, score}]. */
export async function kbSearch(collectionId, query, topN = 8, opts) {
  const r = await ai("POST", `/v1/kb/collections/${encodeURIComponent(collectionId)}/search`, { query, top_n: topN }, opts);
  return r?.citations ?? [];
}

export async function chat(system, user, { maxTokens = 8000, fetch } = {}) {
  const r = await ai("POST", "/v1/chat/completions", {
    model: MODEL(),
    max_tokens: maxTokens,
    messages: [{ role: "system", content: system }, { role: "user", content: user }],
  }, { fetch });
  return r?.choices?.[0]?.message?.content ?? "";
}
