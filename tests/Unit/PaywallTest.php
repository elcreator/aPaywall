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
        ->and($paywall->requiredLevel(999))->toBeNull();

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

it('locks rows and documents it cannot match to a document', function (array $config) {
    pwBoot($config);
    $paywall = app(Paywall::class);
    $top = pwUserAt($config, pwCodes($config)[count($config) - 1]);
    PwState::$site->userId = $top;
    $deleted = pwDocument('Gone', 'SECRET-BODY-MARKER');
    DB::table('site_content')->where('id', $deleted)->delete();

    $rows = $paywall->listing([
        ['pagetitle' => 'No id', 'content' => 'SECRET-BODY-MARKER'],
        ['id' => $deleted, 'content' => 'SECRET-BODY-MARKER'],
        (object) ['id' => 0, 'content' => 'SECRET-BODY-MARKER'],
    ]);

    foreach ($rows as $row) {
        expect($row)->toMatchArray(['paywall_level' => null, 'paywall_label' => 'Restricted', 'paywall_locked' => true])
            ->not->toHaveKey('content');
    }

    expect($paywall->canRead($deleted, $top))->toBeFalse()
        ->and($paywall->canRead($deleted))->toBeFalse()
        ->and($paywall->locked(0))->toBeTrue()
        ->and($paywall->lockIcon($deleted))->toContain('Restricted')->not->toContain('data-paywall-level');
})->with(pwLevelSets());

it('lists Eloquent models as models, with the paywall fields and without locked content', function (array $config) {
    pwBoot($config);
    $paywall = app(Paywall::class);
    $codes = pwCodes($config);
    $open = pwDocument('Open', 'open text');
    $closed = pwDocument('Closed', 'SECRET-BODY-MARKER', end($codes));
    $models = EvolutionCMS\Models\SiteContent::query()->whereIn('id', [$open, $closed])->orderBy('id')->get();

    $rows = $paywall->listing($models);

    expect($rows)->toHaveCount(2)
        ->and($rows[0])->toBeInstanceOf(EvolutionCMS\Models\SiteContent::class)
        ->and((int) $rows[0]->id)->toBe($open)
        ->and($rows[0]->paywall_locked)->toBeFalse()
        ->and($rows[0]->paywall_level)->toBe($codes[0])
        ->and($rows[0]->content)->toBe('open text')
        ->and((int) $rows[1]->id)->toBe($closed)
        ->and($rows[1]->paywall_locked)->toBeTrue()
        ->and($rows[1]->paywall_level)->toBe(end($codes))
        ->and($rows[1]->getAttributes())->not->toHaveKey('content')
        ->and($rows[1]->pagetitle)->toBe('Closed');

    // The given models are not changed.
    expect($models[1]->content)->toBe('SECRET-BODY-MARKER')
        ->and($models[1]->getAttributes())->not->toHaveKey('paywall_locked');

    // Arrayable and JsonSerializable rows come back as arrays.
    $arrayable = new Illuminate\Support\Fluent(['id' => $closed, 'content' => 'SECRET-BODY-MARKER']);
    $json = new class ($closed) implements JsonSerializable {
        public function __construct(private int $id)
        {
        }

        public function jsonSerialize(): array
        {
            return ['id' => $this->id, 'content' => 'SECRET-BODY-MARKER'];
        }
    };

    foreach ($paywall->listing([$arrayable, $json]) as $row) {
        expect($row)->toBeArray()->toMatchArray(['id' => $closed, 'paywall_locked' => true])->not->toHaveKey('content');
    }

    // A row cannot unlock itself with its own paywall fields.
    expect($paywall->listing([['id' => $closed, 'paywall_locked' => false, 'content' => 'SECRET-BODY-MARKER']])[0])
        ->toMatchArray(['paywall_locked' => true])->not->toHaveKey('content');
})->with(pwLevelSets());

it('opens a private document only to readers whose groups the core lets in, not to everyone at its level', function () {
    $config = pwLevelSets()['five levels'][0];
    pwBoot($config);
    $paywall = app(Paywall::class);
    // "Team readers" and "Team admins" both grant team; only "Team readers" has the document group.
    $doc = pwDocument('Team handbook', 'SECRET-BODY-MARKER', null, true, [pwDocGroupOf('Team readers')]);
    $readers = pwUser('Team readers');
    $admins = pwUser('Team admins');
    $enterprise = pwUser('Enterprise readers');

    expect($paywall->requiredLevel($doc))->toBe('team')
        ->and($paywall->level($admins))->toBe('team')
        ->and($paywall->canRead($doc, $readers))->toBeTrue()
        ->and($paywall->canRead($doc, $admins))->toBeFalse()
        ->and($paywall->canRead($doc, $enterprise))->toBeFalse()
        ->and($paywall->canRead($doc, 0))->toBeFalse();

    PwState::$site->userId = $readers;
    expect($paywall->listing([['id' => $doc, 'content' => 'SECRET-BODY-MARKER']])[0])
        ->toMatchArray(['paywall_locked' => false, 'paywall_level' => 'team', 'content' => 'SECRET-BODY-MARKER'])
        ->and($paywall->lockIcon($doc))->toBe('');

    // Has the level, lacks the group: no upgrade opens it, so it is "Restricted".
    PwState::$site->userId = $admins;
    $row = $paywall->listing([['id' => $doc, 'content' => 'SECRET-BODY-MARKER']])[0];
    expect($row)->toMatchArray(['paywall_locked' => true, 'paywall_level' => null, 'paywall_label' => 'Restricted'])
        ->not->toHaveKey('content')
        ->and($paywall->locked($doc))->toBeTrue()
        ->and($paywall->lockIcon($doc))->toContain('Restricted')->not->toContain('data-paywall-level');

    // Below the level: the level is named, as an upgrade is what is missing first.
    PwState::$site->userId = pwUser('Plus readers');
    expect($paywall->listing([['id' => $doc, 'content' => 'SECRET-BODY-MARKER']])[0])
        ->toMatchArray(['paywall_locked' => true, 'paywall_level' => 'team', 'paywall_label' => 'Team'])
        ->not->toHaveKey('content');
});

it('reads the reader\'s document groups from the database, not from the session', function () {
    $config = pwLevelSets()['five levels'][0];
    pwBoot($config);
    $paywall = app(Paywall::class);
    $doc = pwDocument('Team handbook', 'x', null, true, [pwDocGroupOf('Team readers')]);
    $user = pwUser('Team admins');
    $_SESSION = ['webValidated' => 1, 'webInternalKey' => $user, 'webDocgroups' => [pwDocGroupOf('Team readers')]];

    expect($paywall->canRead($doc, $user))->toBeFalse();

    DB::table('member_groups')->insert(['user_group' => pwGroup('Team readers'), 'member' => $user]);
    expect($paywall->canRead($doc, $user))->toBeTrue();
    unset($_SESSION);
});
