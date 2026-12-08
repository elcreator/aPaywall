<?php

use Elcreator\aFina\Commerce\NotFoundException;
use Elcreator\aFina\Commerce\OrderLine;
use Elcreator\aFina\Commerce\OrderProviderInterface;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Delivery\PermanentIntegrationException;
use Elcreator\aFina\Delivery\RetryableIntegrationException;
use Elcreator\aFina\Events\EventRecord;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Finance\Data\ExecutionContext;
use Elcreator\aFina\Finance\Events\PaymentCaptured;
use Elcreator\aFina\Finance\Events\PaymentRefunded;
use Elcreator\aFina\Minimisation\Minimiser;
use Elcreator\aPaywall\Credits\Credits;
use Elcreator\aPaywall\Integration\Afina\AllowanceSubscriber;
use Elcreator\aPaywall\Integration\Afina\EntitlementSubscriber;
use Elcreator\aPaywall\Purchases\Entitlements;
use Elcreator\aPaywall\aPaywallServiceProvider;
use Illuminate\Support\Facades\DB;

const PW_GRANTS = 'apaywall/live/entitlements.v1';
const PW_CREDITS = 'apaywall/live/credits.v1';

beforeEach(function () {
    if (APAYWALL_AFINA_PATH === '') {
        $this->markTestSkipped('aFina source not found: set AFINA_PATH_TEST.');
    }
});

// Declared only with aFina present: the interface is aFina's.
if (APAYWALL_AFINA_PATH !== '') {
    final class PwFakeShop implements OrderProviderInterface
    {
        /** @var array<string, OrderSnapshot> */
        public array $orders = [];

        public ?Throwable $failure = null;

        public function get(string $localId): OrderSnapshot
        {
            if ($this->failure !== null) {
                throw $this->failure;
            }

            return $this->orders[$localId] ?? throw new NotFoundException("No order {$localId}.");
        }
    }
}

/** pwShop() plus a fake shop and the aFina consumers registered the way the provider does it. */
function pwAfina(array $settings = []): PwFakeShop
{
    pwShop(pwLevelSets()['five levels'][0], $settings);
    PwState::$app->singleton(SubscriptionRegistry::class);
    aPaywallServiceProvider::subscribe(PwState::$app);
    // aFina's delivery worker resolves the registry before it reads the minimisation policy.
    PwState::$app->make(SubscriptionRegistry::class);
    $shop = new PwFakeShop();
    PwState::$app->instance(OrderProviderInterface::class, $shop);

    return $shop;
}

/** @param list<string> $skus */
function pwSnapshot(PwFakeShop $shop, ?int $userId, array $skus, int $paymentStatus = 3, string $id = '501', int $status = 2, string $environment = 'live'): OrderSnapshot
{
    $lines = array_map(static function (string $sku): OrderLine {
        $unit = new Money(900, 'EUR');

        return new OrderLine('1:0:' . $sku, 1, 0, $sku, $sku, 'Product ' . $sku, '1', $unit, $unit, false, false);
    }, $skus);

    return $shop->orders[$id] = new OrderSnapshot('scommerce', $id, null, 1, $environment, $userId === null ? null : (string) $userId,
        $userId === null ? 'guest_demo' : null, [], [], $status, $paymentStatus, '2026-12-08T10:00:00.000Z', '2026-12-08T10:00:00.000Z',
        'EUR', new Money(900 * count($skus), 'EUR'), $lines, false);
}

