<?php

use Elcreator\aFina\Privacy\SharedSubject;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Review\ReviewSources;
use Elcreator\aPaywall\Credits\CreditRevocation;
use Elcreator\aPaywall\Credits\Credits;
use Elcreator\aPaywall\Levels\Levels;
use Elcreator\aPaywall\Privacy\ErasureReviews;
use Elcreator\aPaywall\Privacy\SubjectData;
use Elcreator\aPaywall\Privacy\SubjectListener;
use Elcreator\aPaywall\Purchases\Entitlements;
use Elcreator\aPaywall\Purchases\PurchaseReconciler;
use Elcreator\aPaywall\Subscriptions\LevelGrants;
use Elcreator\aPaywall\Withdrawal\Consents;
use Elcreator\aPaywall\aPaywallServiceProvider;
use Illuminate\Support\Facades\DB;

/**
 * A user with a paid order (a course group and a pack), a waiver, download credits with one spent
 * on a course, a held and an applied credit revocation and a manual level.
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

    return $user;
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

    expect($found)->toBe(['package' => 'aPaywall', 'locations' => SubjectData::tables(), 'found' => 10])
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
        ->and(pwErase($user))->toBe(['package' => 'aPaywall', 'locations' => SubjectData::tables(), 'found' => 10, 'erased' => 10])
        ->and(pwSubjectRows($user))->toBe(array_fill_keys(SubjectData::tables(), 0))
        ->and(pwGroupsOf($user))->toBe([])
        ->and(pwRevision($user))->toBeGreaterThan($revision)
        ->and(DB::table('paywall_orders')->where('order_id', '501')->first())->toMatchObject(['user_id' => 0, 'state' => 'revoked', 'reason' => 'erased'])
        ->and((array) DB::table('paywall_withdrawal_consents')->where('order_id', '501')->first(['user_id', 'text_version']))->toBe(['user_id' => 0, 'text_version' => 'v1'])
        ->and(DB::table('paywall_credit_grants')->where('allowance_id', 'inv_1:downloads')->first())->toMatchObject(['user_id' => 0, 'spent' => 1])
        ->and(DB::table('paywall_credit_revocations')->where('allowance_id', 'inv_1:downloads')->value('user_id'))->toBe(0)
        ->and([pwSubjectRows($other), pwGroupsOf($other)])->toBe($otherBefore)
        ->and(pwListener()(['action' => 'find', 'subject' => ['user_id' => (string) $user], 'dry_run' => false]))->toBeNull();
});

it('does not give an erased user back what a replayed order or allowance carried', function () {
    pwShop(pwSubjectLevels());
    $user = pwSubject();
    pwShared();
    pwErase($user);

    PwState::$app->make(PurchaseReconciler::class)->apply(pwOrder($user, ['COURSE-X', 'PACK-ALPHA']));

    expect(pwCredits($user, 3))->toBeFalse()
        ->and(pwSubjectRows($user))->toBe(array_fill_keys(SubjectData::tables(), 0))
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

    expect(pwListener()(['action' => 'erase', 'subject' => $subject]))->toBe(['package' => 'aPaywall', 'locations' => SubjectData::tables(), 'found' => 10])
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
        ->and($ask('find', (string) $user)['found'])->toBe(10)
        ->and($ask('find', $user)['found'])->toBe(10)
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

    expect($exported[0]['found'])->toBe(10)
        ->and($exported[0]['exported'][Entitlements::TABLE])->toHaveCount(3)
        ->and($erased)->toBe([['package' => 'aPaywall', 'locations' => SubjectData::tables(), 'found' => 10, 'erased' => 10]])
        ->and(PwState::$app->make(ReviewSources::class)->get(ErasureReviews::KEY))->toBeInstanceOf(ErasureReviews::class)
        ->and(pwSubjectRows($user))->toBe(array_fill_keys(SubjectData::tables(), 0))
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
        ->and($audit[0])->toMatchArray(['actor' => 'manager:1', 'reason' => 'Art. 17 request', 'rows' => 10, 'review' => null])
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
