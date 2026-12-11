<?php

use Elcreator\aFina\Privacy\SharedSubject;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Review\ReviewSources;
use Elcreator\aPaywall\Access\AccessRevision;
use Elcreator\aPaywall\Credits\CreditRevocation;
use Elcreator\aPaywall\Credits\Credits;
use Elcreator\aPaywall\Levels\Levels;
use Elcreator\aPaywall\Privacy\ErasureReviews;
use Elcreator\aPaywall\Privacy\SubjectData;
use Elcreator\aPaywall\Privacy\SubjectListener;
use Elcreator\aPaywall\Purchases\Entitlements;
use Elcreator\aPaywall\Purchases\PurchaseReconciler;
use Elcreator\aPaywall\Subscriptions\LevelGrants;
use Elcreator\aPaywall\Subscriptions\MembershipChange;
use Elcreator\aPaywall\Withdrawal\Consents;
use Elcreator\aPaywall\aPaywallServiceProvider;
use Illuminate\Support\Facades\DB;

/**
 * A user with a paid order (a course group and a pack), a waiver, download credits with one spent
 * on a course, a held and an applied credit revocation, a manual level and a subscription level.
 */
function pwSubject(string $order = '501', string $allowance = 'inv_1:downloads'): int
{
    $app = PwState::$app;
    $user = pwUser();
    $app->make(PurchaseReconciler::class)->apply(pwOrder($user, ['COURSE-X', 'PACK-ALPHA'], id: $order));
    $app->make(Consents::class)->record('scommerce', $order, $user, 'v1', 14, ['COURSE-X', 'PACK-ALPHA'], '2026-12-01 10:00:00');
    pwCredits($user, 3, $allowance);
    $app->make(Credits::class)->spend($user, 'COURSE-Y');
    $app->make(Credits::class)->revokeOrHold(new CreditRevocation($allowance, $user, 'live', 1, 1, 1));
    $app->make(Credits::class)->revokeOrHold(new CreditRevocation('held:' . $allowance, $user, 'live', 1, 1, 1));
    $app->make(LevelGrants::class)->manual($user, Levels::fromConfig(pwSubjectLevels())->highest()->code, 'press', 'manager:1');
    $app->make(LevelGrants::class)->applySubscription(pwSubjectChange($user), Levels::fromConfig(pwSubjectLevels())->highest()->code);

    return $user;
}

function pwSubjectChange(int $userId, int $revision = 3): MembershipChange
{
    $code = Levels::fromConfig(pwSubjectLevels())->highest()->code;

    return new MembershipChange($userId, 'live', $code, 'plan_' . $code, false, 'renewed', $revision, new DateTimeImmutable('2026-12-01 10:00:00'), null, 'sub_' . $userId);
}

function pwSubjectLevels(): array
{
    return pwLevelSets()['two levels'][0];
}

/** @return array<string, int> every row of the user per table, the tables that hold none included */
function pwSubjectRows(int $userId): array
{
    $rows = [];

    foreach (SubjectData::tables() as $table) {
        $rows[$table] = DB::table($table)->where('user_id', $userId)->count();
    }

    return $rows;
}

/** What an erasure leaves of pwSubject(): no row of the user. */
function pwErased(): array
{
    return array_fill_keys(SubjectData::tables(), 0);
}

function pwListener(): SubjectListener
{
    return new SubjectListener(static fn (): SubjectData => PwState::$app->make(SubjectData::class));
}

function pwShared(bool $on = true): void
{
    PwState::$app['config']->set('cms.settings.aFina.privacy.shared_subject', $on);
}

function pwErase(int $userId): array
{
    return pwListener()(['action' => 'erase', 'subject' => ['email' => null, 'user_id' => (string) $userId, 'external_ids' => []],
        'dry_run' => false, 'actor' => 'manager:1', 'reason' => 'Art. 17 request', 'erasure_id' => '7']);
}

beforeEach(function () {
    if (APAYWALL_AFINA_PATH === '') {
        $this->markTestSkipped('aFina source not found: set AFINA_PATH_TEST.');
    }
});

