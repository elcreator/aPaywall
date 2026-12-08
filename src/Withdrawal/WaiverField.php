<?php

namespace Elcreator\aPaywall\Withdrawal;

use Elcreator\aPaywall\Support\Text;

/**
 * `[!aPaywallWithdrawal!]`: the waiver checkbox for the checkout form. Its name is
 * `withdrawal.field`; the order is refused without it when it holds a product of the catalog.
 * Same markup for every reader, so it may be cached.
 */
final class WaiverField
{
    public function __construct(private readonly WithdrawalSettings $settings)
    {
    }

    public function render(): string
    {
        $field = Text::e($this->settings->field);

        return '<label class="paywall-withdrawal"><input type="checkbox" name="' . $field . '" value="1" required> '
            . Text::html('withdrawal_label', ['days' => $this->settings->periodDays]) . '</label>';
    }
}
