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
    expect($rules)->toBe(['paywall_withdrawal_waiver' => ['sometimes', 'accepted']]);

    // setOrderData() sends partial data without products: the field stays known, so its value is kept.
    $rules = [];
    $events->dispatch('sCommerce.CheckoutValidationRules', [['data' => ['paywall_withdrawal_waiver' => '1'], 'rules' => &$rules]]);
    expect($rules)->toBe(['paywall_withdrawal_waiver' => ['sometimes', 'accepted']]);
});

/**
 * Runs sCommerce's checkout validation with the rules the guard leaves, through the real Laravel validator.
 *
 * @return array<string, list<string>> errors by field
 */
function pwCheckoutErrors(array $data, string $context = 'default'): array
{
    // As sCommerce builds them before plugins: lines are validated, rules without a field in the data are not ours.
    $rules = ['products' => ['array'], 'products.*.quantity' => ['required', 'integer', 'min:1']];
    PwState::$app['events']->dispatch('sCommerce.CheckoutValidationRules', [['data' => $data, 'rules' => &$rules, 'context' => $context]]);

    return pwValidator($data, $rules)->errors()->toArray();
}

function pwValidator(array $data, array $rules): Illuminate\Validation\Validator
{
    return (new Illuminate\Validation\Factory(new Illuminate\Translation\Translator(new Illuminate\Translation\ArrayLoader(), 'en')))->make($data, $rules);
}

it('lets an order without catalog products through the checkout validation without the waiver', function () {
    pwShop(pwLevelSets()['two levels'][0]);
    pwShopEvents();
    $plain = ['products' => [['sku' => 'SHIRT', 'product_sku' => 'SHIRT', 'quantity' => 1]]];

    expect(pwCheckoutErrors($plain))->toBe([])
        // The box is shown, unrequired, when the cart cannot be read: ticked it is still fine.
        ->and(pwCheckoutErrors($plain + ['paywall_withdrawal_waiver' => '1']))->toBe([])
        ->and(pwCheckoutErrors(['products' => []]))->toBe([])
        ->and(pwCheckoutErrors([]))->toBe([]);
});

it('requires the waiver in the checkout validation of an order with a catalog product', function () {
    pwShop(pwLevelSets()['two levels'][0]);
    pwShopEvents();
    $digital = ['products' => [['sku' => 'SHIRT', 'quantity' => 1], ['sku' => 'pack-alpha', 'quantity' => 1]]];

    expect(pwCheckoutErrors($digital))->toHaveKey('paywall_withdrawal_waiver')
        ->and(pwCheckoutErrors($digital + ['paywall_withdrawal_waiver' => 'no']))->toHaveKey('paywall_withdrawal_waiver')
        ->and(pwCheckoutErrors($digital + ['paywall_withdrawal_waiver' => '']))->toHaveKey('paywall_withdrawal_waiver')
        ->and(pwCheckoutErrors($digital + ['paywall_withdrawal_waiver' => '1']))->toBe([])
        ->and(pwCheckoutErrors($digital + ['paywall_withdrawal_waiver' => 'on']))->toBe([]);
});

it('validates quick orders the same way, with or without their prepared line', function () {
    pwShop(pwLevelSets()['two levels'][0]);
    pwShopEvents();
    PwState::$app->instance('sCart', new PwFakeCart([], [7 => [['sku' => 'PACK-BETA', 'product_sku' => 'PACK-BETA']], 8 => [['sku' => 'SHIRT', 'product_sku' => 'SHIRT']]]));

    // sCommerce validates a quick order with its prepared line in `products`.
    $beta = ['productId' => '7', 'products' => [['sku' => 'PACK-BETA', 'quantity' => 1]]];
    $shirt = ['productId' => '8', 'products' => [['sku' => 'SHIRT', 'quantity' => 1]]];
    expect(pwCheckoutErrors($shirt, 'quick'))->toBe([])
        ->and(pwCheckoutErrors($beta, 'quick'))->toHaveKey('paywall_withdrawal_waiver')
        ->and(pwCheckoutErrors($beta + ['paywall_withdrawal_waiver' => '1'], 'quick'))->toBe([]);

    // Without it, the product is read as sCommerce will build its line.
    expect(pwCheckoutErrors(['productId' => 8], 'quick'))->toBe([])
        ->and(pwCheckoutErrors(['productId' => '7'], 'quick'))->toHaveKey('paywall_withdrawal_waiver')
        ->and(pwCheckoutErrors(['productId' => '7', 'paywall_withdrawal_waiver' => 'yes'], 'quick'))->toBe([]);
});

