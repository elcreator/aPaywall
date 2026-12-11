# Snippets

For the options behind them see [Configuration](configuration.md).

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
