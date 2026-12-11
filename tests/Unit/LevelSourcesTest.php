<?php

use Elcreator\aPaywall\Access\SessionRefresher;
use Elcreator\aPaywall\Levels\Levels;
use Elcreator\aPaywall\Paywall;
use Elcreator\aPaywall\Purchases\Catalog;
use Elcreator\aPaywall\Purchases\PurchaseReconciler;
use Elcreator\aPaywall\Purchases\MissingGroup;
use Elcreator\aPaywall\Subscriptions\LevelGrants;
use Elcreator\aPaywall\Subscriptions\LevelMap;
use Elcreator\aPaywall\Subscriptions\MembershipChange;
use Elcreator\aPaywall\Subscriptions\MembershipContract;
use Elcreator\aPaywall\Subscriptions\UnmappedLevel;
use Illuminate\Support\Facades\DB;

function pwGrants(): LevelGrants
{
    return PwState::$app->make(LevelGrants::class);
}

/** A MembershipLevelChanged payload as aFinaSubscriptions publishes it. */
function pwMembership(int $userId, int $revision, ?string $level, array $overrides = []): array
{
    return array_filter($overrides + [
        'local_user_id' => (string) $userId,
        'environment' => 'live',
        'level' => $level,
        'past_due' => false,
        'reason' => $level === null ? 'ended' : 'subscribed',
        'revision' => $revision,
        'changed_at' => '2026-12-10T10:0' . min($revision, 9) . ':00.000Z',
        'subscription_id' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e01',
    ], static fn ($v) => $v !== null);
}

/** Applies a payload the way the consumer does, with the published code taken as the site level. */
function pwApply(int $userId, int $revision, ?string $level, array $overrides = []): string
{
    $payload = pwMembership($userId, $revision, $level, $overrides);
    expect(MembershipContract::errors($payload))->toBe([]);
    $change = MembershipContract::change($payload);

    return pwGrants()->applySubscription($change, PwState::$app->make(LevelMap::class)->level($change->level));
}

function pwLevelOf(int $userId): string
{
    $paywall = PwState::$app->make(Paywall::class);
    $paywall->forget();

    return $paywall->level($userId);
}

const PW_FIVE = 'five levels';

beforeEach(function () {
    $this->levels = pwLevelSets()[PW_FIVE][0];
    pwBoot($this->levels);
});

it('gives the level of a subscription without a new sign-in and raises the access revision (scenario 4)', function () {
    $user = pwUser();
    $session = pwSignedIn($user);
    $refresher = PwState::$app->make(SessionRefresher::class);
    $refresher->refresh($session);

    expect(pwApply($user, 1, 'plus'))->toBe(LevelGrants::APPLIED)
        ->and(pwGroupsOf($user))->toBe(['Plus readers'])
        ->and(pwGrants()->addedGroups($user))->toBe(['Plus readers'])
        ->and(pwRevision($user))->toBe(1)
        ->and(pwLevelOf($user))->toBe('plus')
        ->and($refresher->refresh($session))->toBeTrue()
        ->and($session['webDocgroups'])->toBe([pwDocGroupOf('Plus readers')]);
});

it('works with any level codes', function (array $levels) {
    pwBoot($levels);
    $user = pwUser();
    $top = Levels::fromConfig($levels)->highest();

    expect(pwApply($user, 1, $top->code))->toBe(LevelGrants::APPLIED)
        ->and(pwGroupsOf($user))->toBe([$top->groups[0]])
        ->and(pwLevelOf($user))->toBe($top->code)
        ->and(pwApply($user, 2, null))->toBe(LevelGrants::APPLIED)
        ->and(pwGroupsOf($user))->toBe([])
        ->and(pwLevelOf($user))->toBe(Levels::fromConfig($levels)->lowest()->code);
})->with(pwLevelSets());

