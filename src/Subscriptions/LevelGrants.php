<?php

namespace Elcreator\aPaywall\Subscriptions;

use Elcreator\aPaywall\Access\AccessRevision;
use Elcreator\aPaywall\Levels\Levels;
use Elcreator\aPaywall\Purchases\CourseGroups;
use Elcreator\aPaywall\Purchases\CourseMembership;
use Elcreator\aPaywall\Purchases\Entitlements;
use Elcreator\aPaywall\Purchases\MissingGroup;
use Elcreator\aPaywall\Support\Locks;
use Illuminate\Database\ConnectionInterface;

/**
 * Levels from sources: a subscription per environment, a manual assignment, later a Buy Me a Coffee
 * membership. Each source keeps one row per user with the level it gives (or none). The user is in
 * a group of every level some source gives; a level group no source gives any more is left only
 * when the package added that membership, so one an admin gave in the manager stays. The same goes
 * for an added group the level configuration no longer names.
 *
 * A level joins the first of its groups that exists in EVO; a member already in any group of the
 * level keeps it. Every change runs in one transaction: the user's `levels:<id>` lock, then the
 * (user, group) locks sorted by group id; the access revision is raised in the same transaction.
 */
final class LevelGrants
{
    public const SOURCES = 'paywall_level_sources';
    public const GROUPS = 'paywall_level_groups';

    public const SUBSCRIPTION = 'subscription';
    public const MANUAL = 'manual';

    public const APPLIED = 'applied';
    public const EXISTING = 'existing';
    public const STALE = 'stale';

    /** @param Levels|\Closure(): Levels $levels */
    public function __construct(
        private readonly ConnectionInterface $db,
        private Levels|\Closure $levels,
        private readonly CourseGroups $groups,
        private readonly CourseMembership $membership,
        private readonly Locks $locks,
        private readonly AccessRevision $revisions,
        private readonly Entitlements $entitlements,
    ) {
    }

    /**
     * Applies a membership whose site level is already mapped. Only a revision above the stored one
     * changes anything: an equal one is a repeat, a lower one arrived late and is older than the state.
     *
     * @return string APPLIED, EXISTING or STALE
     * @throws MissingGroup when no group of the level exists in EVO
     */
    public function applySubscription(MembershipChange $change, ?string $level): string
    {
        return $this->db->transaction(function () use ($change, $level): string {
            $this->locks->take(Locks::levels($change->userId));
            $stored = $this->db->table(self::SOURCES)
                ->where('user_id', $change->userId)->where('source', self::SUBSCRIPTION)->where('ref', $change->environment)
                ->lockForUpdate()->value('revision');

            if ($stored !== null && (int) $stored >= $change->revision) {
                return (int) $stored === $change->revision ? self::EXISTING : self::STALE;
            }

            $this->write($change->userId, self::SUBSCRIPTION, $change->environment, [
                'level' => $level,
                'revision' => $change->revision,
                'past_due' => $level !== null && $change->pastDue,
                'access_until' => $change->accessUntil?->format('Y-m-d H:i:s'),
                'reason' => $change->reason,
                'subscription_id' => $change->subscriptionId,
                'plan_code' => (string) $change->planCode,
                'changed_at' => $change->changedAt->format('Y-m-d H:i:s'),
            ]);
            $this->syncLocked($change->userId);

            return self::APPLIED;
        });
    }

    /**
     * EXISTING or STALE when the stored revision already covers the change, else null. Read without
     * locks: the stored revision only grows, so a change found obsolete stays obsolete.
     */
    public function seen(MembershipChange $change): ?string
    {
        $stored = $this->db->table(self::SOURCES)
            ->where('user_id', $change->userId)->where('source', self::SUBSCRIPTION)->where('ref', $change->environment)
            ->value('revision');

        if ($stored === null || (int) $stored < $change->revision) {
            return null;
        }

        return (int) $stored === $change->revision ? self::EXISTING : self::STALE;
    }

    /**
     * Sets or clears (null) the level of one source that has no revision of its own, e.g. a manual one.
     *
     * @param array<string, scalar|null> $fields reason, note, actor
     * @return bool whether the user's groups changed
     * @throws \InvalidArgumentException for an unknown level, or the lowest (which no group gives)
     * @throws MissingGroup when no group of the level exists in EVO
     */
    public function assign(int $userId, string $source, string $ref, ?string $level, array $fields = []): bool
    {
        if ($userId <= 0) {
            throw new \InvalidArgumentException('A level is given to a web user id above 0.');
        }

        if ($level !== null && (!$this->levels()->has($level) || $this->levels()->lowest()->code === $level)) {
            throw new \InvalidArgumentException('"' . $level . '" is not a level above the lowest: ' . implode(', ', array_slice($this->levels()->codes(), 1)) . '.');
        }

        return $this->db->transaction(function () use ($userId, $source, $ref, $level, $fields): bool {
            $this->locks->take(Locks::levels($userId));
            $this->write($userId, $source, $ref, ['level' => $level, 'past_due' => false, 'access_until' => null] + array_intersect_key($fields, array_flip(['reason', 'note', 'actor'])));

            return $this->syncLocked($userId);
        });
    }

