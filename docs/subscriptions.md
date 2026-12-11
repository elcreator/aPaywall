# Levels from subscriptions and by hand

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
  such entries); map it and redeliver. So does a level whose groups do not exist in EVO. `subscriptions.from_plans`
  maps a plan code to a site level and wins over `from_levels`: the publisher also sends an event when a member
  switches plans within a level (reason `plan_changed`, a new revision with the same `level`), so the rights follow
  the plan. A plan without an entry falls back to the level mapping; `apaywall:check` reports an entry that names no level.
- **Past due.** The level stays while the grace window keeps it; `past_due` and `access_until` are stored (informational, it may be stale) with the
  source for `[!aPaywallPastDue!]`.

**By hand.** `php artisan apaywall:level <id>` shows a user's level and sources; `apaywall:level <id> <level>
--reason="Press pass"` gives a manual level, `--revoke --reason=...` takes it back, and `--sync` brings the groups in
line with the sources (e.g. after the level groups changed). From code: `app(LevelGrants::class)->manual($id, $level,
$reason, $actor)`, or `assign()` for a source of your own.
