<?php

namespace Elcreator\aPaywall\Access;

use Illuminate\Database\ConnectionInterface;

/**
 * A counter per user that grows whenever the user's access may have changed, plus a site-wide
 * counter (user 0) for changes to which document groups a user group opens. A session remembers
 * the pair it was built at; when the database holds another, SessionRefresher rebuilds the
 * session's groups. Whoever changes groups outside EVO's own events calls bump().
 */
final class AccessRevision
{
    public const TABLE = 'paywall_access_revisions';
    public const SITE_WIDE = 0;

    public function __construct(private readonly ConnectionInterface $db)
    {
    }

    /** The revision a session must carry to be current, e.g. `3:7` (site-wide:user). */
    public function token(int $userId): string
    {
        $rows = $this->db->table(self::TABLE)
            ->whereIn('user_id', [self::SITE_WIDE, $userId])
            ->pluck('revision', 'user_id')
            ->all();

        return (int) ($rows[self::SITE_WIDE] ?? 0) . ':' . (int) ($rows[$userId] ?? 0);
    }

    /** Marks the user's access as changed: their next request rebuilds the session's groups. */
    public function bump(int $userId): void
    {
        if ($userId < 0) {
            return;
        }

        $now = date('Y-m-d H:i:s');
        $updated = $this->db->table(self::TABLE)->where('user_id', $userId)
            ->update(['revision' => $this->db->raw('revision + 1'), 'updated_at' => $now]);

        if ($updated === 0 && !$this->db->table(self::TABLE)->insertOrIgnore(['user_id' => $userId, 'revision' => 1, 'updated_at' => $now])) {
            // Another request inserted the row in between.
            $this->db->table(self::TABLE)->where('user_id', $userId)
                ->update(['revision' => $this->db->raw('revision + 1'), 'updated_at' => $now]);
        }
    }

    /** Marks every user's access as changed, e.g. after a user group was given another document group. */
    public function bumpAll(): void
    {
        $this->bump(self::SITE_WIDE);
    }
}