it('moves the member between level groups on an upgrade and a downgrade', function () {
    $user = pwUser();
    pwApply($user, 1, 'plus');

    expect(pwApply($user, 2, 'pro', ['reason' => 'upgraded']))->toBe(LevelGrants::APPLIED)
        ->and(pwGroupsOf($user))->toBe(['Pro readers'])
        ->and(pwApply($user, 3, 'plus', ['reason' => 'downgraded']))->toBe(LevelGrants::APPLIED)
        ->and(pwGroupsOf($user))->toBe(['Plus readers'])
        ->and(pwGrants()->addedGroups($user))->toBe(['Plus readers'])
        ->and(pwRevision($user))->toBe(3);
});

it('never flips a level back on a late or repeated event', function () {
    $user = pwUser();
    pwApply($user, 2, 'pro', ['reason' => 'upgraded']);

    // Revision 1 arrives after 2: older than the state, ignored.
    expect(pwApply($user, 1, 'plus'))->toBe(LevelGrants::STALE)
        ->and(pwApply($user, 2, 'pro'))->toBe(LevelGrants::EXISTING)
        ->and(pwGroupsOf($user))->toBe(['Pro readers']);

    // After the end, a replayed "subscribed" cannot bring the level back: the source row keeps its revision.
    expect(pwApply($user, 3, null, ['reason' => 'grace_expired']))->toBe(LevelGrants::APPLIED)
        ->and(pwGroupsOf($user))->toBe([])
        ->and(pwApply($user, 2, 'pro'))->toBe(LevelGrants::STALE)
        ->and(pwGroupsOf($user))->toBe([])
        ->and(DB::table(LevelGrants::SOURCES)->where('user_id', $user)->value('revision'))->toBe(3);
});

it('applies the newest state without waiting for a missing revision', function () {
    $user = pwUser();

    expect(pwApply($user, 5, 'team'))->toBe(LevelGrants::APPLIED)
        ->and(pwGroupsOf($user))->toBe(['Team readers'])
        ->and(pwApply($user, 4, null))->toBe(LevelGrants::STALE);
});

it('keeps the subscriptions of each environment apart', function () {
    pwBoot($this->levels, ['orders' => ['environments' => ['live', 'test']]]);
    $user = pwUser();
    pwApply($user, 1, 'plus');

    expect(pwApply($user, 1, 'pro', ['environment' => 'test']))->toBe(LevelGrants::APPLIED)
        ->and(pwGroupsOf($user))->toBe(['Plus readers', 'Pro readers'])
        ->and(pwApply($user, 2, null, ['environment' => 'test']))->toBe(LevelGrants::APPLIED)
        ->and(pwGroupsOf($user))->toBe(['Plus readers']);
});

it('keeps a level that another source still gives', function () {
    $user = pwUser();
    pwApply($user, 1, 'pro');
    pwGrants()->manual($user, 'pro', 'Press pass', 'manager:1');

    expect(pwApply($user, 2, null))->toBe(LevelGrants::APPLIED)
        ->and(pwGroupsOf($user))->toBe(['Pro readers'])
        ->and(pwLevelOf($user))->toBe('pro')
        ->and(pwGrants()->manual($user, null, 'Press pass ended', 'manager:1'))->toBeTrue()
        ->and(pwGroupsOf($user))->toBe([]);
});

it('tracks each level apart: ending the higher source leaves the lower level', function () {
    $user = pwUser();
    pwGrants()->manual($user, 'plus', 'Comp', 'manager:1');
    pwApply($user, 1, 'team');

    expect(pwGroupsOf($user))->toBe(['Plus readers', 'Team readers'])
        ->and(pwLevelOf($user))->toBe('team')
        ->and(pwApply($user, 2, null))->toBe(LevelGrants::APPLIED)
        ->and(pwGroupsOf($user))->toBe(['Plus readers'])
        ->and(pwLevelOf($user))->toBe('plus');
});

it('leaves a level group an admin gave alone', function () {
    $user = pwUser('Plus readers');

    expect(pwApply($user, 1, 'plus'))->toBe(LevelGrants::APPLIED)
        ->and(pwGrants()->addedGroups($user))->toBe([])
        ->and(pwRevision($user))->toBe(0)
        ->and(pwApply($user, 2, null))->toBe(LevelGrants::APPLIED)
        ->and(pwGroupsOf($user))->toBe(['Plus readers']);
});