function pwPayment(string $type, string $orderId = '501', string $environment = 'live', string $source = 'scommerce'): IntegrationEvent
{
    $payment = (object) [
        'uuid' => '0192a4f0-7c1e-7d3a-9b1e-' . substr(hash('sha256', $orderId . $environment), 0, 12),
        'order_local_id' => $orderId,
        'commerce_source' => $source,
        'connection_id' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e99',
        'provider' => 'mock',
        'account_key' => 'acct_demo',
        'ledger_kind' => 'final',
    ];
    $transaction = (object) [
        'fact_id' => '0192a4f0-7c1e-7d3a-9b1e-' . substr(hash('sha256', $type . $orderId . $environment), 0, 12),
        'uuid' => '0192a4f0-7c1e-7d3a-9b1e-' . substr(hash('sha256', 'tx' . $type . $orderId), 0, 12),
        'provider_fact_id' => 'pi_demo_' . $type,
        'amount_minor' => 900,
        'currency' => 'EUR',
        'method_code' => 'card',
        'parent_fact_id' => '0192a4f0-7c1e-7d3a-9b1e-' . substr(hash('sha256', PaymentCaptured::TYPE . $orderId . $environment), 0, 12),
        'parent_provider_ref' => 'pi_demo_capture',
        'refund_id' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e10',
        'reason' => 'requested_by_customer',
    ];
    $context = new ExecutionContext($environment, $payment->connection_id, 'acct_demo', '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e02', 'user-7');

    return $type === PaymentRefunded::TYPE
        ? PaymentRefunded::event($payment, $transaction, $context, IntegrationEvent::newId(), '2026-12-08T11:00:00.000Z', '2026-12-08T11:00:00.100Z')
        : PaymentCaptured::event($payment, $transaction, $context, IntegrationEvent::newId(), '2026-12-08T10:05:00.000Z', '2026-12-08T10:05:00.100Z');
}

function pwOrderEvent(OrderSnapshot $order): IntegrationEvent
{
    return new IntegrationEvent(IntegrationEvent::newId(), 'OrderUpdated', 1, 'scommerce', 'order', $order->localId, null,
        '2026-12-08T10:06:00.000Z', '2026-12-08T10:06:00.000Z', IntegrationEvent::newId(), null, $order->toArray());
}

function pwAllowanceEvent(array $payload, int $version = 1): IntegrationEvent
{
    return new IntegrationEvent(IntegrationEvent::newId(), 'AllowanceGranted', $version, 'afinasubscriptions', 'subscription', 'sub_1', null,
        '2026-12-08T10:06:00.000Z', '2026-12-08T10:06:00.000Z', IntegrationEvent::newId(), null, $payload);
}

/** Delivers an event the way `afina:deliver` does: through the consumer's minimisation policy as installed. */
function pwDeliver(IntegrationEvent $event, string $consumerId = PW_GRANTS): DeliveryOutcome
{
    $minimiser = Minimiser::fromConfig((array) PwState::$app['config']->get('cms.settings.aFina.minimisation', []));
    $view = $minimiser->project(EventRecord::forEvent($event, 1, 'eu', 1), $consumerId)->event;

    return PwState::$app->make(SubscriptionRegistry::class)->subscriber($consumerId)->handle($view);
}

it('subscribes a grants and a credits consumer per configured environment, with their policies', function () {
    pwAfina(['orders' => ['environments' => ['live', 'test']]]);
    $registry = PwState::$app->make(SubscriptionRegistry::class);
    $recipients = PwState::$app['config']->get('cms.settings.aFina.minimisation.recipients');

    expect($registry->subscriber(PW_GRANTS))->toBeInstanceOf(EntitlementSubscriber::class)
        ->and($registry->subscriber('apaywall/test/entitlements.v1'))->toBeInstanceOf(EntitlementSubscriber::class)
        ->and($registry->subscriber(PW_CREDITS))->toBeInstanceOf(AllowanceSubscriber::class)
        ->and($registry->environment('apaywall/test/credits.v1'))->toBe('test')
        ->and($registry->subscriber(PW_GRANTS)->eventTypes())->toBe(['PaymentCaptured', 'PaymentRefunded', 'OrderCreated', 'OrderUpdated'])
        ->and($recipients[PW_GRANTS])->toBe(EntitlementSubscriber::MINIMISATION)
        ->and(array_keys($recipients))->toHaveCount(4);
});