it('finds and exports every row of the user, and only theirs', function () {
    pwShop(pwSubjectLevels());
    $user = pwSubject();
    pwSubject('502', 'inv_2:downloads');
    pwShared();

    $found = pwListener()(['action' => 'find', 'subject' => ['email' => null, 'user_id' => (string) $user, 'external_ids' => []], 'dry_run' => false]);
    $exported = pwListener()(['action' => 'export', 'subject' => ['email' => null, 'user_id' => (string) $user, 'external_ids' => []], 'dry_run' => false]);

    expect($found)->toBe(['package' => 'aPaywall', 'locations' => SubjectData::tables(), 'found' => 12])
        ->and(array_keys($exported['exported']))->toBe(SubjectData::tables())
        ->and(array_column($exported['exported'][Entitlements::TABLE], 'sku'))->toBe(['COURSE-X', 'PACK-ALPHA', 'COURSE-Y'])
        ->and(array_unique(array_merge(...array_values(array_map(static fn (array $rows) => array_column($rows, 'user_id'), $exported['exported'])))))->toBe([$user])
        ->and($exported['exported'][Consents::TABLE][0]['order_id'])->toBe('501')
        ->and($exported['exported'][LevelGrants::SOURCES][0]['note'])->toBe('press')
        ->and(json_encode($exported, JSON_THROW_ON_ERROR))->toBeString();
});

it('erases the user: rights and package memberships gone, records kept without them, others untouched', function () {
    pwShop(pwSubjectLevels());
    $user = pwSubject();
    $other = pwSubject('502', 'inv_2:downloads');
    $otherBefore = [pwSubjectRows($other), pwGroupsOf($other)];
    $revision = pwRevision($user);
    pwShared();

    expect(pwGroupsOf($user))->not->toBe([])
        ->and(pwErase($user))->toBe(['package' => 'aPaywall', 'locations' => SubjectData::tables(), 'found' => 12, 'erased' => 12])
        ->and(pwSubjectRows($user))->toBe(pwErased())
        ->and(pwGroupsOf($user))->toBe([])
        ->and($revision)->toBeGreaterThan(0)
        ->and(DB::table('paywall_access_revisions')->where('user_id', $user)->exists())->toBeFalse()
        ->and(DB::table('paywall_orders')->where('order_id', '501')->first())->toMatchObject(['user_id' => 0, 'state' => 'revoked', 'reason' => 'erased'])
        ->and((array) DB::table('paywall_withdrawal_consents')->where('order_id', '501')->first(['user_id', 'text_version']))->toBe(['user_id' => 0, 'text_version' => 'v1'])
        ->and(DB::table('paywall_credit_grants')->where('allowance_id', 'inv_1:downloads')->first())->toMatchObject(['user_id' => 0, 'spent' => 1])
        ->and(DB::table('paywall_credit_revocations')->where('allowance_id', 'inv_1:downloads')->value('user_id'))->toBe(0)
        ->and(DB::table(LevelGrants::ERASED)->get()->map(static fn ($row) => (array) $row)->all())
            ->toBe([['environment' => 'live', 'subscription_id' => 'sub_' . $user, 'revision' => 3]])
        ->and([pwSubjectRows($other), pwGroupsOf($other)])->toBe($otherBefore)
        ->and(pwListener()(['action' => 'find', 'subject' => ['user_id' => (string) $user], 'dry_run' => false]))->toBeNull();
});

it('never repeats a revision of a user id, so a session from before the erasure stays stale', function () {
    pwShop(pwSubjectLevels());
    $user = pwSubject();
    pwShared();
    $revisions = app(AccessRevision::class);
    $before = $revisions->token($user);

    pwErase($user);
    $revisions->bump($user);

    expect($revisions->token($user))->not->toBe($before)
        ->and(pwRevision($user))->toBeGreaterThan(1_000_000_000_000_000_000);
});

