// Run the organizer once from a laptop. --dry-run prints the proposal as JSON and files nothing.
// Needs WP_SITE_URL, WP_AGENT_USER, WP_AGENT_APP_PASSWORD, AI_API_KEY and KB_COLLECTION_ID in the environment.
import { runOnce } from "../lib/run.mjs";

const dryRun = process.argv.includes("--dry-run");
const r = await runOnce({ dryRun });
console.log(JSON.stringify(r, null, 2));
if (r.error) process.exitCode = 1;
