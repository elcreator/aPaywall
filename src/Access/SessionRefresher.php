<?php

namespace Elcreator\aPaywall\Access;

/**
 * Keeps a signed-in reader's session groups in step with the database without a new sign-in.
 *
 * The core puts the document groups into the session only at sign-in (UserLogin), and checks
 * private documents against them. Run on every document request (OnWebPageInit, which the core
 * fires before both access checks: the cached page in getDocumentObjectFromCache() and the
 * database load in getDocumentObject()) and from any route that relies on the session groups.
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
     * @return bool true when the groups were rebuilt
     */
    public function refresh(array &$session): bool
    {
        $userId = empty($session['webValidated']) ? 0 : (int) ($session['webInternalKey'] ?? 0);

        if ($userId <= 0) {
            unset($session[self::SESSION_KEY]);

            return false;
        }

        $token = $this->revisions->token($userId);
        $stored = $session[self::SESSION_KEY] ?? null;

        if (is_array($stored) && ($stored['user'] ?? null) === $userId && ($stored['revision'] ?? null) === $token) {
            return false;
        }

        $session['webDocgroups'] = $this->members->documentGroupIds($userId);
        $session['webUserGroupNames'] = $this->members->groupNames($userId);
        // Read by getUserDocGroups(true) when set; would be stale now.
        unset($session['webDocgrpNames']);
        $session[self::SESSION_KEY] = ['user' => $userId, 'revision' => $token];

        return true;
    }
}