it('does not give an erased user back what a replayed order or allowance carried', function () {
    pwShop(pwSubjectLevels());
    $user = pwSubject();
    pwShared();
    pwErase($user);

    PwState::$app->make(PurchaseReconciler::class)->apply(pwOrder($user, ['COURSE-X', 'PACK-ALPHA']));
    $credits = PwState::$app->make(Credits::class);

    expect(pwCredits($user, 3))->toBeFalse()
        ->and($credits->revokeOrHold(new CreditRevocation('inv_1:downloads', $user, 'live', 1, 1, 1))['result'])->toBe(Credits::ERASED)
        ->and($credits->revokeOrHold(new CreditRevocation('inv_1:downloads', $user, 'live', 2, 1, 1))['result'])->toBe(Credits::ERASED)
        ->and(PwState::$app->make(LevelGrants::class)->applySubscription(pwSubjectChange($user), Levels::fromConfig(pwSubjectLevels())->highest()->code))
            ->toBe(LevelGrants::EXISTING)
        ->and(PwState::$app->make(LevelGrants::class)->seen(pwSubjectChange($user, 2)))->toBe(LevelGrants::STALE)
        ->and(PwState::$app->make(LevelGrants::class)->applySubscription(pwSubjectChange($user, 2), 'member'))->toBe(LevelGrants::STALE)
        ->and(pwSubjectRows($user))->toBe(pwErased())
        ->and(pwGroupsOf($user))->toBe([]);
});

it('keeps a membership an admin gave', function () {
    pwShop(pwSubjectLevels());
    $user = pwUser('Course X readers');
    PwState::$app->make(PurchaseReconciler::class)->apply(pwOrder($user, ['COURSE-X']));
    pwShared();

    expect(pwErase($user)['erased'])->toBe(2)
        ->and(pwGroupsOf($user))->toBe(['Course X readers']);
});

it('changes nothing on a dry run, and refuses an erase without actor and reason', function () {
    pwShop(pwSubjectLevels());
    $user = pwSubject();
    $before = [pwSubjectRows($user), pwGroupsOf($user)];
    pwShared();
    $subject = ['email' => null, 'user_id' => (string) $user, 'external_ids' => []];

    expect(pwListener()(['action' => 'erase', 'subject' => $subject]))->toBe(['package' => 'aPaywall', 'locations' => SubjectData::tables(), 'found' => 12])
        ->and(pwListener()(['action' => 'erase', 'subject' => $subject, 'dry_run' => true, 'actor' => 'a', 'reason' => 'b']))->not->toHaveKey('erased')
        ->and(fn () => pwListener()(['action' => 'erase', 'subject' => $subject, 'dry_run' => false, 'actor' => 'manager:1']))->toThrow(InvalidArgumentException::class)
        ->and([pwSubjectRows($user), pwGroupsOf($user)])->toBe($before);
});

it('answers export and erase only while aFina shares them, and names users by id above 0 only', function () {
    pwShop(pwSubjectLevels());
    $user = pwSubject();
    pwShared(false);
    $ask = static fn (string $action, mixed $id) => pwListener()(['action' => $action, 'subject' => ['email' => 'reader@example.com', 'user_id' => $id], 'dry_run' => false, 'actor' => 'a', 'reason' => 'b']);

    expect($ask('export', (string) $user))->toBeNull()
        ->and($ask('erase', (string) $user))->toBeNull()
        ->and($ask('find', (string) $user)['found'])->toBe(12)
        ->and($ask('find', $user)['found'])->toBe(12)
        ->and($ask('find', null))->toBeNull()
        ->and($ask('find', '0'))->toBeNull()
        ->and($ask('find', 'evo_user:' . $user))->toBeNull()
        ->and($ask('find', '-' . $user))->toBeNull()
        ->and($ask('delete', (string) $user))->toBeNull()
        ->and(pwSubjectRows($user)[Entitlements::TABLE])->toBe(3);
});