it('keeps a ticked waiver that setOrderData() validates without the order lines', function () {
    pwShop(pwLevelSets()['two levels'][0]);
    // setOrderData() validates only the rules of the fields it is sent and keeps only the validated ones.
    $data = ['comment' => 'Leave it at the door', 'paywall_withdrawal_waiver' => '1'];
    $rules = [];
    pwShopEvents()->dispatch('sCommerce.CheckoutValidationRules', [['data' => $data, 'rules' => &$rules]]);
    $validator = pwValidator($data, array_intersect_key($rules, Illuminate\Support\Arr::dot($data)));

    expect($validator->validated())->toBe(['paywall_withdrawal_waiver' => '1']);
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

    // The same order id from a test checkout is a consent of its own.
    $events->dispatch('sCommerce.OrderCreated', [['orderId' => 1001, 'order' => $stored, 'environment' => 'test']]);

    $saved = PwState::$app->make(Consents::class)->forOrder('scommerce', '1001');

    expect(DB::table('paywall_withdrawal_consents')->count())->toBe(2)
        ->and(PwState::$app->make(Consents::class)->forOrder('scommerce', '1001', 'test')['text_version'])->toBe('v3')
        ->and(PwState::$app->make(Consents::class)->forOrder('scommerce', '1002', 'test'))->toBeNull()
        ->and($saved['user_id'])->toBe(42)
        ->and($saved['text_version'])->toBe('v3')
        ->and($saved['period_days'])->toBe(14)
        ->and($saved['skus'])->toBe(['PACK-BETA'])
        ->and($saved['accepted_at'])->toMatch('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/')
        ->and(PwState::$site->warnings)->toHaveCount(1)
        ->and(PwState::$site->warnings[0])->toContain('could not be copied');
});

final class PwFakeCart
{
    /**
     * @param list<array<string, mixed>> $items the cart
     * @param array<int, list<array<string, mixed>>> $products lines of a quick order, by product id
     */
    public function __construct(public array $items, public array $products = [])
    {
    }

    public function getMiniCart(): array
    {
        return ['items' => $this->items];
    }

    public function getCartFor(array $cartData): array
    {
        return ['items' => $this->products[(int) array_key_first($cartData)] ?? []];
    }
}

it('shows the waiver checkbox, required, only for a cart with digital content', function () {
    pwShop(pwLevelSets()['two levels'][0], ['withdrawal' => ['period_days' => 21, 'field' => 'digital_waiver']]);
    $field = PwState::$app->make(WaiverField::class);
    $label = 'I want access to the digital content right away and acknowledge that I thereby lose my 21-day right of withdrawal.';

    // No cart to look at: shown, not required; the order check decides.
    expect($field->render())->toBe('<label class="paywall-withdrawal"><input type="checkbox" name="digital_waiver" value="1"> ' . $label . '</label>');

    PwState::$app->instance('sCart', new PwFakeCart([['sku' => 'SHIRT'], ['sku' => 'GIFT-25']]));
    expect($field->render())->toBe('');

    PwState::$app->instance('sCart', new PwFakeCart([['sku' => 'SHIRT'], ['product_sku' => 'pack-beta']]));
    expect($field->render())->toBe('<label class="paywall-withdrawal"><input type="checkbox" name="digital_waiver" value="1" required> ' . $label . '</label>')
        ->and(PwState::$headers)->toContain('Vary: Cookie');

    PwState::$site->buildingPageCache = true;
    expect($field->render())->toBe('')
        ->and(PwState::$site->warnings[0])->toContain('[[aPaywallWithdrawal]] was called cached');
});

it('keeps a broken products configuration away from shoppers', function () {
    pwShop(pwLevelSets()['two levels'][0], ['products' => ['PACK-A' => ['files' => ['zip' => '../x.zip']]]]);
    $events = pwShopEvents();
    $rules = [];

    // Carts keep working through the rules; the order cannot be told apart, so it is refused without details.
    $events->dispatch('sCommerce.CheckoutValidationRules', [['data' => ['products' => [['sku' => 'SHIRT']]], 'rules' => &$rules]]);
    expect($rules)->toBe(['paywall_withdrawal_waiver' => ['sometimes', 'accepted']]);

    try {
        $events->dispatch('sCommerce.BeforeOrderCreate', [['order' => pwShopOrder(['SHIRT']), 'data' => []]]);
        $this->fail('No refusal.');
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->toBe('This order cannot be placed right now. Please try again later.');
    }

    expect(PwState::$site->warnings)->toHaveCount(2)
        ->and(PwState::$site->warnings[1])->toContain('must be relative');
});

