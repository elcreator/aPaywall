<?php

namespace Elcreator\aPaywall\Purchases;

/**
 * Whether a user may have a product now: an active right, or a level at or above the product's
 * `level`. Read from the database on every call; visitors never have a product.
 */
final class Rights
{
    /** @param \Closure(string $level, int $userId): bool $levelAllows */
    public function __construct(private readonly Entitlements $entitlements, private readonly \Closure $levelAllows)
    {
    }

    public function can(int $userId, Product $product): bool
    {
        if ($userId <= 0) {
            return false;
        }

        return $this->entitlements->has($userId, $product->sku)
            || ($product->level !== null && ($this->levelAllows)($product->level, $userId));
    }

    public function byLevel(int $userId, Product $product): bool
    {
        return $userId > 0 && $product->level !== null && ($this->levelAllows)($product->level, $userId);
    }
}
