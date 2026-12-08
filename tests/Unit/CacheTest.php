<?php

use Elcreator\aPaywall\Cache\CachePolicy;
use Elcreator\aPaywall\Listeners;

/** What Core::makePageCacheKey() does around its event: a reference in the params, the last result wins. */
function pwMakePageCacheKey(string $hash): string
{
    $tmp = null;
    $extParams = ['hash' => &$hash, 'id' => 12, 'params' => []];
    $out = app('events')->dispatch('evolution.OnMakePageCacheKey', [$extParams]);
    $results = array_values(array_filter((array) $out, static fn ($r) => $r !== null));

    if ($results !== []) {
        $tmp = array_pop($results);
    }

    return empty($tmp) ? $hash : $tmp;
}

it('makes level-dependent responses private and always revalidated, with Vary: Cookie', function () {
    expect(CachePolicy::headers([]))->toBe(['Cache-Control: private, no-cache, must-revalidate, max-age=0', 'Vary: Cookie'])
        ->and(CachePolicy::headers(['Cache-Control: no-store, no-cache, must-revalidate', 'Content-Type: text/html']))
        ->toBe(['Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0', 'Vary: Cookie'])
        ->and(CachePolicy::headers(['Cache-Control: public, max-age=3600', 'Vary: Accept-Encoding']))
        ->toBe(['Cache-Control: private, no-cache, must-revalidate, max-age=0', 'Vary: Accept-Encoding, Cookie'])
        ->and(CachePolicy::headers(['cache-control: public, max-age=600, s-maxage=3600, immutable, stale-while-revalidate=60']))
        ->toBe(['Cache-Control: private, no-cache, must-revalidate, max-age=0', 'Vary: Cookie'])
        ->and(CachePolicy::headers(['Cache-Control: max-age=3600, No-Store']))->toBe(['Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0', 'Vary: Cookie'])
        ->and(CachePolicy::headers(['Vary: cookie']))->toBe(['Cache-Control: private, no-cache, must-revalidate, max-age=0', 'Vary: cookie'])
        ->and(CachePolicy::headers(['Vary: *']))->toBe(['Cache-Control: private, no-cache, must-revalidate, max-age=0', 'Vary: *']);
});

it('sends the headers on the first mark and again on apply, and only when marked', function () {
    $sent = [];
    $disabled = 0;
    $policy = new CachePolicy(
        static function (string $line) use (&$sent) {
            $sent[] = $line;
        },
        static fn (): array => ['Cache-Control: no-store'],
        static function () use (&$disabled) {
            $disabled++;
        },
    );

    $policy->apply();
    expect($sent)->toBe([]);

    $policy->markLevelDependent();
    $policy->markLevelDependent();
    $policy->apply();

    expect($policy->isMarked())->toBeTrue()
        ->and($disabled)->toBe(1)
        ->and(array_unique($sent))->toBe(['Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0', 'Vary: Cookie']);

    $off = new CachePolicy(static function () use (&$sent) {
        $sent[] = 'never';
    }, static fn () => [], static fn () => null, false);
    $off->markLevelDependent();
    expect($sent)->not->toContain('never');
});

it('adds the reader level to the page cache key when cache_type is 2', function (array $config) {
    pwBoot($config);
    Listeners::register(app('events'), PwState::$app);
    $codes = pwCodes($config);

    expect(pwMakePageCacheKey('12'))->toBe('12');

    PwState::$site->config['cache_type'] = 2;
    expect(pwMakePageCacheKey('12_abc'))->toBe('12_abc_paywall-guest-' . $codes[0]);

    PwState::$site->userId = pwUserAt($config, end($codes));
    app(Elcreator\aPaywall\Paywall::class)->forget();
    expect(pwMakePageCacheKey('12_abc'))->toBe('12_abc_paywall-user-' . end($codes))
        ->and(PwState::$headers)->toContain('Vary: Cookie');
})->with(pwLevelSets());

it('keeps the page cache key when the level key is switched off or the configuration is broken', function () {
    pwBoot(pwLevelSets()['two levels'][0], ['cache' => ['page_key' => false]]);
    Listeners::register(app('events'), PwState::$app);
    PwState::$site->config['cache_type'] = 2;
    expect(pwMakePageCacheKey('12'))->toBe('12');

    pwBoot(pwLevelSets()['two levels'][0]);
    Listeners::register(app('events'), PwState::$app);
    PwState::$site->config['cache_type'] = 2;
    app('config')->set('cms.settings.aPaywall.levels', [['code' => 'a', 'rank' => 0], ['code' => 'a', 'rank' => 0]]);
    PwState::$app->forgetInstance(Elcreator\aPaywall\Levels\Levels::class);
    expect(pwMakePageCacheKey('12'))->toBe('12')
        ->and(PwState::$site->warnings[0])->toContain('code "a" is used by more than one level');
});

it('applies the headers again on OnWebPagePrerender', function () {
    pwBoot(pwLevelSets()['two levels'][0]);
    Listeners::register(app('events'), PwState::$app);

    app('events')->dispatch('evolution.OnWebPagePrerender', [[]]);
    expect(PwState::$headers)->toBe([]);

    paywall()->level();
    app('events')->dispatch('evolution.OnWebPagePrerender', [[]]);
    expect(PwState::$headers)->toBe(['Cache-Control: private, no-cache, must-revalidate, max-age=0', 'Vary: Cookie', 'Cache-Control: private, no-cache, must-revalidate, max-age=0', 'Vary: Cookie']);
});

it('keeps visitors and signed-in readers of the lowest level apart in the page cache key', function (array $config) {
    pwBoot($config);
    Listeners::register(PwState::$app['events'], PwState::$app);
    PwState::$site->config['cache_type'] = 2;
    $paywall = PwState::$app->make(Elcreator\aPaywall\Paywall::class);
    $lowest = pwCodes($config)[0];

    $guestKey = pwMakePageCacheKey('12');
    $paywall->forget();
    expect(pwMakePageCacheKey('12'))->toBe($guestKey)->toBe('12_paywall-guest-' . $lowest);

    PwState::$site->userId = pwUserAt($config, $lowest);
    $paywall->forget();
    $userKey = pwMakePageCacheKey('12');
    expect($userKey)->toBe('12_paywall-user-' . $lowest)->not->toBe($guestKey);

    PwState::$site->userId = 0;
    $paywall->forget();
    expect(pwMakePageCacheKey('12'))->toBe($guestKey);
})->with(pwLevelSets());
