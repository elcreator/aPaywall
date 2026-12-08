<?php

use Elcreator\aPaywall\Paywall;
use Illuminate\Support\Facades\DB;

it('reads every level of a user from their EVO groups', function (array $config) {
    pwBoot($config);
    $paywall = app(Paywall::class);

    foreach (pwCodes($config) as $code) {
        expect($paywall->level(pwUserAt($config, $code)))->toBe($code);
    }

    expect($paywall->level(0))->toBe(pwCodes($config)[0])
        ->and($paywall->level(pwUser('Newsletter')))->toBe(pwCodes($config)[0]);
})->with(pwLevelSets());

it('sees a group change made elsewhere on the next call', function (array $config) {
    pwBoot($config);
    $paywall = app(Paywall::class);
    $codes = pwCodes($config);
    $user = pwUserAt($config, $codes[0]);

    expect($paywall->level($user))->toBe($codes[0]);

    DB::table('member_groups')->insert(['user_group' => pwGroup(pwGroupOf($config, end($codes))), 'member' => $user]);

    expect($paywall->level($user))->toBe(end($codes));
})->with(pwLevelSets());

it('follows the current reader across requests: visitor, top level, visitor again', function (array $config) {
    pwBoot($config);
    $paywall = app(Paywall::class);
    $codes = pwCodes($config);
    $top = pwUserAt($config, end($codes));

    expect($paywall->level())->toBe($codes[0])->and($paywall->isGuest())->toBeTrue();

    PwState::$site->userId = $top;
    expect($paywall->level())->toBe(end($codes))
        ->and($paywall->label())->toBe(Elcreator\aPaywall\Levels\Levels::fromConfig($config)->highest()->label)
        ->and($paywall->isGuest())->toBeFalse()
        ->and($paywall->allows(end($codes)))->toBeTrue();

    PwState::$site->userId = 0;
    expect($paywall->level())->toBe($codes[0])
        ->and($paywall->allows($codes[1]))->toBeFalse();
})->with(pwLevelSets());

it('marks the response level-dependent when the current reader is asked about', function (array $config) {
    pwBoot($config);
    $paywall = app(Paywall::class);

    $paywall->level(pwUser());
    expect(PwState::$headers)->toBe([]);

    $paywall->level();
    expect(PwState::$headers)->toBe(['Cache-Control: private, no-cache, must-revalidate, max-age=0', 'Vary: Cookie'])
        ->and(PwState::$site->conditionalDisabled)->toBeTrue();
})->with(pwLevelSets());

it('works out what a document needs from its TV and its private groups', function (array $config) {
    pwBoot($config);
    $paywall = app(Paywall::class);
    $codes = pwCodes($config);
    $secondGroup = pwGroupOf($config, $codes[1]);

    $open = pwDocument('Open', 'text');
    $default = pwDocument('TV default', 'text', '');
    $tv = pwDocument('By TV', 'text', end($codes));
    $typo = pwDocument('Typo', 'text', 'no-such-level');
    $private = pwDocument('Private', 'text', null, true, [pwDocGroupOf($secondGroup)]);
    $orphan = pwDocument('Private, no level', 'text', null, true, [99]);

    expect($paywall->requiredLevel($open))->toBe($codes[0])
        ->and($paywall->requiredLevel($default))->toBe($codes[0])
        ->and($paywall->requiredLevel($tv))->toBe(end($codes))
        ->and($paywall->requiredLevel($typo))->toBe(end($codes))
        ->and($paywall->requiredLevel($private))->toBe($codes[1])
        ->and($paywall->requiredLevel($orphan))->toBeNull()
        ->and($paywall->requiredLevel(999))->toBe($codes[0]);

    $reader = pwUserAt($config, $codes[1]);
    expect($paywall->canRead($private, $reader))->toBeTrue()
        ->and($paywall->canRead($tv, $reader))->toBe(count($codes) === 2)
        ->and($paywall->locked($private, 0))->toBeTrue();
})->with(pwLevelSets());