it('forgets a membership it added once an admin removed it, and never takes a later one', function () {
    $user = pwUser();
    pwApply($user, 1, 'plus');
    DB::table('member_groups')->where('member', $user)->delete();

    // The source still gives plus: the membership is restored and is the package's again.
    expect(pwGrants()->sync($user))->toBeTrue()
        ->and(pwGroupsOf($user))->toBe(['Plus readers']);

    DB::table('member_groups')->where('member', $user)->delete();
    pwApply($user, 2, null);
    DB::table('member_groups')->insert(['user_group' => pwGroup('Plus readers'), 'member' => $user]);

    expect(pwGrants()->addedGroups($user))->toBe([])
        ->and(pwGrants()->sync($user))->toBeFalse()
        ->and(pwGroupsOf($user))->toBe(['Plus readers']);
});

it('leaves a level group it added once the level configuration no longer names it', function () {
    $user = pwUser();
    $other = pwUser();
    pwApply($user, 1, 'pro');
    pwApply($other, 1, 'enterprise');
    pwGroup('Premium readers');

    // "Pro readers" renamed to "Premium readers" in the configuration, the enterprise level removed.
    $levels = array_values(array_filter(pwLevelSets()[PW_FIVE][0], static fn (array $l): bool => $l['code'] !== 'enterprise'));
    $levels[2]['group'] = 'Premium readers';
    PwState::$app['config']->set('cms.settings.aPaywall.levels', $levels);
    PwState::$app->forgetInstance(Levels::class);
    PwState::$app->forgetInstance(LevelGrants::class);

    expect(pwGrants()->sync($user))->toBeTrue()
        ->and(pwGroupsOf($user))->toBe(['Premium readers'])
        ->and(pwGrants()->addedGroups($user))->toBe(['Premium readers'])
        ->and(pwGrants()->sync($other))->toBeTrue()
        ->and(pwGroupsOf($other))->toBe([])
        ->and(pwGrants()->addedGroups($other))->toBe([])
        ->and(pwGrants()->sync($other))->toBeFalse();
});

it('joins the first group of a level with several, and none when the member has one of them', function () {
    $user = pwUser();
    $admin = pwUser('Team admins');

    pwApply($user, 1, 'team');
    pwApply($admin, 1, 'team');

    expect(pwGroupsOf($user))->toBe(['Team readers'])
        ->and(pwGroupsOf($admin))->toBe(['Team admins'])
        ->and(pwGrants()->addedGroups($admin))->toBe([]);
});

it('stores nothing when the level group is missing, so a redelivery applies it', function () {
    $user = pwUser();
    DB::table('membergroup_names')->where('name', 'Pro readers')->update(['name' => 'Renamed']);

    expect(fn () => pwApply($user, 1, 'pro'))->toThrow(MissingGroup::class, 'Pro readers')
        ->and(DB::table(LevelGrants::SOURCES)->count())->toBe(0)
        ->and(pwRevision($user))->toBe(0);

    DB::table('membergroup_names')->where('name', 'Renamed')->update(['name' => 'Pro readers']);

    expect(pwApply($user, 1, 'pro'))->toBe(LevelGrants::APPLIED)
        ->and(pwGroupsOf($user))->toBe(['Pro readers']);
});

it('records past due with the access end, and clears it on recovery', function () {
    $user = pwUser();
    pwApply($user, 1, 'plus');
    pwApply($user, 2, 'plus', ['past_due' => true, 'reason' => 'past_due', 'access_until' => '2026-12-17T10:00:00.000Z']);

    expect(pwGrants()->pastDue($user))->toMatchArray(['level' => 'plus', 'access_until' => '2026-12-17 10:00:00'])
        ->and(pwGroupsOf($user))->toBe(['Plus readers']);

    pwApply($user, 3, 'plus', ['reason' => 'recovered']);
    expect(pwGrants()->pastDue($user))->toBeNull();
});

