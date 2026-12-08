<?php

namespace Elcreator\aPaywall\Access;

/**
 * Keeps a signed-in reader's session groups in step with the database without a new sign-in.
 *
 * The core puts the document groups into the session only at sign-in (UserLogin), and checks
 * private documents against them. Run on every document request (OnWebPageInit, which the core
 * fires before both access checks: the cached page in getDocumentObjectFromCache() and the
 * database load in getDocumentObject()) and from any route that relies on the session groups.
 *
 * Correctness rests on recomputing the document groups on every call, with UserLogin's query:
 * group rows removed in bulk (`setGroups([])`, a query-builder delete, raw SQL) fire no model
 * event, so no event-driven signal can be trusted to revoke access. The access revision is an
 * extra signal only: when it moved, the group names are reloaded too, even if the document
 * groups stayed the same.
 */
final class SessionRefresher
{
    /** Without a dot: the core's session proxy treats dotted keys as nested ones. */
    public const SESSION_KEY = 'aPaywallRevision';

    public function __construct(
        private readonly AccessRevision $revisions,
        private readonly MembershipRepository $members,
    ) {
    }

    /**
     * @param array<string, mixed> $session usually $_SESSION
     * @return bool true when the session's groups were rewritten
     */
    public function refresh(array &$session): bool
    {
        $userId = empty($session['webValidated']) ? 0 : (int) ($session['webInternalKey'] ?? 0);

        if ($userId <= 0) {
            unset($session[self::SESSION_KEY]);

            return false;
        }

        $groups = $this->members->documentGroupIds($userId);
        $token = $this->token($userId);
        $stored = $session[self::SESSION_KEY] ?? null;
        $sameUser = is_array($stored) && ($stored['user'] ?? null) === $userId;

        $groupsChanged = self::normalize($groups) !== self::normalize($session['webDocgroups'] ?? []);
        // A marker of another user, or a revision that moved since the marker was written.
        $revisionMoved = is_array($stored) && (!$sameUser || ($token !== null && ($stored['revision'] ?? null) !== $token));

        if ($groupsChanged || $revisionMoved) {
            $session['webDocgroups'] = $groups;
            $session['webUserGroupNames'] = $this->members->groupNames($userId);
            // Read by getUserDocGroups(true) when set; would be stale now.
            unset($session['webDocgrpNames']);
        }

        if (!$sameUser || ($token !== null && ($stored['revision'] ?? null) !== $token)) {
            $session[self::SESSION_KEY] = ['user' => $userId, 'revision' => $token];
        }

        return $groupsChanged || $revisionMoved;
    }

    /** The revision, or null when it cannot be read (e.g. before `artisan migrate`): the groups check still runs. */
    private function token(int $userId): ?string
    {
        try {
            return $this->revisions->token($userId);
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return list<int> */
    private static function normalize(mixed $groups): array
    {
        $ids = array_values(array_unique(array_map('intval', is_array($groups) ? $groups : [])));
        sort($ids);

        return $ids;
    }
}
