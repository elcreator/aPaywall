<?php

namespace Elcreator\aPaywall\Withdrawal;

use Elcreator\aPaywall\Cache\CachePolicy;
use Elcreator\aPaywall\Support\Site;
use Elcreator\aPaywall\Support\Text;

/**
 * `[!aPaywallWithdrawal!]`: the waiver checkbox for the checkout form, named `withdrawal.field`.
 * With the visitor's cart known (sCommerce), it appears, required, only when the cart holds a product
 * of the catalog; without a cart it appears unrequired and the server decides. The order itself is
 * checked by CheckoutGuard either way. Depends on the visitor's cart, so uncached only.
 */
final class WaiverField
{
    /** @param \Closure(): ?array $cartLines the cart's lines, null when no cart is available */
    public function __construct(
        private readonly WithdrawalSettings $settings,
        private readonly CheckoutGuard $guard,
        private readonly Site $site,
        private readonly CachePolicy $cache,
        private readonly \Closure $cartLines,
    ) {
    }

    public function render(): string
    {
        if ($this->site->buildingPageCache()) {
            $this->site->logWarning('aPaywall: [[aPaywallWithdrawal]] was called cached; call it uncached as [!aPaywallWithdrawal!].');

            return '';
        }

        $this->cache->markLevelDependent();
        $lines = ($this->cartLines)();

        if ($lines !== null && $this->guard->digitalSkus($lines) === []) {
            return '';
        }

        return '<label class="paywall-withdrawal"><input type="checkbox" name="' . Text::e($this->settings->field) . '" value="1"'
            . ($lines === null ? '' : ' required') . '> ' . Text::html('withdrawal_label', ['days' => $this->settings->periodDays]) . '</label>';
    }
}
