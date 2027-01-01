# Features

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
  user's right in the database. Any refusal answers the same 403. An interrupted download can be resumed.
- **Download credits.** A subscription package grants credits per period (`AllowanceGranted`). A credit buys any
  product marked `credit` for good; unused credits lapse at the end of their period.
- **Levels from subscriptions.** A subscription package's `MembershipLevelChanged` gives and takes the level, in
  revision order. A level can also be given by hand with a reason; each source counts on its own, so ending one keeps
  a level another still gives.
- **AI agents.** With eMCP, the read-only `paywall.level` and `paywall.health` tools show a member's level and its
  sources, and the state of the package.
