# Deploy the organizer

This takes a WordPress site and a fresh copy of this repository to a first proposal. Allow about an hour.

## What you need

- A WordPress site you administer, on WordPress 6.9 or later (the Abilities API is in core from 6.9). Try it on a staging or development copy first.
- WP-CLI access to the site (SSH, or WP Engine's SSH Gateway), or another way to set options and copy files.
- A WP Engine Headless Platform account.
- A WP Engine AI API key with **Full access**: the organizer needs chat completions (write) and knowledge-base search (read), and only Full access covers both. An Account key (`wpe_`) suits a backend service because it doesn't depend on one person's access. See [Authentication](https://developers.wpengine.com/docs/ai/api/authentication/).
- Optional: the site's WP Engine AI knowledge base. With it, the organizer finds similar items and proposes links between them. Without it, the organizer still runs, but every item has an empty list of similar items.

## 1. Deploy the Node app

1. Push this repository to your GitHub account.
2. In the WP Engine User Portal, create a Headless Platform app from that repository. See [Deploy from an Existing Repository](https://developers.wpengine.com/docs/headless-platform/getting-started/deploy-from-existing-repo/). `.wpengine.yaml` sets Node 22 and the build and start commands.
3. Generate a run token, a long random string the site sends to wake the app:

   ```
   openssl rand -hex 32
   ```

4. Set the app's environment variables. Steps 3 and 4 below create the user and password; you can come back and add them.

   | Variable | Value |
   |---|---|
   | `WP_SITE_URL` | The site's URL, such as `https://your-site.example` |
   | `WP_AGENT_USER` | The agent user's login (step 3) |
   | `WP_AGENT_APP_PASSWORD` | Its application password (step 3) |
   | `AI_API_KEY` | Your WP Engine AI API key |
   | `KB_COLLECTION_ID` | The site's knowledge-base collection (see below); leave empty without one, and the organizer skips the search |
   | `RUN_TOKEN` | The run token |
   | `BRIDGE_SECRET` | Optional: the bridge's shared secret (step 6) |
   | `MODEL` | Optional: a model ID; default `anthropic/claude-sonnet-5-5` |
   | `GATEWAY_URL` | Optional: the AI API's base URL; default `https://api.ai.wpengine.com` |
   | `MAX_TOKENS` | Optional: the reply budget, the model's reasoning included; default `32000`. Much lower and the answer can be cut off, which the proposal's stats report as hitting the token limit |

   To find the collection ID, list your collections and pick the site's:

   ```
   curl -s https://api.ai.wpengine.com/v1/kb/collections -H "Authorization: Bearer $AI_API_KEY"
   ```

5. Note the app's URL. `GET /health` answers `{"ok":true,...}` when it's up.

## 2. Install the companion plugin

Copy the plugin and the profiles into the site's must-use plugins folder:

```
wp-content/mu-plugins/site-organizer.php
wp-content/mu-plugins/site-organizer/profiles/wordpress-basic.json
wp-content/mu-plugins/site-organizer/profiles/knowledge-hub.json
```

Pick the profile. `wordpress-basic` is the default, so on an ordinary blog you can skip this:

```
wp option update site_organizer_profile wordpress-basic
```

For your own content model, write a profile (see [profiles.md](profiles.md)), put it in the `profiles` folder, and set the option to its name. The option also takes an absolute path to a JSON file, and the `site_organizer_profile` filter can return a profile array from code.

Check the profile loads:

```
wp eval 'var_dump( is_wp_error( site_organizer_profile() ) ? site_organizer_profile()->get_error_message() : "ok" );'
```

## 3. Create the agent user

The app signs in as a user with the `site_organizer` role. That role can read the items through `list-items` and file proposals through `submit-proposal`, and nothing else. Administrators can't call `list-items`.

```
wp user create organizer-agent organizer-agent@your-site.example --role=site_organizer
wp user application-password create organizer-agent site-organizer --porcelain
```

Put the login and the password in the app's `WP_AGENT_USER` and `WP_AGENT_APP_PASSWORD`.

If the site has a sign-in guard (SSO, a login wall), it must let the app reach `/?rest_route=/wp-abilities/v1/...` with basic authentication. The app uses `?rest_route=` rather than `/wp-json/` so it works with any permalink setting.

## 4. Set the plugin's options

```
wp option update site_organizer_owner_id 1                     # the user whose items are in scope (profiles with owner_only)
wp option update site_organizer_notify_email you@your-site.example   # default: the admin email
wp option update site_organizer_app_url https://your-app-url.example
wp option update site_organizer_run_token <the run token>
```

When both `site_organizer_app_url` and `site_organizer_run_token` are set, the plugin schedules a daily WP-Cron event at 13:00 UTC that sends `POST /run` to the app. WP-Cron runs on site traffic, so on a quiet site the run can be late; a real cron hitting `wp-cron.php` fixes that.

## 5. Run it once

Try a dry run from your computer first. It reads the site and asks the model, then prints the proposal without filing it:

```
cp .env.example .env    # fill it in
node --env-file=.env scripts/run-once.mjs --dry-run
```

Then file a real proposal, either the same way without `--dry-run`, or by waking the deployed app:

```
curl -X POST https://your-app-url.example/run -H "Authorization: Bearer <the run token>"
```

The app answers `202` and runs in the background. `GET /` on the app shows the last run's counts, with no content. One proposal per day: a second run on the same date is refused.

## 6. Review the proposal

The owner gets an email with the first few suggestions. To review them:

- **With an AI assistant.** Connect an MCP client that can run your site's abilities, then ask "Show me the latest organizer proposal." The assistant uses `site-organizer/get-proposal`, then `apply-suggestions`, `reject-suggestions` and `undo-suggestions` with the keys you choose.
- **In wp-admin.** Proposals are private posts under Organizer proposals. The suggestions are stored as JSON; apply them with the abilities.

Every applied suggestion records its before and after values. Undo restores the before value, unless the field has changed since. Rejected and undone suggestions aren't proposed again.

## 7. Optional: the app bridge and the ask ability

The bridge plugin exposes abilities the app declares in `GET /.well-known/wp-abilities.json`. This app declares `site-organizer-app/ask` (questions about the site's structure, answered from its data) and `site-organizer-app/whoami` (a check of the bridge).

```
openssl rand -hex 32                     # the shared secret; also set it as BRIDGE_SECRET on the app
cp bridge/wpe-app-bridge.php wp-content/mu-plugins/
wp option update wpe_app_bridge_url https://your-app-url.example
wp option update wpe_app_bridge_secret <the secret> --autoload=no
wp option update wpe_app_bridge_namespace site-organizer-app
wp wpe-app-bridge refresh
```

Calls are signed both ways with the shared secret and refused after 300 seconds or if replayed.

## Troubleshooting

| Symptom | Check |
|---|---|
| `GET /` says the run failed | The app log. A `401` from the site means the agent user or application password is wrong. A `403` from `list-items` means the user lacks the `site_organizer` role. |
| "the site's profile is not usable" | Run the profile check in step 2; the message names the problem. |
| Every item has no similar items | `KB_COLLECTION_ID` is empty or wrong, or the key lacks knowledge-base search (use Full access). |
| Every ability returns "the site profile is not usable" | The profile failed its check, and the plugin refuses to list, file, apply or reject until it's fixed. `list-proposals` still works. |
| No daily run | Both app options are set (step 4), and the site gets traffic or a real cron. `site-organizer/list-proposals` shows the last request and its HTTP status. |
| A suggestion is marked stale | The field changed after the proposal was made. The organizer leaves it alone; the next run proposes again from the new value. |
