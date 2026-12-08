<?php

use Elcreator\aPaywall\Levels\Levels;
use Elcreator\aPaywall\Purchases\Entitlements;
use Elcreator\aPaywall\Purchases\MissingGroup;
use Elcreator\aPaywall\Purchases\PurchaseReconciler;
use Elcreator\aPaywall\Purchases\Rights;
use Elcreator\aPaywall\Purchases\Catalog;
use Illuminate\Support\Facades\DB;

function pwReconciler(): PurchaseReconciler
{
    return PwState::$app->make(PurchaseReconciler::class);
}

function pwHas(int $userId, string $sku): bool
{
    return PwState::$app->make(Entitlements::class)->has($userId, $sku);
}

it('grants the configured products of a paid order once, whatever repeats', function (array $levels) {
    pwShop($levels);
    $buyer = pwUser();
    $order = pwOrder($buyer, ['PACK-ALPHA', 'pack-beta', 'GIFT-25']);

    expect(pwReconciler()->apply($order)->receipt())->toBe(['granted' => 2, 'existing' => 0, 'revoked' => 0])
        ->and(pwReconciler()->apply($order)->receipt())->toBe(['granted' => 0, 'existing' => 2, 'revoked' => 0])
        ->and(pwHas($buyer, 'PACK-ALPHA'))->toBeTrue()
        ->and(pwHas($buyer, 'PACK-BETA'))->toBeTrue()
        ->and(pwHas($buyer, 'RAW-ONE'))->toBeFalse()
        ->and(pwHas(pwUser(), 'PACK-ALPHA'))->toBeFalse()
        ->and(DB::table('paywall_entitlements')->count())->toBe(2);
})->with(pwLevelSets());

it('grants nothing before full payment, to a guest, for unknown SKUs or in another environment', function () {
    pwShop(pwLevelSets()['two levels'][0]);
    $buyer = pwUser();

    expect(pwReconciler()->apply(pwOrder($buyer, ['PACK-ALPHA'], paymentStatus: 2))->receipt())->toBe(['skipped' => PurchaseReconciler::AWAITING])
        ->and(pwReconciler()->apply(pwOrder($buyer, ['PACK-ALPHA'], paymentStatus: 11))->receipt())->toBe(['skipped' => PurchaseReconciler::AWAITING])
        ->and(pwReconciler()->apply(pwOrder(0, ['PACK-ALPHA']))->receipt())->toBe(['skipped' => PurchaseReconciler::GUEST])
        ->and(pwReconciler()->apply(pwOrder($buyer, ['GIFT-25']))->receipt())->toBe(['skipped' => PurchaseReconciler::NO_PRODUCTS])
        ->and(pwReconciler()->apply(pwOrder($buyer, ['PACK-ALPHA'], environment: 'test'))->receipt())->toBe(['skipped' => PurchaseReconciler::OTHER_ENVIRONMENT])
        ->and(DB::table('paywall_entitlements')->count())->toBe(0);
});

it('revokes on refund, cancellation or deletion, and never grants that order again', function (array $change) {
    pwShop(pwLevelSets()['five levels'][0]);
    $buyer = pwUser();
    pwReconciler()->apply(pwOrder($buyer, ['PACK-ALPHA', 'RAW-ONE']));

    $report = $change === ['refund_event']
        ? pwReconciler()->refunded('scommerce', '501', 'live')
        : pwReconciler()->apply(pwOrder($buyer, ['PACK-ALPHA', 'RAW-ONE'], ...$change));

    expect($report->receipt())->toBe(['granted' => 0, 'existing' => 0, 'revoked' => 2])
        ->and(pwHas($buyer, 'PACK-ALPHA'))->toBeFalse()
        ->and(pwHas($buyer, 'RAW-ONE'))->toBeFalse();

    // A late "paid" report, a duplicate refund: nothing comes back, nothing is revoked twice.
    expect(pwReconciler()->apply(pwOrder($buyer, ['PACK-ALPHA', 'RAW-ONE']))->receipt())->toBe(['skipped' => PurchaseReconciler::REVOKED_EARLIER])
        ->and(pwReconciler()->refunded('scommerce', '501', 'live')->receipt())->toBe(['skipped' => 'nothing_to_revoke'])
        ->and(pwHas($buyer, 'PACK-ALPHA'))->toBeFalse()
        ->and(DB::table('paywall_orders')->where('order_id', '501')->value('state'))->toBe('revoked');
})->with([
    'refunded payment status' => [['paymentStatus' => 6]],
    'partly refunded' => [['paymentStatus' => 7]],
    'cancelled' => [['status' => 9]],
    'deleted' => [['deleted' => true]],
    'refund event while the shop still says paid' => [['refund_event']],
]);