it('takes the levels lock first, then the group locks sorted by group id', function () {
    $user = pwUser();
    $log = [];
    DB::listen(function ($query) use (&$log): void {
        if (str_contains(strtolower($query->sql), 'paywall_locks') && str_starts_with(strtolower($query->sql), 'select')) {
            $log[] = (string) $query->bindings[0];
        }
    });

    pwApply($user, 1, 'pro');
    $ids = array_map(static fn (string $name): int => pwGroup($name), ['Plus readers', 'Pro readers', 'Team readers', 'Team admins', 'Enterprise readers']);
    sort($ids);

    // CourseMembership::lock() takes the levels lock again (a no-op in the same transaction) before the group locks.
    expect($log)->toBe(array_merge(['levels:' . $user, 'levels:' . $user], array_map(static fn (int $id): string => 'group:' . $user . ':' . $id, $ids)));
});

it('asks a manual level for a reason and a level above the lowest', function () {
    $user = pwUser();

    expect(fn () => pwGrants()->manual($user, 'plus', '  ', 'manager:1'))->toThrow(InvalidArgumentException::class, 'reason')
        ->and(fn () => pwGrants()->manual($user, 'basic', 'Comp', 'manager:1'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => pwGrants()->manual($user, 'nope', 'Comp', 'manager:1'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => pwGrants()->manual(0, 'plus', 'Comp', 'manager:1'))->toThrow(InvalidArgumentException::class)
        ->and(DB::table(LevelGrants::SOURCES)->count())->toBe(0);

    pwGrants()->manual($user, 'plus', 'Press', 'manager:3');
    expect(pwGrants()->sources($user)[0])->toMatchArray(['source' => 'manual', 'level' => 'plus', 'note' => 'Press', 'actor' => 'manager:3']);
});

it('maps plans before levels and published levels to site levels, and refuses a code that names none', function () {
    $levels = PwState::$app->make(Levels::class);
    $map = LevelMap::fromConfig(['from_plans' => ['team-yearly' => 'enterprise'], 'from_levels' => ['bronze' => 'plus']], $levels);

    expect($map->level('team'))->toBe('team')
        ->and($map->level('team', 'team-yearly'))->toBe('enterprise')
        ->and($map->level('team', 'team-monthly'))->toBe('team')
        ->and($map->level('bronze', 'other'))->toBe('plus')
        ->and($map->level(null, 'team-yearly'))->toBeNull()
        ->and($map->level('bronze'))->toBe('plus')
        ->and($map->level(null))->toBeNull()
        // An unknown code is never resolved to some level (Levels::resolve() would give the highest).
        ->and(fn () => $map->level('platinum'))->toThrow(UnmappedLevel::class, 'platinum')
        ->and(LevelMap::problems(['from_levels' => ['x' => 'platinum']], $levels))->toHaveCount(1)
        ->and(LevelMap::problems(['from_levels' => 'oops'], $levels))->toHaveCount(1)
        ->and(LevelMap::problems(['from_plans' => ['x' => 'pro']], $levels))->toBe([])
        ->and(implode("\n", LevelMap::problems(['from_plans' => ['x' => 'platinum']], $levels)))->toContain('`subscriptions.from_plans`: "x" must map to one of the levels')
        ->and(LevelMap::problems(['from_plans' => 'oops'], $levels))->toHaveCount(1)
        // An all-digit code becomes an integer key in PHP and still maps.
        ->and(LevelMap::fromConfig(['from_levels' => ['2026' => 'pro']], $levels)->level('2026'))->toBe('pro')
        ->and(LevelMap::problems(['from_levels' => [2026 => 'pro']], $levels))->toBe([]);
});

it('checks every member of the membership contract', function () {
    $valid = pwMembership(7, 1, 'plus', ['plan_code' => 'plus-monthly', 'access_until' => '2026-12-17T10:00:00+01:00']);

    expect(MembershipContract::errors($valid))->toBe([])
        ->and(MembershipContract::change($valid)->accessUntil?->format('H:i'))->toBe('09:00')
        ->and(array_keys(MembershipContract::errors(['local_user_id' => '0', 'environment' => 'prod', 'level' => 'Top!',
            'past_due' => 'no', 'reason' => 'x', 'revision' => 0, 'changed_at' => 'yesterday'])))
        ->toBe(['/local_user_id', '/environment', '/level', '/past_due', '/reason', '/revision', '/changed_at']);
});

it('shows a past due member a notice with the access end, uncached only (scenario 8)', function () {
    PwState::$app['config']->set('cms.settings.aPaywall.subscriptions.billing_page', '/account/billing');
    PwState::$app->forgetInstance(Elcreator\aPaywall\Content\PastDueBanner::class);
    $banner = PwState::$app->make(Elcreator\aPaywall\Content\PastDueBanner::class);
    $user = pwUser();
    pwApply($user, 1, 'plus');
    PwState::$site->userId = $user;

    expect($banner->render())->toBe('');

    pwApply($user, 2, 'plus', ['past_due' => true, 'reason' => 'past_due', 'access_until' => '2026-12-17T10:00:00.000Z']);
    $html = $banner->render();

    expect($html)->toContain('Your Plus access continues for now.')->not->toContain('2026-12-17')
        ->toContain('href="/account/billing"')->toContain('Update payment method')
        ->and(PwState::$headers)->toContain('Vary: Cookie');

    PwState::$site->userId = pwUser();
    expect($banner->render())->toBe('');

    PwState::$site->userId = $user;
    PwState::$site->buildingPageCache = true;
    expect($banner->render())->toBe('')
        ->and(PwState::$site->warnings)->toContain('aPaywall: [[aPaywallPastDue]] was called cached; call it uncached as [!aPaywallPastDue!].');

    // Ended by the grace window: no level, no notice.
    PwState::$site->buildingPageCache = false;
    pwApply($user, 3, null, ['reason' => 'grace_expired']);
    expect($banner->render())->toBe('');
});

it('gives, shows and takes a manual level from the command line, with a reason', function () {
    $user = pwUser();
    $run = function (array $input) use (&$output): int {
        $command = new Elcreator\aPaywall\Console\LevelCommand();
        $command->setLaravel(PwState::$app);
        $output = new Symfony\Component\Console\Output\BufferedOutput();

        return $command->run(new Symfony\Component\Console\Input\ArrayInput($input), $output);
    };

    expect($run(['user' => (string) $user, 'level' => 'pro']))->toBe(1)
        ->and($output->fetch())->toContain('--reason')
        ->and($run(['user' => (string) $user, 'level' => 'nope', '--reason' => 'Comp']))->toBe(1)
        ->and($run(['user' => (string) $user, 'level' => 'pro', '--reason' => 'Press pass']))->toBe(0)
        ->and($output->fetch())->toContain('is at level pro')->toContain('manual pro (Press pass)')
        ->and(pwGroupsOf($user))->toBe(['Pro readers'])
        ->and(pwGrants()->sources($user)[0]['actor'])->toBe('cli')
        ->and($run(['user' => (string) $user, '--revoke' => true, '--reason' => 'Ended']))->toBe(0)
        ->and(pwGroupsOf($user))->toBe([])
        ->and($run(['user' => (string) $user, '--sync' => true]))->toBe(0)
        ->and($output->fetch())->toContain('is at level basic');
});

it('refuses a manual level for a web user that does not exist, before writing anything', function () {
    $ghost = pwUser() + 1000;
    $source = fn () => DB::table(LevelGrants::SOURCES)->where('user_id', $ghost)->count();

    expect(fn () => pwGrants()->manual($ghost, 'pro', 'Comp', 'cli'))->toThrow(InvalidArgumentException::class, 'there is no web user ' . $ghost)
        ->and(fn () => pwGrants()->manual($ghost, null, 'Ended', 'cli'))->toThrow(InvalidArgumentException::class)
        ->and($source())->toBe(0);

    $command = new Elcreator\aPaywall\Console\LevelCommand();
    $command->setLaravel(PwState::$app);
    $output = new Symfony\Component\Console\Output\BufferedOutput();

    expect($command->run(new Symfony\Component\Console\Input\ArrayInput(['user' => (string) $ghost, 'level' => 'pro', '--reason' => 'Comp']), $output))->toBe(1)
        ->and($output->fetch())->toContain('there is no web user')
        ->and($source())->toBe(0);
});

it('keeps a retired level group that a purchase still needs, and leaves it once the purchase is refunded', function () {
    $user = pwUser();
    $levels = pwLevelSets()[PW_FIVE][0];
    pwShop($levels, ['products' => ['COURSE-X' => ['label' => 'Course X', 'group' => 'Course X readers']]]);
    pwApply($user, 1, 'pro');

    // "Pro readers" stops being the pro level's group and becomes the group of the course.
    pwGroup('Premium readers');
    $levels[2]['group'] = 'Premium readers';
    PwState::$app['config']->set('cms.settings.aPaywall.levels', $levels);
    PwState::$app['config']->set('cms.settings.aPaywall.products', ['COURSE-X' => ['label' => 'Course X', 'group' => 'Pro readers']]);
    foreach ([Levels::class, LevelGrants::class, Catalog::class, PurchaseReconciler::class] as $abstract) {
        PwState::$app->forgetInstance($abstract);
    }

    PwState::$app->make(PurchaseReconciler::class)->apply(pwOrder($user, ['COURSE-X']));
    pwGrants()->sync($user);

    expect(pwGroupsOf($user))->toBe(['Premium readers', 'Pro readers']);

    // The level's ownership stays with the membership: the refund leaves a group no holder needs.
    PwState::$app->make(PurchaseReconciler::class)->refunded('scommerce', '501', 'live');

    expect(pwGroupsOf($user))->toBe(['Premium readers'])
        ->and(pwGrants()->addedGroups($user))->toBe(['Premium readers']);
});

it('does not treat a membership in a deleted and recreated group as the level\'s', function () {
    $user = pwUser();
    pwApply($user, 1, 'plus');
    expect(pwGrants()->addedGroups($user))->toBe(['Plus readers']);

    // The group is deleted in EVO and created again under the same name, an admin adds the user.
    DB::table('member_groups')->where('member', $user)->delete();
    DB::table('membergroup_names')->where('id', pwGroup('Plus readers'))->delete();
    $id = (int) DB::table('membergroup_names')->insertGetId(['name' => 'Plus readers']);
    DB::table('member_groups')->insert(['user_group' => $id, 'member' => $user]);
    pwApply($user, 2, null);

    expect(pwGrants()->sync($user))->toBeFalse()
        ->and(pwGroupsOf($user))->toBe(['Plus readers'])
        ->and(pwGrants()->addedGroups($user))->toBe([]);
});

/**
 * COURSE-P gives "Pro readers", then the pro level is reconfigured to that group. The purchase
 * services keep the catalog resolved before, as rights granted under the old configuration do.
 */
function pwSharedGroupShop(): void
{
    $levels = pwLevelSets()[PW_FIVE][0];
    $before = $levels;
    $before[2]['group'] = 'Pro old';
    pwShop($before, ['products' => ['COURSE-P' => ['label' => 'Course P', 'group' => 'Pro readers']]]);
    PwState::$app->make(Catalog::class);

    PwState::$app['config']->set('cms.settings.aPaywall.levels', $levels);
    foreach ([Levels::class, LevelGrants::class, LevelMap::class] as $abstract) {
        PwState::$app->forgetInstance($abstract);
    }
}

function pwBuyShared(int $userId, string $orderId = '501'): void
{
    PwState::$app->make(PurchaseReconciler::class)->apply(pwOrder($userId, ['COURSE-P'], id: $orderId));
}

function pwRefundShared(string $orderId = '501'): void
{
    PwState::$app->make(PurchaseReconciler::class)->refunded('scommerce', $orderId, 'live');
}

it('keeps a shared group while a purchase or a level holds it, whichever came first', function (array $steps) {
    pwSharedGroupShop();
    $user = pwUser();
    $revision = 0;
    $do = [
        'buy' => static fn () => pwBuyShared($user),
        'refund' => static fn () => pwRefundShared(),
        'level' => static function () use ($user, &$revision): void { pwApply($user, ++$revision, 'pro'); },
        'end' => static function () use ($user, &$revision): void { pwApply($user, ++$revision, null); },
    ];

    foreach ($steps as $i => $step) {
        $do[$step]();
        $last = $i === count($steps) - 1;
        expect(pwGroupsOf($user))->toBe($last ? [] : ['Pro readers']);
    }

    expect(pwGrants()->addedGroups($user))->toBe([])
        ->and(DB::table('paywall_entitlements')->where('user_id', $user)->where('group_added', true)->exists())->toBeFalse();
})->with([
    'purchase, level, refund, end' => [['buy', 'level', 'refund', 'end']],
    'purchase, level, end, refund' => [['buy', 'level', 'end', 'refund']],
    'level, purchase, end, refund' => [['level', 'buy', 'end', 'refund']],
    'level, purchase, refund, end' => [['level', 'buy', 'refund', 'end']],
]);

it('never removes a shared group an admin gave, whatever the package grants and revokes', function (array $steps) {
    pwSharedGroupShop();
    $user = pwUser('Pro readers');
    $revision = 0;

    foreach ($steps as $step) {
        match ($step) {
            'buy' => pwBuyShared($user),
            'refund' => pwRefundShared(),
            'level' => pwApply($user, ++$revision, 'pro'),
            'end' => pwApply($user, ++$revision, null),
        };
        expect(pwGroupsOf($user))->toBe(['Pro readers']);
    }

    expect(pwGrants()->addedGroups($user))->toBe([]);
})->with([
    'purchase, level, refund, end' => [['buy', 'level', 'refund', 'end']],
    'level, purchase, end, refund' => [['level', 'buy', 'end', 'refund']],
]);

it('forgets a shared membership an admin removed, and keeps the one the admin gives back', function () {
    pwSharedGroupShop();
    $user = pwUser();
    pwBuyShared($user);
    pwApply($user, 1, 'pro');
    DB::table('member_groups')->where('member', $user)->delete();
    pwRefundShared();
    pwApply($user, 2, null);
    DB::table('member_groups')->insert(['user_group' => pwGroup('Pro readers'), 'member' => $user]);

    expect(pwGrants()->sync($user))->toBeFalse()
        ->and(pwGroupsOf($user))->toBe(['Pro readers']);
});

it('keeps a course group bought earlier and later made a level group while the level holds it (review W03d)', function (bool $syncFirst) {
    $levels = pwLevelSets()[PW_FIVE][0];
    pwShop($levels, ['products' => ['COURSE-X' => ['label' => 'Course X', 'group' => 'Course X readers']]]);
    $user = pwUser();
    PwState::$app->make(PurchaseReconciler::class)->apply(pwOrder($user, ['COURSE-X']));

    // The course moves to a group of its own; its earlier right still names the old group.
    pwCourseGroup('Course X new');
    $levels[2]['group'] = 'Course X readers';
    PwState::$app['config']->set('cms.settings.aPaywall.levels', $levels);
    PwState::$app['config']->set('cms.settings.aPaywall.products', ['COURSE-X' => ['label' => 'Course X', 'group' => 'Course X new']]);
    foreach ([Levels::class, LevelGrants::class, LevelMap::class, Catalog::class, PurchaseReconciler::class] as $abstract) {
        PwState::$app->forgetInstance($abstract);
    }

    pwApply($user, 1, 'pro');
    if ($syncFirst) {
        pwGrants()->sync($user);
    }
    pwRefundShared();

    expect(pwGroupsOf($user))->toBe(['Course X readers'])
        ->and(pwLevelOf($user))->toBe('pro');

    pwApply($user, 2, null);

    expect(pwGroupsOf($user))->toBe([]);
})->with(['without a level sync' => false, 'after a level sync' => true]);

it('forgets a level group an admin removed while the level is kept by another of its groups', function () {
    $user = pwUser();
    pwApply($user, 1, 'team');
    DB::table('member_groups')->where('member', $user)->delete();
    DB::table('member_groups')->insert(['user_group' => pwGroup('Team admins'), 'member' => $user]);

    expect(pwGrants()->sync($user))->toBeFalse()
        ->and(pwGrants()->addedGroups($user))->toBe([]);

    DB::table('member_groups')->insert(['user_group' => pwGroup('Team readers'), 'member' => $user]);
    pwApply($user, 2, null);

    expect(pwGroupsOf($user))->toBe(['Team admins', 'Team readers'])
        ->and(pwGrants()->addedGroups($user))->toBe([]);
});

it('keeps a bought group a held level was moved to, refunded before any level sync', function () {
    $levels = pwLevelSets()[PW_FIVE][0];
    pwShop($levels, ['products' => ['COURSE-X' => ['label' => 'Course X', 'group' => 'Course X readers']]]);
    $user = pwUser();
    pwApply($user, 1, 'pro');
    PwState::$app->make(PurchaseReconciler::class)->apply(pwOrder($user, ['COURSE-X']));

    // The pro level moves to the course's group, which moves to a new one; no level sync runs before the refund.
    pwCourseGroup('Course X new');
    $levels[2]['group'] = 'Course X readers';
    PwState::$app['config']->set('cms.settings.aPaywall.levels', $levels);
    PwState::$app['config']->set('cms.settings.aPaywall.products', ['COURSE-X' => ['label' => 'Course X', 'group' => 'Course X new']]);
    foreach ([Levels::class, LevelGrants::class, LevelMap::class, Catalog::class, PurchaseReconciler::class] as $abstract) {
        PwState::$app->forgetInstance($abstract);
    }

    pwRefundShared();

    expect(pwGroupsOf($user))->toBe(['Course X readers', 'Pro readers']);

    pwApply($user, 2, null);

    expect(pwGroupsOf($user))->toBe([])
        ->and(pwGrants()->addedGroups($user))->toBe([]);
});

it('ends a level whose source ended while another held level has lost its group, and reports that group (review W03f)', function () {
    $user = pwUser();
    pwGrants()->manual($user, 'plus', 'Comp', 'manager:1');
    pwApply($user, 1, 'pro');
    DB::table('membergroup_names')->where('name', 'Plus readers')->delete();

    expect(pwApply($user, 2, null))->toBe(LevelGrants::APPLIED)
        ->and(pwGroupsOf($user))->not->toContain('Pro readers')
        ->and(pwGrants()->missingGroups())->toBe(['Plus readers'])
        ->and(pwGrants()->sync($user))->toBeFalse()
        ->and(pwGrants()->missingGroups())->toBe(['Plus readers']);
});

it('stops counting subscriptions of an environment taken out of the configuration once the levels are synced (review W03f)', function () {
    pwBoot($this->levels, ['orders' => ['environments' => ['live', 'test']]]);
    $tester = pwUser();
    $member = pwUser();
    pwApply($tester, 1, 'pro', ['environment' => 'test']);
    pwApply($member, 1, 'plus');

    PwState::$app['config']->set('cms.settings.aPaywall.orders.environments', ['live']);
    foreach ([Elcreator\aPaywall\Purchases\OrderPolicy::class, Elcreator\aPaywall\Purchases\Entitlements::class, Elcreator\aPaywall\Access\GroupHolders::class, LevelGrants::class] as $service) {
        PwState::$app->forgetInstance($service);
    }

    expect(pwGroupsOf($tester))->toBe(['Pro readers'])
        ->and(pwGrants()->sync($tester))->toBeTrue()
        ->and(pwGroupsOf($tester))->toBe([])
        ->and(pwGrants()->addedGroups($tester))->toBe([])
        ->and(pwGrants()->sync($member))->toBeFalse()
        ->and(pwGroupsOf($member))->toBe(['Plus readers']);
});
