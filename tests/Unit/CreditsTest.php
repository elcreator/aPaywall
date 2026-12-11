<?php

use Elcreator\aPaywall\Credits\AllowanceContract;
use Elcreator\aPaywall\Credits\CreditRevocation;
use Elcreator\aPaywall\Credits\Credits;
use Elcreator\aPaywall\Purchases\Entitlements;
use Elcreator\aPaywall\Purchases\PurchaseReconciler;
use Illuminate\Support\Facades\DB;

function pwCreditService(): Credits
{
    return PwState::$app->make(Credits::class);
}

it('counts a grant once per allowance id and lapses unused credits at the period end', function () {
    pwShop(pwLevelSets()['two levels'][0]);
    $user = pwUser();

    expect(pwCredits($user, 1, 'in_1:downloads'))->toBeTrue()
        ->and(pwCredits($user, 1, 'in_1:downloads'))->toBeFalse()
        ->and(pwCredits($user, 12, 'in_year:downloads', '-1 day', '+364 days'))->toBeTrue()
        ->and(pwCredits($user, 5, 'in_old:downloads', '-60 days', '-30 days'))->toBeTrue()
        ->and(pwCredits($user, 5, 'in_next:downloads', '+30 days', '+60 days'))->toBeTrue()
        ->and(pwCredits(0, 1, 'in_guest:downloads'))->toBeFalse()
        ->and(pwCreditService()->balance($user))->toBe(13)
        ->and(pwCreditService()->balance(pwUser()))->toBe(0)
        ->and(pwCreditService()->nextExpiry($user)?->format('Y-m-d'))->toBe(gmdate('Y-m-d', time() + 29 * 86400));
});

it('spends the credit that lapses first on a product kept for good', function () {
    pwShop(pwLevelSets()['five levels'][0]);
    $user = pwUser();
    pwCredits($user, 1, 'in_year:downloads', '-1 day', '+300 days');
    pwCredits($user, 1, 'in_month:downloads', '-1 day', '+10 days');

    expect(pwCreditService()->spend($user, 'pack-alpha'))->toBe(Credits::SPENT)
        ->and(PwState::$app->make(Entitlements::class)->has($user, 'PACK-ALPHA'))->toBeTrue()
        ->and(DB::table('paywall_credit_grants')->where('allowance_id', 'in_month:downloads')->value('spent'))->toBe(1)
        ->and(pwCreditService()->balance($user))->toBe(1);

    // The period lapsing does not take the pack away.
    DB::table('paywall_credit_grants')->update(['period_end' => '2000-01-01 00:00:00']);
    expect(pwCreditService()->balance($user))->toBe(0)
        ->and(PwState::$app->make(Entitlements::class)->has($user, 'PACK-ALPHA'))->toBeTrue();
});

it('refuses spends that would waste or lack a credit', function () {
    pwShop(pwLevelSets()['five levels'][0]);
    $user = pwUser();
    $top = pwUserAt(pwLevelSets()['five levels'][0], 'enterprise');
    pwCredits($user, 1);
    pwCredits($top, 1, 'in_top:downloads');
    PwState::$app->make(PurchaseReconciler::class)->apply(pwOrder($user, ['PACK-BETA']));

    expect(pwCreditService()->spend(0, 'PACK-ALPHA'))->toBe(Credits::GUEST)
        ->and(pwCreditService()->spend($user, 'GIFT-25'))->toBe(Credits::UNKNOWN)
        ->and(pwCreditService()->spend($user, 'RAW-ONE'))->toBe(Credits::NOT_CREDITABLE)
        ->and(pwCreditService()->spend($user, 'PACK-BETA'))->toBe(Credits::ALREADY_AVAILABLE)
        ->and(pwCreditService()->spend($top, 'PACK-LIB'))->toBe(Credits::ALREADY_AVAILABLE)
        ->and(pwCreditService()->balance($user))->toBe(1)
        ->and(pwCreditService()->balance($top))->toBe(1)
        ->and(pwCreditService()->spend($user, 'PACK-ALPHA'))->toBe(Credits::SPENT)
        ->and(pwCreditService()->spend($user, 'PACK-ALPHA'))->toBe(Credits::ALREADY_AVAILABLE)
        ->and(pwCreditService()->spend($user, 'PACK-LIB'))->toBe(Credits::NO_CREDITS)
        ->and(PwState::$app->make(Entitlements::class)->has($user, 'PACK-LIB'))->toBeFalse();
});