it('takes back a refund that arrives before the capture', function () {
    pwShop(pwLevelSets()['two levels'][0]);
    $buyer = pwUser();

    expect(pwReconciler()->refunded('scommerce', '501', 'live')->receipt())->toBe(['skipped' => 'nothing_to_revoke'])
        ->and(pwReconciler()->apply(pwOrder($buyer, ['PACK-ALPHA']))->receipt())->toBe(['skipped' => PurchaseReconciler::REVOKED_EARLIER])
        ->and(pwHas($buyer, 'PACK-ALPHA'))->toBeFalse();
});

it('keeps other orders of the buyer when one is refunded', function () {
    pwShop(pwLevelSets()['two levels'][0]);
    $buyer = pwUser();
    pwReconciler()->apply(pwOrder($buyer, ['PACK-ALPHA'], id: '501'));
    pwReconciler()->apply(pwOrder($buyer, ['PACK-ALPHA', 'PACK-BETA'], id: '502'));

    pwReconciler()->refunded('scommerce', '502', 'live');

    expect(pwHas($buyer, 'PACK-ALPHA'))->toBeTrue()
        ->and(pwHas($buyer, 'PACK-BETA'))->toBeFalse();
});

it('adds a course buyer to the course group only, raises the revision and takes it away on refund', function (array $levels) {
    pwShop($levels);
    $levelGroup = pwGroupOf($levels, Levels::fromConfig($levels)->highest()->code);
    $buyer = pwUser($levelGroup);

    pwReconciler()->apply(pwOrder($buyer, ['COURSE-X']));

    expect(pwGroupsOf($buyer))->toBe(['Course X readers', $levelGroup])
        ->and(pwRevision($buyer))->toBe(1)
        ->and(PwState::$app->make(Elcreator\aPaywall\Access\MembershipRepository::class)->documentGroupIds($buyer))->toContain(pwDocGroupOf('Course X readers'));

    pwReconciler()->refunded('scommerce', '501', 'live');

    expect(pwGroupsOf($buyer))->toBe([$levelGroup])
        ->and(pwRevision($buyer))->toBe(2);
})->with([
    'five levels' => [pwLevelSets()['five levels'][0]],
    'two levels' => [pwLevelSets()['two levels'][0]],
]);

it('leaves a course group the buyer had before, and one another right still needs', function () {
    pwShop(pwLevelSets()['five levels'][0]);
    $member = pwUser('Course X readers');
    pwReconciler()->apply(pwOrder($member, ['COURSE-X'], id: '601'));
    pwReconciler()->refunded('scommerce', '601', 'live');

    expect(pwGroupsOf($member))->toBe(['Course X readers'])
        ->and(pwRevision($member))->toBe(0);

    $buyer = pwUser();
    pwReconciler()->apply(pwOrder($buyer, ['COURSE-X'], id: '602'));
    pwReconciler()->apply(pwOrder($buyer, ['COURSE-X'], id: '603'));
    pwReconciler()->refunded('scommerce', '602', 'live');

    expect(pwGroupsOf($buyer))->toBe(['Course X readers']);

    pwReconciler()->refunded('scommerce', '603', 'live');

    expect(pwGroupsOf($buyer))->toBe([]);
});

