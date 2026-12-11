<?php

use Elcreator\aPaywall\Credits\Credits;
use Elcreator\aPaywall\Purchases\Entitlements;
use Elcreator\aPaywall\Purchases\PurchaseReconciler;
use Elcreator\aPaywall\Support\Locks;
use Illuminate\Support\Facades\DB;

function pwLockReconciler(): PurchaseReconciler
{
    return PwState::$app->make(PurchaseReconciler::class);
}

/**
 * Records the locks taken, in order: an order's row as `order:<id>`, named locks by name.
 *
 * @return ArrayObject<int, string>
 */
function pwLockLog(): ArrayObject
{
    $log = new ArrayObject();
    DB::listen(function ($query) use ($log): void {
        $sql = strtolower($query->sql);

        if (str_contains($sql, 'for update') || (str_starts_with($sql, 'select') && (str_contains($sql, 'paywall_locks') || str_contains($sql, 'paywall_orders')))) {
            if (str_contains($sql, 'paywall_locks')) {
                $log[] = (string) $query->bindings[0];
            } elseif (str_contains($sql, 'paywall_orders') && str_contains($sql, 'limit')) {
                $log[] = 'order:' . $query->bindings[1];
            }
        }
    });

    return $log;
}

/** Throws once, right after the first query matching $pattern. */
function pwFailAfter(string $pattern): void
{
    $armed = true;
    DB::listen(function ($query) use (&$armed, $pattern): void {
        if ($armed && preg_match($pattern, strtolower($query->sql))) {
            $armed = false;

            throw new RuntimeException('Injected failure.');
        }
    });
}

it('takes the order lock first, then the course group locks sorted by group id', function () {
    pwShop(pwLevelSets()['two levels'][0]);
    $buyer = pwUser();
    $x = pwGroup('Course X readers');
    $y = pwGroup('Course Y readers');
    $sorted = $x < $y ? ["group:{$buyer}:{$x}", "group:{$buyer}:{$y}"] : ["group:{$buyer}:{$y}", "group:{$buyer}:{$x}"];
    $log = pwLockLog();

    pwLockReconciler()->apply(pwOrder($buyer, ['COURSE-Y', 'COURSE-X'], id: '901'));
    expect($log->getArrayCopy())->toBe(['order:901', "spend:{$buyer}:COURSE-X", "spend:{$buyer}:COURSE-Y", "levels:{$buyer}", ...$sorted]);

    $log->exchangeArray([]);
    pwLockReconciler()->refunded('scommerce', '901', 'live');
    expect($log->getArrayCopy())->toBe(['order:901', "levels:{$buyer}", ...$sorted]);

    // A spend has no order: its own lock first, then the levels and group locks.
    pwCredits($buyer, 1);
    $log->exchangeArray([]);
    expect(PwState::$app->make(Credits::class)->spend($buyer, 'COURSE-Y'))->toBe(Credits::SPENT)
        ->and($log->getArrayCopy())->toBe(["spend:{$buyer}:COURSE-Y", "levels:{$buyer}", "group:{$buyer}:{$y}"]);
});

it('removes a course membership when two orders granting it are revoked in interleaved transactions', function () {
    pwShop(pwLevelSets()['two levels'][0]);
    $buyer = pwUser();
    pwLockReconciler()->apply(pwOrder($buyer, ['COURSE-X'], id: '701'));
    pwLockReconciler()->apply(pwOrder($buyer, ['COURSE-X'], id: '702'));
    $fired = false;

    // While the refund of 701 is between revoking its rows and checking the group, 702 is refunded.
    DB::listen(function ($query) use (&$fired): void {
        if (!$fired && str_starts_with(strtolower($query->sql), 'update') && str_contains($query->sql, 'paywall_entitlements')) {
            $fired = true;
            pwLockReconciler()->refunded('scommerce', '702', 'live');
        }
    });

    pwLockReconciler()->refunded('scommerce', '701', 'live');

    expect($fired)->toBeTrue()
        ->and(pwGroupsOf($buyer))->toBe([])
        ->and(DB::table('paywall_entitlements')->whereNull('revoked_at')->count())->toBe(0)
        ->and(pwRevision($buyer))->toBe(2);
});

it('rolls a grant back with its membership and revision, and a retry applies both', function () {
    pwShop(pwLevelSets()['two levels'][0]);
    $buyer = pwUser();
    pwFailAfter('/^insert (or ignore )?into .?member_groups/');

    expect(fn () => pwLockReconciler()->apply(pwOrder($buyer, ['COURSE-X'])))->toThrow(RuntimeException::class, 'Injected failure.');
    expect(pwGroupsOf($buyer))->toBe([])
        ->and(DB::table('paywall_entitlements')->count())->toBe(0)
        ->and(DB::table('paywall_orders')->count())->toBe(0)
        ->and(pwRevision($buyer))->toBe(0);

    expect(pwLockReconciler()->apply(pwOrder($buyer, ['COURSE-X']))->receipt())->toBe(['granted' => 1, 'existing' => 0, 'revoked' => 0])
        ->and(pwGroupsOf($buyer))->toBe(['Course X readers'])
        ->and(pwRevision($buyer))->toBe(1);
});

