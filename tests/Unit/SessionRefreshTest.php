<?php

use Elcreator\aPaywall\Access\AccessRevision;
use Elcreator\aPaywall\Access\SessionRefresher;
use Elcreator\aPaywall\Listeners;
use EvolutionCMS\Models\MemberGroup;
use EvolutionCMS\Models\MembergroupAccess;
use Illuminate\Support\Facades\DB;

/** A session as UserLogin::writeSession() leaves it at sign-in. */
function pwSignedIn(int $userId): array
{
    return [
        'webValidated' => 1,
        'webInternalKey' => $userId,
        'webDocgroups' => DB::table('member_groups')
            ->join('membergroup_access', 'membergroup_access.membergroup', '=', 'member_groups.user_group')
            ->where('member_groups.member', $userId)->pluck('documentgroup')->toArray(),
    ];
}

it('leaves a visitor session alone', function (array $config) {
    pwBoot($config);
    $session = ['foo' => 'bar', SessionRefresher::SESSION_KEY => ['user' => 5, 'revision' => '0:0']];

    expect(app(SessionRefresher::class)->refresh($session))->toBeFalse()
        ->and($session)->toBe(['foo' => 'bar']);
})->with(pwLevelSets());

it('rebuilds the groups once after sign-in, then only when the revision moves', function (array $config) {
    pwBoot($config);
    $codes = pwCodes($config);
    $user = pwUserAt($config, $codes[0]);
    $session = pwSignedIn($user);
    $refresher = app(SessionRefresher::class);

    expect($refresher->refresh($session))->toBeTrue()
        ->and($session['webDocgroups'])->toBe([])
        ->and($session[SessionRefresher::SESSION_KEY])->toBe(['user' => $user, 'revision' => '0:0'])
        ->and($refresher->refresh($session))->toBeFalse();

    // A webhook in a worker raises the level: groups change, the revision is bumped.
    DB::table('member_groups')->insert(['user_group' => pwGroup(pwGroupOf($config, end($codes))), 'member' => $user]);
    expect($refresher->refresh($session))->toBeFalse();

    app(AccessRevision::class)->bump($user);
    $session['webDocgrpNames'] = ['stale'];

    expect($refresher->refresh($session))->toBeTrue()
        ->and($session['webDocgroups'])->toBe(pwSignedIn($user)['webDocgroups'])
        ->and($session['webDocgroups'])->toContain(pwDocGroupOf(pwGroupOf($config, end($codes))))
        ->and($session['webUserGroupNames'])->toBe([pwGroupOf($config, end($codes))])
        ->and($session)->not->toHaveKey('webDocgrpNames')
        ->and($session[SessionRefresher::SESSION_KEY]['revision'])->toBe('0:1')
        ->and($refresher->refresh($session))->toBeFalse();
})->with(pwLevelSets());

it('rebuilds when another user signs in on the same session', function (array $config) {
    pwBoot($config);
    $first = pwUserAt($config, pwCodes($config)[0]);
    $second = pwUserAt($config, pwCodes($config)[1]);
    $session = pwSignedIn($first);
    $refresher = app(SessionRefresher::class);
    $refresher->refresh($session);

    $session['webInternalKey'] = $second;

    expect($refresher->refresh($session))->toBeTrue()
        ->and($session['webDocgroups'])->toBe(pwSignedIn($second)['webDocgroups']);
})->with(pwLevelSets());

it('counts revisions per user and site-wide', function () {
    pwBoot(pwLevelSets()['two levels'][0]);
    $revisions = app(AccessRevision::class);

    expect($revisions->token(7))->toBe('0:0');
    $revisions->bump(7);
    $revisions->bump(7);
    $revisions->bump(8);
    $revisions->bumpAll();

    expect($revisions->token(7))->toBe('1:2')
        ->and($revisions->token(8))->toBe('1:1')
        ->and($revisions->token(9))->toBe('1:0');
});

it('bumps the revision on EVO group changes', function (array $config) {
    pwBoot($config);
    Listeners::register(app('events'), PwState::$app);
    $codes = pwCodes($config);
    $user = pwUserAt($config, $codes[0]);
    $revisions = app(AccessRevision::class);

    // UserManager::setGroups() creates the rows through the model.
    MemberGroup::query()->create(['user_group' => pwGroup(pwGroupOf($config, end($codes))), 'member' => $user]);
    expect($revisions->token($user))->toBe('0:1');

    MemberGroup::query()->where('member', $user)->first()->delete();
    expect($revisions->token($user))->toBe('0:2');

    app('events')->dispatch('evolution.OnUserFormSave', [['mode' => 'upd', 'userid' => $user]]);
    expect($revisions->token($user))->toBe('0:3');

    MembergroupAccess::query()->create(['membergroup' => pwGroup('Newsletter'), 'documentgroup' => 1, 'context' => 1]);
    expect($revisions->token($user))->toBe('1:3');
})->with(pwLevelSets());

it('refreshes $_SESSION on OnWebPageInit', function (array $config) {
    pwBoot($config);
    Listeners::register(app('events'), PwState::$app);
    $codes = pwCodes($config);
    $user = pwUserAt($config, end($codes));
    $_SESSION = ['webValidated' => 1, 'webInternalKey' => $user, 'webDocgroups' => []];

    app('events')->dispatch('evolution.OnWebPageInit', [[]]);

    expect($_SESSION['webDocgroups'])->toContain(pwDocGroupOf(pwGroupOf($config, end($codes))));
    unset($_SESSION);
})->with(pwLevelSets());
