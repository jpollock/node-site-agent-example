# Site profiles

A site profile is one JSON file that describes the site's content model to the organizer: which post types to read, which fields it may suggest changes to, and, optionally, who can see what. The plugin loads it, checks it, and sends it to the app with the items, so the app and the site never disagree about the rules.

Two profiles ship in `profiles/`:

- `wordpress-basic`: posts and pages; categories and tags; the excerpt as a summary; a `related_posts` meta field for links; a read-only `last_reviewed` date.
- `knowledge-hub`: entries and decks (a deck's text is in a `slides_html` meta field); topics with a primary topic; links (`refs`) and a series, stored with ACF when it's active; a one-line summary (`dek`); the period the data covers (`as_of`); an expiry date; and audience rules (internal, shared with named people, personal).

## A minimal profile

```json
{
  "name": "my-site",
  "description": "a WordPress site of recipes",
  "content": [{ "post_type": "post" }],
  "fields": {
    "cuisines": { "kind": "terms", "taxonomy": "cuisine" },
    "summary":  { "kind": "text", "source": "excerpt", "max": 200 }
  }
}
```

That lets the organizer suggest a post's cuisines (existing terms only) and a summary of up to 200 characters, and nothing else.

## Top-level keys

| Key | Required | Meaning |
|---|---|---|
| `name` | yes | The profile's name. |
| `description` | no | Half a sentence the prompt uses to describe the site, such as "a WordPress site of recipes". The site's name comes from WordPress. |
| `content` | yes | The post types the organizer reads, as `{ "post_type": "..." }`. Add `"body_meta": "key"` when a type keeps its text in post meta; the organizer falls back to the post content when that meta is empty. |
| `fields` | yes | The fields, by name (lower case letters, digits and `_`). See below. |
| `scope` | no | `{ "owner_only": true }` limits suggestions to items written by the user in the `site_organizer_owner_id` option. Default: every published item of the content types. |
| `grouping` | no | The `terms` field that groups the site's items, such as topics or categories. Turns on the `merge-topics` and `split-topic` structure ideas. |
| `series` | no | The `relation` field that puts items in a series. Turns on the `new-series` structure idea. |
| `audience` | no | Who can see what (see below). Without it, there are no audience checks. |
| `signals` | no | `{ "visitors": "meta_key" }` names the post meta holding visitor counts, which the organizer uses as evidence. On WP Engine that's `wpe_analytics_visitor_count`. Use `null` for none. |
| `caps` | no | `{ "field": 15, "structure": 3 }`: the most field suggestions and structure ideas per run. A profile can lower these, not raise them. |

## Fields

Every field has a `kind`. The kind decides the suggestion types, how a value is checked, and where it's stored.

| Kind | Suggestion types | Value check | Stored in |
|---|---|---|---|
| `terms` | `set-<field>`: the full list of term slugs. With `primary`, also `set-primary-<field>`: one term ID. | Slugs that already exist. The organizer never creates terms. | The `taxonomy`. The primary term ID goes in the post meta named by `primary`. |
| `relations` | `add-<field>` and `remove-<field>`: one item ID. | A published item of the content types, not the item itself, not password-protected, and allowed by the audience rules. | Post meta (`meta`, default the field name) as an array of IDs (WordPress stores it serialized), or ACF with `"acf": true`. A comma-separated string isn't read as a list. |
| `relation` | `set-<field>`: one item ID, or 0 to clear. | As for `relations`. `target_type` limits it to one post type. | Post meta or ACF. |
| `text` | `set-<field>`: plain text. | Not empty, at most `max` characters (default 160), and plain text: a value with markup or line breaks is refused, not cleaned. | Post meta or ACF, or the excerpt with `"source": "excerpt"`. |
| `date` | `set-<field>`: a date. | `format` `date` (YYYY-MM-DD, the default) or `period` (YYYY-MM or YYYY-Qn). With `"future": true`, only dates after today. | Post meta or ACF. |

Underscores in a field name become hyphens in its types: a field `as_of` gives `set-as-of`. To keep other type names, set `types`, such as `{ "add": "add-ref", "remove": "remove-ref" }` for a `relations` field or `{ "primary": "set-primary-topic" }` for a `terms` field.

Other field keys:

| Key | Meaning |
|---|---|
| `editable` | `false` shows the field to the model as context and allows no suggestions for it. Default `true`. |
| `label` | The word the prompt uses for the field's terms, such as "category". Default: the field name. |
| `hint` | Words the prompt adds to the field's line, such as "a one-line summary". |
| `acf` | `true` reads and writes through ACF's `get_field` and `update_field` when ACF is active, using `meta` as the ACF field name. Falls back to post meta. |

## Audience

```json
"audience": {
  "meta": "audience",
  "default": "internal",
  "order": ["internal", "shared", "personal"],
  "grouped": "shared",
  "group_meta": "shared_with"
}
```

- `meta` is the post meta holding each item's audience; `default` applies when it's empty.
- `order` runs from widest to narrowest. The organizer never links an item to one with a narrower audience, so a link can't show an item to people who can't see it.
- `grouped` names the audience whose items are shared with a list of people, kept in the post meta `group_meta` (addresses separated by commas or new lines). Two items in that audience can link only if they're shared with the same people. The list never leaves the site: the app sees a fingerprint per item (`share_key`), and the plugin removes `group_meta` from the profile it sends.

The rules are checked when a proposal is filed and again when a suggestion is applied, so an item whose audience narrowed in between is refused.

## Rules no profile can change

- The organizer never edits content, titles, slugs, status or authors, and never the audience field or the reader list. A profile whose field would write any of them is refused. So is a field that would write a content type's `body_meta`, the visitor counter, another field's primary key, or a meta key starting with `_`.
- `body_meta` can't be the audience field or the reader list.
- Password-protected posts are never read or linked to.
- A field name can't be one of the keys the organizer uses itself: `id`, `type`, `title`, `path`, `text`, `modified`, `audience`, `share_key`, `author_is_owner`, `visitors`, `content`, `status`, `slug`, `author`, `password`.
- Two fields can't write the same place, and two fields can't share a suggestion type.
- Structure ideas are never applied: the owner can only reject them, and acts on them by hand.

Optional keys set to `null` count as absent.

If the plugin can't use a profile, `list-items`, `submit-proposal` and the review abilities (including reject) return an error that names the problem, and the app files nothing. `list-proposals` still works.
