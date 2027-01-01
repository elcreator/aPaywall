# Changelog

All notable changes to this package are recorded here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [Unreleased]

### Added

- Downloads can be resumed: one byte range is answered with 206 (416 outside the file), with an `ETag` for
  `If-Range` and `If-Match`. The link and the right are checked on every request as before. A custom `FileStore`
  resumes when it implements the new `VersionedFileStore`.
- Rights, waivers, credits, level sources and erasures keep UTC seconds and the zone they were recorded in. New
  migration; earlier rows are read in the website's present zone (marked `assumed`). **Upgrading:** stop workers and
  put the site in maintenance until `php artisan migrate` has run ([Times](docs/privacy.md#times)).
- Agent skill `apaywall` for the `paywall.*` MCP tools (`skills/`, MIT) and its Claude Code plugin manifest.
- Manager icon constants `MODULE_ICON` (Tabler, for 3.6) and `MODULE_ICON_FALLBACK` (Font Awesome 5, for 3.5).

### Changed

- Data export, `paywall.level` and credit revocations answer times as RFC 3339 in UTC with `Z`; the downloads block
  shows the day credits lapse in the website's time zone.
- The package switch is `enabled` (`APAYWALL_ENABLED`). Off, aPaywall keeps paid content closed and keeps granting
  access for payments and renewals that arrive as events, and registers nothing that sells or manages (waiver field
  and snippet, past-due notice, ads, MCP tools, commands). It still serves what was paid: the credit-spend route and
  the `aPaywallDownloads` snippet stay, and the sCommerce checkout refuses any order with a paywall product.
- Docs: `docs/configuration.md` lists every option of the package and where it is set; a test keeps it complete.
- README shortened to a pitch, features and install; the manuals moved to new `docs/` pages.

### Fixed

- A download no longer holds the PHP session while the file is sent: the buyer's other pages had to wait for it.
- Erasure deletes the user's row in `paywall_access_revisions` (last, in the same transaction) instead of raising it,
  and find/export list it. Manager notes of manual levels go to the erasure's audit row and open a `notes_kept`
  review in aFina's Reviews tab; resolving it clears them. New migration adds `paywall_erasures.kept_notes`.

### Added

- Data subjects: aPaywall answers aFina's `afina:subject:find|export|erase` for a user id, also while the package
  is off. Export lists the user's rights, orders, credits, waivers and level sources. Erasure takes back the user's
  rights and the memberships the package added, deletes rights and level sources, keeps a subscription's revision
  by subscription id without the user (new table `paywall_erased_subscriptions`), and keeps orders, credit records
  and withdrawal waivers without the user id. A credit revocation for an erased user's grant or held revocation is
  answered `erased`; a held one still applies to a grant that arrives after the erasure. Orders, credit grants,
  revocations and spends and new waivers of the user run one by one with the erasure
  ([Data subjects](docs/privacy.md)).
- Erasure audit: each erasure writes a `paywall_erasures` row (aFina's erasure id, actor, reason, kept waivers; no
  user id). An erasure that kept withdrawal waivers is listed in aFina's Reviews tab until the owner resolves it.
- `AllowanceRevoked` (contract v1) in the credits consumer: after a refund it takes back at most the unused credits
  of the grant, once per `allowance_id` and `revision`; spent credits and products got with a credit stay and the
  balance never goes below 0. What was asked, proposed and taken back is shown by `paywall.level` under `credits`.
  A revocation that arrives before its grant is kept and applied when the grant arrives.
  New tables `paywall_credit_revocations` and `paywall_credit_pending_revocations` (run `artisan migrate`).
- `subscriptions.from_plans` (plan code => level) again, now that the publisher also sends `MembershipLevelChanged`
  for a plan change within a level (reason `plan_changed`); `apaywall:check` and `paywall.health` report entries that
  name no level.

- `docs/legal-basis.md`: the legal basis of the withdrawal waiver, the 14-day period, the stored consent and the
  minimisation policies, with entry IDs referenced from config, code and `lang/en`.
- One-off products from configuration (`products`): files, a course user group, credit eligibility and an optional
  level that downloads without buying, validated as a whole (also by `apaywall:check`).
- aFina consumer per environment granting the products of fully paid orders and revoking them for good on refund,
  cancellation or deletion, reading the order again on every event (`PaymentCaptured`, `PaymentRefunded`, order
  events); course groups joined and left row by row with the access revision raised.
- Signed, expiring download links and `GET paywall/download/{token}`, which refreshes the session groups and checks
  the right on every request; files outside the web root, in a directory, on a filesystem disk or in a bound store.
- Download credits per user and period from `AllowanceGranted` (contract v1), lapsing at the period end, spent
  atomically with `POST paywall/credit`; products got with a credit survive refunds.
- Snippets `aPaywallDownloads` (account and thank-you pages, credit offers) and `aPaywallWithdrawal`, and sCommerce
  checkout hooks requiring and storing the right of withdrawal waiver (`withdrawal.period_days`, `text_version`);
  `sCommerce.OrderCancelled` and `sCommerce.OrderDeleted` revoke an order's rights at once.
- Rights and credits count only for the environments in `orders.environments`; `orders.revoke_on_chargeback`
  (default false) lets a disputed payment take the rights back.
- Grants and revokes of one order are serialised on its `paywall_orders` row, so a revoke that wins a race stays
  final; rights, revocations, credits and consents are kept apart per environment; the package releases a course
  membership it removed, so one an admin gives later is never taken.
- Course memberships are derived from active rights under a (user, group) row lock (`paywall_locks`), taken after the
  order or spend lock and sorted by group id; the access revision is raised in the same transaction, and any re-run
  repairs a membership that does not match. Credit spends are serialised per user and product across environments.
- The waiver field and the checkout rules see a quick order's product as sCommerce will build its line; order grants
  take the spend locks of their products; `AllowanceGranted` is checked against the contract before any skip.
- The credit form carries the package's own session token: the core checks CSRF only for manager sessions. Snippets,
  routes and checkout hooks fail closed and quietly (empty output, 403, generic refusal) before the migration or with
  a broken configuration.

- Levels from subscriptions: an aFina consumer per environment of `MembershipLevelChanged` v1 gives and takes the
  level in revision order (repeats and late events change nothing, a replay after the end cannot re-grant), with
  `subscriptions.from_levels` mapping published levels to site levels; an unmapped level fails the delivery. Plans
  are mapped by `subscriptions.from_plans`. Only the publisher in `subscriptions.source` counts.
- Level sources per user (`paywall_level_sources`: subscription per environment, manual, later Buy Me a Coffee): a
  level group is joined while any source gives the level. One ownership rule for level and course groups: a membership
  stays while an active purchase right or a level needs it and is left only when the package added it; changes run
  under the user's levels lock, then the (user, group) locks, with the access revision raised in the same transaction.
- `apaywall:level` shows a user's level and sources, gives or takes a manual level with a reason, and re-syncs the
  level groups; `apaywall:check` also checks the subscription mapping.
- Snippet `aPaywallPastDue`: a notice for a member kept only by the grace window, with the access end and a link to
  `subscriptions.billing_page`.
- Read-only eMCP tools `paywall.level` (a member's level, groups and sources, e-mail masked) and `paywall.health`,
  on aFina's MCP layer (`mcp.enabled`, `mcp.server`, permission `afina_view`).

### Changed

- `aPaywallServiceProvider::version()` reads the installed version from composer (`dev` outside composer) and
  replaces the `VERSION` constant, which no release kept up to date.

### Fixed

- The sCommerce checkout of an order without catalog products no longer fails validation: the waiver field is
  `sometimes|accepted` there (it was `nullable|accepted`, and `accepted` fails an absent field). An order with a
  catalog product still requires it.

## [0.1.0] - 2026-12-08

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
