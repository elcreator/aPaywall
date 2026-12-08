<?php

if (!function_exists('paywall')) {
    /** The aPaywall service, for Blade and Latte: `{paywall()->level()}`, `{paywall()->locked($id)}`. */
    function paywall(): \Elcreator\aPaywall\Paywall
    {
        return app(\Elcreator\aPaywall\Paywall::class);
    }
}