it('revokes the rights of an order sCommerce reports cancelled or deleted', function () {
    pwShop(pwLevelSets()['two levels'][0]);
    $events = pwShopEvents();
    $buyer = pwUser();
    $reconciler = PwState::$app->make(Elcreator\aPaywall\Purchases\PurchaseReconciler::class);
    $entitlements = PwState::$app->make(Elcreator\aPaywall\Purchases\Entitlements::class);
    $reconciler->apply(pwOrder($buyer, ['PACK-ALPHA'], id: '801'));
    $reconciler->apply(pwOrder($buyer, ['PACK-BETA'], id: '802'));

    $events->dispatch('sCommerce.OrderCancelled', [['orderId' => 801, 'environment' => 'live']]);
    $events->dispatch('sCommerce.OrderDeleted', [['orderId' => 802]]);
    $events->dispatch('sCommerce.OrderDeleted', [['orderId' => 0]]);

    expect($entitlements->has($buyer, 'PACK-ALPHA'))->toBeFalse()
        ->and($entitlements->has($buyer, 'PACK-BETA'))->toBeFalse()
        ->and(DB::table('paywall_orders')->where('order_id', '801')->value('reason'))->toBe('cancelled')
        ->and(DB::table('paywall_orders')->where('order_id', '802')->value('reason'))->toBe('deleted')
        ->and($reconciler->apply(pwOrder($buyer, ['PACK-ALPHA'], id: '801'))->receipt())->toBe(['skipped' => 'revoked_earlier']);

    // Without the environment sCommerce names, both are revoked: the safe side.
    pwShop(pwLevelSets()['two levels'][0], ['orders' => ['environments' => ['live', 'test']]]);
    $events = pwShopEvents();
    $tester = pwUser();
    PwState::$app->make(Elcreator\aPaywall\Purchases\PurchaseReconciler::class)->apply(pwOrder($tester, ['PACK-ALPHA'], id: '804', environment: 'test'));
    PwState::$app->make(Elcreator\aPaywall\Purchases\PurchaseReconciler::class)->apply(pwOrder($tester, ['PACK-BETA'], id: '805', environment: 'test'));
    $events->dispatch('sCommerce.OrderCancelled', [['orderId' => 804, 'environment' => 'live']]);
    $events->dispatch('sCommerce.OrderCancelled', [['orderId' => 805]]);
    expect(PwState::$app->make(Elcreator\aPaywall\Purchases\Entitlements::class)->has($tester, 'PACK-ALPHA'))->toBeTrue()
        ->and(PwState::$app->make(Elcreator\aPaywall\Purchases\Entitlements::class)->has($tester, 'PACK-BETA'))->toBeFalse();

    // A failure is logged, never thrown into the shop's committed change.
    Illuminate\Support\Facades\Schema::drop('paywall_orders');
    $events->dispatch('sCommerce.OrderCancelled', [['orderId' => 803]]);
    expect(PwState::$site->warnings[0])->toContain('rights of order 803 could not be revoked');
});

it('asks for the waiver on a quick order of a digital product with an empty cart', function () {
    pwShop(pwLevelSets()['two levels'][0]);
    $events = pwShopEvents();
    $field = PwState::$app->make(WaiverField::class);
    $snippet = aPaywallServiceProvider::snippets(PwState::$app)['aPaywallWithdrawal'];
    // Product 7 is the Beta pack, product 8 a shirt; the cart is empty.
    PwState::$app->instance('sCart', new PwFakeCart([], [7 => [['sku' => 'PACK-BETA', 'product_sku' => 'PACK-BETA']], 8 => [['sku' => 'SHIRT', 'product_sku' => 'SHIRT']]]));

    expect($field->render())->toBe('');

    $_GET = ['productId' => '7'];
    expect($field->render())->toContain(' required>');
    $_GET = ['productId' => '8'];
    expect($field->render())->toBe('');
    $_GET = [];
    expect($snippet(['product' => '7']))->toContain(' required>')
        ->and($snippet(['product' => '8']))->toBe('')
        ->and($snippet(['product' => '99']))->toBe('');

    // The validation and the order check use the same product.
    $rules = [];
    $events->dispatch('sCommerce.CheckoutValidationRules', [['data' => ['productId' => '7', 'email' => 'a@example.test'], 'rules' => &$rules, 'context' => 'quick']]);
    expect($rules)->toBe(['paywall_withdrawal_waiver' => ['required', 'accepted']]);
    $rules = [];
    $events->dispatch('sCommerce.CheckoutValidationRules', [['data' => ['productId' => 8], 'rules' => &$rules, 'context' => 'quick']]);
    expect($rules)->toBe(['paywall_withdrawal_waiver' => ['sometimes', 'accepted']]);

    expect(fn () => $events->dispatch('sCommerce.BeforeOrderCreate', [['order' => pwShopOrder(['PACK-BETA']), 'data' => ['productId' => '7'], 'source' => 'storefront_quick']]))
        ->toThrow(InvalidArgumentException::class, 'right of withdrawal');
    $events->dispatch('sCommerce.BeforeOrderCreate', [['order' => pwShopOrder(['SHIRT']), 'data' => ['productId' => '8'], 'source' => 'storefront_quick']]);

    // Without sCommerce's cart service nothing can be told: shown, not required.
    PwState::$app->offsetUnset('sCart');
    $_GET = ['productId' => '7'];
    expect($field->render())->toBe('<label class="paywall-withdrawal"><input type="checkbox" name="paywall_withdrawal_waiver" value="1"> I want access to the digital content right away and acknowledge that I thereby lose my 14-day right of withdrawal.</label>');
    $_GET = [];
});

