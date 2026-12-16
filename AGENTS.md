# AGENTS.md

Guidance for coding agents and contributors working on this plugin. Read
`readme.md` first for what it does.

This is a **generic** plugin, reused across sites (some as a git subtree). It
knows nothing about any one site. Site-specific behaviour goes in that site,
through this plugin's filters.

## Layout

| File | Responsibility |
| --- | --- |
| `bol-redirect-triage.php` | Bootstrap: header (`Requires Plugins: redirection`), constants, requires, activation hook, admin and CLI wiring. |
| `includes/class-bol-redirect-triage-urls.php` | `BOL_Redirect_Triage_Urls`: pure URL parsing (post ID from `/?p=`, target cleaning, archive URLs). No WordPress beyond `wp_parse_url`; unit tested. |
| `includes/class-bol-redirect-triage-store.php` | `BOL_Redirect_Triage_Store`: the queue table, statuses, history. Static; no hooks. |
| `includes/class-bol-redirect-triage-redirection.php` | `BOL_Redirect_Triage_Redirection`: the only code that touches Redirection. Reads its tables; writes through `Red_Item`. |
| `includes/class-bol-redirect-triage.php` | `BOL_Redirect_Triage`: settings, imports, and `apply()`, the single entry point for decisions and undo. Resolves items on publish. |
| `includes/class-bol-redirect-triage-archive.php` | REST route `bol-redirect-triage/v1/archive?id=` (Wayback availability lookup, cached). |
| `includes/class-bol-redirect-triage-admin.php` | Tools screen (tabs: Triage, Add URLs, Settings) and its admin-post handlers. |
| `includes/class-bol-redirect-triage-cli.php` | `wp redirect-triage import|list|stats|decide`. |
| `assets/admin.js`, `assets/admin.css` | Target search (core `wp/v2/search`), archive lookups, confirmation. No build step. |
| `tests/` | Unit tests for the URL helpers. No WordPress needed. |

## Invariants: don't break these

- **Every decision goes through `BOL_Redirect_Triage::apply()`**, and every
  change it makes is recorded in the item's history with enough to undo it
  (`previous` snapshot, `created` redirect ID, or `previous_status`).
- **Write to Redirection only through `Red_Item`** (`update()`, `create()`,
  `delete()`), so its sanitiser, cache flushes and hooks run. Pass the full
  details from `to_json()` minus `id`, `hits`, `last_access` and `match_url`,
  or the update will reset fields.
- **Never redirect to unpublished content** and never to the URL itself.
- **Targets on this site are stored as paths**, so redirects survive a domain
  change. External targets must be http(s).
- **The archive route only looks up queued URLs**, never an arbitrary URL,
  so it can't be used to make the server fetch something.
- **Capability is Redirection's** (`redirection_role`), filterable with
  `bol_redirect_triage_capability`. Every handler checks it and a nonce.
- **Archive failures return 200 with `error: true`**, not a 5xx: some proxies
  replace 5xx bodies with their own page. Failures are not cached.

## Checks

`composer check` runs what CI runs: `php -l`, PHPCS (`.phpcs.xml`:
WordPress-Extra, WordPress-Docs, PHPCompatibilityWP 7.4+) and `tests/run.php`.
