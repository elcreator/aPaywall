<?php

namespace Elcreator\aPaywall\Purchases;

/** What the grants need of a shop order, as the shop reports it now. */
final readonly class PurchaseOrder
{
    /**
     * @param int $userId the buyer's web user id; 0 for a guest order
     * @param list<string> $skus the SKUs of its lines (line SKU and product SKU)
     */
    public function __construct(
        public string $source,
        public string $id,
        public string $environment,
        public int $userId,
        public int $status,
        public int $paymentStatus,
        public bool $deleted,
        public array $skus,
    ) {
    }
}