it('rolls a spend back when a parallel request already got the product with a credit', function () {
    pwShop(pwLevelSets()['two levels'][0]);
    $user = pwUser();
    pwCredits($user, 2);
    // What the other request left: its credit row for the product, written after this request checked the rights.
    DB::table('paywall_entitlements')->insert(['user_id' => $user, 'sku' => 'PACK-ALPHA', 'origin' => 'credit', 'revoked_at' => '2026-01-01 00:00:00']);

    expect(pwCreditService()->spend($user, 'PACK-ALPHA'))->toBe(Credits::ALREADY_AVAILABLE)
        ->and(pwCreditService()->balance($user))->toBe(2)
        ->and(DB::table('paywall_entitlements')->count())->toBe(1);
});

it('never spends the same last credit twice', function () {
    pwShop(pwLevelSets()['two levels'][0]);
    $user = pwUser();
    pwCredits($user, 1);
    $raced = false;
    // Another request takes the credit right after this one listed the open grants.
    DB::connection()->listen(static function ($query) use (&$raced): void {
        if (!$raced && str_starts_with($query->sql, 'select "id" from "paywall_credit_grants"')) {
            $raced = true;
            DB::table('paywall_credit_grants')->update(['spent' => 1]);
        }
    });

    expect(pwCreditService()->spend($user, 'PACK-ALPHA'))->toBe(Credits::NO_CREDITS)
        ->and($raced)->toBeTrue()
        // The simulated other request shares this connection, so the rollback undoes its update too.
        ->and(DB::table('paywall_credit_grants')->value('spent'))->toBe(0)
        ->and(PwState::$app->make(Entitlements::class)->has($user, 'PACK-ALPHA'))->toBeFalse();
});

it('keeps credit packs and spent credits through a refund after partial use', function () {
    pwShop(pwLevelSets()['five levels'][0]);
    $user = pwUser();
    pwCredits($user, 2);
    pwCreditService()->spend($user, 'PACK-ALPHA');
    PwState::$app->make(PurchaseReconciler::class)->apply(pwOrder($user, ['PACK-ALPHA', 'PACK-BETA']));

    PwState::$app->make(PurchaseReconciler::class)->refunded('scommerce', '501', 'live');
    PwState::$app->make(PurchaseReconciler::class)->refunded('scommerce', '501', 'live');

    $entitlements = PwState::$app->make(Entitlements::class);
    expect($entitlements->has($user, 'PACK-ALPHA'))->toBeTrue()
        ->and($entitlements->has($user, 'PACK-BETA'))->toBeFalse()
        ->and(pwCreditService()->balance($user))->toBe(1)
        ->and(DB::table('paywall_entitlements')->where('origin', 'credit')->whereNull('revoked_at')->count())->toBe(1);
});

it('joins the course group of a product got with a credit', function () {
    pwShop(pwLevelSets()['two levels'][0]);
    $user = pwUser();
    pwCredits($user, 1);

    expect(pwCreditService()->spend($user, 'COURSE-Y'))->toBe(Credits::SPENT)
        ->and(pwGroupsOf($user))->toBe(['Course Y readers'])
        ->and(pwRevision($user))->toBe(1);
});

