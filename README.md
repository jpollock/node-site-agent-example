# node-site-agent-example

A site agent, written in Node, that runs on WP Engine's Headless Platform next to a WordPress site. Once a day the agent reads the site's content, works out what would make it easier to find and follow, and files a proposal: topics to add, links between related items, one-line summaries, and dates for content that goes stale. A person reviews the proposal and applies, rejects or undoes each suggestion. The agent never changes content itself.

The organizer is the worked example. The same pattern fits any agent that has to read a site, reason about it with a model, and hand its work to a person:

- **Runs on WP Engine.** The Node app is a Headless Platform app, the model calls go through the WP Engine AI API, and similar items come from the site's knowledge base.
- **Talks to WordPress through abilities.** The app reads and writes only through WordPress abilities, using an agent user that can read the items and file proposals, and nothing else.
- **A person decides.** Every change is a suggestion with a reason and evidence. Applying, rejecting and undoing are abilities too, so the owner can review from wp-admin or from any AI assistant connected to the site's abilities.
- **Configured, not forked.** A site profile (one JSON file) tells the organizer which post types to read and which fields it may suggest changes to. Two profiles ship: `wordpress-basic` (posts and pages, categories, tags, the excerpt, related posts) and `knowledge-hub` (entries and decks with topics, links, series, summaries, dates and audience rules).

## How it fits together

```
 WordPress site                                    Node app on WP Engine Headless
 ─────────────────────────────────────            ───────────────────────────────────────
 site-organizer.php (must-use plugin)              server.mjs
   daily WP-Cron ── POST /run (bearer token) ──▶     runOnce()
   ability: site-organizer/list-items  ◀────────       read items + profile (agent user)
                                                        WP Engine AI: knowledge-base search
                                                        WP Engine AI: chat completion
                                                        check every suggestion
   ability: site-organizer/submit-proposal ◀────       file one proposal
   email to the owner

 The owner reviews with get-proposal, apply-suggestions, reject-suggestions and undo-suggestions.

 wpe-app-bridge.php (optional)  ── signed call ──▶  POST /abilities/ask (questions about the site)
```

More detail: [docs/how-it-works.md](docs/how-it-works.md).

## Get started

You need a WordPress site with the Abilities API (WordPress 6.9 or later), a WP Engine Headless Platform app, and a WP Engine AI API key with Full access.

1. Push this repository to your GitHub account and create a Headless Platform app from it.
2. Install `wordpress/site-organizer.php` as a must-use plugin, with the profiles next to it, and pick a profile.
3. Create the agent user and an application password for it.
4. Set the app's environment variables and the plugin's options.
5. Run the organizer once and review the proposal.

Every step, with commands: [docs/deploy.md](docs/deploy.md). To describe your own content model: [docs/profiles.md](docs/profiles.md).

## Repository layout

| Path | What it is |
|---|---|
| `server.mjs` | The app: `POST /run` (daily run), `GET /` (last run, no content), `GET /health`, and the bridge routes |
| `lib/run.mjs` | One run: read, gather evidence, ask the model, check, file |
| `lib/profile.mjs` | Checks a site profile and derives the suggestion types it allows |
| `lib/suggestions.mjs` | The rules every suggestion must pass before it's filed |
| `lib/think.mjs` | The prompt, built from the profile, and the parser for the model's answer |
| `lib/signals.mjs` | Evidence: similar items from the knowledge base, and visitor counts |
| `lib/ask.mjs` | The read-only `ask` ability, served through the bridge |
| `lib/wp.mjs`, `lib/ai.mjs`, `lib/bridge.mjs` | Clients for WordPress abilities, the WP Engine AI API and the bridge signature |
| `wordpress/site-organizer.php` | The companion plugin: agent role, private proposals, abilities, daily ping, email |
| `bridge/wpe-app-bridge.php` | Optional generic plugin that exposes the app's own abilities on the site |
| `profiles/` | The two site profiles |
| `test/` | Node tests (`npm test`) and plugin contract tests for a local WordPress site |

## Tests

```
npm test
```

runs the app's tests and the repository guards (no keys, private hosts, platform IDs or promises in the docs). The plugin contract tests run on a local WordPress site, never production:

```
WP_PATH=/path/to/site/public bash test/plugin/run-local.sh
WP_PATH=/path/to/site/public bash test/bridge/run-local.sh
```

They create their own items, users and proposals and delete them at the end.

## License

MIT. See [LICENSE](LICENSE).
