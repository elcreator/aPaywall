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
use Elcreator\aPaywall\Credits\AllowanceContract;
use Elcreator\aPaywall\Credits\Credits;
use Elcreator\aPaywall\Integration\Afina\AllowanceSubscriber;
use Elcreator\aPaywall\Integration\Afina\EntitlementSubscriber;
use Elcreator\aPaywall\Integration\Afina\MembershipSubscriber;
use Elcreator\aPaywall\Subscriptions\LevelGrants;
use Elcreator\aPaywall\Subscriptions\LevelMap;
use Elcreator\aPaywall\Subscriptions\MembershipContract;
use Elcreator\aPaywall\Purchases\Entitlements;
use Elcreator\aPaywall\aPaywallServiceProvider;
use Illuminate\Support\Facades\DB;

const PW_GRANTS = 'apaywall/live/entitlements.v1';
const PW_CREDITS = 'apaywall/live/credits.v1';
const PW_MEMBERSHIP = 'apaywall/live/membership.v1';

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
        ->and($registry->subscriber(PW_MEMBERSHIP))->toBeInstanceOf(MembershipSubscriber::class)
        ->and($registry->environment('apaywall/test/membership.v1'))->toBe('test')
        ->and($recipients[PW_MEMBERSHIP])->toBe(MembershipContract::MINIMISATION)
        ->and(array_keys($recipients))->toHaveCount(6);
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

/** A MembershipLevelChanged event as aFinaSubscriptions' MembershipContract::event() builds it. */
function pwMembershipEvent(array $payload, int $version = 1, string $source = 'afinasubscriptions'): IntegrationEvent
{
    return new IntegrationEvent(IntegrationEvent::newId(), 'MembershipLevelChanged', $version, $source, 'member',
        ($payload['environment'] ?? 'live') . ':' . ($payload['local_user_id'] ?? '0'), null, $at = (string) ($payload['changed_at'] ?? '2026-12-10T10:00:00.000Z'),
        max($at, '2026-12-10T10:00:00.100Z'), IntegrationEvent::newId(), null, $payload);
}

it('gives and takes the level of a membership through the installed policy, in revision order (scenarios 5, 8)', function () {
    pwAfina();
    $user = pwUser();

    expect(pwDeliver(pwMembershipEvent(pwMembership($user, 1, 'plus', ['previous_level' => 'basic', 'plan_code' => 'plus-monthly'])), PW_MEMBERSHIP)->receipt)
        ->toBe(['result' => 'applied', 'revision' => 1, 'level' => 'plus'])
        ->and(pwGroupsOf($user))->toBe(['Plus readers'])
        ->and(pwRevision($user))->toBe(1)
        // The plan code passed the minimisation policy.
        ->and(PwState::$app->make(LevelGrants::class)->sources($user)[0]['plan_code'])->toBe('plus-monthly');

    $late = pwMembershipEvent(pwMembership($user, 3, null, ['reason' => 'grace_expired']));
    expect(pwDeliver($late, PW_MEMBERSHIP)->receipt)->toBe(['result' => 'applied', 'revision' => 3, 'level' => ''])
        ->and(pwDeliver(pwMembershipEvent(pwMembership($user, 2, 'plus', ['past_due' => true, 'reason' => 'past_due'])), PW_MEMBERSHIP)->receipt)
        ->toBe(['result' => 'stale', 'revision' => 2])
        ->and(pwDeliver($late, PW_MEMBERSHIP)->receipt['result'])->toBe('existing')
        ->and(pwGroupsOf($user))->toBe([]);
});

