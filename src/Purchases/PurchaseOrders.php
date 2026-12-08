<?php

namespace Elcreator\aPaywall\Purchases;

use Illuminate\Database\ConnectionInterface;

/**
 * The orders the grants have seen. `revoked` is final: once a refund, cancellation or deletion took
 * an order's rights back, a later "paid" report of the same order grants nothing.
 */
final class PurchaseOrders
{
    public const TABLE = 'paywall_orders';
    public const GRANTED = 'granted';
    public const REVOKED = 'revoked';

    public function __construct(private readonly ConnectionInterface $db)
    {
    }

    public function isRevoked(string $source, string $orderId, string $environment): bool
    {
        return $this->db->table(self::TABLE)->where('order_source', $source)->where('order_id', $orderId)
            ->where('environment', $environment)->where('state', self::REVOKED)->exists();
    }

    public function markGranted(PurchaseOrder $order): void
    {
        $key = ['order_source' => $order->source, 'order_id' => $order->id, 'environment' => $order->environment];

        $this->db->table(self::TABLE)->insertOrIgnore($key + ['user_id' => $order->userId, 'state' => self::GRANTED, 'updated_at' => date('Y-m-d H:i:s')]);
    }

    public function markRevoked(string $source, string $orderId, string $environment, int $userId, string $reason): void
    {
        $key = ['order_source' => $source, 'order_id' => $orderId, 'environment' => $environment];
        $values = ['state' => self::REVOKED, 'reason' => substr($reason, 0, 32), 'updated_at' => date('Y-m-d H:i:s')];

        if ($this->db->table(self::TABLE)->where($key)->where('state', '!=', self::REVOKED)->update($values) === 0) {
            $this->db->table(self::TABLE)->insertOrIgnore($key + $values + ['user_id' => max(0, $userId)]);
        }
    }
}
