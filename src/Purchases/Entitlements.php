<?php

namespace Elcreator\aPaywall\Purchases;

use Elcreator\aPaywall\Support\Times;
use Illuminate\Database\ConnectionInterface;

/**
 * Product rights, one row per origin: an order line (`order`) or a spent credit (`credit`). A right
 * holds while any of its rows is active. Order events touch only `order` rows; a revoked row stays
 * revoked (inserting the same key again is ignored). Only rows of the configured environments
 * (`orders.environments`) count as rights: a test payment on a live-only site gives nothing.
 */
final class Entitlements
{
    public const TABLE = 'paywall_entitlements';
    public const ORDER = 'order';
    public const CREDIT = 'credit';

    /** @param list<string> $environments the environments whose rows count */
    public function __construct(private readonly ConnectionInterface $db, private readonly array $environments = ['live'])
    {
    }

    /** @return list<string> */
    public function environments(): array
    {
        return $this->environments;
    }

    /**
     * @return bool whether a new row was written; never for an environment that is not configured.
     * `group_added` is set later by CourseMembership, when the membership is actually added.
     */
    public function grantOrder(PurchaseOrder $order, Product $product, string $groupName, bool $groupAdded = false): bool
    {
        if (!in_array($order->environment, $this->environments, true)) {
            return false;
        }

        return $this->insert([
            'user_id' => $order->userId,
            'sku' => $product->sku,
            'origin' => self::ORDER,
            'order_source' => $order->source,
            'order_id' => $order->id,
            'environment' => $order->environment,
            'group_name' => $groupName,
            'group_added' => $groupAdded,
        ]);
    }

    /** @return bool whether a new row was written; false when the user already has a credit row for the SKU */
    public function grantCredit(int $userId, Product $product, int $grantId, string $environment, string $groupName, bool $groupAdded = false): bool
    {
        if (!in_array($environment, $this->environments, true)) {
            return false;
        }

        return $this->insert([
            'user_id' => $userId,
            'sku' => $product->sku,
            'origin' => self::CREDIT,
            'order_source' => '',
            'order_id' => '',
            'environment' => $environment,
            'credit_grant_id' => $grantId,
            'group_name' => $groupName,
            'group_added' => $groupAdded,
        ]);
    }

    /**
     * Revokes the active order rows of an order in one environment.
     *
     * @return list<object> the rows revoked now
     */
    public function revokeOrder(string $source, string $orderId, string $environment, string $reason): array
    {
        $rows = $this->db->table(self::TABLE)->where('origin', self::ORDER)->where('order_source', $source)
            ->where('order_id', $orderId)->where('environment', $environment)->whereNull('revoked_at')->lockForUpdate()->get()->all();

        if ($rows !== []) {
            $this->db->table(self::TABLE)->whereIn('id', array_map(static fn ($row) => (int) $row->id, $rows))->whereNull('revoked_at')
                ->update(Times::stamp('revoked') + ['revoke_reason' => substr($reason, 0, 32)]);
        }

        return $rows;
    }

    /** @param bool $forUpdate a locking read: the latest committed rows, inside a transaction */
    public function has(int $userId, string $sku, bool $forUpdate = false): bool
    {
        if ($userId <= 0) {
            return false;
        }

        $query = $this->active()->where('user_id', $userId)->where('sku', strtoupper($sku));

        return ($forUpdate ? $query->lockForUpdate() : $query)->exists();
    }

    /** @return list<string> SKUs with an active row, in the order first granted */
    public function activeSkus(int $userId, ?string $orderSource = null, ?string $orderId = null): array
    {
        if ($userId <= 0) {
            return [];
        }

        $query = $this->active()->where('user_id', $userId);

        if ($orderId !== null) {
            $query->where('origin', self::ORDER)->where('order_source', (string) $orderSource)->where('order_id', $orderId);
        }

        return array_values(array_unique(array_map('strval', $query->orderBy('id')->pluck('sku')->all())));
    }

    /**
     * Users and groups of every order row of an order in one environment, revoked or not.
     *
     * @return list<array{0: int, 1: string}>
     */
    public function orderGroups(string $source, string $orderId, string $environment): array
    {
        return array_map(static fn ($row): array => [(int) $row->user_id, (string) $row->group_name], $this->db->table(self::TABLE)
            ->where('origin', self::ORDER)->where('order_source', $source)->where('order_id', $orderId)->where('environment', $environment)
            ->where('group_name', '!=', '')->distinct()->get(['user_id', 'group_name'])->all());
    }

    /** Whether an active row of the user needs the group (a locking read, for CourseMembership). */
    public function groupHeld(int $userId, string $groupName): bool
    {
        return $this->active()->where('user_id', $userId)->where('group_name', $groupName)->lockForUpdate()->exists();
    }

    /** The package added the membership for the user's active rows that need it. */
    public function claimGroup(int $userId, string $groupName): void
    {
        $this->active()->where('user_id', $userId)->where('group_name', $groupName)->update(['group_added' => true]);
    }

    /**
     * Whether the package owns the membership: a right of the user (active or not) added it, and the
     * package has not removed it since. Any environment: the membership itself is shared.
     */
    public function groupAdded(int $userId, string $groupName): bool
    {
        return $this->db->table(self::TABLE)->where('user_id', $userId)->where('group_name', $groupName)->where('group_added', true)
            ->lockForUpdate()->exists();
    }

    /** The package removed the membership: no row of the user owns it any more. */
    public function releaseGroup(int $userId, string $groupName): void
    {
        $this->db->table(self::TABLE)->where('user_id', $userId)->where('group_name', $groupName)->where('group_added', true)
            ->update(['group_added' => false]);
    }

    /** Unrevoked rows of the configured environments; none at all when no environment is configured. */
    private function active(): \Illuminate\Database\Query\Builder
    {
        return $this->db->table(self::TABLE)->whereNull('revoked_at')->whereIn('environment', $this->environments);
    }

    /** @param array<string, mixed> $values */
    private function insert(array $values): bool
    {
        return $this->db->table(self::TABLE)->insertOrIgnore($values + Times::stamp('granted') + Times::zoneColumns()) > 0;
    }
}
