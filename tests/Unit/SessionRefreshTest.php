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

it('rewrites the session only when the groups or the revision changed', function (array $config) {
    pwBoot($config);
    $codes = pwCodes($config);
    $user = pwUserAt($config, $codes[0]);
    $session = pwSignedIn($user);
    $refresher = app(SessionRefresher::class);

    // The first request after sign-in has no marker: groups and names are reloaded once.
    expect($refresher->refresh($session))->toBeTrue()
        ->and($session['webDocgroups'])->toBe([])
        ->and($session['webUserGroupNames'])->toBe([])
        ->and($session[SessionRefresher::SESSION_KEY])->toBe(['user' => $user, 'revision' => '0:0']);

    $before = $session;
    expect($refresher->refresh($session))->toBeFalse()
        ->and($session)->toBe($before);

    // A webhook in a worker raises the level; no bump is needed.
    DB::table('member_groups')->insert(['user_group' => pwGroup(pwGroupOf($config, end($codes))), 'member' => $user]);
    $session['webDocgrpNames'] = ['stale'];

    expect($refresher->refresh($session))->toBeTrue()
        ->and($session['webDocgroups'])->toBe(pwSignedIn($user)['webDocgroups'])
        ->and($session['webDocgroups'])->toContain(pwDocGroupOf(pwGroupOf($config, end($codes))))
        ->and($session['webUserGroupNames'])->toBe([pwGroupOf($config, end($codes))])
        ->and($session)->not->toHaveKey('webDocgrpNames')
        ->and($refresher->refresh($session))->toBeFalse();

    // A group without document access changes no document group; the bumped revision reloads the names.
    DB::table('member_groups')->insert(['user_group' => pwGroup('Newsletter readers'), 'member' => $user]);
    DB::table('membergroup_access')->where('membergroup', pwGroup('Newsletter readers'))->delete();
    expect($refresher->refresh($session))->toBeFalse();

    app(AccessRevision::class)->bump($user);
    expect($refresher->refresh($session))->toBeTrue()
        ->and($session['webUserGroupNames'])->toContain('Newsletter readers')
        ->and($session[SessionRefresher::SESSION_KEY]['revision'])->toBe('0:' . pwRevision($user))
        ->and($refresher->refresh($session))->toBeFalse();
})->with(pwLevelSets());

it('revokes access on the next request after a bulk delete that fires no event', function (array $config, Closure $revoke) {
    pwBoot($config);
    Listeners::register(PwState::$app['events'], PwState::$app);
    $codes = pwCodes($config);
    $user = pwUserAt($config, end($codes));
    $docGroup = pwDocGroupOf(pwGroupOf($config, end($codes)));
    $_SESSION = pwSignedIn($user);
    PwState::$app['events']->dispatch('evolution.OnWebPageInit', [[]]);
    expect($_SESSION['webDocgroups'])->toContain($docGroup);

    $revoke($user, pwGroup(pwGroupOf($config, end($codes))));
    expect(app(AccessRevision::class)->token($user))->toBe('0:0');

    PwState::$app['events']->dispatch('evolution.OnWebPageInit', [[]]);
    expect($_SESSION['webDocgroups'])->not->toContain($docGroup);
    unset($_SESSION);
})->with(pwLevelSets())->with([
    'setGroups([]): relation bulk delete' => [static function (int $user, int $group): void {
        EvolutionCMS\Models\User::query()->find($user)->memberGroups()->delete();
    }],
    'MembergroupAccess::where()->delete()' => [static function (int $user, int $group): void {
        MembergroupAccess::query()->where('membergroup', $group)->delete();
    }],
    'raw DB delete' => [static function (int $user, int $group): void {
        DB::table('member_groups')->where('member', $user)->delete();
    }],
]);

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
    $first = pwRevision(7);
    $revisions->bump(7);
    $revisions->bump(8);
    $revisions->bumpAll();

    // A user's first revision is clock-based; later bumps add one.
    expect($revisions->token(7))->toBe('1:' . (pwRevision(7)))
        ->and(pwRevision(8))->toBeGreaterThan(1_000_000_000_000_000_000)
        ->and(pwRevision(7))->toBeGreaterThan(1_000_000_000_000_000_000)
        ->and($revisions->token(9))->toBe('1:0');
    $revisions->bump(7);
    expect(pwRevision(7))->toBe($first + 2);
});

it('bumps the revision on EVO group changes', function (array $config) {
    pwBoot($config);
    Listeners::register(app('events'), PwState::$app);
    $codes = pwCodes($config);
    $user = pwUserAt($config, $codes[0]);
    $revisions = app(AccessRevision::class);

    // UserManager::setGroups() creates the rows through the model.
    MemberGroup::query()->create(['user_group' => pwGroup(pwGroupOf($config, end($codes))), 'member' => $user]);
    $first = pwRevision($user);
    expect($revisions->token($user))->toBe('0:' . $first);

    MemberGroup::query()->where('member', $user)->first()->delete();
    expect($revisions->token($user))->toBe('0:' . ($first + 1));

    app('events')->dispatch('evolution.OnUserFormSave', [['mode' => 'upd', 'userid' => $user]]);
    expect($revisions->token($user))->toBe('0:' . ($first + 2));

    MembergroupAccess::query()->create(['membergroup' => pwGroup('Newsletter'), 'documentgroup' => 1, 'context' => 1]);
    expect($revisions->token($user))->toBe('1:' . ($first + 2));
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

it('reloads stale group names on the first request of a session without a marker', function (array $config) {
    pwBoot($config);
    $codes = pwCodes($config);
    $user = pwUserAt($config, end($codes));
    $session = pwSignedIn($user) + ['webUserGroupNames' => ['Old group'], 'webDocgrpNames' => ['stale']];

    expect(app(SessionRefresher::class)->refresh($session))->toBeTrue()
        ->and($session['webUserGroupNames'])->toBe([pwGroupOf($config, end($codes))])
        ->and($session['webDocgroups'])->toBe(pwSignedIn($user)['webDocgroups'])
        ->and($session)->not->toHaveKey('webDocgrpNames')
        ->and($session[SessionRefresher::SESSION_KEY])->toBe(['user' => $user, 'revision' => '0:0']);
})->with(pwLevelSets());
