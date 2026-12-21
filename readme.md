<div align="center"><table width="60%"><tr>
<td width="70"><a href="https://www.bigorangelab.com/"><img src="https://avatars.githubusercontent.com/u/18298036?s=200&v=4" width="50" alt="Big Orange Lab"></a></td>
<td valign="middle"><strong><a href="https://www.bigorangelab.com/">Big Orange Lab</a></strong> is a full-service digital agency specializing in WordPress and HubSpot website design, development, branding, and UX for B2B organizations.</td>
</tr></table></div>

---

# BOL Redirect Triage

Work through a queue of old URLs a few at a time, and decide where each one
should go. Decisions are written to the [Redirection](https://wordpress.org/plugins/redirection/)
plugin, and each can be undone.

Made for the weeks after a site migration, when hundreds of old addresses
point at pages that aren't published yet, or at nothing at all, and nobody has
time to fix them in one sitting.

Requires Redirection (WordPress won't activate this plugin without it),
WordPress 6.7+ and PHP 7.4+.

## Try it

[**Open a live demo in WordPress Playground**](https://playground.wordpress.net/?blueprint-url=https://raw.githubusercontent.com/BigOrangeLab/bol-redirect-triage/main/.wordpress-org/blueprints/blueprint.json):
a throwaway WordPress in your browser, nothing to install. It sets up a small
bakery site that has just been migrated: launch redirects pointing at pages
still in draft, and old addresses piling up in the 404 log. Redirection is
installed, the queue is filled, and you land on **Tools → Redirect Triage**
signed in as admin. The Proposals tab has a few more waiting: search
descriptions carried over from the old site, a broken file link, alt text, the
tagline. Every decision you make is real (and can be undone); the
site disappears when you close the tab.

The blueprint is in [`.wordpress-org/blueprints/blueprint.json`](.wordpress-org/blueprints/blueprint.json).
(Playground loads the plugin from this repository, so the link needs the
repository to be public.)

To run the same demo on your own machine from a checkout, including
uncommitted changes, run `.wordpress-org/blueprints/local-demo.sh` (needs
Node.js) and open http://127.0.0.1:9400.

## Where it lives

**Tools → Redirect Triage**, for anyone who can manage Redirection (the
`redirection_role` capability, `manage_options` by default; override with the
`bol_redirect_triage_capability` filter). Three tabs:

- **Triage**: the next batch of URLs, most-visited first, and recent decisions
  with an Undo button.
- **Add URLs**: fill the queue.
- **Settings**: batch size, the Redirection group for new redirects, and where
  the old site lived (for Internet Archive links).

## Filling the queue

- **Redirects that point at unpublished pages**: every enabled Redirection
  redirect whose target names a post by ID (`/?p=123`, `/?page_id=123`) that
  is a draft, pending, private, scheduled, trashed or missing. This is how a
  launch redirect to a not-yet-published page is written, and those
  redirects send visitors to a 404.
- **Top 404s**: URLs in Redirection's 404 log with at least N visits that no
  redirect covers. `/?p=` requests are left out: they're visitors following
  the redirects above.
- **A pasted list** of paths or URLs on the site.

Re-importing refreshes the visit counts of undecided items and leaves decided
ones alone. WP-CLI: `wp redirect-triage import [--source=unpublished|404|file]`.

## Deciding

Each row shows the old URL, its visits, what it points at now (with Edit and
Preview links for an unpublished page), and links to the Internet Archive:
every capture, the capture from before the "Old site until" date, and a
looked-up "closest capture".

**What the visit count means.** For redirects, it's Redirection's own hit
counter for that redirect at the time it was queued: every visit since the
redirect was created (or its count reset). For 404s, it's the requests in
Redirection's 404 log, which Redirection prunes after the number of days set
in its options. Hover the count for the same explanation.

Choices:

| Choice | What happens |
| --- | --- |
| Redirect to… | Search published content by title (narrow by type), or paste a path or URL. Updates the existing redirect (keeping a 302/307/308 code if it had one, else 301), or creates a 301 in the chosen group. Refuses unpublished targets and self-redirects. |
| Publish that page | Publishes the draft the redirect points at, so the redirect starts landing on it. Asks for confirmation. Only offered to users who can publish it. |
| Keep waiting for that page | Leaves the redirect alone. The item clears itself when the page is published. |
| Show the 404 page | Turns the redirect into a 404 response. |
| Gone for good (410) | Turns the redirect into a 410 response. |
| Skip for now | Moves it to the back of the queue. |

Publishing a page, from here or anywhere else, resolves every queued URL that
points at it.

**Undo** reverses the latest decision and puts the item back in the queue:
the redirect is restored as it was, a redirect this plugin created is deleted,
and a page it published goes back to its previous status (along with the other
URLs that publish resolved).

## Proposals

The same idea, for any change a client has to agree to first. A migration
script (or a developer) works out what it would change, writes it as a
**proposal**, and the reviewer approves or rejects it on **Tools → Redirect
Triage → Proposals**. A proposal is a question, some context to judge it by
(an explanation, before/after text, links to the old and new pages), and one
or more actions to run if they agree:

| `type` | Fields | What it does |
| --- | --- | --- |
| `post_meta` | `post_id`, `key`, `value` | Set a post meta value (an SEO description, say) |
| `post_field` | `post_id`, `field`, `value` | Set `post_title`, `post_excerpt`, `post_content`, `post_name`, `menu_order`, `comment_status` or `ping_status` |
| `post_status` | `post_id`, `value` | `publish`, `draft`, `pending` or `private` |
| `option` | `name`, `value` | Set an option (an ACF options-page field is the option `options_<name>`) |
| `replace` | `post_id`, `search`, `value` | Replace text inside one post's content (an old file link, say) |
| `alt_text` | `post_id`, `value` | Set an image's alt text |
| `redirect` | `source`, `value` | Add a redirect in Redirection from `source` to `value`, or `404` / `410` |

Any action with a text `value` (all but `post_status`) can be marked
`"editable": true`, so the reviewer can change it before approving. An optional `label` names the field
in plain words ("the search description").

```json
[
  {
    "key": "metadesc-1234",
    "group": "Descriptions: same address",
    "confidence": "high",
    "question": "Use the old site's description for \"About us\"?",
    "context": {
      "text": "Matched by the old page's ID.",
      "links": [ { "label": "Old page", "url": "https://web.archive.org/web/2024/https://example.org/about" } ]
    },
    "actions": [
      { "type": "post_meta", "post_id": 12, "key": "_yoast_wpseo_metadesc", "label": "the search description", "value": "Who we are and what we bake.", "editable": true }
    ]
  }
]
```

Import a file on the Proposals tab or with
`wp redirect-triage proposals import file.json --user=<admin>`. A proposal
whose `key` is already queued is skipped (keys are unique and
case-insensitive), so a script can re-run safely.
`wp redirect-triage proposals add`, `list`, `decide` and `approve-group` do
the rest from the command line.

**Reviewing.** Approve, Reject (with an optional note), or edit then approve.
Groups and confidence labels let a reviewer approve a trusted batch in one go
(**Approve all in …**, or only its high-confidence ones) and look closely at
the rest. A group is approved 100 at a time; approve it again for the next
100 (the CLI's `approve-group` keeps going until it's done).

**Who applies.** Approving applies a proposal straight away only when the
person approving may make every change in it themselves: edit that post,
publish it, change settings (`manage_options`), add redirects. Otherwise it
waits as *approved* until someone who may clicks **Apply**. So an editor can
approve settings changes for an administrator to apply. The approved list
shows every value that would be written, edits included, and markup typed
by a reviewer without the `unfiltered_html` capability is filtered as it
would be in a post. Untick *Apply a
proposal as soon as it is approved* in Settings to make every approval wait.
The capability to approve is filterable
(`bol_redirect_triage_review_capability`, narrowing the screen's own), as is
the one to import (`bol_redirect_triage_import_capability`, default
`manage_options`).

**Safety.**

- Actions run in order. If one fails, the ones before it are reversed. If
  reversing one of those fails too, the proposal is marked *partly
  reversed*, keeps the undo record for exactly what is still on the site,
  and can only be undone (try again with **Undo the rest**).
- Every applied action stores what it replaced, and **Undo** puts it back.
  Undo refuses if the value was changed again since (a redirect edited in
  Redirection counts), rather than overwrite someone's later edit.
- A request that dies mid-change (a timeout, a fatal error) leaves its
  proposal *being changed*; after ten minutes it goes back to where it was.
- Proposals can't set options that control access or loading (`siteurl`,
  `default_role`, `users_can_register`, `active_plugins`, the roles list,
  …) or meta WordPress manages itself, in any letter case. Use `bol_redirect_triage_option_allowed`
  and `bol_redirect_triage_meta_allowed` to restrict further.
- Redirects are never added to unpublished content.
- Not everything is perfectly reversible, and the proposal says so on screen
  before anyone approves it. Publishing a draft gives it a date
  (and a slug, if it had none) that undo leaves in place. Publishing a
  future-dated post schedules it instead. Option and meta values that were
  PHP objects come back as arrays.

**History.** Each proposal keeps who approved, edited, rejected, applied or
undid it, and when. **Download every proposal** on the tab exports it all as
CSV.

## Data

Two tables, `{prefix}bol_redirect_triage` and
`{prefix}bol_redirect_triage_proposals`, plus three options
(`bol_redirect_triage_settings`, `bol_redirect_triage_db_version`,
`bol_redirect_triage_proposals_db_version`). Each item keeps a JSON history of
who decided what, and when. Uninstalling drops the tables and options and
leaves Redirection's redirects, and changes applied from proposals, as they
are.

Internet Archive lookups go from the server to `archive.org/wayback/available`
for queued URLs only, and are cached (a week for a capture, a day for none).

## Development

```bash
composer install
composer check   # php -l, PHPCS, unit tests
```

See `AGENTS.md` for the layout and the rules not to break.