it('validates AllowanceGranted payloads against contract v1', function () {
    expect(AllowanceContract::errors(pwAllowance(7)))->toBe([])
        ->and(AllowanceContract::grant(pwAllowance(7))->userId)->toBe(7)
        ->and(AllowanceContract::grant(pwAllowance(7, ['period_end' => '2027-01-01T01:00:00+01:00']))->periodEnd->format('Y-m-d H:i'))->toBe('2027-01-01 00:00')
        ->and(array_keys(AllowanceContract::errors([])))->toBe(['/allowance_id', '/environment', '/local_user_id', '/allowance', '/quantity', '/period_start', '/period_end'])
        ->and(AllowanceContract::errors(pwAllowance(7, ['local_user_id' => 7, 'quantity' => '1'])))->toHaveKeys(['/local_user_id', '/quantity'])
        ->and(AllowanceContract::errors(pwAllowance(7, ['quantity' => 0, 'allowance' => 'Downloads'])))->toHaveKeys(['/quantity', '/allowance'])
        ->and(AllowanceContract::errors(pwAllowance(7, ['period_start' => '2027-01-02T00:00:00Z', 'period_end' => '2027-01-01T00:00:00Z'])))->toBe(['/period_end' => 'must be after period_start'])
        ->and(AllowanceContract::errors(pwAllowance(7, ['period_end' => '2027-01-01 00:00:00'])))->toHaveKey('/period_end')
        ->and(AllowanceContract::errors(pwAllowance(7, ['allowance_id' => str_repeat('x', 129)])))->toHaveKey('/allowance_id');
});

it('takes back at most the unused credits of a grant, once per revision, and never below zero', function () {
    pwShop(pwLevelSets()['five levels'][0]);
    $user = pwUser();
    pwCredits($user, 5, 'in_1:downloads');
    pwCredits($user, 2, 'in_2:downloads');
    $credits = pwCreditService();
    $revoke = static fn (string $id, int $revision, int $asked, ?int $userId = null) => $credits->revoke(
        new CreditRevocation($id, $userId ?? (int) DB::table('paywall_credit_grants')->where('allowance_id', $id)->value('user_id'), 'live', $revision, $asked, $asked));
    DB::table('paywall_credit_grants')->where('allowance_id', 'in_1:downloads')->update(['spent' => 3]);

    // More than the 2 unused credits: those 2 are taken, the 3 spent stay spent.
    expect($revoke('in_1:downloads', 1, 4))->toBe(['result' => Credits::REVOKED, 'asked' => 4, 'revoked' => 2])
        ->and($credits->balance($user))->toBe(2)
        ->and($revoke('in_1:downloads', 1, 4)['result'])->toBe(Credits::EXISTING)
        ->and($credits->balance($user))->toBe(2)
        ->and($revoke('in_1:downloads', 2, 3)['revoked'])->toBe(0)
        ->and(DB::table('paywall_credit_grants')->where('allowance_id', 'in_1:downloads')->first())->toMatchObject(['quantity' => 3, 'spent' => 3])
        ->and($revoke('in_2:downloads', 1, 1)['revoked'])->toBe(1)
        ->and($credits->balance($user))->toBe(1)
        // A grant that is not here, or belongs to another user, records nothing.
        ->and($revoke('in_9:downloads', 1, 1, $user)['result'])->toBe(Credits::NO_GRANT)
        ->and($revoke('in_2:downloads', 5, 1, $user + 1000)['result'])->toBe(Credits::NO_GRANT)
        ->and(array_column($credits->revocations($user), 'revoked'))->toBe([1, 0, 2]);
});

it('takes nothing back from a lapsed period but keeps the record', function () {
    pwShop(pwLevelSets()['five levels'][0]);
    $user = pwUser();
    pwCredits($user, 3, 'in_old:downloads', '-60 days', '-30 days');

    expect(pwCreditService()->revoke(new CreditRevocation('in_old:downloads', $user, 'live', 1, 2, 2)))->toBe(['result' => Credits::REVOKED, 'asked' => 2, 'revoked' => 0])
        ->and(DB::table('paywall_credit_grants')->value('quantity'))->toBe(3);
});

it('leaves a product got with a credit when the credits are taken back', function () {
    pwShop(pwLevelSets()['five levels'][0]);
    $user = pwUser();
    pwCredits($user, 2, 'in_1:downloads');

    expect(pwCreditService()->spend($user, 'pack-alpha'))->toBe(Credits::SPENT)
        ->and(pwCreditService()->revoke(new CreditRevocation('in_1:downloads', $user, 'live', 1, 5, 5))['revoked'])->toBe(1)
        ->and(pwCreditService()->balance($user))->toBe(0)
        ->and(PwState::$app->make(Entitlements::class)->has($user, 'PACK-ALPHA'))->toBeTrue();
});
