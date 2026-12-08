<?php

use Elcreator\aPaywall\Withdrawal\CheckoutGuard;
use Elcreator\aPaywall\Withdrawal\Consents;
use Elcreator\aPaywall\Withdrawal\WaiverField;
use Elcreator\aPaywall\aPaywallServiceProvider;
use Illuminate\Support\Facades\DB;

function pwGuard(): CheckoutGuard
{
    return PwState::$app->make(CheckoutGuard::class);
}

function pwShopEvents(): Illuminate\Events\Dispatcher
{
    $events = PwState::$app['events'];
    aPaywallServiceProvider::listenToShop($events, PwState::$app);

    return $events;
}

it('makes the waiver a required checkout field when the order data holds digital content', function () {
    pwShop(pwLevelSets()['two levels'][0]);
    $events = pwShopEvents();
    $rules = ['user.email' => 'required|email'];

    // As sCommerce dispatches it: the rules travel by reference inside the payload.
    $events->dispatch('sCommerce.CheckoutValidationRules', [['data' => ['products' => [['sku' => 'pack-alpha']]], 'rules' => &$rules, 'context' => 'default']]);

    expect($rules)->toBe(['user.email' => 'required|email', 'paywall_withdrawal_waiver' => ['required', 'accepted']]);

    $rules = [];
    $events->dispatch('sCommerce.CheckoutValidationRules', [['data' => ['products' => [['sku' => 'SHIRT-1', 'product_sku' => 'SHIRT']]], 'rules' => &$rules]]);
    expect($rules)->toBe(['paywall_withdrawal_waiver' => ['nullable', 'accepted']]);

    // setOrderData() sends partial data without products: the field stays known, so its value is kept.
    $rules = [];
    $events->dispatch('sCommerce.CheckoutValidationRules', [['data' => ['paywall_withdrawal_waiver' => '1'], 'rules' => &$rules]]);
    expect($rules)->toBe(['paywall_withdrawal_waiver' => ['nullable', 'accepted']]);
});

it('stores the consent with the order and refuses an order without it', function () {
    pwShop(pwLevelSets()['five levels'][0], ['withdrawal' => ['period_days' => 30, 'text_version' => '2026-12']]);
    $events = pwShopEvents();

    $refused = pwShopOrder(['PACK-ALPHA']);
    expect(fn () => $events->dispatch('sCommerce.BeforeOrderCreate', [['order' => $refused, 'data' => [], 'source' => 'storefront']]))
        ->toThrow(InvalidArgumentException::class, 'give up the 30-day right of withdrawal');
    expect(fn () => $events->dispatch('sCommerce.BeforeOrderCreate', [['order' => $refused, 'data' => ['paywall_withdrawal_waiver' => 'no'], 'source' => 'storefront_quick']]))
        ->toThrow(InvalidArgumentException::class);

    $order = pwShopOrder(['SHIRT', 'pack-alpha', 'COURSE-X']);
    $events->dispatch('sCommerce.BeforeOrderCreate', [['order' => $order, 'data' => ['paywall_withdrawal_waiver' => 'on'], 'source' => 'storefront']]);
    $consent = $order->meta['apaywall']['withdrawal'];

    expect($order->meta['integration'])->toBe(['environment' => 'live'])
        ->and($consent['text_version'])->toBe('2026-12')
        ->and($consent['period_days'])->toBe(30)
        ->and($consent['skus'])->toBe(['PACK-ALPHA', 'COURSE-X'])
        ->and($consent['accepted_at'])->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/');

    // Without digital content nothing is asked or written.
    $plain = pwShopOrder(['SHIRT']);
    $events->dispatch('sCommerce.BeforeOrderCreate', [['order' => $plain, 'data' => [], 'source' => 'storefront']]);
    expect($plain->meta)->toBe(['integration' => ['environment' => 'live']]);
});

it('refuses digital content to guests and without the order meta column', function () {
    pwShop(pwLevelSets()['two levels'][0]);
    $consent = ['paywall_withdrawal_waiver' => '1'];

    expect(fn () => pwGuard()->beforeCreate(['order' => pwShopOrder(['PACK-ALPHA'], 0), 'data' => $consent]))
        ->toThrow(InvalidArgumentException::class, 'Please sign in to buy digital content');

    $order = pwShopOrder(['PACK-ALPHA']);
    $order->metaColumn = false;

    expect(fn () => pwGuard()->beforeCreate(['order' => $order, 'data' => $consent]))->toThrow(InvalidArgumentException::class, 'cannot be placed right now')
        ->and(PwState::$site->warnings[0])->toContain('order meta column is missing');

    // Guests may still buy anything else.
    pwGuard()->beforeCreate(['order' => pwShopOrder(['SHIRT'], 0), 'data' => []]);
    pwGuard()->beforeCreate(['order' => 'not a model']);
});

it('copies the consent into its own table once the order exists, once', function () {
    pwShop(pwLevelSets()['two levels'][0], ['withdrawal' => ['text_version' => 'v3']]);
    $events = pwShopEvents();
    $order = pwShopOrder(['PACK-BETA'], 42);
    $events->dispatch('sCommerce.BeforeOrderCreate', [['order' => $order, 'data' => ['paywall_withdrawal_waiver' => true]]]);
    // sCommerce.OrderCreated hands listeners a detached copy of the stored row.
    $stored = (new PwShopOrder())->newFromBuilder(['id' => 1001, 'user_id' => 42, 'meta' => json_encode($order->meta)]);

    $events->dispatch('sCommerce.OrderCreated', [['orderId' => 1001, 'order' => $stored]]);
    $events->dispatch('sCommerce.OrderCreated', [['orderId' => 1001, 'order' => $stored]]);
    $events->dispatch('sCommerce.OrderCreated', [['orderId' => 1002, 'order' => (new PwShopOrder())->newFromBuilder(['id' => 1002, 'meta' => '{"x":1}'])]]);
    $events->dispatch('sCommerce.OrderCreated', [['orderId' => 1003, 'order' => (new PwShopOrder())->newFromBuilder(['id' => 1003, 'meta' => '{"apaywall":{"withdrawal":{"accepted_at":"not a time"}}}'])]]);

    $saved = PwState::$app->make(Consents::class)->forOrder('scommerce', '1001');

    expect(DB::table('paywall_withdrawal_consents')->count())->toBe(1)
        ->and($saved['user_id'])->toBe(42)
        ->and($saved['text_version'])->toBe('v3')
        ->and($saved['period_days'])->toBe(14)
        ->and($saved['skus'])->toBe(['PACK-BETA'])
        ->and($saved['accepted_at'])->toMatch('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/')
        ->and(PwState::$site->warnings)->toHaveCount(1)
        ->and(PwState::$site->warnings[0])->toContain('could not be copied');
});

it('renders the waiver checkbox with the configured period and field', function () {
    pwShop(pwLevelSets()['two levels'][0], ['withdrawal' => ['period_days' => 21, 'field' => 'digital_waiver']]);

    expect(PwState::$app->make(WaiverField::class)->render())
        ->toBe('<label class="paywall-withdrawal"><input type="checkbox" name="digital_waiver" value="1" required> I want access to the digital content right away and acknowledge that I thereby lose my 21-day right of withdrawal.</label>');
});