    /** A manager's own level for a user (comp, press), with a reason; null takes it back. */
    public function manual(int $userId, ?string $level, string $reason, string $actor): bool
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw new \InvalidArgumentException('A manual level needs a reason.');
        }

        return $this->assign($userId, self::MANUAL, '', $level, [
            'reason' => 'manual',
            'note' => mb_substr($reason, 0, 255),
            'actor' => mb_substr($actor, 0, 64),
        ]);
    }

    /** Brings the user's level groups in line with their sources, e.g. after the level configuration changed. */
    public function sync(int $userId): bool
    {
        return $this->db->transaction(function () use ($userId): bool {
            $this->locks->take(Locks::levels($userId));

            return $this->syncLocked($userId);
        });
    }

    /** @return list<array<string, mixed>> the user's sources, those giving a level first */
    public function sources(int $userId): array
    {
        return $this->db->table(self::SOURCES)->where('user_id', $userId)
            ->orderByRaw('CASE WHEN level IS NULL THEN 1 ELSE 0 END')->orderBy('source')->orderBy('ref')
            ->get()->map(static fn ($row): array => (array) $row)->all();
    }

    /** @return list<string> level groups of the user that the package added */
    public function addedGroups(int $userId): array
    {
        return $this->db->table(self::GROUPS)->where('user_id', $userId)->orderBy('group_name')->pluck('group_name')
            ->map(static fn ($name): string => (string) $name)->all();
    }

    /** The subscription source that keeps a level only by its grace window, or null. */
    public function pastDue(int $userId): ?array
    {
        $row = $this->db->table(self::SOURCES)->where('user_id', $userId)->where('source', self::SUBSCRIPTION)
            ->where('past_due', true)->whereNotNull('level')->orderBy('access_until')->first();

        return $row === null ? null : (array) $row;
    }

    /** @param array<string, mixed> $values */
    private function write(int $userId, string $source, string $ref, array $values): void
    {
        $values['updated_at'] = date('Y-m-d H:i:s');
        $key = ['user_id' => $userId, 'source' => $source, 'ref' => $ref];

        // Under the user's levels lock, so no other writer can insert the row in between.
        if ($this->db->table(self::SOURCES)->where($key)->exists()) {
            $this->db->table(self::SOURCES)->where($key)->update($values);
        } else {
            $this->db->table(self::SOURCES)->insert($key + $values);
        }
    }

    /** Call under the user's levels lock, inside the transaction. */
    private function syncLocked(int $userId): bool
    {
        $levels = $this->levels();
        $added = $this->ownedGroups($userId);
        // Groups the package added that the configuration no longer names are locked in the same sorted pass.
        $existing = array_flip($this->membership->lock($userId, array_merge($levels->groupNames(), array_keys($added)), false));
        $needed = array_flip($this->db->table(self::SOURCES)->where('user_id', $userId)->whereNotNull('level')
            ->lockForUpdate()->pluck('level')->map(static fn ($l): string => (string) $l)->all());
        $changed = false;

        foreach ($levels->all() as $level) {
            $groups = array_values(array_filter($level->groups, static fn (string $g): bool => isset($existing[$g])));

            if ($groups === []) {
                if (isset($needed[$level->code]) && $level->groups !== []) {
                    throw new MissingGroup($level->groups[0]);
                }

                continue;
            }

            $member = [];
            foreach ($groups as $group) {
                $member[$group] = $this->groups->isMember($userId, $group);
            }

            if (isset($needed[$level->code])) {
                if (!in_array(true, $member, true)) {
                    $this->groups->join($userId, $groups[0]);
                    $this->db->table(self::GROUPS)->insertOrIgnore([
                        'user_id' => $userId, 'group_name' => $groups[0], 'group_id' => (int) $this->groups->id($groups[0]), 'added_at' => date('Y-m-d H:i:s'),
                    ]);
                    $member[$groups[0]] = true;
                    $added[$groups[0]] = true;
                    $changed = true;
                }
            } else {
                foreach ($groups as $group) {
                    if ($member[$group] && isset($added[$group])) {
                        $left = $this->release($userId, $group);
                        $member[$group] = !$left;
                        $changed = $changed || $left;
                    }
                }
            }

            // A membership the package added and that is gone (or now kept by a purchase) is no longer the level's: one an admin gives later stays.
            foreach ($groups as $group) {
                if (isset($added[$group]) && (!$member[$group] || !isset($needed[$level->code]))) {
                    $this->db->table(self::GROUPS)->where('user_id', $userId)->where('group_name', $group)->delete();
                    unset($added[$group]);
                }
            }
        }

        // A group the package added that no level names any more (renamed or removed) is left.
        foreach (array_diff(array_map('strval', array_keys($added)), $levels->groupNames()) as $group) {
            if (isset($existing[$group]) && $this->groups->isMember($userId, $group)) {
                $changed = $this->release($userId, $group) || $changed;
            }

            $this->db->table(self::GROUPS)->where('user_id', $userId)->where('group_name', $group)->delete();
        }

        if ($changed) {
            $this->revisions->bump($userId);
        }

        return $changed;
    }

    /**
     * The groups the package added for the user, by name. A row of a group that was deleted (or
     * deleted and created again: another id) is not the package's any more and is dropped.
     *
     * @return array<string, true>
     */
    private function ownedGroups(int $userId): array
    {
        $owned = [];

        foreach ($this->db->table(self::GROUPS)->where('user_id', $userId)->get(['group_name', 'group_id']) as $row) {
            $name = (string) $row->group_name;

            if ($this->groups->id($name) === (int) $row->group_id) {
                $owned[$name] = true;
            } else {
                $this->db->table(self::GROUPS)->where('user_id', $userId)->where('group_name', $name)->delete();
            }
        }

        return $owned;
    }

    /**
     * Leaves a group the package added for a level, unless an active purchase right still needs it:
     * then the membership stays and the right owns it from now on.
     *
     * @return bool whether the membership was removed
     */
    private function release(int $userId, string $group): bool
    {
        if ($this->entitlements->groupHeld($userId, $group)) {
            $this->entitlements->claimGroup($userId, $group);

            return false;
        }

        $this->groups->leave($userId, $group);

        return true;
    }

    private function levels(): Levels
    {
        if ($this->levels instanceof \Closure) {
            $this->levels = ($this->levels)();
        }

        return $this->levels;
    }
}
