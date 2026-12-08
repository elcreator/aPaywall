<?php

namespace Elcreator\aPaywall\Withdrawal;

use Illuminate\Contracts\Container\Container;

/**
 * Order lines as sCommerce will build them, read through its cart service (bound as `sCart`), by
 * name only: the visitor's cart, or one product of a quick order. The lines carry the same SKUs
 * (`sku`, `product_sku`) that the order will hold, so the waiver field and the order check look at
 * the same products. Null when sCommerce cannot tell.
 */
class ShopLines
{
    public function __construct(private readonly Container $app)
    {
    }

    /** @return list<array<string, mixed>>|null */
    public function cart(): ?array
    {
        return $this->read(static fn (object $cart): mixed => $cart->getMiniCart());
    }

    /**
     * The line of a quick order of one product (sCommerce `quickOrder()` with `productId`).
     *
     * @return list<array<string, mixed>>|null
     */
    public function product(int $productId, int $optionId = 0): ?array
    {
        if ($productId <= 0) {
            return null;
        }

        return $this->read(static fn (object $cart): mixed => $cart->getCartFor([$productId => [max(0, $optionId) => 1]]));
    }

    /**
     * The quick order's product id and option id in checkout data or a request, as sCommerce reads
     * them; null when the data names no product (the order is the cart).
     *
     * @param array<string, mixed> $data
     * @return array{0: int, 1: int}|null
     */
    public static function quickProduct(array $data): ?array
    {
        $id = $data['productId'] ?? null;

        if (!(is_int($id) || (is_string($id) && ctype_digit(trim($id)))) || (int) $id <= 0) {
            return null;
        }

        $option = $data['optionId'] ?? 0;

        return [(int) $id, is_numeric($option) ? max(0, (int) $option) : 0];
    }

    /** @return list<array<string, mixed>>|null */
    private function read(\Closure $call): ?array
    {
        if (!$this->app->bound('sCart')) {
            return null;
        }

        try {
            $items = $call($this->app->make('sCart'))['items'] ?? null;
        } catch (\Throwable) {
            return null;
        }

        return is_array($items) ? array_values(array_filter($items, 'is_array')) : null;
    }
}
