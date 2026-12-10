# aPaywall

Access levels for Evolution CMS 3.5 on top of its own user and document groups. It provides server-side teasers, house
ads for the lowest level and output that is safe to cache. It also handles one-off digital products: rights granted by
paid shop orders, signed downloads and download credits.

- **Levels.** Any number of levels, with any codes, are ordered by rank in the configuration. Each level above the lowest
  is granted by an EVO user group. The lowest level is everyone's: visitors and readers without a level group.
- **No sign-in after a level change.** The core reads a reader's document groups only at sign-in. On `OnWebPageInit`,
  aPaywall recomputes them with the core's sign-in query and rewrites the session when they differ, so a level gained
  or lost anywhere (a worker, a bulk delete, raw SQL) counts on the next request. The core fires that event before it
  checks access to cached and uncached documents. Neither the core nor UserManager is patched.
- **Teaser.** A public document whose `access_level` TV asks for a higher level shows the first paragraphs (or the
  introtext) and an upgrade block. The full text is never in the HTML of a reader without the level. Only visible
  paragraphs count: comments, `<script>`, `<style>`, `<template>`, `<noscript>` and anything inside a `hidden` or
  `aria-hidden="true"` element are skipped.
- **Upsell page.** `[!aPaywallUpsell!]` on the `unauthorized_page` names the refused private document and the level it
  needs.
- **House ads.** A slot renders a local chunk, picture or text for readers below `hide_from`, and no markup at all from
  that level on. No external scripts, trackers or requests are involved.
- **Cache safety.** Level-dependent responses get `Cache-Control: private, no-cache, must-revalidate, max-age=0`
  (`no-store` kept when set; any `max-age`, `s-maxage`, `immutable` dropped) and `Vary: Cookie`, and the core does not
  answer them with 304. With `cache_type = 2`, whether the reader is signed in, their level and a hash of their document
  groups become part of the page cache key.
- **One-off products.** A fully paid shop order grants its buyer the products configured for its SKUs: files to
  download, and an EVO user group for a course bought on its own. A refund, cancellation or deletion takes them back
  for good. This needs aFina; with sCommerce the checkout asks for the right of withdrawal waiver.
- **Downloads.** Files live outside the web root. Links are signed and expire, and every request checks the signed-in
  user's right in the database. Any refusal answers the same 403.
- **Download credits.** A subscription package grants credits per period (`AllowanceGranted`). A credit buys any
  product marked `credit` for good; unused credits lapse at the end of their period.
- **Levels from subscriptions.** A subscription package's `MembershipLevelChanged` gives and takes the level, in
  revision order. A level can also be given by hand with a reason; each source counts on its own, so ending one keeps
  a level another still gives.
- **AI agents.** With eMCP, the read-only `paywall.level` and `paywall.health` tools show a member's level and its
  sources, and the state of the package.

Requirements: PHP 8.3+ and Evolution CMS 3.5.9+. Products need aFina 0.1.5+; the checkout waiver needs sCommerce.

## Setup

