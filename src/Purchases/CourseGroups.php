<?php

namespace Elcreator\aPaywall\Purchases;

use Illuminate\Database\ConnectionInterface;

/**
 * Membership of one EVO user group, row by row. `\UserManager::setGroups()` replaces every group of a
 * user, so a single `member_groups` row is written or removed instead. Plain queries fire no model
 * events: callers raise the access revision themselves.
 */
final class CourseGroups
{
    public function __construct(private readonly ConnectionInterface $db)
    {
    }

    public function id(string $name): ?int
    {
        $id = $this->db->table('membergroup_names')->where('name', $name)->value('id');

        return $id === null ? null : (int) $id;
    }

    /**
     * @return bool whether the membership was added now (false: the user already had it)
     * @throws MissingGroup when no such group exists
     */
    public function join(int $userId, string $name): bool
    {
        $id = $this->id($name) ?? throw new MissingGroup($name);

        return $this->db->table('member_groups')->insertOrIgnore(['user_group' => $id, 'member' => $userId]) > 0;
    }

    /** A locking read: the latest committed membership. */
    public function isMember(int $userId, string $name): bool
    {
        $id = $this->id($name) ?? throw new MissingGroup($name);

        return $this->db->table('member_groups')->where('user_group', $id)->where('member', $userId)->lockForUpdate()->exists();
    }

    public function leave(int $userId, string $name): void
    {
        if (($id = $this->id($name)) !== null) {
            $this->db->table('member_groups')->where('user_group', $id)->where('member', $userId)->delete();
        }
    }
}
