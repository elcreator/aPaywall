---
name: apaywall
description: Explains who may read what on an Evolution CMS site with aPaywall, through read-only eMCP tools. Use when a member cannot open paid content, when the user asks which level someone has and why, or to check the paywall's configuration and member counts. Do NOT use for granting levels, refunds or editing documents.
license: MIT
compatibility: Evolution CMS 3.5.9+ with evolution-cms/emcp, elcreator/afina and elcreator/apaywall installed; an MCP client connected to the site's eMCP server
metadata:
  version: "1.0.0"
  author: Artur Kyryliuk <mail@artur.work>
  tags:
    - evolution-cms
    - mcp
    - paywall
    - memberships
  package: elcreator/apaywall
---

# aPaywall via eMCP

## Purpose

aPaywall opens content by access level. A level comes from sources: a subscription,
or a manual grant by a manager. The two tools show a web user's level with every
source behind it, and the health of the paywall. Both only read, acting as the
manager who owns the eMCP token.

## When to Use

Use when a member says paid content is locked, when the user asks which level
someone has, since when and why, or whether the paywall is configured correctly.

Do NOT use for giving or taking a level (no tool does that), for payments, refunds or
renewals (use the `afinasubscriptions` or `afina` skill), or for editing documents
(use `evolution-cms-mcp`).

## Prerequisites

- `tools/list` contains `paywall.*` tools. Otherwise eMCP, aFina or aPaywall is
  missing, `mcp.enabled` is off, or the manager lacks `afina_view`.
- The scopes `mcp:read` and `mcp:call` are enough. No write scope is used.
- When only `evo.tools.*` are listed, the connection is compact (`/mcp/compact`): the tools
  named here are operations. `evo.tools.search` with `{"package": "apaywall", "detail": "names"}` lists
  them, with `{"names": ["<operation>"]}` it gives the schema; call each through the `gateway` it
  names, with the arguments shown here.

## Instructions

1. **Ask for the web user id.** `paywall.level` takes an id, never an e-mail. The
   answer shows the e-mail masked; do not try to recover it.
2. **Explain the level from `sources`.** Each has its `source`, `level`, `reason`,
   `past_due` and `access_until` (times are UTC, ending in `Z`); a manual one also has `note` and `actor`. A row with
   `level: null` is a source that gives nothing any more.
3. **`past_due` is a warning, not a lock.** The level stays during the grace window.
   The stored flag and `access_until` can be stale; for the current payment state
   read `subscriptions.member` when that tool is available.
4. **Compare groups.** `level_groups` are the level's EVO groups the user is in;
   `added_groups` are those aPaywall added. A group an administrator gave stays
   when a subscription ends.
5. **Check `paywall.health` when several members are affected.** `problems` names
   missing EVO groups and mappings that point to no level. One of these can stop
   every new subscription from giving its level.
6. **Notes can be personal.** `note` is free text a manager wrote. Repeat only what
   answers the question.

## Tools

| Tool | Kind | Key arguments |
|---|---|---|
| `paywall.level` | read | `user`* (web user id) |
| `paywall.health` | read | none |

`*` required.

## Typical cases

### "I paid but the article is locked"

1. `paywall.level` `{"user": 7}`.
2. Level present: the document may need a higher level, or it is private and its
   document groups are not open to the level's user groups. An administrator checks
   the document's access settings.
3. Level missing and no subscription in `sources`: the subscription has not reached
   aPaywall. Run `paywall.health`: look at `problems`, and at `consumers` for the
   environment. Then check the payment with `subscriptions.member` or
   `afina.delivery.list`.
4. Level missing with a source that has `level: null`: that source stopped giving it.
   `reason` says why: `ended` or `grace_expired` for a subscription, `manual` when a
   manager took the level back.

### "How many members do we have?"

`paywall.health`: `levels[].members` counts users in the level's groups, including
those an administrator added by hand. `sources[]` counts members per source, with
`past_due`.

## Limitations

- No tool changes a level. On the server an administrator uses
  `php artisan apaywall:level <id> <level> --reason="..."`, and `--revoke` to take a
  manual level back.
- The tools do not tell which document needs which level.
- `credits` shows the download balance and the credits taken back after refunds; it
  cannot be changed here.

## Troubleshooting

| Symptom | Cause | Fix |
|---|---|---|
| No `paywall.*` tools | eMCP, aFina or aPaywall missing, `mcp.enabled` off, or no `afina_view` | Install, enable, grant the permission |
| `forbidden` | The manager lacks `afina_view` | Ask the owner to grant it |
| `invalid` on `user` | Not a positive integer, such as an e-mail | Use the web user id |
| `not_found` | No web user with that id | Check the id |
| `tables` has a `false` value in `paywall.health` | Migrations did not run | An administrator runs `php artisan migrate` |
| `problems` is not empty | Levels or mappings are misconfigured | Pass the list to the administrator; `php artisan apaywall:check` shows it too |
