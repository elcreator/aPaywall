<?php

namespace Elcreator\aPaywall\Purchases;

use Elcreator\aPaywall\Access\GroupHolders;
use Elcreator\aPaywall\Support\Locks;

/**
 * Course group memberships derived from rights: a user is in a course group while an active right
 * of a configured environment needs it. Every check and change runs under the user's levels lock
 * and the (user, group) lock and reads with locking reads, so concurrent grants, revokes, spends and
 * level changes see each other's committed rows. Removal follows GroupHolders: only a membership
 * the package owns, and only once no right and no level needs it.
 */
final class CourseMembership
{
    public function __construct(
        private readonly CourseGroups $groups,
        private readonly Entitlements $entitlements,
        private readonly Locks $locks,
        private readonly GroupHolders $holders,
    ) {
    }

    /**
     * Takes the user's levels lock, then the (user, group) locks sorted by group id. Call inside a
     * transaction, after any order or spend lock.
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
        // A removal reads the level sources too (GroupHolders): their writers hold this lock.
        $this->locks->take(Locks::levels($userId));

        foreach ($ids as $id) {
            $this->locks->take(Locks::group($userId, $id));
        }

        return array_map('strval', array_keys($ids));
    }

    /**
     * Brings the membership in line with the user's active rights; a membership a level still needs
     * stays. Call under lock().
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
            $this->holders->claim($userId, $groupName);

            return true;
        }

        if (!$needed) {
            return $this->holders->release($userId, $groupName);
        }

        // Already a member: the right records its share of a membership the package owns, never of an admin's.
        if ($this->holders->owned($userId, $groupName)) {
            $this->holders->claim($userId, $groupName);
        }

        return false;
    }
}
