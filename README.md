# aPaywall

aPaywall helps Evolution CMS publishers and shop owners sell access to content and digital products without a separate membership system, by mapping paid levels onto EVO user groups, recomputing them on every request and serving teasers, signed downloads and cache-safe output.

Levels come from the configuration; each level above the lowest is an EVO user group. Server-side teasers, house ads, level changes from subscription packages and one-off products with signed downloads and credits are built on that.

## Features

- **Levels without re-login.** A level gained or lost anywhere counts on the next request: [Features](docs/features.md).
- **Teasers and upsell page.** The full text never reaches a reader without the level: [Features](docs/features.md), [Snippets](docs/snippets.md).
- **House ads and cache safety.** Local ads and level-aware cache headers: [Snippets](docs/snippets.md).
- **Levels from subscriptions or by hand.** Per-source grants in revision order: [Subscriptions](docs/subscriptions.md), [From code](docs/levels.md).
- **One-off products.** Rights from paid orders, signed downloads and credits: [Products](docs/products.md).
- **AI agents.** Read-only `paywall.level` and `paywall.health` tools: [MCP](docs/mcp.md).
- **Works with:** [aFinaSubscriptions](https://github.com/elcreator/aFinaSubscriptions), whose membership events give the levels, and [aLatteX](https://github.com/elcreator/aLatteX), where `{paywall()->level()}` works in Latte templates as in Blade.

## Requirements

PHP 8.3+ and Evolution CMS 3.5.9+. Products need [aFina](https://github.com/elcreator/aFina) 0.1.5+; the checkout waiver needs sCommerce.

## Install

```sh
cd core
php artisan package:installrequire elcreator/apaywall "*"
php artisan migrate
```

The CMS's own command adds the package to `core/custom/composer.json` and puts the previous state back when the
installation fails.

Upgrading: stop workers and put the site in maintenance first ([Times](docs/privacy.md#times)).

## Quick start

1. Define your levels in `core/custom/config/cms/settings/aPaywall.php` (see `config/aPaywall.php`):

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
2. `php artisan apaywall:tv --template=3 --template=4` creates the `access_level` dropdown TV from the levels, or
   updates its options.
3. Set `pages.pricing` and `pages.login` (document ids or site paths), and make your `unauthorized_page` call
   `[!aPaywallUpsell!]`.

## Turning the package off

Set `APAYWALL_ENABLED=false` (config key `enabled`). Paid content stays closed: the access gate (the content, upsell,
lock and level snippets, the session refresh, the page cache key and the download link check) works as before, so a
visitor without the level sees the teaser and the upgrade block, never the full text. Selling is off: the sCommerce
checkout refuses any order that contains a paywall product (so the shop never sells digital content without the
withdrawal waiver), and there is no waiver field, waiver and past-due snippets, ads, MCP tools or console commands.
What was paid is still granted: the aFina consumers that issue or renew access stay on, so a payment or a renewal
published while the package is off is not lost; credits already bought can still be spent (`POST paywall/credit`) and
the `aPaywallDownloads` snippet still lists downloads and the credit form. A cancelled or deleted order still takes
its access back. aFina's subject commands still find, export and erase what the package stores about a user
([Data subjects](docs/privacy.md)).
For a staging copy of a site, set `APAYWALL_ENABLED=false`.

## Documentation

- [Configuration reference](docs/configuration.md)
- [Features](docs/features.md)
- [Snippets](docs/snippets.md)
- [Changing levels from code](docs/levels.md)
- [Levels from subscriptions and by hand](docs/subscriptions.md)
- [AI agents (MCP)](docs/mcp.md)
- [One-off products, downloads and credits](docs/products.md)
- [Tests](docs/development.md)
- [Legal basis](docs/legal-basis.md)
- [Data subjects: export and erasure](docs/privacy.md)

## License

GPL-3.0-or-later, see [LICENSE](LICENSE).
