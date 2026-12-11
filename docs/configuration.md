# Configuration reference

Every option of aPaywall in one place. For the options of the aFina kernel (environments, minimisation, queues and
so on) see [aFina configuration](https://github.com/elcreator/aFina/blob/main/docs/configuration.md); they are not
repeated here.

## Where options are set

aPaywall has no manager module, no EVO system settings and no connection form fields. It registers no EVO
permission of its own. Everything is set in files:

| Place | What |
|---|---|
| `config/aPaywall.php` of the package | the defaults, merged under `cms.settings.aPaywall` |
| `core/custom/config/cms/settings/aPaywall.php` | your overrides; return only the top-level keys you change (see below) |
| Environment variables | five keys, read by `config/aPaywall.php` with `env()` |
| Snippet parameters | per call, see [Snippets](snippets.md) |
| Manager: template variable | the access level TV of each document (name from `tv`) |

Precedence, highest first:

1. A snippet parameter on the call (`&level`, `&teaser`, `&paragraphs`, `&hide_from`).
2. The override file in `core/custom`.
3. The environment variable, for the five keys marked below. The default of the key is `env('NAME', '')`, so a
   value in the override file replaces the variable.
4. The default in `config/aPaywall.php`.

The override file is merged with the defaults one top-level key at a time (Laravel `mergeConfigFrom`). A top-level
key you return replaces the whole default for that key. Sections such as `pages`, `downloads`, `teaser`, `ads` and
`cache` are not merged key by key. If you return `downloads` with only `link_minutes`, `downloads.key` is gone: it no
longer reads `APAYWALL_DOWNLOAD_KEY`. If you return `pages` with only `return_param`, `pages.pricing` and
`pages.login` are gone too. To change one nested option, copy the whole section from `config/aPaywall.php`, keep the
`env()` calls you still want, and change the value. Top-level keys you do not return keep their defaults.

Config is read when the application boots. After a change, restart long-running workers (queue workers, PHP-FPM
with a long-lived opcache, Swoole or similar). If you cache the configuration, rebuild the cache.

## Environment variables

| Variable | Config key | Default | Meaning |
|---|---|---|---|
| `APAYWALL_ENABLED` | `enabled` | `true` | When `false`, aPaywall does not sell and does not manage, but keeps the gate: paid content stays closed, orders with a paywall product are refused, and what was paid (grants, credits, downloads) is still served. See [Turning the package off](../README.md#turning-the-package-off). |
| `APAYWALL_PRICING_PAGE` | `pages.pricing` | empty | Document id or path of the pricing page. |
| `APAYWALL_LOGIN_PAGE` | `pages.login` | empty | Document id or path of the sign-in page. |
| `APAYWALL_DOWNLOAD_KEY` | `downloads.key` | empty | Key that signs download links. |
| `APAYWALL_BILLING_PAGE` | `subscriptions.billing_page` | empty | Page for updating the payment method. |

## Levels and content

The switch `enabled` (`APAYWALL_ENABLED`, bool, `true`) is in the [environment table](#environment-variables).

All set in the override file. See [Features](features.md) and [Snippets](snippets.md).

| Key | Type, default | Meaning |
|---|---|---|
| `levels` | list, three example levels | Access levels: `code`, `label`, unique integer `rank`, and `group` or `groups` (EVO user groups that grant it). The lowest rank is everyone's. `php artisan apaywall:check` validates the list. |
| `tv` | string, `access_level` | Name of the template variable that holds a document's level code. `php artisan apaywall:tv` creates it. |
| `teaser.mode` | string, `paragraphs` | What a reader without the level sees: `paragraphs`, `introtext` or `none`. The snippet parameter `&teaser` overrides it. |
| `teaser.paragraphs` | int, `2` | Number of `<p>` shown in `paragraphs` mode. `&paragraphs` overrides it. |
| `upsell.chunk` | string, empty | Name of a chunk that replaces the built-in upgrade block. |
| `pages.return_param` | string, `refurl` | Query parameter of the sign-in link that carries the URL of the locked page. |

`pages.pricing` and `pages.login` are in the [environment table](#environment-variables).

## Ads and cache

| Key | Type, default | Meaning |
|---|---|---|
| `ads.hide_from` | string or null, `null` | Level from which no ads are shown. `null`: the level above the lowest. `&hide_from` overrides it. |
| `ads.slots` | map, three text slots | Slot name to a chunk, or to a local picture or text. Links and pictures must be on the site. See [Snippets](snippets.md). |
| `cache.headers` | bool, `true` | Send `Cache-Control: private, no-cache, must-revalidate, max-age=0` and `Vary: Cookie` on level-dependent responses. |
| `cache.page_key` | bool, `true` | With the EVO setting `cache_type = 2`, add the reader's state, level and document groups (hashed) to the page cache key. |

`cache_type` itself is an EVO setting (manager: Configuration), not an aPaywall option.

## Products, orders, downloads and credits

See [One-off products](products.md).

| Key | Type, default | Meaning |
|---|---|---|
| `products` | map, empty | SKU to `label`, `files`, `group`, `credit`, `level`. `php artisan apaywall:check` validates it. |
| `orders.source` | string, `scommerce` | aFina commerce source whose orders are read. |
| `orders.environments` | list, `['live']` | aFina environments that have a consumer. Add `test` for test checkouts. |
| `orders.paid_statuses` | list of int, `[3]` | Payment statuses that mean paid in full. |
| `orders.revoke_payment_statuses` | list of int, `[6, 7]` | Payment statuses that take the rights back. |
| `orders.revoke_statuses` | list of int, `[0, 9, 12, 13]` | Order statuses that take the rights back. |
| `orders.revoke_on_chargeback` | bool, `false` | Whether a disputed payment takes the rights back at once. |
| `orders.dispute_payment_statuses` | list of int, `[8]` | Payment statuses of a dispute. |
| `downloads.root` | string or null, `null` | Directory outside the web root. `null`: `core/storage/app/paywall`. |
| `downloads.disk` | string or null, `null` | A Laravel filesystem disk instead of the directory. |
| `downloads.link_minutes` | int, `30` | How long a download link is valid. |
| `downloads.key` | string, empty | 32 random bytes, base64 or hex, that sign links. Empty: a key generated once and kept in the database. Env: `APAYWALL_DOWNLOAD_KEY`. |
| `credits.allowance` | string, `downloads` | Allowance kind of `AllowanceGranted` events that counts as download credits. |

## Subscriptions

See [Levels from subscriptions](subscriptions.md). The consumer runs once per environment in `orders.environments`.

| Key | Type, default | Meaning |
|---|---|---|
| `subscriptions.source` | string, `afinasubscriptions` | aFina source of the membership events. |
| `subscriptions.from_levels` | map, empty | Published level code to level code. |
| `subscriptions.from_plans` | map, empty | Plan code to level code. Wins over `from_levels`. |
| `subscriptions.billing_page` | string, empty | Page linked from `[!aPaywallPastDue!]`. Env: `APAYWALL_BILLING_PAGE`. |

## AI agents

See [AI agents (MCP)](mcp.md). The tools need aFina's `afina_view` permission, which is an aFina permission, not
an aPaywall one.

| Key | Type, default | Meaning |
|---|---|---|
| `mcp.enabled` | bool, `true` | Register the read-only tools when eMCP and aFina are installed. |
| `mcp.server` | string, `content` | The eMCP server the tools join. |

## Right of withdrawal

See [Legal basis](legal-basis.md).

| Key | Type, default | Meaning |
|---|---|---|
| `withdrawal.period_days` | int, `14` | Withdrawal period named in the checkbox text. |
| `withdrawal.text_version` | string, `1` | Stored with every consent. Raise it whenever the checkbox text changes. |
| `withdrawal.field` | string, `paywall_withdrawal_waiver` | Checkout field of the checkbox. |
