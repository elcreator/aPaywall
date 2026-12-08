<?php

namespace Elcreator\aPaywall\Purchases;

use Elcreator\aPaywall\Support\Site;

/**
 * `sCommerce.OrderCancelled` and `sCommerce.OrderDeleted`, by name: the order's rights end at once,
 * also without aFina and for a force-deleted order, which aFina can no longer read.
 */
final class ShopOrderEvents
{
    public const SOURCE = 'scommerce';

    /** @param \Closure(): PurchaseReconciler $reconciler */
    public function __construct(private readonly \Closure $reconciler, private readonly Site $site)
    {
    }

    /** @param array{orderId?: int, environment?: string} $payload never throws: the shop's change is committed */
    public function ended(array $payload, string $reason): void
    {
        $orderId = (int) ($payload['orderId'] ?? 0);

        if ($orderId <= 0) {
            return;
        }

        // sCommerce names the order's environment; without it, revoking in both is the safe side.
        $environments = in_array($payload['environment'] ?? null, ['live', 'test'], true) ? [$payload['environment']] : ['live', 'test'];

        try {
            foreach ($environments as $environment) {
                ($this->reconciler)()->ended(self::SOURCE, (string) $orderId, $environment, $reason);
            }
        } catch (\Throwable $e) {
            $this->site->logWarning('aPaywall: the rights of order ' . $orderId . ' could not be revoked: ' . $e->getMessage());
        }
    }
}
