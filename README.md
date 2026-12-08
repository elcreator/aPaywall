# aPaywall

Access levels for Evolution CMS 3.5 on top of its own user and document groups. It provides server-side teasers, house
ads for the lowest level and output that is safe to cache.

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

Requirements: PHP 8.3+ and Evolution CMS 3.5.9+.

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
3. `php artisan apaywall:tv --template=3 --template=4` creates the `access_level` dropdown TV from the levels, or
   updates its options.
4. Set `pages.pricing` and `pages.login` (document ids or site paths), and make your `unauthorized_page` call
   `[!aPaywallUpsell!]`.

## Snippets

Always call them uncached, so a cached page never carries one reader's variant to another. A cached `[[aPaywallContent]]` on a cacheable page gives every reader the teaser, also with `cache_type = 2`: only a call from the core's uncached pass (`outputContent()`) may show the full text.

| Snippet | Output |
|---|---|
| `[!aPaywallContent!]` | the document text, or a teaser and the upgrade block. `&level`, `&teaser=paragraphs\|introtext\|none`, `&paragraphs` |
| `[!aPaywallAds? &slot=`top` &hide_from=`plus`!]` | a house ad from `ads.slots`, or an empty string. `hide_from` defaults to `ads.hide_from`, then to the level above the lowest |
| `[!aPaywallUpsell!]` | the upgrade block for the page refused with 401 (`refurl`) |
| `[!aPaywallLock? &id=`[+id+]`!]` | a lock mark for a listing row the reader cannot open |
| `[!aPaywallLevel!]` | the reader's level code (`&field=`label`` for its label) |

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

## Tests

```sh
EVO_CORE_PATH_TEST=/path/to/evolution/core php /path/to/evolution/core/vendor/pestphp/pest/bin/pest --no-coverage
```

The suite runs against a five-level and a two-level configuration with codes other than those of the example.

## License

GPL-3.0-or-later
