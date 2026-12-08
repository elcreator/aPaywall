<?php

namespace Elcreator\aPaywall\Purchases;

use Elcreator\aPaywall\Access\AccessRevision;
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
        private readonly CourseGroups $groups,
        private readonly AccessRevision $revisions,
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

            $granted = $existing = 0;
            $joined = false;

            foreach ($products as $product) {
                $added = $product->group !== null && $this->groups->join($order->userId, $product->group);
                $joined = $joined || $added;

                if ($this->entitlements->grantOrder($order, $product, (string) $product->group, $added)) {
                    $granted++;
                } else {
                    $existing++;
                }
            }

            $this->orders->markGranted($order);

            return [$granted, $existing, $joined];
        });

        if ($outcome === null) {
            return GrantReport::skipped(self::REVOKED_EARLIER);
        }

        [$granted, $existing, $joined] = $outcome;

        if ($joined) {
            $this->revisions->bump($order->userId);
        }

        return new GrantReport($granted, $existing);
    }

    private function revoke(string $source, string $orderId, string $environment, int $userId, string $reason): GrantReport
    {
        $changed = $this->db->transaction(function () use ($source, $orderId, $environment, $userId, $reason): array {
            $this->orders->lock($source, $orderId, $environment, $userId);
            $rows = $this->entitlements->revokeOrder($source, $orderId, $environment, $reason);
            $this->orders->markRevoked($source, $orderId, $environment, $userId ?: (int) ($rows[0]->user_id ?? 0), $reason);
            $left = [];

            foreach ($rows as $row) {
                $group = (string) $row->group_name;

                // Only a membership this package added, and only when no other right still needs it.
                if ($group !== '' && !$this->entitlements->groupHeld((int) $row->user_id, $group)
                    && $this->entitlements->groupAdded((int) $row->user_id, $group)) {
                    $this->groups->leave((int) $row->user_id, $group);
                    // The membership is gone: one the user gets back elsewhere (an admin) is not the package's.
                    $this->entitlements->releaseGroup((int) $row->user_id, $group);
                    $left[(int) $row->user_id] = true;
                }
            }

            return [count($rows), array_keys($left)];
        });

        foreach ($changed[1] as $user) {
            $this->revisions->bump($user);
        }

        return $changed[0] > 0 ? new GrantReport(revoked: $changed[0]) : GrantReport::skipped('nothing_to_revoke');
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
