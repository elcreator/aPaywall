# AI agents (MCP)

With eMCP (`evolution-cms/emcp`) and aFina installed, aPaywall registers two read-only tools on the eMCP server
`mcp.server` (default `content`; `mcp.enabled` turns them off). They run as the manager eMCP signs in and need aFina's
`afina_view` permission.

| Tool | Answer |
|---|---|
| `paywall.level` | for a web user id: the level and label, the level groups (and which aPaywall added), every source with its revision, `past_due`, access end, reason and actor; the e-mail masked (`j***@e***.com`) |
| `paywall.health` | version, tables, configuration problems (levels, missing groups, unmapped levels, refused plan mappings), members per level, sources by kind with the past due count, the membership consumers |

Times are RFC 3339 in UTC with `Z` ([Times](privacy.md#times)).

The [`apaywall` skill](../skills/apaywall/SKILL.md) teaches an agent the usual cases ("I paid but the article is locked",
member counts, configuration problems).
