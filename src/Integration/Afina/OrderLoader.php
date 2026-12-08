<?php

namespace Elcreator\aPaywall\Integration\Afina;

use Elcreator\aFina\Commerce\NotFoundException;
use Elcreator\aFina\Commerce\OrderProviderInterface;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aPaywall\Purchases\PurchaseOrder;
use Illuminate\Contracts\Container\Container;

/**
 * Shop orders through aFina, found only through container bindings: a bound OrderProviderInterface,
 * else aFina's sCommerce adapter (bound only when sCommerce is present). Never resolves an unbound
 * class.
 */
final class OrderLoader
{
    public const SCOMMERCE_ADAPTER = 'Elcreator\aFina\SCommerce\SCommerceAdapter';

    public function __construct(private readonly Container $app)
    {
    }

    public function available(): bool
    {
        return $this->binding() !== null;
    }

    /**
     * @return PurchaseOrder|null null when the shop has no such order
     * @throws OrderSourceMissing when no order source is installed
     * @throws \Throwable when it cannot be read
     */
    public function load(string $orderId): ?PurchaseOrder
    {
        $binding = $this->binding() ?? throw new OrderSourceMissing('No order source is available: install or enable one such as sCommerce, then redeliver.');
        $provider = $this->app->make($binding);

        if (!$provider instanceof OrderProviderInterface) {
            throw new OrderSourceMissing('The bound order source does not provide orders.');
        }

        try {
            return self::purchase($provider->get($orderId));
        } catch (NotFoundException) {
            return null;
        }
    }

    public static function purchase(OrderSnapshot $order): PurchaseOrder
    {
        $skus = [];

        foreach ($order->lines as $line) {
            foreach ([$line->sku, $line->productSku, (string) $line->variantSku] as $sku) {
                if ($sku !== '') {
                    $skus[strtoupper($sku)] = strtoupper($sku);
                }
            }
        }

        $user = (string) $order->customerId;

        return new PurchaseOrder(
            $order->source,
            $order->localId,
            $order->environment,
            ctype_digit($user) ? (int) $user : 0,
            $order->status,
            $order->paymentStatus,
            $order->deleted,
            array_values($skus),
        );
    }

    private function binding(): ?string
    {
        return match (true) {
            $this->app->bound(OrderProviderInterface::class) => OrderProviderInterface::class,
            $this->app->bound(self::SCOMMERCE_ADAPTER) => self::SCOMMERCE_ADAPTER,
            default => null,
        };
    }
}