it('maps a plan before its level, so a plan change within a level changes the rights', function () {
    pwAfina(['subscriptions' => ['from_plans' => ['studio-yearly' => 'enterprise'], 'from_levels' => ['studio' => 'team']]]);
    $user = pwUser();
    $other = pwUser();

    expect(pwDeliver(pwMembershipEvent(pwMembership($user, 1, 'studio', ['plan_code' => 'studio-monthly'])), PW_MEMBERSHIP)->receipt['level'])->toBe('team')
        ->and(pwDeliver(pwMembershipEvent(pwMembership($other, 1, 'studio', ['plan_code' => 'studio-yearly'])), PW_MEMBERSHIP)->receipt['level'])->toBe('enterprise')
        ->and(pwGroupsOf($user))->toBe(['Team readers'])
        ->and(pwGroupsOf($other))->toBe(['Enterprise readers']);

    // The same level, another plan: a new revision with reason plan_changed moves the user from team to enterprise.
    $change = pwMembership($user, 2, 'studio', ['plan_code' => 'studio-yearly', 'reason' => 'plan_changed']);
    expect(pwDeliver(pwMembershipEvent($change), PW_MEMBERSHIP)->receipt)->toBe(['result' => 'applied', 'revision' => 2, 'level' => 'enterprise'])
        ->and(pwGroupsOf($user))->toBe(['Enterprise readers'])
        ->and(PwState::$app->make(LevelGrants::class)->sources($user)[0]['plan_code'])->toBe('studio-yearly');
});

it('fails an unmapped level until it is mapped, without moving the revision', function () {
    pwAfina();
    $user = pwUser();
    $event = pwMembershipEvent(pwMembership($user, 1, 'platinum'));

    try {
        pwDeliver($event, PW_MEMBERSHIP);
        $this->fail('No refusal.');
    } catch (PermanentIntegrationException $e) {
        expect($e->getMessage())->toContain('"platinum"')
            ->and($e->remedy)->toContain('subscriptions.from_levels');
    }

    expect(DB::table(LevelGrants::SOURCES)->count())->toBe(0);

    PwState::$app['config']->set('cms.settings.aPaywall.subscriptions.from_levels', ['platinum' => 'enterprise']);
    PwState::$app->forgetInstance(LevelMap::class);

    expect(pwDeliver($event, PW_MEMBERSHIP)->receipt)->toBe(['result' => 'applied', 'revision' => 1, 'level' => 'enterprise']);
});

it('discards an obsolete membership whose level is no longer mapped instead of failing it', function () {
    pwAfina();
    $user = pwUser();
    pwDeliver(pwMembershipEvent(pwMembership($user, 2, 'plus')), PW_MEMBERSHIP);

    // The publisher's old level code is gone from the configuration; the state already moved past it.
    expect(pwDeliver(pwMembershipEvent(pwMembership($user, 1, 'platinum')), PW_MEMBERSHIP)->receipt)->toBe(['result' => 'stale', 'revision' => 1])
        ->and(pwDeliver(pwMembershipEvent(pwMembership($user, 2, 'platinum')), PW_MEMBERSHIP)->receipt)->toBe(['result' => 'existing', 'revision' => 2])
        ->and(fn () => pwDeliver(pwMembershipEvent(pwMembership($user, 3, 'platinum')), PW_MEMBERSHIP))->toThrow(PermanentIntegrationException::class, '"platinum"')
        ->and(pwGroupsOf($user))->toBe(['Plus readers']);
});

it('reports a stale revision, not an unmapped level, when a newer one lands between the checks', function () {
    pwAfina();
    $user = pwUser();
    $grants = PwState::$app->make(LevelGrants::class);
    $map = PwState::$app->make(LevelMap::class);
    // The map lookup of the older event runs after the newer revision was applied by a concurrent delivery.
    $subscriber = new MembershipSubscriber('live', fn () => $grants, function () use ($grants, $map, $user) {
        $grants->applySubscription(MembershipContract::change(pwMembership($user, 2, 'plus')), 'plus');

        return $map;
    });

    expect($subscriber->handle(pwMembershipEvent(pwMembership($user, 1, 'platinum')))->receipt)->toBe(['result' => 'stale', 'revision' => 1])
        ->and($grants->sources($user)[0]['revision'])->toBe(2);
});