1. `composer require elcreator/apaywall`, then `php artisan migrate`.
2. Define your levels in `core/custom/config/cms/settings/aPaywall.php` (see `config/aPaywall.php`):

   ```php
   'levels' => [
       ['code' => 'basic', 'label' => 'Basic', 'rank' => 0],
       ['code' => 'plus', 'label' => 'Plus', 'rank' => 10, 'group' => 'Plus readers'],
       ['code' => 'pro', 'label' => 'Pro', 'rank' => 20, 'groups' => ['Pro readers', 'Pro trial']],
   ],
   ```

   Give each higher level's user group read access to the document groups of every level below it
   (`membergroup_access`). `php artisan apaywall:check` validates the list against the EVO groups.

   Your file is merged over `config/aPaywall.php` by top-level key only (Laravel's `mergeConfigFrom`): a key you set
   replaces the default as a whole, so a site that overrides `ads.slots` has to restate `ads.hide_from` too.
3. `php artisan apaywall:tv --template=3 --template=4` creates the `access_level` dropdown TV from the levels, or
   updates its options.
4. Set `pages.pricing` and `pages.login` (document ids or site paths), and make your `unauthorized_page` call
   `[!aPaywallUpsell!]`.

## Snippets

Always call them uncached, so a cached page never carries one reader's variant to another. A cached `[[aPaywallContent]]` on a cacheable page gives every reader the teaser, also with `cache_type = 2`: only a call from the core's uncached pass (`outputContent()`) may show the full text.

| Snippet | Output |
|---|---|
| `[!aPaywallContent!]` | the document text, or a teaser and the upgrade block. `&level`, `&teaser=paragraphs\|introtext\|none`, `&paragraphs` |
| `` [!aPaywallAds? &slot=`top` &hide_from=`plus`!] `` | a house ad from `ads.slots`, or an empty string. `hide_from` defaults to `ads.hide_from`, then to the level above the lowest |
| `[!aPaywallUpsell!]` | the upgrade block for the page refused with 401 (`refurl`) |
| `` [!aPaywallLock? &id=`[+id+]`!] `` | a lock mark for a listing row the reader cannot open |
| `[!aPaywallLevel!]` | the reader's level code (`` &field=`label` `` for its label) |
| `[!aPaywallDownloads!]` | the reader's downloads with fresh links. `` &order=`<id>` `` (thank-you page): only what that order granted; `` &credit=`1` ``: the credit balance and a "Get with credit" button per product |
| `[!aPaywallPastDue!]` | a notice for a member whose renewal failed and whose level is kept by the grace window, with a link to `subscriptions.billing_page` |
| `[!aPaywallWithdrawal!]` | the right of withdrawal waiver checkbox for the checkout form, only when the order will hold a product. In a quick-order form, `` &product=`<id>` `` (and `&option`) names the product; the request's `productId` works too |

In Blade and Latte (aLatteX), `paywall()` returns the service. Examples: `{paywall()->level()}`,
`{paywall()->allows('plus')}`, `{paywall()->locked($id)}`, and `{paywall()->listing($rows)}`, which adds
`paywall_level` and `paywall_locked` to listing rows and drops `content` from the locked ones. Arrays stay arrays and
Eloquent models come back as copies with these attributes; other objects come back as arrays. In Latte, use it only on
uncached pages, or with `cache_type = 2`. Latte output is part of the page cache. The `cache_type = 2` key covers
everything these helpers answer except `paywall()->userId()`: output naming the user, and `[!aPaywallUpsell!]` (it
reads `refurl` from the request), stay uncached-only.

Templates must not print `[*content*]` for levelled documents. Listings should show the introtext, not a summary cut
from `content`.

## Changing levels from code

Nothing is needed for access: the session's groups are recomputed on every document request, and a route outside the
document parser calls `app(\Elcreator\aPaywall\Access\SessionRefresher::class)->refresh($_SESSION)` itself. Calling
`app(\Elcreator\aPaywall\Access\AccessRevision::class)->bump($userId)` (or `php artisan apaywall:bump <id>`) also
reloads the group names kept in the session.

A document that does not exist (or a listing row without an id), and a private document whose document groups no
level's user group may read, are locked for every level: `canRead()` is
false, `requiredLevel()` is null, and `listing()` keeps the row with `paywall_locked` true, `paywall_level` null and no
`content`. Whether such a row is listed at all is up to the listing query.

For a private document, `canRead()` checks what the core checks as well: one of the document's groups must be among
the reader's document groups (read from the database). A reader who has the level through a user group that does not
open the document is locked too, labelled "Restricted": no upgrade would open it. A reader below the level sees the
level's label.

## Levels from subscriptions and by hand

A level has sources, one row each per user in `paywall_level_sources`: a subscription per environment, a manual
level, later a Buy Me a Coffee membership. The user is in a group of every level some source gives, the first of the
level's groups that exists in EVO; a member already in any group of the level keeps it. One rule covers every group
membership aPaywall manages, level and course groups alike: it stays while any holder needs it (an active purchase
right or a level some source gives), and is left only when aPaywall added it (`paywall_level_groups` or a right's
`group_added`), so a membership an admin gave in the manager stays. A course group later made a level group keeps
the membership through a refund while the level needs it. Groups are written row by row (`\UserManager::setGroups()` replaces every group of a user), under
the user's `levels` lock and then the (user, group) locks sorted by group id, and the access revision is raised in the
same transaction: the member's next request has the new level without a new sign-in.

**Subscriptions.** With aFina installed, a consumer per environment in `orders.environments`
(`apaywall/<env>/membership.v1`) reads `MembershipLevelChanged` v1 (`Elcreator\aPaywall\Subscriptions\MembershipContract`):
the aFina envelope with schema 1 and entity `member`. The payload holds `local_user_id` (digits), `environment`,
`past_due`, `reason`, `revision` (from 1, per member) and `changed_at` (RFC 3339), plus the optional `level`,
`plan_code`, `access_until` and `subscription_id`; no `level` means the subscriptions give none (`ended`,
`grace_expired`). Only subscriptions of an environment still in `orders.environments` give a level: after taking
one out, `php artisan apaywall:level <id> --sync` removes the access only its subscriptions gave.

- **Publisher.** Only events of the aFina source `subscriptions.source` (default `afinasubscriptions`) count; others
  are skipped, because each publisher numbers its revisions on its own.
- **Order.** The payload is the member's state after the change. An event applies only when its `revision` is above
  the stored one: an equal one is a repeat, a lower one arrived late and changes nothing, even when its level is no
  longer mapped. A gap is not waited for. The source row is never deleted, so a replayed `subscribed` after `ended`
  cannot bring the level back.
- **Mapping.** `subscriptions.from_levels` maps a published level to a site level. A published level without an
  entry gives the level of the same code. A code that names no level fails the delivery (`apaywall:check` reports
  such entries); map it and redeliver. So does a level whose groups do not exist in EVO. Plans are not mapped: an
  event is published only when the level or `past_due` changes, not when a member switches plans within a level, so
  a plan mapping would go stale; `apaywall:check` refuses `subscriptions.from_plans` and the consumer ignores it.
- **Past due.** The level stays while the grace window keeps it; `past_due` and `access_until` are stored (informational, it may be stale) with the
  source for `[!aPaywallPastDue!]`.

**By hand.** `php artisan apaywall:level <id>` shows a user's level and sources; `apaywall:level <id> <level>
--reason="Press pass"` gives a manual level, `--revoke --reason=...` takes it back, and `--sync` brings the groups in
line with the sources (e.g. after the level groups changed). From code: `app(LevelGrants::class)->manual($id, $level,
$reason, $actor)`, or `assign()` for a source of your own.

## AI agents (MCP)

With eMCP (`evolution-cms/emcp`) and aFina installed, aPaywall registers two read-only tools on the eMCP server
`mcp.server` (default `content`; `mcp.enabled` turns them off). They run as the manager eMCP signs in and need aFina's
`afina_view` permission.

| Tool | Answer |
|---|---|
| `paywall.level` | for a web user id: the level and label, the level groups (and which aPaywall added), every source with its revision, `past_due`, access end, reason and actor; the e-mail masked (`j***@e***.com`) |
| `paywall.health` | version, tables, configuration problems (levels, missing groups, unmapped levels, refused plan mappings), members per level, sources by kind with the past due count, the membership consumers |

## One-off products, downloads and credits

List the products by SKU (the shop line's SKU or product SKU, any case) under `products`:

```php
'products' => [
    'PACK-GOLDEN-HOUR' => ['label' => 'Golden hour presets', 'files' => ['zip' => 'packs/golden-hour.zip'], 'credit' => true, 'level' => 'gold'],
    'COURSE-NIGHT' => ['label' => 'Night photography', 'group' => 'Course: Night photography'],
],
```

- `files` maps a file key to a path in the download store: `core/storage/app/paywall` by default, `downloads.root`
  for another directory, `downloads.disk` for a Laravel filesystem disk (e.g. S3). For any other store, such as an
  aMount mount, bind your own `Elcreator\aPaywall\Downloads\FileStore`.
- `group` is the EVO user group a buyer joins, e.g. the group that reads one course's lessons. It must not be a level
  group: a refund removes the membership (only one the package added, and only when no other right and no level still
  needs it).
- `credit` lets a download credit buy the product. `level` lets readers at that level or above download it without
  buying, for as long as they have the level.

`php artisan apaywall:check` validates `products` too, including that the groups exist.

**Grants.** With aFina installed, a consumer per environment in `orders.environments` (`apaywall/<env>/entitlements.v1`)
reads `PaymentCaptured`, `PaymentRefunded` and aFina's order events. Each event only names an order: the order is read
again from the shop and its rights follow its state. Paid in full (`orders.paid_statuses`) grants. Cancelled, deleted,
returned or refunded (`orders.revoke_statuses`, `orders.revoke_payment_statuses`) revokes. A `PaymentRefunded` revokes
even before the shop records the refund. A disputed payment (`orders.dispute_payment_statuses`) keeps the rights
unless `orders.revoke_on_chargeback` is true. A revoked order never grants again, so a late "paid" event cannot bring its
rights back. A guest order grants nothing, so the checkout asks guests to sign in before they buy digital content.
Duplicate events change nothing. Only rights and credits of the environments in `orders.environments` (default
`['live']`) are granted or count: a test payment on a live-only site gives nothing. `sCommerce.OrderCancelled` and `sCommerce.OrderDeleted` revoke at once, also without
aFina and for an order deleted for good. The consumer installs its own minimisation policy unless you configured one for its
id.

**Downloads.** `GET paywall/download/{token}` serves a file. The token names the user, the SKU and a file key (never a
path), and is valid for `downloads.link_minutes`. The route refreshes the session's groups, needs the same signed-in
user, and checks the right in the database on every request. Responses are `private, no-store`. The signing key is
`downloads.key` (`APAYWALL_DOWNLOAD_KEY`, 32 bytes as base64 or hex), or a key generated once and kept in the
database. Any failure, e.g. before `artisan migrate`, is refused with the same 403.

**Credits.** A consumer of `AllowanceGranted` (`apaywall/<env>/credits.v1`) adds credits of the `credits.allowance`
kind once per `allowance_id` (aFinaSubscriptions: `afsub:<period uuid>:<kind>`), so a second event for the same
allowance adds nothing. Contract v1 (`Elcreator\aPaywall\Credits\AllowanceContract`): the aFina envelope with
event type `AllowanceGranted`, schema 1 and entity `subscription`. The payload holds `allowance_id`, `environment`,
`local_user_id` (digits), `allowance`, `quantity` (1-1000), `period_start` and `period_end` (RFC 3339), plus the
optional `subscription_id` and `plan_ref`. `POST paywall/credit` (`sku`, `return`, `_token`) spends the credit that
lapses first. The core checks CSRF tokens only for manager sessions, so the form carries the package's own session
token (`Http\FormToken`). A product the reader can already have costs nothing. A refund of an order never
touches a product got with a credit and gives no credit back. `Credits::grant()` is the same entry point for code
without aFina.

**Right of withdrawal.** Put `[!aPaywallWithdrawal!]` (uncached) in the sCommerce checkout form. It shows the checkbox,
required, only when the order will hold a product: the quick order's product (`&product`, or `productId` in the
request), otherwise the visitor's cart. When the order holds a product,
sCommerce requires the box (`sCommerce.CheckoutValidationRules`), and `sCommerce.BeforeOrderCreate` checks it again
for every checkout path. The consent is stored in `meta.apaywall.withdrawal` and, once the order exists, in
`paywall_withdrawal_consents`: time, `withdrawal.text_version`, `withdrawal.period_days` (default 14) and the SKUs.
Raise `text_version` whenever you change the text. sCommerce is not patched. The provisions behind the waiver, the
14 days and the stored consent, and what the package leaves to the shop, are in [docs/legal-basis.md](docs/legal-basis.md).

## Tests

```sh
EVO_CORE_PATH_TEST=/path/to/evolution/core php /path/to/evolution/core/vendor/pestphp/pest/bin/pest --no-coverage
```

The suite runs against a five-level and a two-level configuration with codes other than those of the example. The
aFina consumers are tested against the aFina source from `AFINA_PATH_TEST` (or a sibling `aFina/` checkout). Without
it, those tests are skipped; `APAYWALL_REQUIRE_AFINA=1` turns a missing source into an error.

## License

GPL-3.0-or-later
