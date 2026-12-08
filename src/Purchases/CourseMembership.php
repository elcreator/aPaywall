<?php

namespace Elcreator\aPaywall\Purchases;

use Elcreator\aPaywall\Support\Locks;

/**
 * Course group memberships derived from rights: a user is in a course group while an active right
 * of a configured environment needs it. Every check and change runs under the (user, group) lock
 * and reads with locking reads, so concurrent grants, revokes and spends see each other's
 * committed rows. The package removes only a membership it added (a row's `group_added`).
 */
final class CourseMembership
{
    public function __construct(
        private readonly CourseGroups $groups,
        private readonly Entitlements $entitlements,
        private readonly Locks $locks,
    ) {
    }

    /**
     * Takes the (user, group) locks, sorted by group id. Call inside a transaction, after any order
     * or spend lock.
     *
     * @param list<string> $groupNames
     * @param bool $requireAll false: a group that no longer exists is left out (no membership to change)
     * @return list<string> the groups locked
     * @throws MissingGroup when a group does not exist and $requireAll
     */
    public function lock(int $userId, array $groupNames, bool $requireAll = true): array
    {
        $ids = [];

        foreach (array_unique(array_filter($groupNames, static fn (string $name): bool => $name !== '')) as $name) {
            $id = $this->groups->id($name);

            if ($id === null && $requireAll) {
                throw new MissingGroup($name);
            }

            if ($id !== null) {
                $ids[$name] = $id;
            }
        }

        asort($ids);

        foreach ($ids as $id) {
            $this->locks->take(Locks::group($userId, $id));
        }

        return array_map('strval', array_keys($ids));
    }

    /**
     * Brings the membership in line with the user's active rights. Call under lock().
     *
     * @return bool whether the membership changed (the caller raises the access revision)
     * @throws MissingGroup when the group does not exist
     */
    public function sync(int $userId, string $groupName): bool
    {
        if ($groupName === '') {
            return false;
        }

        $needed = $this->entitlements->groupHeld($userId, $groupName);
        $member = $this->groups->isMember($userId, $groupName);

        if ($needed && !$member) {
            $this->groups->join($userId, $groupName);
            $this->entitlements->claimGroup($userId, $groupName);

            return true;
        }

        if (!$needed && $member && $this->entitlements->groupAdded($userId, $groupName)) {
            $this->groups->leave($userId, $groupName);
            // The membership is gone: one the user gets back elsewhere (an admin) is not the package's.
            $this->entitlements->releaseGroup($userId, $groupName);

            return true;
        }

        return false;
    }
}
