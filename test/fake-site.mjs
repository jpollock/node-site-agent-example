// In-process fake of the site's two agent abilities, served through a fetch function.
import { readFileSync } from "node:fs";

const fixture = () => JSON.parse(readFileSync(new URL("./fixture-items.json", import.meta.url), "utf8"));

export function fakeSite({ duplicateDates = [], decided = { rejected: [], applied: [] }, today = "2026-12-23" } = {}) {
  const { items, terms } = fixture();
  const profile = JSON.parse(readFileSync(new URL("../profiles/knowledge-hub.json", import.meta.url), "utf8"));
  const state = { calls: [], submitted: [], user: "organizer-agent", appPassword: "abcd efgh ijkl mnop" };
  const json = (status, body) => new Response(JSON.stringify(body), { status, headers: { "content-type": "application/json" } });

  state.fetch = async (url, init = {}) => {
    const u = new URL(url);
    const route = u.searchParams.get("rest_route") ?? "";
    state.calls.push({ method: init.method ?? "GET", route, auth: init.headers?.authorization ?? "" });
    const want = "Basic " + Buffer.from(`${state.user}:${state.appPassword.replace(/\s+/g, "")}`).toString("base64");
    if (init.headers?.authorization !== want) return json(401, { code: "rest_forbidden", message: "Sorry, you are not allowed to do that." });
    if (route === "/wp-abilities/v1/abilities/site-organizer/list-items/run" && (init.method ?? "GET") === "GET") {
      return json(200, { items, terms, decided, owner_id: 1, today, site: { name: "Example Hub" }, profile });
    }
    if (route === "/wp-abilities/v1/abilities/site-organizer/submit-proposal/run" && init.method === "POST") {
      const { input } = JSON.parse(init.body);
      if (duplicateDates.includes(input.run_date)) return json(409, { code: "site_organizer_duplicate_run", message: `A proposal for ${input.run_date} already exists.` });
      state.submitted.push(input);
      return json(200, { id: 900 + state.submitted.length, kept: input.suggestions.length, dropped: 0, emailed: input.suggestions.length > 0 });
    }
    return json(404, { code: "rest_no_route", message: "No route" });
  };
  return state;
}
