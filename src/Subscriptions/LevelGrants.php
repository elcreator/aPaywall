<?php

namespace Elcreator\aPaywall\Subscriptions;

use Elcreator\aPaywall\Access\AccessRevision;
use Elcreator\aPaywall\Access\GroupHolders;
use Elcreator\aPaywall\Levels\Levels;
use Elcreator\aPaywall\Purchases\CourseGroups;
use Elcreator\aPaywall\Purchases\CourseMembership;
use Elcreator\aPaywall\Purchases\MissingGroup;
use Elcreator\aPaywall\Support\Locks;
use Elcreator\aPaywall\Support\Text;
use Elcreator\aPaywall\Support\Times;
use Illuminate\Database\ConnectionInterface;

/**
 * Levels from sources: a subscription per environment, a manual assignment, later a Buy Me a Coffee
 * membership. Each source keeps one row per user with the level it gives (or none). The user is in
 * a group of every level some source gives. A level group no source gives any more, or an added
 * group the level configuration no longer names, is left by the GroupHolders rule: only when the
 * package owns the membership and no purchase right needs it, so one an admin gave stays.
 *
 * A level joins the first of its groups that exists in EVO; a member already in any group of the
 * level keeps it. Every change runs in one transaction: the user's `levels:<id>` lock, then the
 * (user, group) locks sorted by group id; the access revision is raised in the same transaction.
 */
final class LevelGrants
{
    public const SOURCES = 'paywall_level_sources';
    public const GROUPS = 'paywall_level_groups';
    /** Newest revision of each erased subscription, keyed by subscription id, without the user. */
    public const ERASED = 'paywall_erased_subscriptions';

    public const SUBSCRIPTION = 'subscription';
    public const MANUAL = 'manual';

    public const APPLIED = 'applied';
    public const EXISTING = 'existing';
    public const STALE = 'stale';

    /** @var list<string> */
    private array $missing = [];