it('grants on the capture of a paid order, once, and revokes on its refund (scenarios 11 and 14)', function () {
    $shop = pwAfina();
    $buyer = pwUser();
    pwSnapshot($shop, $buyer, ['PACK-ALPHA', 'GIFT-25']);
    $capture = pwPayment(PaymentCaptured::TYPE);

    expect(pwDeliver($capture)->receipt)->toBe(['granted' => 1, 'existing' => 0, 'revoked' => 0])
        ->and(pwDeliver($capture)->receipt)->toBe(['granted' => 0, 'existing' => 1, 'revoked' => 0])
        ->and(PwState::$app->make(Entitlements::class)->has($buyer, 'PACK-ALPHA'))->toBeTrue();

    // The shop still says paid: the refund event alone takes the right back.
    $refund = pwPayment(PaymentRefunded::TYPE);
    expect(pwDeliver($refund)->receipt)->toBe(['granted' => 0, 'existing' => 0, 'revoked' => 1])
        ->and(pwDeliver($refund)->receipt)->toBe(['skipped' => 'nothing_to_revoke'])
        ->and(pwDeliver($capture)->receipt)->toBe(['skipped' => 'revoked_earlier'])
        ->and(PwState::$app->make(Entitlements::class)->has($buyer, 'PACK-ALPHA'))->toBeFalse();
});

it('waits on a partial payment and grants when the order event reports it paid', function () {
    $shop = pwAfina();
    $buyer = pwUser();
    pwSnapshot($shop, $buyer, ['COURSE-X'], paymentStatus: 2);

    expect(pwDeliver(pwPayment(PaymentCaptured::TYPE))->receipt)->toBe(['skipped' => 'awaiting_full_payment']);

    $paid = pwSnapshot($shop, $buyer, ['COURSE-X']);
    expect(pwDeliver(pwOrderEvent($paid))->receipt)->toBe(['granted' => 1, 'existing' => 0, 'revoked' => 0])
        ->and(pwGroupsOf($buyer))->toBe(['Course X readers']);

    $cancelled = pwSnapshot($shop, $buyer, ['COURSE-X'], status: 9);
    expect(pwDeliver(pwOrderEvent($cancelled))->receipt)->toBe(['granted' => 0, 'existing' => 0, 'revoked' => 1])
        ->and(pwGroupsOf($buyer))->toBe([]);
});

it('revokes the rights of an order the shop no longer has', function () {
    $shop = pwAfina();
    $buyer = pwUser();
    $order = pwSnapshot($shop, $buyer, ['PACK-ALPHA']);
    pwDeliver(pwPayment(PaymentCaptured::TYPE));
    unset($shop->orders['501']);

    expect(pwDeliver(pwOrderEvent($order))->receipt)->toBe(['granted' => 0, 'existing' => 0, 'revoked' => 1]);
});

it('skips other sources, environments, guests and orders without products', function () {
    $shop = pwAfina();
    pwSnapshot($shop, null, ['PACK-ALPHA'], id: '700');
    pwSnapshot($shop, pwUser(), ['SHIRT'], id: '701');

    expect(pwDeliver(pwPayment(PaymentCaptured::TYPE, '700'))->receipt)->toBe(['skipped' => 'guest_order'])
        ->and(pwDeliver(pwPayment(PaymentCaptured::TYPE, '701'))->receipt)->toBe(['skipped' => 'no_products'])
        ->and(pwDeliver(pwPayment(PaymentCaptured::TYPE, '700', source: 'woo'))->receipt)->toBe(['skipped' => 'no_order'])
        ->and(pwDeliver(pwPayment(PaymentCaptured::TYPE, '700', 'test'))->receipt)->toBe(['skipped' => 'other_environment'])
        ->and(DB::table('paywall_entitlements')->count())->toBe(0);

    $foreign = new IntegrationEvent(IntegrationEvent::newId(), 'OrderUpdated', 1, 'woo', 'order', '700', null,
        '2026-12-08T10:06:00.000Z', '2026-12-08T10:06:00.000Z', IntegrationEvent::newId(), null, ['source' => 'woo', 'local_id' => '700', 'payment_status' => 3]);
    expect(pwDeliver($foreign)->receipt)->toBe(['skipped' => 'other_source']);
});

