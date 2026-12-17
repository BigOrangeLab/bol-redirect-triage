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
signed in as admin. Every decision you make is real (and can be undone); the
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

## Data

One table, `{prefix}bol_redirect_triage`, plus two options
(`bol_redirect_triage_settings`, `bol_redirect_triage_db_version`). Each item
keeps a JSON history of who decided what, and when. Uninstalling drops the
table and options and leaves Redirection's redirects as they are.

Internet Archive lookups go from the server to `archive.org/wayback/available`
for queued URLs only, and are cached (a week for a capture, a day for none).

## Development

```bash
composer install
composer check   # php -l, PHPCS, unit tests
```

See `AGENTS.md` for the layout and the rules not to break.
