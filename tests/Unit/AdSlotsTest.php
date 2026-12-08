<?php

use Elcreator\aPaywall\Ads\AdSlots;

function pwAds(): AdSlots
{
    return app(AdSlots::class);
}

it('shows the house ad to the lowest level and no markup at all to any level above', function (array $config) {
    pwBoot($config, ['pages' => ['pricing' => '/plans/']]);
    $codes = pwCodes($config);

    $ad = pwAds()->render('top');
    expect($ad)->toContain('data-ad-slot="top"')->toContain('href="/plans/"')->toContain('House ad');

    foreach (array_slice($codes, 1) as $code) {
        PwState::$site->userId = pwUserAt($config, $code);
        expect(pwAds()->render('top'))->toBe('')
            ->and(pwAds()->render('sidebar'))->toBe('');
    }

    expect(PwState::$headers)->toContain('Vary: Cookie');
})->with(pwLevelSets());

it('hides ads from the level named by hide_from', function () {
    $config = pwLevelSets()['five levels'][0];
    pwBoot($config, ['pages' => ['pricing' => '/plans/']]);

    foreach (['basic' => true, 'plus' => true, 'pro' => true, 'team' => false, 'enterprise' => false] as $code => $sees) {
        PwState::$site->userId = pwUserAt($config, $code);
        expect(pwAds()->render('inline', 'team') !== '')->toBe($sees, $code);
    }
});

it('takes ads.hide_from from the configuration and ignores an unknown level', function () {
    $config = pwLevelSets()['five levels'][0];
    pwBoot($config, ['ads' => ['hide_from' => 'pro'], 'pages' => ['pricing' => '/plans/']]);

    PwState::$site->userId = pwUserAt($config, 'plus');
    expect(pwAds()->render('top'))->not->toBe('');

    PwState::$site->userId = pwUserAt($config, 'pro');
    expect(pwAds()->render('top'))->toBe('')
        ->and(pwAds()->render('top', 'no-such-level'))->toBe('')
        ->and(PwState::$site->warnings)->toBe(['aPaywallAds: "no-such-level" is not a level; using the default.']);
});

it('shows ads to everyone on a site with a single level', function () {
    pwBoot([['code' => 'everyone', 'rank' => 0]], ['pages' => ['pricing' => '/plans/']]);

    expect(pwAds()->hiddenFrom())->toBeNull()
        ->and(pwAds()->render('top'))->not->toBe('');
});

it('renders a local picture or a chunk, and nothing that points to another host', function (array $config) {
    pwBoot($config, ['ads' => ['slots' => [
        'pic' => ['href' => '/shop/pack/', 'image' => '/assets/ads/top.svg', 'width' => 970, 'height' => 120, 'alt' => 'A "pack"'],
        'remote-image' => ['href' => '/shop/', 'image' => 'https://ads.example.com/a.png'],
        'remote-link' => ['href' => '//tracker.example.com/', 'text' => 'Click'],
        'script-link' => ['href' => 'javascript:alert(1)', 'text' => 'Click'],
        'chunk' => ['chunk' => 'houseAd', 'href' => '/shop/'],
    ]]]);
    PwState::$site->chunks['houseAd'] = '<div class="mine">[+slot+] [+href+]</div>';

    expect(pwAds()->render('pic'))->toBe('<aside class="paywall-ad paywall-ad--pic" data-ad-slot="pic"><a href="/shop/pack/">'
        . '<img src="/assets/ads/top.svg" alt="A &quot;pack&quot;" width="970" height="120" loading="lazy"></a>'
        . '<small class="paywall-ad__label">House ad</small></aside>')
        ->and(pwAds()->render('remote-image'))->toBe('')
        ->and(pwAds()->render('remote-link'))->toBe('')
        ->and(pwAds()->render('script-link'))->toBe('')
        ->and(pwAds()->render('chunk'))->toBe('<div class="mine">chunk /shop/</div>')
        ->and(pwAds()->render('no-such-slot'))->toBe('');
})->with(pwLevelSets());