it('fails loudly where redelivery can help and retries a shop that cannot be read', function () {
    $shop = pwAfina();
    $buyer = pwUser();

    // An operator policy that drops the order link.
    $recipients = PwState::$app['config']->get('cms.settings.aFina.minimisation.recipients');
    $recipients[PW_GRANTS] = ['mode' => 'allowlist', 'allow' => ['/environment'], 'mask' => []];
    PwState::$app['config']->set('cms.settings.aFina.minimisation.recipients', $recipients);
    expect(fn () => pwDeliver(pwPayment(PaymentCaptured::TYPE)))->toThrow(PermanentIntegrationException::class, 'MINIMISATION_POLICY_MISSING');
    $recipients[PW_GRANTS] = EntitlementSubscriber::MINIMISATION;
    PwState::$app['config']->set('cms.settings.aFina.minimisation.recipients', $recipients);

    $shop->failure = new RuntimeException('database gone');
    expect(fn () => pwDeliver(pwPayment(PaymentCaptured::TYPE)))->toThrow(RetryableIntegrationException::class, 'is retried');
    $shop->failure = null;

    pwSnapshot($shop, $buyer, ['PACK-ALPHA'], environment: 'test');
    expect(fn () => pwDeliver(pwPayment(PaymentCaptured::TYPE)))->toThrow(PermanentIntegrationException::class, 'is a test order');

    pwSnapshot($shop, $buyer, ['COURSE-X']);
    DB::table('membergroup_names')->where('name', 'Course X readers')->delete();
    expect(fn () => pwDeliver(pwPayment(PaymentCaptured::TYPE)))->toThrow(PermanentIntegrationException::class, 'Course X readers');

    PwState::$app->offsetUnset(OrderProviderInterface::class);
    expect(fn () => pwDeliver(pwPayment(PaymentCaptured::TYPE)))->toThrow(PermanentIntegrationException::class, 'No order source is available');
});

it('adds download credits from AllowanceGranted once (scenarios 12 and 19)', function () {
    pwAfina();
    $user = pwUser();
    $event = pwAllowanceEvent(pwAllowance($user, ['quantity' => 12]));

    expect(pwDeliver($event, PW_CREDITS)->receipt)->toBe(['granted' => 12])
        ->and(pwDeliver(pwAllowanceEvent(pwAllowance($user, ['quantity' => 12])), PW_CREDITS)->receipt)->toBe(['existing' => 1])
        ->and(PwState::$app->make(Credits::class)->balance($user))->toBe(12)
        ->and(pwDeliver(pwAllowanceEvent(pwAllowance($user, ['allowance_id' => 'x:seats', 'allowance' => 'seats'])), PW_CREDITS)->receipt)->toBe(['skipped' => 'other_allowance'])
        ->and(pwDeliver(pwAllowanceEvent(pwAllowance($user, ['environment' => 'test'])), PW_CREDITS)->receipt)->toBe(['skipped' => 'other_environment'])
        ->and(fn () => pwDeliver(pwAllowanceEvent(pwAllowance($user, ['quantity' => 0])), PW_CREDITS))->toThrow(PermanentIntegrationException::class, '/quantity')
        ->and(fn () => pwDeliver(pwAllowanceEvent(pwAllowance($user), 2), PW_CREDITS))->toThrow(PermanentIntegrationException::class, 'schema version 2');
});

it('refuses an AllowanceGranted without an environment instead of skipping it', function () {
    pwAfina();
    $user = pwUser();
    $payload = pwAllowance($user);
    unset($payload['environment']);

    try {
        pwDeliver(pwAllowanceEvent($payload), PW_CREDITS);
        $this->fail('No refusal.');
    } catch (PermanentIntegrationException $e) {
        expect($e->getMessage())->toContain('/environment must be live or test')
            ->and($e->getMessage())->toContain('contract v1');
    }

    // Broken payloads of the other environment or another allowance kind are refused too, never acknowledged.
    expect(fn () => pwDeliver(pwAllowanceEvent(pwAllowance($user, ['environment' => 'staging'])), PW_CREDITS))->toThrow(PermanentIntegrationException::class, '/environment')
        ->and(fn () => pwDeliver(pwAllowanceEvent(pwAllowance($user, ['environment' => 'test', 'quantity' => 0])), PW_CREDITS))->toThrow(PermanentIntegrationException::class, '/quantity')
        ->and(fn () => pwDeliver(pwAllowanceEvent(pwAllowance($user, ['allowance' => 'seats', 'local_user_id' => 'x'])), PW_CREDITS))->toThrow(PermanentIntegrationException::class, '/local_user_id')
        ->and(PwState::$app->make(Credits::class)->balance($user))->toBe(0);
});
