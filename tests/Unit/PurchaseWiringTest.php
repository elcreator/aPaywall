<?php

use Elcreator\aPaywall\Downloads\LinkSigner;
use Elcreator\aPaywall\aPaywallServiceProvider;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;

it('declares the download and credit routes in the web middleware group', function () {
    pwShop(pwLevelSets()['two levels'][0]);
    $router = new Router(PwState::$app['events'], PwState::$app);
    PwState::$app->instance('router', $router);
    Route::clearResolvedInstance('router');

    require pwPath('routes/web.php');
    $routes = $router->getRoutes();
    $routes->refreshNameLookups();
    $download = $routes->getByName('aPaywall.download');
    $credit = $routes->getByName('aPaywall.credit');
    $token = PwState::$app->make(LinkSigner::class)->token(7, 'PACK-ALPHA', 'zip', 60);

    expect($download->uri())->toBe('paywall/download/{token}')
        ->and($download->methods())->toContain('GET')
        ->and($download->gatherMiddleware())->toBe(['web'])
        ->and(preg_match('/^' . $download->wheres['token'] . '$/', $token))->toBe(1)
        ->and($credit->uri())->toBe('paywall/credit')
        ->and($credit->methods())->toBe(['POST'])
        ->and($credit->gatherMiddleware())->toBe(['web']);
});

it('listens to the sCommerce checkout by event name on boot', function () {
    pwShop(pwLevelSets()['two levels'][0]);
    $app = PwState::$app;
    $app->instance('config', new Illuminate\Config\Repository([]));

    $provider = new aPaywallServiceProvider($app);
    $provider->register();
    $provider->boot();

    expect($app['events']->hasListeners('sCommerce.CheckoutValidationRules'))->toBeTrue()
        ->and($app['events']->hasListeners('sCommerce.BeforeOrderCreate'))->toBeTrue()
        ->and($app['events']->hasListeners('sCommerce.OrderCreated'))->toBeTrue()
        ->and($app['events']->hasListeners('sCommerce.OrderCancelled'))->toBeTrue()
        ->and($app['events']->hasListeners('sCommerce.OrderDeleted'))->toBeTrue()
        ->and(config('cms.settings.aPaywall.withdrawal.period_days'))->toBe(14)
        ->and(config('cms.settings.aPaywall.orders.environments'))->toBe(['live']);
});