it('grants nothing of an order whose course group is missing', function () {
    pwShop(pwLevelSets()['five levels'][0]);
    DB::table('membergroup_names')->where('name', 'Course X readers')->delete();
    $buyer = pwUser();

    expect(fn () => pwReconciler()->apply(pwOrder($buyer, ['PACK-ALPHA', 'COURSE-X'])))->toThrow(MissingGroup::class, 'Course X readers');
    expect(DB::table('paywall_entitlements')->count())->toBe(0)
        ->and(DB::table('paywall_orders')->count())->toBe(0);
});

it('lets readers at a product level have it without buying, never visitors', function (array $levels) {
    pwShop($levels);
    $catalog = PwState::$app->make(Catalog::class);
    $rights = PwState::$app->make(Rights::class);
    $top = pwUserAt($levels, Levels::fromConfig($levels)->highest()->code);
    $low = pwUser();

    expect($rights->can($top, $catalog->get('PACK-LIB')))->toBeTrue()
        ->and($rights->can($top, $catalog->get('PACK-ALPHA')))->toBeFalse()
        ->and($rights->can($low, $catalog->get('PACK-LIB')))->toBeFalse()
        ->and($rights->can(0, $catalog->get('PACK-LIB')))->toBeFalse();

    // The level is read from the database on every call: losing the group loses the product.
    DB::table('member_groups')->where('member', $top)->delete();
    expect($rights->can($top, $catalog->get('PACK-LIB')))->toBeFalse();
})->with(pwLevelSets());

it('gives nothing for test payments on a live-only site, not even from rows already stored', function () {
    pwShop(pwLevelSets()['two levels'][0]);
    $buyer = pwUser();
    $credits = PwState::$app->make(Elcreator\aPaywall\Credits\Credits::class);
    $test = pwOrder($buyer, ['PACK-ALPHA'], environment: 'test');

    // Rows a test checkout left while `test` was listed, or that came in some other way.
    DB::table('paywall_entitlements')->insert(['user_id' => $buyer, 'sku' => 'PACK-BETA', 'origin' => 'order', 'order_source' => 'scommerce',
        'order_id' => '900', 'environment' => 'test', 'group_name' => '', 'group_added' => false, 'granted_at' => date('Y-m-d H:i:s')]);
    DB::table('paywall_credit_grants')->insert(['allowance_id' => 'in_test:downloads', 'user_id' => $buyer, 'environment' => 'test', 'quantity' => 3,
        'spent' => 0, 'period_start' => gmdate('Y-m-d H:i:s', time() - 86400), 'period_end' => gmdate('Y-m-d H:i:s', time() + 86400)]);

    expect(pwReconciler()->apply($test)->receipt())->toBe(['skipped' => PurchaseReconciler::OTHER_ENVIRONMENT])
        ->and(PwState::$app->make(Entitlements::class)->grantOrder($test, PwState::$app->make(Catalog::class)->get('PACK-ALPHA'), '', false))->toBeFalse()
        ->and(pwCredits($buyer, 2, 'in_t2:downloads', environment: 'test'))->toBeFalse()
        ->and(pwHas($buyer, 'PACK-ALPHA'))->toBeFalse()
        ->and(pwHas($buyer, 'PACK-BETA'))->toBeFalse()
        ->and(PwState::$app->make(Entitlements::class)->activeSkus($buyer))->toBe([])
        ->and(PwState::$app->make(Elcreator\aPaywall\Downloads\Downloads::class)->entries($buyer))->toBe([])
        ->and($credits->balance($buyer))->toBe(0)
        ->and($credits->nextExpiry($buyer))->toBeNull()
        ->and($credits->spend($buyer, 'PACK-ALPHA'))->toBe(Elcreator\aPaywall\Credits\Credits::NO_CREDITS)
        ->and(DB::table('paywall_credit_grants')->where('environment', 'test')->value('spent'))->toBe(0);

    // Live keeps working beside them.
    pwReconciler()->apply(pwOrder($buyer, ['PACK-ALPHA']));
    expect(pwHas($buyer, 'PACK-ALPHA'))->toBeTrue()
        ->and(PwState::$app->make(Entitlements::class)->activeSkus($buyer))->toBe(['PACK-ALPHA']);
});

