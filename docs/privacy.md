# Data subjects

aPaywall stores no names, e-mails or addresses. It keeps what a web user bought, which levels they hold and how many
download credits they have, keyed by the EVO user id. aFina's subject commands find, export and erase these rows:

```bash
php artisan afina:subject:find --user=42
php artisan afina:subject:export --user=42
php artisan afina:subject:erase --user=42 --actor="manager:1" --reason="Art. 17 request" --force
```

aPaywall answers the `evo.SubjectData` event that the commands fire (see aFina's `docs/privacy.md`). It matches the
user id only, so name the subject with `--user=42` or `--local=evo_user:42`. An e-mail alone finds nothing here.
`find` always gets an answer. Export and erase get one only while the owner sets aFina's `privacy.shared_subject` to
`true`. The listener is registered while the package is off too (`APAYWALL_ENABLED=false`), so the data stays
subject to export and erasure.

## Export

`export` adds one entry per table that holds rows of the user, with every column as stored except that times are
answered in UTC ([Times](#times)): rights and their
orders, the orders the package has seen, credit grants and revocations (also those still waiting for their grant),
withdrawal waivers, level sources (a manual level's note and the manager who set it included) and the level
memberships the package added. Downloads leave no rows: a download link is signed, and nothing is logged when it is
used.

## Times

Rows of rights, waivers, credits, level sources and erasures keep each moment as whole seconds since 1970 UTC
(`granted_ts`, `revoked_ts`, `accepted_ts`, `created_ts`, `reviewed_ts`, `updated_ts`) and the website's zone
(`site_timezone`) at the time it was recorded (`day_zone`, `day_zone_from` = `recorded`). The older text columns are
written as before. Export, `paywall.level` and credit revocations answer RFC 3339 with `Z`;
exported times of tables that keep no zone stay as stored, in the website's time.

The migration fills earlier rows once: it reads their text in the website's **present** `site_timezone` (UTC text,
such as a waiver's `accepted_at` or a credit's `created_at`, in UTC), marks the zone `assumed` and names it in the
EVO system log. If the website used another zone when those rows were written, their seconds are off by the
difference. A time in the hour the clocks repeat in autumn cannot be told apart: it gets no seconds, is named in the
log, and is answered as stored, without `Z`.

Upgrading: stop queue and aFina delivery workers and put the site in maintenance, update the package, run
`php artisan migrate`, then start them again. A worker still running the previous version writes text times only;
those rows have no seconds and no zone and are read in the website's zone. New code before the migration cannot
write these rows (the columns are missing), and the copy of a checkout waiver is only logged.

## Erasure

An erasure first takes back every right the user holds, then deletes or anonymises their rows. Each order of the user
ends as if the shop had cancelled it: its rights are revoked and the order is marked `revoked` with the reason
`erased`, so a paid event replayed later grants nothing. Level sources are deleted, and every user-group membership
the package added and no other right needs is removed. A membership an admin gave stays: it is EVO's data, not the
package's. The user's access revision is deleted, so the next request rebuilds the session's groups. All of it runs in
one transaction: an erasure that fails changes nothing and can be run again.

| Table | On erasure | Why |
| --- | --- | --- |
| `paywall_entitlements` | Rights revoked, rows deleted | The order or credit spend they came from is kept below, without the user. |
| `paywall_level_sources` | Deleted | A manual note can name the person: the note text moves to the erasure's audit row for review (below). A subscription's revision is kept below, without the user. |
| `paywall_erased_subscriptions` | Written: environment, subscription id and revision | No user id. A redelivered membership change of that subscription with that revision or an older one gives nothing back. A change without a `subscription_id` is not covered. |
| `paywall_level_groups` | Deleted | Package-added level memberships, removed first. |
| `paywall_orders` | `user_id` set to 0, state `revoked`, reason `erased` | Stops a replayed paid event from granting again. The shop keeps the order itself. |
| `paywall_credit_grants` | `user_id` set to 0 | The `allowance_id` deduplicates a replayed `AllowanceGranted`. Quantity and spent stay for the books. |
| `paywall_credit_revocations` | `user_id` set to 0 | A later `AllowanceRevoked` for the grant changes nothing and is answered `erased`, never held for the user. |
| `paywall_credit_pending_revocations` | `user_id` set to 0 | A refund that waits for a credit grant that never came. A later `AllowanceRevoked` of that allowance is answered `erased` and kept the same way. If the grant arrives after all, every such refund is taken from it, so it never gives back refunded credits. |
| `paywall_withdrawal_consents` | `user_id` set to 0 | Evidence of the waiver (LB-EU-WAIVER-CONFIRMATION), kept with the order id. Delete it once the owner's retention period ends. |
| `paywall_access_revisions` | Deleted | The user's counter, removed last in the erasure transaction. A session built at an earlier revision no longer matches, so the next request rebuilds its groups. |
| `paywall_locks` | Kept | Lock names such as `levels:42` hold no data. |
| `paywall_erasures` | Written | The audit row of the erasure itself, without the user id. |

Rows with the user id 0 are not found again by any subject. A waiver or an order row is still tied to the person
through the order id while the shop keeps the order. The owner decides how long waivers are kept; see the owner
questions in [Legal basis](legal-basis.md).

What aPaywall guarantees against a replay: a paid event of an erased order grants nothing, an `AllowanceGranted`
already seen adds no credits, an `AllowanceRevoked` is not held for the user, and a membership change of a revision
already seen gives no level when it carries the id of the subscription the user had at the erasure (a change without
a subscription id, or of an earlier subscription of the user, is not recognised). A newer event still applies: a subscription that keeps running at the provider gives
its level or credits again on its next renewal, and a payment event for an order aPaywall never saw grants as usual.
End the user's subscriptions before the erasure.

## Audit and review

Each real erasure writes one row to `paywall_erasures`: aFina's erasure id, the actor, the reason, how many rows went
and the orders whose withdrawal waivers were kept. It holds no user id. While an erasure kept waivers, aFina's
**Reviews** tab lists it (source `apaywall_erasure`, code `waivers_kept`) with those orders, so the kept waivers do
not sit unseen. An erasure that kept manager notes (the free text of manual levels, e.g. from `--reason`) is listed the same way with the code `notes_kept`, or inside the waiver review when both were kept: the notes may name the person, so check
them. Resolving or dismissing the review clears the notes from the audit row. Reason codes stay.
Delete the waivers when the retention period ends, then resolve the review; Dismiss closes it without
that. Both record the manager and the reason in the row. Without aFina there is no review list, and no erasure either.

Erase without `--force` is a dry run that reports what would go. A real erase needs an actor and a reason. Without
them aFina lists the package as failed and nothing changes.