it('exports and erases through aFina with the package switched off', function () {
    pwShop(pwSubjectLevels(), ['enabled' => false]);
    (new aPaywallServiceProvider(PwState::$app))->register();
    $user = pwSubject();
    pwShared();
    $subject = SharedSubject::subject(null, (string) $user, []);
    $shared = new SharedSubject();

    $exported = $shared->ask('export', $subject, false);
    $erased = $shared->ask('erase', $subject, false, ['actor' => 'manager:1', 'reason' => 'Art. 17 request', 'erasure_id' => '7']);

    expect($exported[0]['found'])->toBe(12)
        ->and($exported[0]['exported'][Entitlements::TABLE])->toHaveCount(3)
        ->and($erased)->toBe([['package' => 'aPaywall', 'locations' => SubjectData::tables(), 'found' => 12, 'erased' => 12]])
        ->and(PwState::$app->make(ReviewSources::class)->get(ErasureReviews::KEY))->toBeInstanceOf(ErasureReviews::class)
        ->and(pwSubjectRows($user))->toBe(pwErased())
        ->and(pwGroupsOf($user))->toBe([]);
});

it('keeps an audit row without the user, and a review while waivers are kept', function () {
    pwShop(pwSubjectLevels());
    $user = pwSubject();
    $admin = pwUser('Course X readers');
    PwState::$app->make(PurchaseReconciler::class)->apply(pwOrder($admin, ['COURSE-X'], id: '777'));
    pwShared();
    pwErase($user);
    pwErase($admin);
    $reviews = new ErasureReviews(DB::connection());

    $audit = DB::table(SubjectData::ERASURES)->orderBy('id')->get()->map(static fn ($row) => (array) $row)->all();
    $items = $reviews->open(1);

    expect(array_column($audit, 'erasure_id'))->toBe(['7', '7'])
        ->and($audit[0])->toMatchArray(['actor' => 'manager:1', 'reason' => 'Art. 17 request', 'erased_rows' => 12, 'review' => null])
        ->and($audit[0])->not->toHaveKey('user_id')
        ->and(json_decode($audit[0]['kept_waivers'], true))->toBe([['order_source' => 'scommerce', 'order_id' => '501', 'environment' => 'live']])
        ->and($audit[1]['kept_waivers'])->toBe('[]')
        ->and($reviews->openCount())->toBe(1)
        ->and($reviews->openCount(new DateTimeImmutable('+1 hour')))->toBe(0)
        ->and($items)->toHaveCount(1)
        ->and($items[0])->toMatchObject(['id' => (string) $audit[0]['id'], 'code' => ErasureReviews::CODE, 'subject' => 'erasure:7'])
        ->and($items[0]->remedy)->toContain('scommerce:501')
        ->and($reviews->open(1, ['code' => 'other']))->toBe([]);

    $reviews->resolve($items[0]->id, 'manager:1', 'retention ended');

    expect($reviews->openCount())->toBe(0)
        ->and(DB::table(SubjectData::ERASURES)->where('id', $audit[0]['id'])->first())->toMatchObject(['review' => 'resolved', 'reviewed_by' => 'manager:1'])
        ->and(fn () => $reviews->dismiss($items[0]->id, 'manager:1', 'again'))->toThrow(ReviewException::class)
        ->and(fn () => $reviews->resolve('x', 'manager:1', 'no'))->toThrow(ReviewException::class);
});

it('keeps manager notes for review, without the user, and clears them once resolved', function () {
    pwShop(pwSubjectLevels());
    $user = pwUser();
    PwState::$app->make(LevelGrants::class)->manual($user, Levels::fromConfig(pwSubjectLevels())->highest()->code, 'comp for Jane Roe', 'manager:1');
    pwShared();
    pwErase($user);
    $reviews = new ErasureReviews(DB::connection());
    $items = $reviews->open(1);

    expect(DB::table(LevelGrants::SOURCES)->where('user_id', $user)->count())->toBe(0)
        ->and($items)->toHaveCount(1)
        ->and($items[0]->code)->toBe(ErasureReviews::NOTES_CODE)
        ->and($items[0]->remedy)->toContain('comp for Jane Roe')
        ->and($reviews->open(1, ['code' => ErasureReviews::CODE]))->toBe([])
        ->and($reviews->open(1, ['code' => ErasureReviews::NOTES_CODE]))->toHaveCount(1);

    $reviews->resolve($items[0]->id, 'manager:1', 'checked');

    expect($reviews->openCount())->toBe(0)
        ->and(DB::table(SubjectData::ERASURES)->value('kept_notes'))->toBeNull();
});

