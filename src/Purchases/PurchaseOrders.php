<?php

namespace Elcreator\aPaywall\Purchases;

use Illuminate\Database\ConnectionInterface;

/**
 * The orders the grants have seen, per environment, source and order id. `revoked` is final: once a
 * refund, cancellation or deletion took an order's rights back, a later "paid" report of the same
 * order grants nothing. The row is also the order's lock: grants and revokes of one order run one
 * after the other.
 */
final class PurchaseOrders
{
    public const TABLE = 'paywall_orders';
    public const GRANTED = 'granted';
    public const REVOKED = 'revoked';
    public const OPEN = 'open';

    public function __construct(private readonly ConnectionInterface $db)
    {
    }

    public function isRevoked(string $source, string $orderId, string $environment): bool
    {
        return $this->db->table(self::TABLE)->where('order_source', $source)->where('order_id', $orderId)
            ->where('environment', $environment)->where('state', self::REVOKED)->exists();
    }

    /**
     * Locks the order's row until the surrounding transaction ends, creating it first, so the locking
     * read never meets a missing key (a gap lock would not serialize two first events).
     *
     * @return string the order's state under the lock
     */
    public function lock(string $source, string $orderId, string $environment, int $userId): string
    {
        $key = ['order_source' => $source, 'order_id' => $orderId, 'environment' => $environment];
        $this->db->table(self::TABLE)->insertOrIgnore($key + ['user_id' => max(0, $userId), 'state' => self::OPEN, 'updated_at' => date('Y-m-d H:i:s')]);

        return (string) $this->db->table(self::TABLE)->where($key)->lockForUpdate()->value('state');
    }

    /** Never turns a revoked order back into a granted one. */
    public function markGranted(PurchaseOrder $order): void
    {
        $this->db->table(self::TABLE)->where(['order_source' => $order->source, 'order_id' => $order->id, 'environment' => $order->environment])
            ->where('state', '!=', self::REVOKED)->update(['state' => self::GRANTED, 'user_id' => $order->userId, 'updated_at' => date('Y-m-d H:i:s')]);
    }

    /** Call under lock(), which created the row. */
    public function markRevoked(string $source, string $orderId, string $environment, int $userId, string $reason): void
    {
        $query = $this->db->table(self::TABLE)->where(['order_source' => $source, 'order_id' => $orderId, 'environment' => $environment])
            ->where('state', '!=', self::REVOKED);
        $values = ['state' => self::REVOKED, 'reason' => substr($reason, 0, 32), 'updated_at' => date('Y-m-d H:i:s')];

        $query->update($userId > 0 ? $values + ['user_id' => $userId] : $values);
    }
}
