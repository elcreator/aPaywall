<?php

use Elcreator\aPaywall\Levels\Levels;
use Elcreator\aPaywall\Support\TvSync;
use Elcreator\aPaywall\aPaywallServiceProvider;
use Illuminate\Support\Facades\DB;

it('creates the access level TV from the levels and updates it when they change', function () {
    pwBoot(pwLevelSets()['five levels'][0]);
    $sync = app(TvSync::class);

    $id = $sync->sync(Levels::fromConfig(pwLevelSets()['five levels'][0]), 'access_level', 'Access level', 'desc', [3, 4, 3]);
    $tv = DB::table('site_tmplvars')->where('id', $id)->first();

    expect($tv->type)->toBe('dropdown')
        ->and($tv->elements)->toBe('Basic==basic||Plus==plus||Pro==pro||Team==team||Enterprise==enterprise')
        ->and($tv->default_text)->toBe('basic')
        ->and(DB::table('site_tmplvar_templates')->where('tmplvarid', $id)->orderBy('templateid')->pluck('templateid')->all())->toBe([3, 4]);

    $again = $sync->sync(Levels::fromConfig(pwLevelSets()['two levels'][0]), 'access_level', 'Access level', 'desc', [4, 5]);
    $tv = DB::table('site_tmplvars')->where('id', $id)->first();

    expect($again)->toBe($id)
        ->and(DB::table('site_tmplvars')->where('name', 'access_level')->count())->toBe(1)
        ->and($tv->elements)->toBe('Open==open||Member==member')
        ->and($tv->default_text)->toBe('open')
        ->and(DB::table('site_tmplvar_templates')->where('tmplvarid', $id)->count())->toBe(3);
});

it('registers the snippets and answers with the reader level', function (array $config) {
    pwBoot($config, ['pages' => ['pricing' => '/plans/']]);
    $snippets = aPaywallServiceProvider::snippets(PwState::$app);
    $levels = Levels::fromConfig($config);

    expect(array_keys($snippets))->toBe(['aPaywallContent', 'aPaywallUpsell', 'aPaywallAds', 'aPaywallLock', 'aPaywallLevel', 'aPaywallDownloads', 'aPaywallWithdrawal', 'aPaywallPastDue'])
        ->and($snippets['aPaywallLevel']([]))->toBe($levels->lowest()->code)
        ->and($snippets['aPaywallLevel'](['field' => 'label']))->toBe($levels->lowest()->label)
        ->and($snippets['aPaywallAds'](['slot' => 'top']))->toContain('data-ad-slot="top"')
        ->and($snippets['aPaywallLock'](['id' => pwDocument('Closed', 'x', $levels->highest()->code)]))->toContain('paywall-lock');

    PwState::$site->document = ['id' => 1, 'content' => 'Body', 'access_level' => ['access_level', '', '', '', 'dropdown']];
    expect($snippets['aPaywallContent']('not an array'))->toBe('Body');
})->with(pwLevelSets());

it('renders nothing from any snippet when the levels are misconfigured', function () {
    pwBoot([['code' => 'basic', 'rank' => 0], ['code' => 'pro', 'rank' => 0]]);
    PwState::$site->document = ['id' => 1, 'content' => 'SECRET-BODY-MARKER'];

    PwState::$site->userId = pwUser();

    foreach (aPaywallServiceProvider::snippets(PwState::$app) as $name => $snippet) {
        // The waiver checkbox reads no level: the same markup for everyone.
        if ($name !== 'aPaywallWithdrawal') {
            expect($snippet(['slot' => 'top', 'id' => 1, 'credit' => '1']))->toBe('', $name);
        }
    }

    expect(PwState::$site->warnings[0])->toContain('rank 0 is used by more than one level');
});

it('keeps the example levels of the shipped configuration valid', function () {
    $config = require pwPath('config/aPaywall.php');

    expect(Levels::fromConfig($config['levels'])->codes())->toHaveCount(3);
});
