<?php

use Elcreator\aPaywall\Content\ContentGate;
use Elcreator\aPaywall\Listeners;
use Elcreator\aPaywall\aPaywallServiceProvider;
use Illuminate\Config\Repository;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;

/** Boots the provider the way the core does, with the switch set; returns the number of command bootstrappers it added. */
function pwProvider(bool $enabled, array $levels = []): int
{
    $levels = $levels ?: pwLevelSets()['two levels'][0];
    pwShop($levels);
    $app = PwState::$app;
    $app->instance('config', new Repository(['cms' => ['settings' => ['aPaywall' => ['enabled' => $enabled, 'levels' => $levels]]]]));

    $property = new ReflectionProperty(Illuminate\Console\Application::class, 'bootstrappers');
    $before = count($property->getValue());

    $provider = new aPaywallServiceProvider($app);
    $provider->register();
    $provider->boot();

    return count($property->getValue()) - $before;
}

it('reads the switch from APAYWALL_ENABLED, on by default', function () {
    $config = require pwPath('config/aPaywall.php');

    expect($config['enabled'])->toBeTrue()
        ->and($config)->not->toHaveKey('enable');

    putenv('APAYWALL_ENABLED=false');
    try {
        expect((require pwPath('config/aPaywall.php'))['enabled'])->toBeFalse();
    } finally {
        putenv('APAYWALL_ENABLED');
    }
});

it('registers everything when enabled', function () {
    $commands = pwProvider(true);
    $events = PwState::$app['events'];

    expect($commands)->toBe(1)
        ->and(array_keys(PaywallTestCore::$snippets))->toBe(['aPaywallContent', 'aPaywallUpsell', 'aPaywallAds', 'aPaywallLock', 'aPaywallLevel', 'aPaywallDownloads', 'aPaywallWithdrawal', 'aPaywallPastDue'])
        ->and($events->hasListeners('sCommerce.CheckoutValidationRules'))->toBeTrue()
        ->and($events->hasListeners('sCommerce.BeforeOrderCreate'))->toBeTrue()
        ->and($events->hasListeners('sCommerce.OrderCreated'))->toBeTrue()
        ->and($events->hasListeners('sCommerce.OrderCancelled'))->toBeTrue()
        ->and($events->hasListeners('evolution.OnWebPageInit'))->toBeTrue();
});

it('keeps the gate and the paid entitlements when off: gate and downloads snippets, listeners, order endings, checkout refusal, no selling', function () {
    $commands = pwProvider(false);
    $events = PwState::$app['events'];

    expect($commands)->toBe(0)
        ->and(array_keys(PaywallTestCore::$snippets))->toBe(aPaywallServiceProvider::GATE_SNIPPETS)
        ->and($events->hasListeners('sCommerce.CheckoutValidationRules'))->toBeFalse()
        ->and($events->hasListeners('sCommerce.BeforeOrderCreate'))->toBeTrue()
        ->and($events->hasListeners('sCommerce.OrderCreated'))->toBeFalse()
        ->and($events->hasListeners('sCommerce.OrderCancelled'))->toBeTrue()
        ->and($events->hasListeners('sCommerce.OrderDeleted'))->toBeTrue()
        ->and($events->hasListeners('evolution.OnWebPageInit'))->toBeTrue()
        ->and($events->hasListeners('evolution.OnMakePageCacheKey'))->toBeTrue()
        ->and($events->hasListeners('eloquent.created: ' . Listeners::MEMBER_GROUP))->toBeTrue();
});

it('keeps the credit and download routes when off', function (bool $enabled) {
    pwShop(pwLevelSets()['two levels'][0], ['enabled' => $enabled]);
    $router = new Router(PwState::$app['events'], PwState::$app);
    PwState::$app->instance('router', $router);
    Route::clearResolvedInstance('router');

    require pwPath('routes/web.php');
    $routes = $router->getRoutes();
    $routes->refreshNameLookups();

    expect($routes->getByName('aPaywall.download'))->not->toBeNull()
        ->and($routes->getByName('aPaywall.credit'))->not->toBeNull();
})->with(['on' => [true], 'off' => [false]]);

it('spends a bought credit and lists downloads when off', function () {
    pwShop(pwLevelSets()['two levels'][0], ['enabled' => false]);
    $user = pwUser();
    pwSignIn($user);
    pwCredits($user, 1);

    $spent = PwState::$app->make(Elcreator\aPaywall\Http\CreditController::class)(['sku' => 'PACK-ALPHA', '_token' => Elcreator\aPaywall\Http\FormToken::issue($_SESSION)]);

    expect($spent->headers->get('Location'))->toBe('/?paywall_credit=spent')
        ->and(PwState::$app->make(Elcreator\aPaywall\Credits\Credits::class)->balance($user))->toBe(0)
        ->and(aPaywallServiceProvider::snippets(PwState::$app)['aPaywallDownloads']([]))->toContain('PACK-ALPHA');
});

it('refuses an order with a paywall product when off and lets it pass when on', function (bool $enabled, bool $refused) {
    pwShop(pwLevelSets()['two levels'][0], ['enabled' => $enabled]);
    $events = PwState::$app['events'];
    aPaywallServiceProvider::listenToShop($events, PwState::$app, $enabled);
    $order = pwShopOrder(['SHIRT', 'PACK-ALPHA']);
    $dispatch = fn () => $events->dispatch('sCommerce.BeforeOrderCreate', [['order' => $order, 'data' => ['paywall_withdrawal_waiver' => 'on'], 'source' => 'storefront']]);

    if ($refused) {
        expect($dispatch)->toThrow(InvalidArgumentException::class, 'Digital content cannot be bought right now');
    } else {
        $dispatch();
        expect($order->meta['apaywall']['withdrawal']['skus'])->toBe(['PACK-ALPHA']);
    }
})->with(['on' => [true, false], 'off' => [false, true]]);

it('lets an order without paywall products pass when off', function () {
    pwShop(pwLevelSets()['two levels'][0], ['enabled' => false]);
    $events = PwState::$app['events'];
    aPaywallServiceProvider::listenToShop($events, PwState::$app, false);
    $order = pwShopOrder(['SHIRT']);

    $events->dispatch('sCommerce.BeforeOrderCreate', [['order' => $order, 'data' => [], 'source' => 'storefront']]);

    expect($order->meta)->toBe(['integration' => ['environment' => 'live']]);
});

it('registers no MCP tools when off, even with eMCP present', function () {
    pwBoot(pwLevelSets()['two levels'][0], ['enabled' => false]);

    expect(aPaywallServiceProvider::registerMcpTools(PwState::$app))->toBeFalse();
});

it('keeps paid content closed to guests and to readers without the level when off', function () {
    $config = pwLevelSets()['two levels'][0];
    pwBoot($config, ['enabled' => false]);
    $codes = pwCodes($config);
    PwState::$site->document = pwDocumentObject(pwDocument('Long read', pwArticle(), end($codes)));

    foreach ([0, pwUser()] as $userId) {
        PwState::$site->userId = $userId;
        app(Elcreator\aPaywall\Paywall::class)->forget();

        expect(app(ContentGate::class)->render())->not->toContain('SECRET-BODY-MARKER')
            ->toContain('class="paywall-upsell"');
    }
});
