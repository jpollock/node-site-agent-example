# How it works

## One run

1. **Wake.** The plugin's daily WP-Cron event sends `POST /run` to the app with the run token. The app answers `202` and works in the background, one run at a time.
2. **Read.** The app calls `site-organizer/list-items` as the agent user. It gets every published item of the profile's content types, except password-protected ones (metadata, visitor count, and up to 4,000 characters of plain text), the term lists, the keys already applied or rejected, the site's name and the checked profile.
3. **Gather evidence.** If the site has a knowledge-base collection, the app searches it for each item with the item's title and summary and keeps the matches that are other items, with their scores. It ranks items by visitors and flags the busiest quarter whose metadata is thin.
4. **Think.** The app builds a prompt from the profile: the allowed suggestion types, the value rules, the audience rules and the evidence. It asks the model, through the WP Engine AI API, for a summary and a list of suggestions as JSON.
5. **Check.** Every suggestion passes the rules in `lib/suggestions.mjs` or is dropped, with a reason that's counted in the run's stats: unknown type, unknown item, not the owner's, bad value, no change, narrower audience, already decided, duplicate, or over the cap.
6. **File.** The app calls `site-organizer/submit-proposal`. The plugin checks every suggestion again against the live site, stores the proposal as a private post, and emails the owner.

## Review

The owner reviews with four abilities, from any AI assistant connected to the site's abilities or by calling them directly:

- `get-proposal` groups the suggestions into metadata, relationships and structure ideas. Each has a key, the item, the current and proposed value, a reason and evidence.
- `apply-suggestions` takes keys. Before writing, it checks the value again and checks that the field still holds the value the proposal saw; if not, the suggestion is marked stale and left alone. It records the before and after values.
- `reject-suggestions` takes keys. Rejected keys are never proposed again.
- `undo-suggestions` restores the before value, if the field still holds the after value. Undone keys are never proposed again.

`list-proposals` shows recent proposals with their counts and when the site last woke the app.

## Keys

A suggestion's key is stable, so a decision sticks across runs. A link is keyed by its target (`add-ref:12:34`). Everything else is keyed by a hash of the proposed value (`set-dek:11:1a2b3c4d`), so a different proposal for the same field gets a new key, and the owner sees it.

## Where the safety comes from

| Rule | Where it's enforced |
|---|---|
| The agent user can read items and file proposals, and nothing else | The `site_organizer` role and the permission callbacks |
| Only the profile's editable fields change | The app's checks, the plugin's checks on submit, and again on apply |
| Content, titles, status, audience and reader lists never change | Hard-coded; a profile that tries is refused |
| No link shows an item to people who can't see it | The audience rules, checked on submit and on apply |
| Nothing changes without a person | Only administrators can apply, and each change can be undone |
| Proposals stay private | A private post type, out of REST, search and the knowledge base |
| The app's public page shows no content | `GET /` shows counts only, never model output or API errors |

## Why the pieces sit where they do

- **The app is a Headless Platform app**, so it deploys from GitHub, scales and logs like any Node app, and keeps the model calls and their keys off the WordPress server.
- **WordPress wakes the app**, because a Headless app has no scheduler of its own. WP-Cron is enough for one run a day.
- **The app reaches WordPress only through abilities**, so every read and write goes through WordPress's own permission checks and input schemas, and the same abilities serve the owner's AI assistant.
- **The profile lives on the site**, so the rules that decide what can change are next to the data they protect, and the app can't loosen them.