it('ends an order granted while the erasure runs before it anonymises it', function () {
    pwShop(pwSubjectLevels());
    $user = pwSubject();
    pwShared();
    $fired = false;

    // A paid order lands right after the erasure read the user's orders.
    DB::listen(function ($query) use (&$fired, $user): void {
        if (!$fired && DB::transactionLevel() === 0 && str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, 'paywall_entitlements')
            && str_contains($query->sql, 'origin')) {
            $fired = true;
            PwState::$app->make(PurchaseReconciler::class)->apply(pwOrder($user, ['COURSE-Y'], id: '503'));
        }
    });

    $erased = pwErase($user)['erased'];
    PwState::$app->make(PurchaseReconciler::class)->apply(pwOrder($user, ['COURSE-Y'], id: '503'));

    expect($fired)->toBeTrue()
        ->and(DB::table('paywall_orders')->where('order_id', '503')->first())->toMatchObject(['user_id' => 0, 'state' => 'revoked', 'reason' => 'erased'])
        ->and($erased)->toBe(14)
        ->and(pwSubjectRows($user))->toBe(pwErased())
        ->and(pwGroupsOf($user))->toBe([]);
});

it('removes a level membership granted while the erasure reads the groups', function () {
    pwShop(pwSubjectLevels());
    $user = pwUser();
    pwCredits($user, 3);
    pwShared();
    $armed = $fired = false;

    // A manager gives a level between the erasure's first order statement and its next lock.
    DB::listen(function ($query) use (&$armed, &$fired, $user): void {
        $sql = strtolower($query->sql);

        if (DB::transactionLevel() > 0 && str_contains($sql, 'paywall_orders')) {
            $armed = true;
        } elseif ($armed && !$fired && str_starts_with($sql, 'insert') && str_contains($sql, 'paywall_locks')) {
            $fired = true;
            PwState::$app->make(LevelGrants::class)->manual($user, 'member', 'press', 'manager:1');
        }
    });

    pwErase($user);

    expect($fired)->toBeTrue()
        ->and(pwGroupsOf($user))->toBe([])
        ->and(pwSubjectRows($user))->toBe(array_fill_keys(SubjectData::tables(), 0));
});

it('gives up without anonymising anything while orders keep arriving during the erasure', function () {
    pwShop(pwSubjectLevels());
    $user = pwSubject();
    $before = pwSubjectRows($user);
    $next = 600;

    DB::listen(function ($query) use (&$next, $user): void {
        if (DB::transactionLevel() === 0 && str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, 'paywall_entitlements')
            && str_contains($query->sql, 'origin')) {
            PwState::$app->make(PurchaseReconciler::class)->apply(pwOrder($user, ['COURSE-Y'], id: (string) $next++));
        }
    });

    expect(fn () => PwState::$app->make(SubjectData::class)->erase($user, 'manager:1', 'Art. 17 request'))->toThrow(RuntimeException::class)
        ->and(DB::table(SubjectData::ERASURES)->count())->toBe(0)
        ->and(DB::table('paywall_orders')->where('order_id', '501')->value('state'))->toBe('granted')
        ->and(array_diff_key(pwSubjectRows($user), [Entitlements::TABLE => 0, 'paywall_orders' => 0]))->toBe(array_diff_key($before, [Entitlements::TABLE => 0, 'paywall_orders' => 0]));
});

it('keeps a revocation for an erased user whose grant never came only without the user', function () {
    pwShop(pwSubjectLevels());
    $user = pwSubject();
    pwShared();
    pwErase($user);
    $credits = PwState::$app->make(Credits::class);

    expect($credits->revokeOrHold(new CreditRevocation('held:inv_1:downloads', $user, 'live', 1, 1, 1))['result'])->toBe(Credits::ERASED)
        ->and($credits->revokeOrHold(new CreditRevocation('held:inv_1:downloads', $user, 'live', 2, 1, 1))['result'])->toBe(Credits::ERASED)
        ->and(DB::table(Credits::PENDING)->where('allowance_id', 'held:inv_1:downloads')->orderBy('revision')->pluck('user_id')->all())->toBe([0, 0])
        ->and(pwSubjectRows($user))->toBe(pwErased());
});

