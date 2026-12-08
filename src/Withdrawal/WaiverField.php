<?php

namespace Elcreator\aPaywall\Withdrawal;

use Elcreator\aPaywall\Cache\CachePolicy;
use Elcreator\aPaywall\Support\Site;
use Elcreator\aPaywall\Support\Text;

/**
 * `[!aPaywallWithdrawal!]`: the waiver checkbox for the checkout form, named `withdrawal.field`.
 *
 * It looks at the products the order will hold, as CheckoutGuard does: for a quick order the
 * product in `&product` / `&option` or the request's `productId` / `optionId`, otherwise the
 * visitor's cart. It appears, required, when they include a product of the catalog, and not at all
 * when they do not. When sCommerce cannot tell, it appears unrequired and the order check decides.
 * Depends on the visitor, so uncached only. LB-EU-DIGITAL-WAIVER, LB-SK-DIGITAL-WAIVER (docs/legal-basis.md).
 */
final class WaiverField
{
    /** @param \Closure(): array<string, mixed> $request the request input */
    public function __construct(
        private readonly WithdrawalSettings $settings,
        private readonly CheckoutGuard $guard,
        private readonly Site $site,
        private readonly CachePolicy $cache,
        private readonly ShopLines $lines,
        private readonly \Closure $request,
    ) {
    }

    /** @param array<string, mixed> $params snippet parameters: `product`, `option` */
    public function render(array $params = []): string
    {
        if ($this->site->buildingPageCache()) {
            $this->site->logWarning('aPaywall: [[aPaywallWithdrawal]] was called cached; call it uncached as [!aPaywallWithdrawal!].');

            return '';
        }

        $this->cache->markLevelDependent();
        $quick = isset($params['product'])
            ? ShopLines::quickProduct(['productId' => (string) $params['product'], 'optionId' => $params['option'] ?? 0])
            : ShopLines::quickProduct(($this->request)());
        $lines = $quick === null ? $this->lines->cart() : $this->lines->product(...$quick);

        if ($lines !== null && $this->guard->digitalSkus($lines) === []) {
            return '';
        }

        return '<label class="paywall-withdrawal"><input type="checkbox" name="' . Text::e($this->settings->field) . '" value="1"'
            . ($lines === null ? '' : ' required') . '> ' . Text::html('withdrawal_label', ['days' => $this->settings->periodDays]) . '</label>';
    }
}
