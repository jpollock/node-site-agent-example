// One knowledge-base search with AI_API_KEY, to check the key reaches the site's collection.
// Prints only the status, the citation count and the titles. Usage: node scripts/kb-smoke.mjs "<query>" [collection]
// The collection defaults to KB_COLLECTION_ID.
import { kbSearch } from "../lib/ai.mjs";

const query = process.argv[2] || "getting started";
const collection = process.argv[3] || process.env.KB_COLLECTION_ID;
if (!collection) { console.log("Set KB_COLLECTION_ID or pass a collection id."); process.exit(1); }
try {
  const citations = await kbSearch(collection, query, 5);
  console.log(`status 200 · ${citations.length} citations`);
  for (const c of citations) console.log(`- ${c.title} (${c.type}, score ${Number(c.score).toFixed(2)})`);
} catch (e) {
  console.log(`status ${e.status ?? "error"} · ${String(e.message).replace(/Bearer\s+\S+/g, "Bearer ***").slice(0, 200)}`);
  process.exitCode = 1;
}