    /** @param Levels|\Closure(): Levels $levels */
    public function __construct(
        private readonly ConnectionInterface $db,
        private Levels|\Closure $levels,
        private readonly CourseGroups $groups,
        private readonly CourseMembership $membership,
        private readonly Locks $locks,
        private readonly AccessRevision $revisions,
        private readonly GroupHolders $holders,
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

            if (($seen = $this->compare($this->storedRevision($change, true), $change)) !== null) {
                return $seen;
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
            $this->syncLocked($change->userId, $level);

            return self::APPLIED;
        });
    }

    /**
     * EXISTING or STALE when the stored revision already covers the change, else null. Read without
     * locks: the stored revision only grows, so a change found obsolete stays obsolete.
     */
    public function seen(MembershipChange $change): ?string
    {
        return $this->compare($this->storedRevision($change, false), $change);
    }

    /** The newest revision seen of the change's source: the user's own or what an erasure kept of the subscription. */
    private function storedRevision(MembershipChange $change, bool $lock): ?int
    {
        $query = $this->db->table(self::SOURCES)->where('user_id', $change->userId)->where('source', self::SUBSCRIPTION)->where('ref', $change->environment);
        $revisions = [($lock ? $query->lockForUpdate() : $query)->value('revision')];

        if ($change->subscriptionId !== '') {
            $erased = $this->db->table(self::ERASED)->where('environment', $change->environment)->where('subscription_id', $change->subscriptionId);
            // Locking under the levels lock: a plain read could miss a marker an erasure committed while this waited.
            $revisions[] = ($lock ? $erased->sharedLock() : $erased)->value('revision');
        }

        $revisions = array_filter($revisions, static fn ($revision): bool => $revision !== null);

        return $revisions === [] ? null : (int) max($revisions);
    }

    private function compare(?int $stored, MembershipChange $change): ?string
    {
        if ($stored === null || $stored < $change->revision) {
            return null;
        }

        return $stored === $change->revision ? self::EXISTING : self::STALE;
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

            return $this->syncLocked($userId, $level);
        });
    }

    /** A manager's own level for a user (comp, press), with a reason; null takes it back. */
    public function manual(int $userId, ?string $level, string $reason, string $actor): bool
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw new \InvalidArgumentException('A manual level needs a reason.');
        }

        if ($userId > 0 && !$this->db->table('users')->where('id', $userId)->exists()) {
            throw new \InvalidArgumentException(Text::get('level_user_missing', ['id' => $userId]));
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

    /**
     * First groups of levels still held whose groups are all missing in EVO, skipped by the last sync
     * (the health check lists them too): another source's broken group never blocks a revocation.
     *
     * @return list<string>
     */
    public function missingGroups(): array
    {
        return $this->missing;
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
        $row = $this->holders->levelSources($userId)->where('source', self::SUBSCRIPTION)
            ->where('past_due', true)->whereNotNull('level')->orderBy('access_until')->first();

        return $row === null ? null : (array) $row;
    }

    /** @param array<string, mixed> $values */
    private function write(int $userId, string $source, string $ref, array $values): void
    {
        // The row holds the newest change, so its zone is that of the change.
        $values = array_merge($values, Times::stamp('updated'), Times::zoneColumns());
        $key = ['user_id' => $userId, 'source' => $source, 'ref' => $ref];

        // Under the user's levels lock, so no other writer can insert the row in between.
        if ($this->db->table(self::SOURCES)->where($key)->exists()) {
            $this->db->table(self::SOURCES)->where($key)->update($values);
        } else {
            $this->db->table(self::SOURCES)->insert($key + $values);
        }
    }

    /**
     * Call under the user's levels lock, inside the transaction.
     *
     * @param ?string $require the level just written: only its missing group fails the change
     */
    private function syncLocked(int $userId, ?string $require = null): bool
    {
        $this->missing = [];
        $levels = $this->levels();
        $added = $this->ownedGroups($userId);
        // Groups the package added that the configuration no longer names are locked in the same sorted pass.
        $existing = array_flip($this->membership->lock($userId, array_merge($levels->groupNames(), array_keys($added)), false));
        $needed = array_flip($this->holders->levelSources($userId)->whereNotNull('level')
            ->lockForUpdate()->pluck('level')->map(static fn ($l): string => (string) $l)->all());
        $changed = false;

        foreach ($levels->all() as $level) {
            $groups = array_values(array_filter($level->groups, static fn (string $g): bool => isset($existing[$g])));

            if ($groups === []) {
                if (isset($needed[$level->code]) && $level->groups !== []) {
                    if ($level->code === $require) {
                        throw new MissingGroup($level->groups[0]);
                    }

                    $this->missing[] = $level->groups[0];
                }

                continue;
            }

            if (isset($needed[$level->code])) {
                $member = array_values(array_filter($groups, fn (string $g): bool => $this->groups->isMember($userId, $g)));

                if ($member === []) {
                    $this->groups->join($userId, $groups[0]);
                    $this->holders->claim($userId, $groups[0]);
                    $member = [$groups[0]];
                    $changed = true;
                }

                foreach ($groups as $group) {
                    if (!in_array($group, $member, true)) {
                        // Gone (an admin removed it): its ownership ends, so a membership given back later is the admin's.
                        $this->holders->release($userId, $group);
                    } elseif ($this->holders->owned($userId, $group)) {
                        // The level records its share of a membership the package owns (a purchase added it), never of an admin's.
                        $this->holders->claim($userId, $group);
                    }
                }
            } else {
                foreach ($groups as $group) {
                    $changed = $this->holders->release($userId, $group) || $changed;
                }
            }
        }

        // A group the package added that no level names any more (renamed or removed) is left unless a purchase needs it.
        foreach (array_diff(array_map('strval', array_keys($added)), $levels->groupNames()) as $group) {
            if (isset($existing[$group])) {
                $changed = $this->holders->release($userId, $group) || $changed;
            } else {
                $this->db->table(self::GROUPS)->where('user_id', $userId)->where('group_name', $group)->delete();
            }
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

    private function levels(): Levels
    {
        if ($this->levels instanceof \Closure) {
            $this->levels = ($this->levels)();
        }

        return $this->levels;
    }
}
