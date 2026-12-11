# Changing levels from code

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