it('applies an erased held revocation to a grant that arrives after the erasure', function () {
    pwShop(pwSubjectLevels());
    $user = pwSubject();
    pwShared();
    pwErase($user);
    $credits = PwState::$app->make(Credits::class);

    // A refund of revision 2 arrives between the erasure and the grant: it is kept for the grant, not dropped.
    expect($credits->revokeOrHold(new CreditRevocation('held:inv_1:downloads', $user, 'live', 2, 2, 2))['result'])->toBe(Credits::ERASED)
        ->and(pwCredits($user, 5, 'held:inv_1:downloads'))->toBeTrue()
        ->and(DB::table(Credits::TABLE)->where('allowance_id', 'held:inv_1:downloads')->value('quantity'))->toBe(2)
        ->and(DB::table(Credits::PENDING)->where('allowance_id', 'held:inv_1:downloads')->count())->toBe(0)
        ->and($credits->revokeOrHold(new CreditRevocation('held:inv_1:downloads', $user, 'live', 1, 1, 1))['result'])->toBe(Credits::EXISTING)
        ->and(DB::table(Credits::TABLE)->where('allowance_id', 'held:inv_1:downloads')->value('quantity'))->toBe(2);
});

it('takes the levels lock for a credit spend of a product without a group', function () {
    pwShop(pwSubjectLevels());
    $user = pwUser();
    pwCredits($user, 3);
    $locks = [];

    DB::listen(function ($query) use (&$locks): void {
        if (str_contains($query->sql, 'paywall_locks') && str_starts_with(strtolower($query->sql), 'insert')) {
            $locks = array_merge($locks, $query->bindings);
        }
    });

    expect(PwState::$app->make(Credits::class)->spend($user, 'PACK-BETA'))->toBe(Credits::SPENT)
        ->and($locks)->toContain('levels:' . $user);
});

it('spends nothing of a grant anonymised by an erasure that ran after the spend read the grants', function () {
    pwShop(pwSubjectLevels());
    $user = pwUser();
    pwCredits($user, 3);
    $fired = false;

    DB::listen(function ($query) use (&$fired, $user): void {
        if (!$fired && DB::transactionLevel() > 0 && str_contains($query->sql, 'paywall_credit_grants') && str_contains(strtolower($query->sql), 'order by')) {
            $fired = true;
            PwState::$app->make(SubjectData::class)->erase($user, 'manager:1', 'Art. 17 request');
        }
    });

    expect(PwState::$app->make(Credits::class)->spend($user, 'PACK-BETA'))->toBe(Credits::NO_CREDITS)
        ->and($fired)->toBeTrue()
        // The aborted spend rolls back the erasure nested in it here; what counts is that nothing was spent or granted.
        ->and(DB::table(Credits::TABLE)->where('allowance_id', 'inv_1:downloads')->value('spent'))->toBe(0)
        ->and(DB::table(Entitlements::TABLE)->count())->toBe(0);
});

it('leaves every order and right in place when the erasure fails, and finishes on a retry', function () {
    pwShop(pwSubjectLevels());
    $user = pwSubject();
    $before = [pwSubjectRows($user), pwGroupsOf($user), DB::table('paywall_orders')->where('order_id', '501')->value('state')];
    $fail = true;

    DB::listen(function ($query) use (&$fail): void {
        if ($fail && str_starts_with(strtolower($query->sql), 'insert') && str_contains($query->sql, SubjectData::ERASURES)) {
            throw new RuntimeException('audit insert failed');
        }
    });

    expect(fn () => PwState::$app->make(SubjectData::class)->erase($user, 'manager:1', 'Art. 17 request'))->toThrow(RuntimeException::class, 'audit insert failed')
        ->and([pwSubjectRows($user), pwGroupsOf($user), DB::table('paywall_orders')->where('order_id', '501')->value('state')])->toBe($before)
        ->and(DB::table(Entitlements::TABLE)->where('user_id', $user)->whereNotNull('revoked_at')->count())->toBe(0);

    $fail = false;

    expect(PwState::$app->make(SubjectData::class)->erase($user, 'manager:1', 'Art. 17 request'))->toBe(12)
        ->and(pwSubjectRows($user))->toBe(pwErased())
        ->and(DB::table('paywall_orders')->where('order_id', '501')->first())->toMatchObject(['user_id' => 0, 'state' => 'revoked', 'reason' => 'erased']);
});

