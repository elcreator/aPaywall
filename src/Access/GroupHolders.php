<?php

namespace Elcreator\aPaywall\Access;

use Elcreator\aPaywall\Levels\Levels;
use Elcreator\aPaywall\Purchases\CourseGroups;
use Elcreator\aPaywall\Purchases\Entitlements;
use Elcreator\aPaywall\Subscriptions\LevelGrants;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;

/**
 * The one ownership rule for group memberships the package manages. Holders are active purchase
 * rights and level sources; each records its own ownership of a membership the package has (a
 * right's `group_added`, a `paywall_level_groups` row). A membership stays while any holder needs
 * it, and only one the package owns is ever removed: an admin's stays. Ownership ends only when the
 * membership is removed or found gone, never because one holder stopped needing it.
 *
 * Call every method under the user's levels lock and the (user, group) lock (CourseMembership::lock()).
 */
final class GroupHolders
{
    /** @param \Closure(): Levels $levels resolved per call: the level configuration may change */
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly CourseGroups $groups,
        private readonly Entitlements $entitlements,
        private readonly \Closure $levels,
    ) {
    }

    /** Whether an active purchase right or a level some source gives still needs the membership. */
    public function held(int $userId, string $group): bool
    {
        return $this->entitlements->groupHeld($userId, $group) || $this->levelHeld($userId, $group);
    }

    /** Whether a level some source gives names the group (every group of a level with several). */
    public function levelHeld(int $userId, string $group): bool
    {
        $codes = [];

        foreach (($this->levels)()->all() as $level) {
            if (in_array($group, $level->groups, true)) {
                $codes[] = $level->code;
            }
        }

        return $codes !== [] && $this->levelSources($userId)->whereIn('level', $codes)->lockForUpdate()->exists();
    }

    /**
     * The user's level sources that count: a subscription only of an environment in `orders.environments`,
     * so a test subscription stops giving its level once `test` is taken out (a level sync then removes it).
     */
    public function levelSources(int $userId): Builder
    {
        return $this->db->table(LevelGrants::SOURCES)->where('user_id', $userId)->where(function (Builder $q): void {
            $q->where('source', '!=', LevelGrants::SUBSCRIPTION)->orWhereIn('ref', $this->entitlements->environments());
        });
    }

    /** Whether the package added the membership, for either holder. */
    public function owned(int $userId, string $group): bool
    {
        $id = $this->groups->id($group);

        return $this->entitlements->groupAdded($userId, $group) || ($id !== null && $this->db->table(LevelGrants::GROUPS)
            ->where('user_id', $userId)->where('group_name', $group)->where('group_id', $id)->exists());
    }

    /** The package has the membership: every holder that needs it records its ownership. */
    public function claim(int $userId, string $group): void
    {
        $this->entitlements->claimGroup($userId, $group);

        if (($id = $this->groups->id($group)) !== null && $this->levelHeld($userId, $group)) {
            // A row of a deleted and recreated group (another id) is not the package's.
            $this->db->table(LevelGrants::GROUPS)->where('user_id', $userId)->where('group_name', $group)->where('group_id', '!=', $id)->delete();
            $this->db->table(LevelGrants::GROUPS)->insertOrIgnore([
                'user_id' => $userId, 'group_name' => $group, 'group_id' => $id, 'added_at' => date('Y-m-d H:i:s'),
            ]);
        }
    }

    /**
     * Leaves a membership the package owns once no holder needs it. A membership found gone loses
     * its ownership, so one an admin gives back later is the admin's.
     *
     * @return bool whether the membership was removed now
     */
    public function release(int $userId, string $group): bool
    {
        if ($this->groups->id($group) === null) {
            $this->forget($userId, $group);

            return false;
        }

        $member = $this->groups->isMember($userId, $group);

        if ($member && ($this->held($userId, $group) || !$this->owned($userId, $group))) {
            return false;
        }

        if ($member) {
            $this->groups->leave($userId, $group);
        }

        $this->forget($userId, $group);

        return $member;
    }

    private function forget(int $userId, string $group): void
    {
        $this->entitlements->releaseGroup($userId, $group);
        $this->db->table(LevelGrants::GROUPS)->where('user_id', $userId)->where('group_name', $group)->delete();
    }
}
