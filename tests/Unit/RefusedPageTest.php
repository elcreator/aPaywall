<?php

use Elcreator\aPaywall\Content\RefusedPage;
use Elcreator\aPaywall\Levels\Levels;

it('names the refused page and the level it needs on the unauthorized page', function (array $config) {
    pwBoot($config, ['pages' => ['pricing' => '/plans/', 'login' => '/sign-in/']]);
    $codes = pwCodes($config);
    $levels = Levels::fromConfig($config);
    $lesson = pwDocument('Night <lesson>', 'SECRET-BODY-MARKER', null, true, [pwDocGroupOf(pwGroupOf($config, end($codes)))]);

    $html = app(RefusedPage::class)->render((string) $lesson);

    expect($html)->toContain('“Night &lt;lesson&gt;” is for ' . $levels->highest()->label . ' members.')
        ->toContain('data-paywall-level="' . end($codes) . '"')
        ->toContain('href="/sign-in/?refurl=%2Fdoc-' . $lesson . '%2F"')
        ->not->toContain('SECRET-BODY-MARKER');
})->with(pwLevelSets());

it('offers the next level when refurl names no published page', function (array $config) {
    pwBoot($config, ['pages' => ['pricing' => '/plans/']]);
    $codes = pwCodes($config);
    $draft = pwDocument('Draft', 'text', end($codes), false, [], false);

    foreach (['', 'abc', '5 OR 1=1', (string) $draft, '999', null, ['x']] as $refurl) {
        $html = app(RefusedPage::class)->render($refurl);
        expect($html)->toContain('data-paywall-level="' . $codes[1] . '"')
            ->not->toContain('Draft');
    }
})->with(pwLevelSets());

it('reads refurl from the request in the snippet', function (array $config) {
    pwBoot($config);
    $codes = pwCodes($config);
    $doc = pwDocument('Members article', 'text', end($codes));
    $_REQUEST['refurl'] = $doc;

    $html = Elcreator\aPaywall\aPaywallServiceProvider::snippets(PwState::$app)['aPaywallUpsell']([]);
    unset($_REQUEST['refurl']);

    expect($html)->toContain('“Members article”');
})->with(pwLevelSets());