it('honours test payments where test is listed, and only test ones on a test-only stand', function () {
    pwShop(pwLevelSets()['two levels'][0], ['orders' => ['environments' => ['live', 'test']]]);
    $buyer = pwUser();
    $credits = PwState::$app->make(Elcreator\aPaywall\Credits\Credits::class);

    pwReconciler()->apply(pwOrder($buyer, ['PACK-ALPHA'], environment: 'test'));
    expect(pwHas($buyer, 'PACK-ALPHA'))->toBeTrue()
        ->and(DB::table('paywall_entitlements')->value('environment'))->toBe('test')
        ->and(pwCredits($buyer, 1, 'in_t:downloads', environment: 'test'))->toBeTrue()
        ->and($credits->spend($buyer, 'PACK-BETA'))->toBe(Elcreator\aPaywall\Credits\Credits::SPENT)
        ->and(DB::table('paywall_entitlements')->where('origin', 'credit')->value('environment'))->toBe('test');

    pwShop(pwLevelSets()['two levels'][0], ['orders' => ['environments' => ['test']]]);
    $other = pwUser();
    expect(pwReconciler()->apply(pwOrder($other, ['PACK-ALPHA']))->receipt())->toBe(['skipped' => PurchaseReconciler::OTHER_ENVIRONMENT])
        ->and(pwCredits($other, 1, 'in_live:downloads'))->toBeFalse()
        ->and(pwHas($other, 'PACK-ALPHA'))->toBeFalse();
});

it('keeps the rights of a disputed order unless revoke_on_chargeback is on', function (bool $revoke) {
    pwShop(pwLevelSets()['two levels'][0], $revoke ? ['orders' => ['revoke_on_chargeback' => true]] : []);
    $buyer = pwUser();
    pwReconciler()->apply(pwOrder($buyer, ['PACK-ALPHA']));
    $report = pwReconciler()->apply(pwOrder($buyer, ['PACK-ALPHA'], paymentStatus: 8));

    if (!$revoke) {
        expect($report->receipt())->toBe(['skipped' => PurchaseReconciler::AWAITING])
            ->and(pwHas($buyer, 'PACK-ALPHA'))->toBeTrue()
            ->and(PwState::$app->make(Elcreator\aPaywall\Purchases\OrderPolicy::class)->revokeOnChargeback)->toBeFalse();

        return;
    }

    expect($report->receipt())->toBe(['granted' => 0, 'existing' => 0, 'revoked' => 1])
        ->and(pwHas($buyer, 'PACK-ALPHA'))->toBeFalse()
        ->and(DB::table('paywall_orders')->where('order_id', '501')->value('reason'))->toBe('chargeback')
        // Final: a won dispute reported as paid again brings nothing back.
        ->and(pwReconciler()->apply(pwOrder($buyer, ['PACK-ALPHA']))->receipt())->toBe(['skipped' => PurchaseReconciler::REVOKED_EARLIER]);
})->with(['default: kept' => [false], 'revoke_on_chargeback' => [true]]);

it('reads revoke_on_chargeback strictly', function () {
    expect(Elcreator\aPaywall\Purchases\OrderPolicy::fromConfig([])->revokeOnChargeback)->toBeFalse()
        ->and(Elcreator\aPaywall\Purchases\OrderPolicy::fromConfig(['revoke_on_chargeback' => 'yes'])->revokeOnChargeback)->toBeFalse()
        ->and(Elcreator\aPaywall\Purchases\OrderPolicy::fromConfig(['revoke_on_chargeback' => true])->disputePaymentStatuses)->toBe([8]);
});