it('refuses a membership that breaks the contract instead of skipping it', function () {
    pwAfina();
    $user = pwUser();
    $payload = pwMembership($user, 1, 'plus');
    unset($payload['revision']);

    expect(fn () => pwDeliver(pwMembershipEvent($payload), PW_MEMBERSHIP))->toThrow(PermanentIntegrationException::class, '/revision must be a positive integer')
        ->and(fn () => pwDeliver(pwMembershipEvent(pwMembership($user, 1, 'plus'), 2), PW_MEMBERSHIP))->toThrow(PermanentIntegrationException::class, 'schema version 2')
        ->and(fn () => pwDeliver(pwMembershipEvent(pwMembership($user, 1, 'plus', ['environment' => 'staging'])), PW_MEMBERSHIP))->toThrow(PermanentIntegrationException::class, '/environment')
        ->and(PwState::$app->make(SubscriptionRegistry::class)->subscriber(PW_MEMBERSHIP)
            ->handle(pwMembershipEvent(pwMembership($user, 1, 'plus', ['environment' => 'test'])))->receipt)->toBe(['skipped' => 'other_environment'])
        ->and(pwGroupsOf($user))->toBe([]);
});

it('fails a membership whose level group is missing, so a redelivery applies it', function () {
    pwAfina();
    $user = pwUser();
    DB::table('membergroup_names')->where('name', 'Pro readers')->delete();

    expect(fn () => pwDeliver(pwMembershipEvent(pwMembership($user, 1, 'pro')), PW_MEMBERSHIP))->toThrow(PermanentIntegrationException::class, 'Pro readers');
});

it('adds credits from an AllowanceGranted shaped as aFinaSubscriptions publishes it', function () {
    pwAfina();
    $user = pwUser();
    $payload = [
        'allowance_id' => 'afsub:0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e55:downloads',
        'environment' => 'live',
        'local_user_id' => (string) $user,
        'allowance' => 'downloads',
        'quantity' => 1,
        'period_start' => gmdate('Y-m-d\TH:i:s', time() - 86400) . '.000Z',
        'period_end' => gmdate('Y-m-d\TH:i:s', time() + 29 * 86400) . '.000Z',
        'subscription_id' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e01',
        'plan_ref' => 'plus-monthly',
    ];

    expect(pwDeliver(pwAllowanceEvent($payload), PW_CREDITS)->receipt)->toBe(['granted' => 1])
        // A second event with another id but the same allowance adds nothing.
        ->and(pwDeliver(pwAllowanceEvent($payload), PW_CREDITS)->receipt)->toBe(['existing' => 1])
        ->and(PwState::$app->make(Credits::class)->balance($user))->toBe(1);
});

it('takes memberships only from the configured publisher, whose revisions are one sequence', function () {
    pwAfina(['subscriptions' => ['source' => 'othersubs']]);
    $user = pwUser();

    expect(pwDeliver(pwMembershipEvent(pwMembership($user, 9, 'pro')), PW_MEMBERSHIP)->receipt)->toBe(['skipped' => 'other_source'])
        ->and(pwDeliver(pwMembershipEvent(pwMembership($user, 1, 'plus'), source: 'othersubs'), PW_MEMBERSHIP)->receipt['result'])->toBe('applied')
        ->and(pwGroupsOf($user))->toBe(['Plus readers']);
});

function pwRevocationEvent(array $payload): IntegrationEvent
{
    return new IntegrationEvent(IntegrationEvent::newId(), 'AllowanceRevoked', 1, 'afinasubscriptions', 'subscription', 'sub_1', null,
        '2026-12-11T10:06:00.000Z', '2026-12-11T10:06:00.000Z', IntegrationEvent::newId(), null, $payload);
}