it('still answers a replayed change of an erased subscription after the user got another one', function () {
    pwShop(pwSubjectLevels());
    $user = pwSubject();
    pwShared();
    pwErase($user);
    $grants = PwState::$app->make(LevelGrants::class);
    $other = new MembershipChange($user, 'live', 'member', 'plan_member', false, 'renewed', 1, new DateTimeImmutable('2026-12-02 10:00:00'), null, 'sub_other');

    expect($grants->applySubscription($other, 'member'))->toBe(LevelGrants::APPLIED)
        ->and($grants->seen(pwSubjectChange($user)))->toBe(LevelGrants::EXISTING)
        ->and($grants->applySubscription(pwSubjectChange($user), Levels::fromConfig(pwSubjectLevels())->highest()->code))->toBe(LevelGrants::EXISTING)
        ->and(DB::table(LevelGrants::SOURCES)->where('user_id', $user)->value('subscription_id'))->toBe('sub_other');
});

/** Records lock names and statements on the credit and waiver tables, in the order they run, into $trace. */
function pwLockTrace(array &$trace): void
{
    DB::listen(function ($query) use (&$trace): void {
        $sql = strtolower($query->sql);

        if (str_contains($sql, 'paywall_locks') && str_starts_with($sql, 'insert')) {
            $trace = array_merge($trace, array_map(static fn ($name): string => str_starts_with((string) $name, 'allowance:') ? 'allowance' : (string) $name, $query->bindings));
        } elseif (preg_match('/paywall_(credit_grants|credit_revocations|credit_pending_revocations|withdrawal_consents)/', $sql, $table)) {
            $trace[] = 'table:' . $table[1];
        }
    });
}

it('takes the user\'s levels lock before the allowance lock and any credit row in every credit writer', function () {
    pwShop(pwSubjectLevels());
    $user = pwUser();
    $credits = PwState::$app->make(Credits::class);
    $calls = [
        'grant' => static fn () => pwCredits($user, 3, 'lock:a'),
        'hold' => static fn () => $credits->revokeOrHold(new CreditRevocation('lock:b', $user, 'live', 1, 1, 1)),
        'grant with a held revocation' => static fn () => pwCredits($user, 3, 'lock:b'),
        'revoke or hold' => static fn () => $credits->revokeOrHold(new CreditRevocation('lock:a', $user, 'live', 1, 1, 1)),
        'revoke' => static fn () => $credits->revoke(new CreditRevocation('lock:a', $user, 'live', 2, 1, 1)),
    ];
    $trace = [];
    pwLockTrace($trace);

    foreach ($calls as $name => $call) {
        $trace = [];
        $call();

        expect($trace[0] ?? null)->toBe('levels:' . $user, $name);
    }

    expect(DB::table(Credits::PENDING)->count())->toBe(0)
        ->and(DB::table(Credits::REVOCATIONS)->where('user_id', $user)->count())->toBe(3);
});

it('takes the user\'s levels lock before it keeps a withdrawal waiver', function () {
    pwShop(pwSubjectLevels());
    $user = pwUser();
    $trace = [];
    pwLockTrace($trace);
    PwState::$app->make(Consents::class)->record('scommerce', '9001', $user, 'v1', 14, ['COURSE-X'], '2026-12-01 10:00:00');

    expect($trace[0] ?? null)->toBe('levels:' . $user)
        ->and(PwState::$app->make(Consents::class)->forOrder('scommerce', '9001')['user_id'])->toBe($user);
});
