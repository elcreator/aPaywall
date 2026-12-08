# Changelog

All notable changes to this package are recorded here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [Unreleased]

### Added

- Access levels from configuration: any number, any codes, ordered by unique ranks, each level above the lowest granted
  by EVO user groups. The configuration is validated (codes, ranks, groups) with every problem reported; the
  `apaywall:check` command also checks that the groups exist.
- `Paywall` service and the `paywall()` helper for Blade and Latte: the reader's level, `allows()`, a document's
  required level (access level TV, or the groups of a private document), `locked()`, `listing()` and `lockIcon()`.
- Session refresh on `OnWebPageInit`: the session's document groups are recomputed with UserLogin's query and
  rewritten when they differ, so a level gained or lost needs no new sign-in, even when the groups were removed by a
  bulk delete or raw SQL. `SessionRefresher` is callable from routes outside the document parser.
- Access revision per user and site-wide (`paywall_access_revisions`), bumped by group changes through EVO models and
  user saves, by `AccessRevision::bump()` and by `apaywall:bump`; a moved revision also reloads the group names.
- A private document that no level opens, a missing document and a listing row without an id stay locked for every
  level in `canRead()`, `listing()` and `lockIcon()`. `listing()` keeps arrays and Eloquent models as they are.
- A private document is readable only when the reader has its level and one of its document groups (from the
  database), as the core checks; a reader with the level through another user group is locked as "Restricted".
- Snippets `aPaywallContent` (server-side teaser and upgrade block), `aPaywallUpsell` (unauthorized page),
  `aPaywallAds` (local house ads below `hide_from`, no markup from it on), `aPaywallLock` and `aPaywallLevel`.
- Cache safety: `Cache-Control: private, no-cache, must-revalidate, max-age=0` (keeping `no-store`, dropping any
  freshness lifetime) and `Vary: Cookie` on level-dependent responses, no 304 for them, the reader's sign-in state,
  level and a hash of their document groups in the page cache key with `cache_type = 2`, and no full text from any call on a cacheable page outside the core's uncached pass.
- `apaywall:tv` creates or updates the access level TV from the configured levels.
- Tests with a five-level and a two-level configuration, a guard that the source names no level, and a check of the
  core's event order.
