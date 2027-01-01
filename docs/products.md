# One-off products, downloads and credits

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

An interrupted download can be resumed: the route answers one byte range with 206, a range outside the file with 416,
and several ranges with the whole file. The `ETag` changes with the file, so a resume with `If-Range` after an update
gets the whole new file (with `If-Match`: 412). Every resume is checked like a first request: after the link has
expired or the right is gone it is refused, and the buyer needs a fresh link. Downloads are not counted, and neither
a download nor a resume uses a credit. A store of your own resumes when it also implements
`Elcreator\aPaywall\Downloads\VersionedFileStore`; otherwise it always sends the whole file.
Files in a local directory and on S3 can be resumed; other disks, e.g. FTP, have no checksum to tell a changed file by,
so they send the whole file.

The PHP session is closed before the file is sent, so the buyer's other pages do not wait for it. On an S3 disk set
`'stream_reads' => true`: without it the whole object is fetched to the server first, with the session still open. To
resume from such a disk the server reads and drops the bytes before the offset, so that traffic is still paid for.

**Credits.** A consumer of `AllowanceGranted` (`apaywall/<env>/credits.v1`) adds credits of the `credits.allowance`
kind once per `allowance_id` (aFinaSubscriptions: `afsub:<period uuid>:<kind>`), so a second event for the same
allowance adds nothing. Contract v1 (`Elcreator\aPaywall\Credits\AllowanceContract`): the aFina envelope with
event type `AllowanceGranted`, schema 1 and entity `subscription`. The payload holds `allowance_id`, `environment`,
`local_user_id` (digits), `allowance`, `quantity` (1-1000), `period_start` and `period_end` (RFC 3339), plus the
optional `subscription_id` and `plan_ref`. `POST paywall/credit` (`sku`, `return`, `_token`) spends the credit that
lapses first. The core checks CSRF tokens only for manager sessions, so the form carries the package's own session
token (`Http\FormToken`). A product the reader can already have costs nothing. A refund of an order never
touches a product got with a credit and gives no credit back.

**Credits taken back.** `AllowanceRevoked` (v1: `allowance_id`, `environment`, `local_user_id`, `allowance`, `revoke`
1-1000, `proposed`, `revision`) is sent after a refund of a period. The consumer takes back at most the credits of
that grant that are still unused: what was spent stays spent, a lapsed period has nothing to take, and the balance
never goes below 0. Each `revision` of an `allowance_id` counts once; a repeat changes nothing. A revocation
that arrives before its grant is retried. Products got with a credit stay. How much was asked, proposed and taken
back is kept per revision and shown by the MCP tool `paywall.level` under `credits`. `Credits::grant()` is the same entry point for code
without aFina.

**Right of withdrawal.** Put `[!aPaywallWithdrawal!]` (uncached) in the sCommerce checkout form. It shows the checkbox,
required, only when the order will hold a product: the quick order's product (`&product`, or `productId` in the
request), otherwise the visitor's cart. When the order holds a product,
sCommerce requires the box (`sCommerce.CheckoutValidationRules`), and `sCommerce.BeforeOrderCreate` checks it again
for every checkout path. The consent is stored in `meta.apaywall.withdrawal` and, once the order exists, in
`paywall_withdrawal_consents`: time, `withdrawal.text_version`, `withdrawal.period_days` (default 14) and the SKUs.
Raise `text_version` whenever you change the text. sCommerce is not patched. The provisions behind the waiver, the
14 days and the stored consent, and what the package leaves to the shop, are in [docs/legal-basis.md](legal-basis.md).