it('keeps a private document that no level opens locked for every level, the highest included', function (array $config) {
    pwBoot($config);
    $paywall = app(Paywall::class);
    $codes = pwCodes($config);
    $orphan = pwDocument('Staff only', 'SECRET-BODY-MARKER', null, true, [99]);
    $open = pwDocument('Open', 'open text');
    $top = pwUserAt($config, end($codes));
    PwState::$site->userId = $top;

    expect($paywall->canRead($orphan, $top))->toBeFalse()
        ->and($paywall->canRead($orphan))->toBeFalse()
        ->and($paywall->locked($orphan))->toBeTrue();

    $rows = $paywall->listing([['id' => $orphan, 'content' => 'SECRET-BODY-MARKER'], ['id' => $open, 'content' => 'open text']]);
    expect($rows[0])->toBe(['id' => $orphan, 'paywall_level' => null, 'paywall_label' => 'Restricted', 'paywall_locked' => true])
        ->and($rows[1]['paywall_locked'])->toBeFalse()
        ->and($rows[1]['content'])->toBe('open text');

    expect($paywall->lockIcon($orphan))->toContain('Restricted')->not->toContain('data-paywall-level');
})->with(pwLevelSets());

it('uses the TV default for a document whose template has the TV', function () {
    $config = pwLevelSets()['five levels'][0];
    pwBoot($config);
    $doc = pwDocument('Default', 'text', '');
    DB::table('site_tmplvars')->where('name', 'access_level')->update(['default_text' => 'pro']);

    expect(app(Paywall::class)->requiredLevel($doc))->toBe('pro');
});

it('lists documents with their level and lock, never with a locked text', function (array $config) {
    pwBoot($config);
    $paywall = app(Paywall::class);
    $codes = pwCodes($config);
    $open = pwDocument('Open', 'open text');
    $closed = pwDocument('Closed', 'SECRET-BODY-MARKER', end($codes));

    $rows = $paywall->listing([
        ['id' => $open, 'pagetitle' => 'Open', 'content' => 'open text'],
        (object) ['id' => $closed, 'pagetitle' => 'Closed', 'content' => 'SECRET-BODY-MARKER'],
    ]);

    expect($rows[0])->toMatchArray(['paywall_level' => $codes[0], 'paywall_locked' => false, 'content' => 'open text'])
        ->and($rows[1])->toMatchArray(['paywall_level' => end($codes), 'paywall_locked' => true, 'pagetitle' => 'Closed'])
        ->and($rows[1])->not->toHaveKey('content');

    expect($paywall->lockIcon($open))->toBe('');
    $lock = $paywall->lockIcon($closed);
    expect($lock)->toContain('class="paywall-lock"')
        ->toContain('data-paywall-level="' . end($codes) . '"')
        ->toContain(Elcreator\aPaywall\Levels\Levels::fromConfig($config)->highest()->label)
        ->not->toContain('SECRET');

    PwState::$site->userId = pwUserAt($config, end($codes));
    expect($paywall->listing([['id' => $closed, 'content' => 'SECRET-BODY-MARKER']])[0]['paywall_locked'])->toBeFalse()
        ->and($paywall->lockIcon($closed))->toBe('');
})->with(pwLevelSets());

it('exposes the service to templates as paywall()', function (array $config) {
    pwBoot($config);

    expect(paywall())->toBe(app(Paywall::class))
        ->and(paywall()->level())->toBe(pwCodes($config)[0]);
})->with(pwLevelSets());

it('ignores a TV value left behind by a former template, in the listing and in the gate', function (array $config) {
    pwBoot($config);
    $paywall = app(Paywall::class);
    $codes = pwCodes($config);
    $doc = pwDocument('Moved', pwArticle(), end($codes));
    expect($paywall->requiredLevel($doc))->toBe(end($codes));

    // Switched to a template without the TV; the value row stays behind.
    DB::table('site_content')->where('id', $doc)->update(['template' => 8]);
    PwState::$app->forgetInstance(Elcreator\aPaywall\Access\RequiredLevels::class);
    PwState::$app->forgetInstance(Paywall::class);
    PwState::$app->forgetInstance(Elcreator\aPaywall\Content\ContentGate::class);
    $paywall = app(Paywall::class);

    expect(DB::table('site_tmplvar_contentvalues')->where('contentid', $doc)->value('value'))->toBe(end($codes))
        ->and($paywall->requiredLevel($doc))->toBe($codes[0])
        ->and($paywall->listing([['id' => $doc, 'content' => pwArticle()]])[0])->toMatchArray(['paywall_locked' => false, 'content' => pwArticle()])
        ->and($paywall->lockIcon($doc))->toBe('');

    PwState::$site->document = pwDocumentObject($doc);
    expect(PwState::$site->document)->not->toHaveKey('access_level')
        ->and(app(Elcreator\aPaywall\Content\ContentGate::class)->render())->toBe(pwArticle());
})->with(pwLevelSets());
