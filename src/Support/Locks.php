<?php

namespace Elcreator\aPaywall\Support;

use Illuminate\Database\ConnectionInterface;

/**
 * Named row locks held until the surrounding transaction ends. The row is created first, so the
 * locking read never meets a missing key (a gap lock would not serialize two first callers).
 *
 * Lock order, everywhere: an order's `paywall_orders` row (grants and revokes), then spend locks
 * sorted by SKU (grants and credit spends), then a user's levels lock (level sources, also read by
 * every group change: CourseMembership::lock() takes it), then
 * (user, group) locks sorted by group id (course and level groups). An allowance lock (credit grants
 * and revocations of one allowance) comes right after the user's levels lock, with no group lock, and
 * before its grant row. Every writer of a user's rows that an erasure deletes or anonymises holds that
 * user's levels lock when it commits, so its rows land wholly before or after the erasure.
 */
final class Locks
{
    public const TABLE = 'paywall_locks';

    public function __construct(private readonly ConnectionInterface $db)
    {
    }

    public static function group(int $userId, int $groupId): string
    {
        return 'group:' . $userId . ':' . $groupId;
    }

    public static function levels(int $userId): string
    {
        return 'levels:' . $userId;
    }

    public static function allowance(string $environment, string $allowanceId): string
    {
        // Ids run to 128 chars; a hash keeps the name inside the 96-char column.
        return 'allowance:' . hash('sha256', $environment . "\0" . $allowanceId);
    }

    public static function spend(int $userId, string $sku): string
    {
        return 'spend:' . $userId . ':' . strtoupper($sku);
    }

    /** Call inside a transaction. */
    public function take(string $name): void
    {
        $this->db->table(self::TABLE)->insertOrIgnore(['name' => $name]);
        $this->db->table(self::TABLE)->where('name', $name)->lockForUpdate()->value('name');
    }
}