function pwRevocation(int $userId, int $revision, int $revoke, array $overrides = []): array
{
    return $overrides + ['allowance_id' => 'in_1001:downloads', 'environment' => 'live', 'local_user_id' => (string) $userId, 'allowance' => 'downloads',
        'period_start' => '2026-12-01T00:00:00+00:00', 'period_end' => '2027-12-01T00:00:00+00:00', 'revoke' => $revoke, 'proposed' => $revoke,
        'actor' => 'manager:7', 'reason' => 'refund', 'revision' => $revision];
}

it('takes back unused credits on AllowanceRevoked through the installed policy, once per revision', function () {
    pwAfina();
    $user = pwUser();
    PwState::$app->make(Credits::class)->grant(AllowanceContract::grant(pwAllowance($user, ['quantity' => 3,
        'period_start' => gmdate('Y-m-d\TH:i:s\Z', time() - 86400), 'period_end' => gmdate('Y-m-d\TH:i:s\Z', time() + 86400 * 29)])));
    $event = pwRevocationEvent(pwRevocation($user, 1, 10));

    expect(PwState::$app->make(SubscriptionRegistry::class)->subscriber(PW_CREDITS)->eventTypes())->toBe(['AllowanceGranted', 'AllowanceRevoked'])
        ->and(pwDeliver($event, PW_CREDITS)->receipt)->toBe(['result' => 'revoked', 'asked' => 10, 'revoked' => 3])
        ->and(pwDeliver($event, PW_CREDITS)->receipt['result'])->toBe('existing')
        ->and(PwState::$app->make(Credits::class)->balance($user))->toBe(0)
        ->and(pwDeliver(pwRevocationEvent(pwRevocation($user, 1, 1, ['allowance' => 'other'])), PW_CREDITS)->receipt)->toBe(['skipped' => 'other_allowance']);
});

it('keeps an AllowanceRevoked that came before its grant and applies it once, when the grant arrives', function () {
    pwAfina();
    $user = pwUser();
    $window = ['period_start' => gmdate('Y-m-d\TH:i:s\Z', time() - 86400), 'period_end' => gmdate('Y-m-d\TH:i:s\Z', time() + 86400 * 29)];
    $event = pwRevocationEvent(pwRevocation($user, 1, 2));

    // Delivered any number of times, it is acknowledged and held once.
    expect(pwDeliver($event, PW_CREDITS)->receipt)->toBe(['result' => 'pending', 'asked' => 2, 'revoked' => 0])
        ->and(pwDeliver($event, PW_CREDITS)->receipt['result'])->toBe('pending')
        ->and(DB::table('paywall_credit_pending_revocations')->count())->toBe(1)
        ->and(DB::table('paywall_credit_revocations')->count())->toBe(0)
        ->and(pwDeliver(pwAllowanceEvent(pwAllowance($user, ['quantity' => 3] + $window)), PW_CREDITS)->receipt)->toBe(['granted' => 3])
        ->and(PwState::$app->make(Credits::class)->balance($user))->toBe(1)
        ->and(DB::table('paywall_credit_pending_revocations')->count())->toBe(0)
        ->and(DB::table('paywall_credit_revocations')->count())->toBe(1)
        // A later delivery of the same revision takes nothing more.
        ->and(pwDeliver($event, PW_CREDITS)->receipt['result'])->toBe('existing')
        ->and(PwState::$app->make(Credits::class)->balance($user))->toBe(1);
});

it('applies a revocation whose grant lands between its check and its hold', function () {
    pwAfina();
    $user = pwUser();
    $window = ['period_start' => gmdate('Y-m-d\TH:i:s\Z', time() - 86400), 'period_end' => gmdate('Y-m-d\TH:i:s\Z', time() + 86400 * 29)];
    $grant = pwAllowanceEvent(pwAllowance($user, ['quantity' => 3] + $window));
    $armed = true;
    // The concurrent grant: inserted and its pending scan done right after the revocation found no grant.
    DB::listen(function ($query) use (&$armed, $grant): void {
        $sql = strtolower($query->sql);

        if ($armed && str_starts_with($sql, 'select') && str_contains($sql, 'paywall_credit_grants')) {
            $armed = false;
            pwDeliver($grant, PW_CREDITS);
        }
    });

    expect(pwDeliver(pwRevocationEvent(pwRevocation($user, 1, 2)), PW_CREDITS)->receipt)->toBe(['result' => 'revoked', 'asked' => 2, 'revoked' => 2])
        ->and($armed)->toBeFalse()
        ->and(PwState::$app->make(Credits::class)->balance($user))->toBe(1)
        ->and(DB::table('paywall_credit_pending_revocations')->count())->toBe(0)
        ->and(DB::table('paywall_credit_revocations')->count())->toBe(1);
});