it('rolls a revoke back with its membership and revision, and a retry applies both', function () {
    pwShop(pwLevelSets()['two levels'][0]);
    $buyer = pwUser();
    pwLockReconciler()->apply(pwOrder($buyer, ['COURSE-X']));
    pwFailAfter('/^delete from .?member_groups/');

    expect(fn () => pwLockReconciler()->refunded('scommerce', '501', 'live'))->toThrow(RuntimeException::class, 'Injected failure.');
    expect(pwGroupsOf($buyer))->toBe(['Course X readers'])
        ->and(PwState::$app->make(Entitlements::class)->has($buyer, 'COURSE-X'))->toBeTrue()
        ->and(pwRevision($buyer))->toBe(1);

    expect(pwLockReconciler()->refunded('scommerce', '501', 'live')->receipt())->toBe(['granted' => 0, 'existing' => 0, 'revoked' => 1])
        ->and(pwGroupsOf($buyer))->toBe([])
        ->and(pwRevision($buyer))->toBe(2);
});

it('repairs a membership that does not match the rights on any re-run', function () {
    pwShop(pwLevelSets()['two levels'][0]);
    $buyer = pwUser();
    pwLockReconciler()->apply(pwOrder($buyer, ['COURSE-X']));

    // Lost by a failure the database did not roll back: the duplicate event puts it back.
    DB::table('member_groups')->where('member', $buyer)->delete();
    expect(pwLockReconciler()->apply(pwOrder($buyer, ['COURSE-X']))->receipt())->toBe(['granted' => 0, 'existing' => 1, 'revoked' => 0])
        ->and(pwGroupsOf($buyer))->toBe(['Course X readers'])
        ->and(pwRevision($buyer))->toBe(2);

    // Rows revoked but the membership left behind: a repeated refund takes it away.
    pwLockReconciler()->refunded('scommerce', '501', 'live');
    DB::table('member_groups')->insert(['user_group' => pwGroup('Course X readers'), 'member' => $buyer]);
    DB::table('paywall_entitlements')->update(['group_added' => true]);
    expect(pwLockReconciler()->refunded('scommerce', '501', 'live')->receipt())->toBe(['skipped' => 'nothing_to_revoke'])
        ->and(pwGroupsOf($buyer))->toBe([])
        ->and(pwRevision($buyer))->toBe(4);
});

it('charges one credit when two spends of a product race with live and test credits', function () {
    pwShop(pwLevelSets()['two levels'][0], ['orders' => ['environments' => ['live', 'test']]]);
    $user = pwUser();
    pwCredits($user, 1, 'in_test:downloads', '-1 day', '+5 days', 'test');
    pwCredits($user, 1, 'in_live:downloads');
    $credits = PwState::$app->make(Credits::class);
    $fired = false;
    $other = null;

    // The second request runs in full right after the first one's quick look.
    DB::listen(function ($query) use (&$fired, &$other, $credits, $user): void {
        if (!$fired && str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, 'paywall_entitlements')) {
            $fired = true;
            $other = $credits->spend($user, 'PACK-ALPHA');
        }
    });

    $first = $credits->spend($user, 'PACK-ALPHA');

    expect($fired)->toBeTrue()
        ->and([$first, $other])->toBe([Credits::ALREADY_AVAILABLE, Credits::SPENT])
        ->and((int) DB::table('paywall_credit_grants')->sum('spent'))->toBe(1)
        ->and(DB::table('paywall_entitlements')->where('origin', 'credit')->count())->toBe(1)
        ->and($credits->balance($user))->toBe(1);
});

it('serialises an order grant and a credit spend of one product, and keeps both rights', function () {
    pwShop(pwLevelSets()['two levels'][0]);
    $user = pwUser();
    pwCredits($user, 2);
    $credits = PwState::$app->make(Credits::class);
    $entitlements = PwState::$app->make(Entitlements::class);
    $fired = false;

    // The order is paid in full right after the spend's quick look: under the lock the spend sees it and charges nothing.
    DB::listen(function ($query) use (&$fired, $user): void {
        if (!$fired && str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, 'paywall_entitlements')) {
            $fired = true;
            pwLockReconciler()->apply(pwOrder($user, ['PACK-ALPHA'], id: '911'));
        }
    });

    expect($credits->spend($user, 'PACK-ALPHA'))->toBe(Credits::ALREADY_AVAILABLE)
        ->and($fired)->toBeTrue()
        ->and($credits->balance($user))->toBe(2);

    // The other way round: a product got with a credit, then bought; the refund leaves the credit right.
    expect($credits->spend($user, 'PACK-BETA'))->toBe(Credits::SPENT)
        ->and(pwLockReconciler()->apply(pwOrder($user, ['PACK-BETA'], id: '912'))->receipt())->toBe(['granted' => 1, 'existing' => 0, 'revoked' => 0])
        ->and(DB::table('paywall_entitlements')->where('sku', 'PACK-BETA')->pluck('origin')->sort()->values()->all())->toBe(['credit', 'order']);

    pwLockReconciler()->refunded('scommerce', '912', 'live');
    expect($entitlements->has($user, 'PACK-BETA'))->toBeTrue()
        ->and($credits->balance($user))->toBe(1)
        ->and(DB::table('paywall_entitlements')->where('sku', 'PACK-BETA')->whereNull('revoked_at')->value('origin'))->toBe('credit');
});


it('keeps allowance lock names within the lock column and distinct per environment and id', function () {
    $long = str_repeat('a', 128);
    $name = Locks::allowance('live', $long);

    expect(strlen($name))->toBeLessThanOrEqual(96)
        ->and(Locks::allowance('live', $long))->toBe($name)
        ->and(Locks::allowance('test', $long))->not->toBe($name)
        ->and(Locks::allowance('live', $long . 'b'))->not->toBe($name);

    $locks = PwState::$app->make(Locks::class);
    DB::transaction(function () use ($locks, $name): void {
        $locks->take($name);
        $locks->take($name);
    });

    expect(DB::table(Locks::TABLE)->where('name', $name)->count())->toBe(1);
});
