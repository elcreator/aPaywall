<?php

use Elcreator\aPaywall\Credits\CreditRevocation;
use Elcreator\aPaywall\Credits\Credits;
use Elcreator\aPaywall\Privacy\ErasureReviews;
use Elcreator\aPaywall\Privacy\SubjectData;
use Elcreator\aPaywall\Purchases\Entitlements;
use Elcreator\aPaywall\Subscriptions\LevelGrants;
use Elcreator\aPaywall\Support\Times;
use Elcreator\aPaywall\Withdrawal\Consents;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->zone = date_default_timezone_get();
    pwShop(pwLevelSets()['five levels'][0]);
});

afterEach(function (): void {
    Times::$clock = null;
    unset(PaywallTestCore::$config['site_timezone']);
    date_default_timezone_set($this->zone);
});

/** The website in $zone, as the core sets both, at the moment $utc. */
function pwAt(string $zone, string $utc): int
{
    PaywallTestCore::$config['site_timezone'] = $zone;
    date_default_timezone_set($zone);
    $at = (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->getTimestamp();
    Times::$clock = static fn (): int => $at;

    return $at;
}

function pwTimesErasure(int $user): int
{
    $id = DB::table(SubjectData::ERASURES)->insertGetId([
        'actor' => 'manager:1', 'reason' => 'x', 'kept_waivers' => '[{"order_source":"scommerce","order_id":"1","environment":"live"}]',
    ] + Times::stamp('created') + Times::zoneColumns());

    return (int) $id;
}

it('keeps the seconds and the zone beside the old wall time', function (string $zone, string $utc, string $wall): void {
    $at = pwAt($zone, $utc);
    DB::table(Entitlements::TABLE)->insert(['user_id' => 5, 'sku' => 'A', 'origin' => 'order'] + Times::stamp('granted') + Times::zoneColumns());
    app()->make(Consents::class)->record('scommerce', '7', 5, 'v1', 14, ['A'], gmdate('Y-m-d H:i:s', $at));

    expect((array) DB::table(Entitlements::TABLE)->first())->toMatchArray(['granted_at' => $wall, 'granted_ts' => $at, 'day_zone' => $zone, 'day_zone_from' => 'recorded']);
    $consent = (array) DB::table(Consents::TABLE)->first();
    expect($consent)->toMatchArray(['accepted_at' => gmdate('Y-m-d H:i:s', $at), 'accepted_ts' => $at, 'created_at' => $wall, 'created_ts' => $at, 'day_zone' => $zone])
        ->and(app()->make(Consents::class)->forOrder('scommerce', '7')['accepted_at'])->toBe(gmdate('Y-m-d H:i:s', $at));
})->with([
    'new year in Bratislava' => ['Europe/Bratislava', '2026-12-31 23:30:00', '2027-01-01 00:30:00'],
    'new year in New York' => ['America/New_York', '2027-01-01 05:30:00', '2027-01-01 00:30:00'],
    'new year in Auckland' => ['Pacific/Auckland', '2026-12-31 11:30:00', '2027-01-01 00:30:00'],
    'second 02:30 of the autumn night' => ['Europe/Bratislava', '2026-10-25 01:30:00', '2026-10-25 02:30:00'],
]);

it('revokes with seconds and leaves the recorded zone alone', function (): void {
    pwAt('Europe/Bratislava', '2026-12-10 10:00:00');
    $entitlements = app()->make(Entitlements::class);
    DB::table(Entitlements::TABLE)->insert(['user_id' => 5, 'sku' => 'A', 'origin' => 'order', 'order_source' => 's', 'order_id' => '1'] + Times::stamp('granted') + Times::zoneColumns());
    $at = pwAt('America/New_York', '2026-12-11 10:00:00');
    $entitlements->revokeOrder('s', '1', 'live', 'refund');

    expect((array) DB::table(Entitlements::TABLE)->first())->toMatchArray(['revoked_at' => '2026-12-11 05:00:00', 'revoked_ts' => $at, 'day_zone' => 'Europe/Bratislava']);
});

it('answers UTC with Z in the export and the revocations', function (): void {
    pwAt('Pacific/Auckland', '2026-12-31 11:30:00');
    $user = pwUser();
    $credits = app()->make(Credits::class);
    pwCredits($user, 2, 'a-1');
    $credits->revoke(new CreditRevocation('a-1', $user, 'live', 1, 1, 1));
    DB::table(Entitlements::TABLE)->insert(['user_id' => $user, 'sku' => 'A', 'origin' => 'order', 'granted_at' => '2027-01-01 00:30:00']);

    $export = app()->make(SubjectData::class)->export($user);

    expect($credits->revocations($user)[0]['created_at'])->toEndWith('Z')
        ->and($export[Credits::TABLE][0]['period_end'])->toEndWith('Z')
        // No seconds and no zone: the website's.
        ->and($export[Entitlements::TABLE][0]['granted_at'])->toBe('2026-12-31T11:30:00Z');
});

it('answers a repeated-hour text without seconds as stored and takes the newer text of a previous worker', function (): void {
    pwAt('Europe/Bratislava', '2026-12-10 10:00:00');

    expect(Times::utc(null, '2026-10-25 02:30:00'))->toBe('2026-10-25 02:30:00')
        ->and(Times::utc(null, '2026-10-25 03:30:00'))->toBe('2026-10-25T02:30:00Z')
        // Two hours there, and half an hour on Lord Howe.
        ->and(Times::ambiguous('2026-10-25 01:30:00', 'Antarctica/Troll'))->toBeTrue()
        ->and(Times::ambiguous('2026-10-25 03:30:00', 'Antarctica/Troll'))->toBeFalse()
        ->and(Times::ambiguous('2027-04-04 01:45:00', 'Australia/Lord_Howe'))->toBeTrue()
        ->and(Times::latest(Times::now(), '2026-12-10 12:00:00'))->toBe('2026-12-10T11:00:00Z')
        ->and(Times::latest(Times::now(), '2026-12-10 11:00:00'))->toBe('2026-12-10T10:00:00Z')
        // Newer, but which of the two is not known; the second one is told by its own seconds.
        ->and(Times::latest(Times::seconds('2026-10-24 12:00:00', 'Europe/Bratislava'), '2026-10-25 02:30:00'))->toBe('2026-10-25 02:30:00')
        ->and(Times::latest(1792891800, '2026-10-25 02:30:00'))->toBe('2026-10-25T01:30:00Z')
        ->and(Times::latest(Times::now() + 5, '2026-10-25 02:30:00'))->toBe('2026-12-10T10:00:05Z');
});

it('orders and dates erasure reviews by the moment', function (): void {
    if (APAYWALL_AFINA_PATH === '') {
        $this->markTestSkipped('aFina source not found: set AFINA_PATH_TEST.');
    }

    $at = pwAt('America/New_York', '2027-01-01 05:30:00');
    pwTimesErasure(1);
    $reviews = new ErasureReviews(DB::connection());

    expect($reviews->openCount(new DateTimeImmutable('2027-01-01T05:00:00Z')))->toBe(1)
        ->and($reviews->openCount(new DateTimeImmutable('2027-01-01T06:00:00Z')))->toBe(0);
    DB::table(SubjectData::ERASURES)->update(['created_ts' => null]);
    expect($reviews->openCount(new DateTimeImmutable('2027-01-01T05:00:00Z')))->toBe(1)
        ->and($reviews->openCount(new DateTimeImmutable('2027-01-01T06:00:00Z')))->toBe(0);
    // The website moves: the row keeps its zone.
    foreach (['Pacific/Auckland', 'Pacific/Honolulu'] as $moved) {
        pwAt($moved, '2027-01-01 05:30:00');
        expect($reviews->openCount(new DateTimeImmutable('2027-01-01T05:30:00Z')))->toBe(1)
            ->and($reviews->openCount(new DateTimeImmutable('2027-01-01T05:30:01Z')))->toBe(0);
    }
    pwAt('America/New_York', '2027-01-01 05:30:00');
    DB::table(SubjectData::ERASURES)->update(['created_ts' => $at]);

    expect($reviews->open(1)[0]->createdAt->getTimestamp())->toBe($at);
    $reviews->resolve((string) DB::table(SubjectData::ERASURES)->value('id'), 'manager:1', 'done');
    expect((array) DB::table(SubjectData::ERASURES)->first())->toMatchArray(['reviewed_ts' => $at, 'reviewed_at' => '2027-01-01 00:30:00']);
});

it('converts earlier rows once, in the present zone, and leaves the repeated hour unsettled', function (): void {
    pwAt('America/Chicago', '2026-12-10 10:00:00');
    $migration = require pwPath('database/migrations/2026_12_28_000001_add_paywall_utc_times.php');
    $migration->down();
    DB::table(Entitlements::TABLE)->insert([
        ['user_id' => 5, 'sku' => 'A', 'origin' => 'order', 'order_id' => '1', 'granted_at' => '2026-12-31 18:30:00'],
        ['user_id' => 5, 'sku' => 'A', 'origin' => 'order', 'order_id' => '2', 'granted_at' => '2026-11-01 01:30:00'],
    ]);
    DB::table(Consents::TABLE)->insert(['order_source' => 's', 'order_id' => '1', 'text_version' => '1', 'period_days' => 14, 'skus' => '[]', 'accepted_at' => '2027-01-01 00:30:00']);

    $migration->up();
    PaywallTestCore::$config['site_timezone'] = 'Europe/Bratislava';
    $migration->up();

    $rows = DB::table(Entitlements::TABLE)->orderBy('id')->get()->all();
    expect($rows[0]->granted_ts)->toBe(strtotime('2027-01-01T00:30:00Z'))
        ->and($rows[0]->granted_at)->toBe('2026-12-31 18:30:00')
        ->and([$rows[0]->day_zone, $rows[0]->day_zone_from])->toBe(['America/Chicago', 'assumed'])
        ->and($rows[1]->granted_ts)->toBeNull()
        ->and(DB::table(Consents::TABLE)->value('accepted_ts'))->toBe(strtotime('2027-01-01T00:30:00Z'))
        ->and(implode("\n", PwState::$site->warnings))->toContain('granted_at id ' . $rows[1]->id)->toContain('America/Chicago');
});

it('shows the website day on which credits lapse', function (): void {
    pwAt('Pacific/Auckland', gmdate('Y-m-d H:i:s'));
    $user = pwUser();
    // 31 December in UTC, 1 January in Auckland.
    $end = (new DateTimeImmutable('first day of january next year midnight', new DateTimeZone('UTC')))->modify('-30 minutes');
    pwCredits($user, 1, 'a-1', '-1 day', $end->format('Y-m-d H:i:sP'));
    PwState::$site->userId = $user;

    expect(app()->make(\Elcreator\aPaywall\Downloads\DownloadsBlock::class)->render(['credit' => '1']))
        ->toContain('lapse on ' . ((int) $end->format('Y') + 1) . '-01-01');
});

it('stamps the rows the package writes and reads them in their own zone', function (): void {
    $at = pwAt('America/New_York', '2027-01-01 05:30:00');
    $user = pwUser();
    pwBuy($user, ['PACK-ALPHA']);
    pwCredits($user, 2, 'a-1');
    app()->make(Credits::class)->revoke(new CreditRevocation('a-1', $user, 'live', 1, 1, 1));
    $change = pwMembership($user, 1, 'plus', ['changed_at' => '2027-01-01T05:00:00Z', 'access_until' => '2027-02-01T05:00:00Z']);
    app()->make(LevelGrants::class)->applySubscription(\Elcreator\aPaywall\Subscriptions\MembershipContract::change($change), 'plus');
    $stamp = ['day_zone' => 'America/New_York', 'day_zone_from' => 'recorded'];

    expect((array) DB::table(Entitlements::TABLE)->first())->toMatchArray($stamp + ['granted_ts' => $at])
        ->and((array) DB::table(Credits::TABLE)->first())->toMatchArray($stamp)
        ->and((array) DB::table(Credits::REVOCATIONS)->first())->toMatchArray($stamp)
        ->and((array) DB::table(LevelGrants::SOURCES)->first())->toMatchArray($stamp + ['updated_ts' => $at]);

    // Credits have their own clock: the seconds and the UTC text are one instant.
    foreach ([Credits::TABLE, Credits::REVOCATIONS] as $table) {
        $row = DB::table($table)->first();
        expect(gmdate('Y-m-d H:i:s', (int) $row->created_ts))->toBe($row->created_at);
    }

    // The website moves: a recorded row keeps its zone and its moment.
    PaywallTestCore::$config['site_timezone'] = 'Pacific/Auckland';
    $export = app()->make(SubjectData::class)->export($user);

    expect($export[LevelGrants::SOURCES][0])->toMatchArray(['updated_at' => '2027-01-01T05:30:00Z',
        'changed_at' => '2027-01-01T05:00:00Z', 'access_until' => '2027-02-01T05:00:00Z'])
        ->and($export[Entitlements::TABLE][0]['granted_at'])->toBe('2027-01-01T05:30:00Z')
        ->and($export[Credits::TABLE][0]['created_at'])->toEndWith('Z');

    PaywallTestCore::$config['site_timezone'] = 'America/New_York';
    app()->make(SubjectData::class)->erase($user, 'manager:1', 'request');

    expect((array) DB::table(SubjectData::ERASURES)->first())->toMatchArray($stamp + ['created_ts' => $at]);
});