it('serializes the grant and the revocation of one allowance on its lock', function () {
    pwAfina();
    $user = pwUser();
    $window = ['period_start' => gmdate('Y-m-d\TH:i:s\Z', time() - 86400), 'period_end' => gmdate('Y-m-d\TH:i:s\Z', time() + 86400 * 29)];
    $log = new ArrayObject();
    DB::listen(function ($query) use ($log): void {
        $sql = strtolower($query->sql);

        if (str_starts_with($sql, 'select') && str_contains($sql, 'paywall_locks')) {
            $log[] = 'lock:' . $query->bindings[0];
        } elseif (preg_match('/^(select|insert).*paywall_credit_(grants|pending_revocations)/', $sql, $m)) {
            $log[] = $m[1] . ':' . $m[2];
        }
    });

    pwDeliver(pwRevocationEvent(pwRevocation($user, 1, 2)), PW_CREDITS);
    pwDeliver(pwAllowanceEvent(pwAllowance($user, ['quantity' => 3] + $window)), PW_CREDITS);
    $locks = array_values(array_filter($log->getArrayCopy(), static fn (string $entry) => str_starts_with($entry, 'lock:allowance:')));

    expect($locks)->toHaveCount(2)
        ->and($locks[0])->toBe($locks[1])
        // The user's levels lock comes first, as an erasure takes it (Support\Locks).
        ->and($log[0])->toBe('lock:levels:' . $user)
        ->and($log[1])->toBe($locks[0])
        ->and($log[array_search('insert:grants', $log->getArrayCopy(), true) - 1])->toBe($locks[0]);
});

it('never takes the balance below zero from a revocation held before its grant', function () {
    pwAfina();
    $user = pwUser();
    $window = ['period_start' => gmdate('Y-m-d\TH:i:s\Z', time() - 86400), 'period_end' => gmdate('Y-m-d\TH:i:s\Z', time() + 86400 * 29)];

    pwDeliver(pwRevocationEvent(pwRevocation($user, 1, 2)), PW_CREDITS);
    pwDeliver(pwRevocationEvent(pwRevocation($user, 2, 5)), PW_CREDITS);
    pwDeliver(pwAllowanceEvent(pwAllowance($user, ['quantity' => 3] + $window)), PW_CREDITS);

    expect(PwState::$app->make(Credits::class)->balance($user))->toBe(0)
        ->and(DB::table('paywall_credit_revocations')->orderBy('revision')->pluck('revoked')->map(fn ($n) => (int) $n)->all())->toBe([2, 1]);
});

it('refuses a broken AllowanceRevoked', function () {
    pwAfina();

    expect(fn () => pwDeliver(pwRevocationEvent(pwRevocation(pwUser(), 0, 1)), PW_CREDITS))->toThrow(PermanentIntegrationException::class, '/revision');
});

it('still grants access for a paid order while the package is off', function () {
    $shop = pwAfina(['enabled' => false]);
    $buyer = pwUser();
    pwSnapshot($shop, $buyer, ['COURSE-X']);

    expect(pwDeliver(pwPayment(PaymentCaptured::TYPE))->receipt)->toBe(['granted' => 1, 'existing' => 0, 'revoked' => 0])
        ->and(pwGroupsOf($buyer))->toBe(['Course X readers']);
});
