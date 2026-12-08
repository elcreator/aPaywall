<?php

namespace Elcreator\aPaywall\Access;

use Illuminate\Database\ConnectionInterface;

/** Reads EVO user and document group memberships straight from the database. */
final class MembershipRepository
{
    public function __construct(private readonly ConnectionInterface $db)
    {
    }

    /** @return list<string> names of the user's EVO user groups */
    public function groupNames(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }

        return $this->db->table('member_groups')
            ->join('membergroup_names', 'membergroup_names.id', '=', 'member_groups.user_group')
            ->where('member_groups.member', $userId)
            ->orderBy('membergroup_names.name')
            ->pluck('membergroup_names.name')
            ->map(static fn ($name): string => (string) $name)
            ->all();
    }

    /**
     * The document groups the user may read: the same query as UserManager's UserLogin::writeSession(),
     * so a refreshed session equals a fresh sign-in.
     *
     * @return list<int>
     */
    public function documentGroupIds(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }

        return $this->db->table('member_groups')
            ->join('membergroup_access', 'membergroup_access.membergroup', '=', 'member_groups.user_group')
            ->where('member_groups.member', $userId)
            ->pluck('documentgroup')
            ->map(static fn ($id): int => (int) $id)
            ->all();
    }

    /** @return list<string> every EVO user group name */
    public function allGroupNames(): array
    {
        return $this->db->table('membergroup_names')->pluck('name')->map(static fn ($n): string => (string) $n)->all();
    }
}
