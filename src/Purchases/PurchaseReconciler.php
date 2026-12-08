<?php

namespace Elcreator\aPaywall\Purchases;

use Elcreator\aPaywall\Access\AccessRevision;
use Elcreator\aPaywall\Support\Locks;
use Illuminate\Database\ConnectionInterface;

/**
 * Brings an order's rights in line with the order as the shop reports it now. Events only say
 * which order to look at, so a duplicate, late or reordered event changes nothing:
 *
 * - paid in full and not ended: the buyer gets every configured product of its lines;
 * - cancelled, deleted, returned or refunded: its order rights are revoked, for good;
 * - anything else (pending, partly paid): nothing yet.
 *
 * A refund reported by the payment side revokes as well, whatever the order says (the shop may
 * record it later). Rights obtained with a credit are never touched here.
 *
 * Each order is changed under its `paywall_orders` row lock, then the spend locks of its products
 * (sorted by SKU), then the (user, group) locks of its course groups; the access revision is raised
 * in the same transaction as the membership. A product also got with a credit keeps both rights:
 * a refund of the order never touches the credit one.
 */
final class PurchaseReconciler
{
    public const GUEST = 'guest_order';
    public const AWAITING = 'awaiting_full_payment';
    public const NO_PRODUCTS = 'no_products';
    public const REVOKED_EARLIER = 'revoked_earlier';
    public const OTHER_ENVIRONMENT = 'other_environment';

    /** @param Catalog|\Closure(): Catalog $catalog */
    public function __construct(
        private readonly ConnectionInterface $db,
        private Catalog|\Closure $catalog,
        private readonly OrderPolicy $policy,
        private readonly Entitlements $entitlements,
        private readonly PurchaseOrders $orders,
        private readonly CourseMembership $membership,
        private readonly AccessRevision $revisions,
        private readonly Locks $locks,
    ) {
    }

    /** @throws MissingGroup nothing is granted then: the delivery can be repeated once the group exists */
    public function apply(PurchaseOrder $order): GrantReport
    {
        if (!in_array($order->environment, $this->policy->environments, true)) {
            return GrantReport::skipped(self::OTHER_ENVIRONMENT);
        }

        return match ($this->policy->verdict($order)) {
            OrderPolicy::REVOKE => $this->revoke($order->source, $order->id, $order->environment, $order->userId, $this->reasonOf($order)),
            OrderPolicy::GRANT => $this->grant($order),
            default => GrantReport::skipped(self::AWAITING),
        };
    }

    /** Money of the order went back: its order rights end, even before the shop records the refund. */
    public function refunded(string $source, string $orderId, string $environment): GrantReport
    {
        return $this->revoke($source, $orderId, $environment, 0, 'refunded');
    }

    /** The shop reports the order cancelled or deleted: its order rights end for good. */
    public function ended(string $source, string $orderId, string $environment, string $reason): GrantReport
    {
        return $this->revoke($source, $orderId, $environment, 0, $reason);
    }

    private function grant(PurchaseOrder $order): GrantReport
    {
        if ($this->orders->isRevoked($order->source, $order->id, $order->environment)) {
            return GrantReport::skipped(self::REVOKED_EARLIER);
        }

        if ($order->userId <= 0) {
            return GrantReport::skipped(self::GUEST);
        }

        $products = $this->catalog()->forSkus($order->skus);

        if ($products === []) {
            return GrantReport::skipped(self::NO_PRODUCTS);
        }

        $outcome = $this->db->transaction(function () use ($order, $products): ?array {
            // A revoke that won the race since the check above is final.
            if ($this->orders->lock($order->source, $order->id, $order->environment, $order->userId) === PurchaseOrders::REVOKED) {
                return null;
            }

            // The spend locks of the products, as a credit spend takes them: a spend and a grant of one product run one by one.
            $skus = array_map(static fn (Product $product): string => $product->sku, $products);
            sort($skus, SORT_STRING);

            foreach ($skus as $sku) {
                $this->locks->take(Locks::spend($order->userId, $sku));
            }

            $groups = $this->membership->lock($order->userId, array_map(static fn (Product $product): string => (string) $product->group, $products));
            $granted = $existing = 0;

            foreach ($products as $product) {
                if ($this->entitlements->grantOrder($order, $product, (string) $product->group)) {
                    $granted++;
                } else {
                    $existing++;
                }
            }

            // Derived, so a re-run also repairs a membership that is missing.
            $changed = false;

            foreach ($groups as $group) {
                $changed = $this->membership->sync($order->userId, $group) || $changed;
            }

            if ($changed) {
                $this->revisions->bump($order->userId);
            }

            $this->orders->markGranted($order);

            return [$granted, $existing];
        });

        return $outcome === null ? GrantReport::skipped(self::REVOKED_EARLIER) : new GrantReport(...$outcome);
    }

    private function revoke(string $source, string $orderId, string $environment, int $userId, string $reason): GrantReport
    {
        $revoked = $this->db->transaction(function () use ($source, $orderId, $environment, $userId, $reason): int {
            $this->orders->lock($source, $orderId, $environment, $userId);
            $groups = [];

            // Every group the order ever needed, also of rows revoked before: a re-run repairs the membership.
            foreach ($this->entitlements->orderGroups($source, $orderId, $environment) as [$user, $group]) {
                $groups[$user][] = $group;
            }

            ksort($groups);
            $locked = [];

            foreach ($groups as $user => $names) {
                $locked[$user] = $this->membership->lock($user, $names, false);
            }

            $rows = $this->entitlements->revokeOrder($source, $orderId, $environment, $reason);
            $this->orders->markRevoked($source, $orderId, $environment, $userId ?: (int) ($rows[0]->user_id ?? 0), $reason);

            foreach ($locked as $user => $names) {
                $changed = false;

                // Only a membership this package added, and only when no other right still needs it.
                foreach ($names as $group) {
                    $changed = $this->membership->sync($user, $group) || $changed;
                }

                if ($changed) {
                    $this->revisions->bump($user);
                }
            }

            return count($rows);
        });

        return $revoked > 0 ? new GrantReport(revoked: $revoked) : GrantReport::skipped('nothing_to_revoke');
    }

    private function reasonOf(PurchaseOrder $order): string
    {
        return match (true) {
            $order->deleted => 'deleted',
            in_array($order->paymentStatus, $this->policy->revokePaymentStatuses, true) => 'refunded',
            in_array($order->paymentStatus, $this->policy->disputePaymentStatuses, true) => 'chargeback',
            default => 'order_status_' . $order->status,
        };
    }

    private function catalog(): Catalog
    {
        return $this->catalog instanceof \Closure ? ($this->catalog = ($this->catalog)()) : $this->catalog;
    }
}
