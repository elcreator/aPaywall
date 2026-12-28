<?php

namespace Elcreator\aPaywall\Privacy;

use Elcreator\aPaywall\Access\AccessRevision;
use Elcreator\aPaywall\Credits\Credits;
use Elcreator\aPaywall\Purchases\CourseMembership;
use Elcreator\aPaywall\Purchases\Entitlements;
use Elcreator\aPaywall\Purchases\PurchaseOrders;
use Elcreator\aPaywall\Purchases\PurchaseReconciler;
use Elcreator\aPaywall\Subscriptions\LevelGrants;
use Elcreator\aPaywall\Support\Times;
use Elcreator\aPaywall\Withdrawal\Consents;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;

/**
 * Everything aPaywall holds about one web user, found, exported and erased by user id (the package
 * stores no email). What each table does on erasure is listed in docs/privacy.md.
 */
final class SubjectData
{
    /** One audit row per erasure, without the user id. */
    public const ERASURES = 'paywall_erasures';

    /** The revoke reason and order state reason an erasure leaves. */
    public const REASON = 'erased';

    /** Rows deleted on erasure, after the rights in them were taken back. */
    public const DELETED = [Entitlements::TABLE, LevelGrants::SOURCES, LevelGrants::GROUPS, AccessRevision::TABLE];

    /** Rows kept without the user: they deduplicate a replayed event or are records the owner may have to keep. */
    public const ANONYMISED = [PurchaseOrders::TABLE, Credits::TABLE, Credits::REVOCATIONS, Credits::PENDING, Consents::TABLE];

    /** Columns that hold UTC text; every other `_at` column of these tables holds the website's wall time. */
    private const UTC_COLUMNS = [
        Credits::TABLE => ['period_start', 'period_end', 'created_at'],
        Credits::REVOCATIONS => ['created_at'],
        Credits::PENDING => ['created_at'],
        Consents::TABLE => ['accepted_at'],
        LevelGrants::SOURCES => ['access_until', 'changed_at'],
    ];

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly PurchaseReconciler $reconciler,
        private readonly PurchaseOrders $orders,
        private readonly CourseMembership $membership,
    ) {
    }

    /** @return array<string, int> rows of the user per table, only tables that hold some */
    public function count(int $userId): array
    {
        $counts = [];

        foreach (self::tables() as $table) {
            if ($userId > 0 && ($n = $this->rows($table, $userId)->count()) > 0) {
                $counts[$table] = $n;
            }
        }

        return $counts;
    }

    /**
     * @return array<string, list<array<string, mixed>>> the user's rows per table, as stored except that the
     *         `_at` times are RFC 3339 with `Z`
     */
    public function export(int $userId): array
    {
        $out = [];

        foreach (array_keys($this->count($userId)) as $table) {
            $query = $this->rows($table, $userId);

            // The two tables without an id column are ordered by their primary key.
            foreach (match ($table) {
                LevelGrants::GROUPS => ['group_name'],
                AccessRevision::TABLE => ['user_id'],
                PurchaseOrders::TABLE => ['order_source', 'order_id', 'environment'],
                default => ['id'],
            } as $column) {
                $query->orderBy($column);
            }

            $out[$table] = $query->get()->map(static fn ($row): array => self::times($table, (array) $row))->all();
        }

        return $out;
    }

    /**
     * Takes back every right of the user, then deletes or anonymises their rows, in one transaction: a failed
     * erasure changes nothing. Each order ends as a cancellation would, so a replayed paid event grants nothing again.
     *
     * @param string|null $erasureId aFina's erasure id, kept in the audit row
     * @return int rows deleted or anonymised
     */
    public function erase(int $userId, string $actor, string $reason, ?string $erasureId = null): int
    {
        if (trim($actor) === '' || trim($reason) === '') {
            throw new \InvalidArgumentException('Erasure needs an actor and a reason.');
        }

        if ($this->count($userId) === []) {
            return 0;
        }

        for ($attempt = 1; ; $attempt++) {
            // Read before the transaction: their order rows have to be locked before the user's locks.
            $orders = $this->orders($userId);
            $this->db->beginTransaction();

            try {
                if (($erased = $this->wipe($userId, $actor, $reason, $erasureId, $orders)) === null) {
                    $this->db->rollBack();
                } else {
                    $this->db->commit();
                }
            } catch (\Throwable $e) {
                $this->db->rollBack();

                throw $e;
            }

            if ($erased !== null) {
                return $erased;
            }

            if ($attempt >= 3) {
                throw new \RuntimeException('Orders of the user kept arriving during the erasure; run it again.');
            }
        }
    }

    /**
     * Ends the user's orders, then deletes or anonymises their rows. Call inside a transaction.
     *
     * @param array<string, array{0: string, 1: string, 2: string}> $orders the user's orders, read before the transaction
     * @return int|null rows deleted or anonymised; null when the user's orders changed since they were read
     */
    private function wipe(int $userId, string $actor, string $reason, ?string $erasureId, array $orders): ?int
    {
        // Order rows first, as everywhere (Support\Locks), then the levels lock every grant, spend and group change
        // takes: what is read below can no longer change until the commit.
        ksort($orders, SORT_STRING);

        foreach ($orders as [$source, $orderId, $environment]) {
            $this->orders->lock($source, $orderId, $environment, 0);
        }

        $this->db->table(PurchaseOrders::TABLE)->where('user_id', $userId)->lockForUpdate()->get(['order_id']);
        $this->membership->lock($userId, [], false);
        $current = $this->orders($userId);
        ksort($current, SORT_STRING);

        if (array_keys($current) !== array_keys($orders)) {
            return null;
        }

        // Every row counted here is deleted or anonymised below; a membership release also drops some on its own.
        $erased = array_sum($this->count($userId));

        foreach ($orders as [$source, $orderId, $environment]) {
            $this->reconciler->ended($source, $orderId, $environment, self::REASON);
        }

        $this->db->table(PurchaseOrders::TABLE)->where('user_id', $userId)->update(['user_id' => 0]);
        $waivers = $this->db->table(Consents::TABLE)->where('user_id', $userId)->orderBy('id')->get(['order_source', 'order_id', 'environment'])
            ->map(static fn ($row): array => ['order_source' => (string) $row->order_source, 'order_id' => (string) $row->order_id, 'environment' => (string) $row->environment])
            ->all();

        $groups = array_merge(
            $this->db->table(Entitlements::TABLE)->where('user_id', $userId)->where('group_name', '!=', '')->pluck('group_name')->all(),
            $this->db->table(LevelGrants::GROUPS)->where('user_id', $userId)->pluck('group_name')->all(),
        );
        $locked = $this->membership->lock($userId, array_values(array_unique(array_map('strval', $groups))), false);

        // A subscription leaves its revision under its own id, without the user: a redelivered change of that
        // revision or an older one then gives nothing back (LevelGrants::applySubscription()).
        $subscriptions = $this->db->table(LevelGrants::SOURCES)->where('user_id', $userId)->where('source', LevelGrants::SUBSCRIPTION)
            ->where('subscription_id', '!=', '')->get(['ref', 'subscription_id', 'revision']);

        foreach ($subscriptions as $row) {
            $key = ['environment' => (string) $row->ref, 'subscription_id' => (string) $row->subscription_id];
            $this->db->table(LevelGrants::ERASED)->insertOrIgnore($key + ['revision' => (int) $row->revision]);
            $this->db->table(LevelGrants::ERASED)->where($key)->where('revision', '<', (int) $row->revision)->update(['revision' => (int) $row->revision]);
        }

        // A manager's note can name the person: kept for the operator's review, without the user id.
        $notes = $this->db->table(LevelGrants::SOURCES)->where('user_id', $userId)->where('note', '!=', '')->orderBy('id')
            ->get(['source', 'ref', 'note'])
            ->map(static fn ($row): array => ['source' => (string) $row->source, 'ref' => (string) $row->ref, 'note' => (string) $row->note])
            ->all();

        // Without a right or a level left, sync() leaves every membership the package added, never an admin's.
        $this->db->table(LevelGrants::SOURCES)->where('user_id', $userId)->delete();
        $this->db->table(Entitlements::TABLE)->where('user_id', $userId)->whereNull('revoked_at')
            ->update(Times::stamp('revoked') + ['revoke_reason' => self::REASON]);

        foreach ($locked as $group) {
            $this->membership->sync($userId, $group);
        }

        foreach (array_diff(self::DELETED, [LevelGrants::SOURCES, AccessRevision::TABLE]) as $table) {
            $this->db->table($table)->where('user_id', $userId)->delete();
        }

        foreach (array_diff(self::ANONYMISED, [PurchaseOrders::TABLE]) as $table) {
            $this->db->table($table)->where('user_id', $userId)->update(['user_id' => 0]);
        }

        // Last, after everything above that raises it: the next request finds no revision and rebuilds the groups.
        $this->db->table(AccessRevision::TABLE)->where('user_id', $userId)->delete();
        // A kept waiver is an open review (ErasureReviews) until the owner's retention period is dealt with.
        $this->db->table(self::ERASURES)->insert([
            'erasure_id' => mb_substr((string) $erasureId, 0, 64),
            'actor' => mb_substr(trim($actor), 0, 64),
            'reason' => mb_substr(trim($reason), 0, 191),
            'erased_rows' => $erased,
            'kept_waivers' => json_encode($waivers, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'kept_notes' => json_encode($notes, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ] + Times::stamp('created') + Times::zoneColumns());

        return $erased;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function times(string $table, array $row): array
    {
        foreach ($row as $column => $value) {
            $moment = str_ends_with((string) $column, '_at');

            if (!$moment && !in_array($column, ['period_start', 'period_end', 'access_until'], true)) {
                continue;
            }

            $utc = in_array($column, self::UTC_COLUMNS[$table] ?? [], true);

            if (!$utc && !array_key_exists('day_zone', $row)) {
                continue; // The table keeps no zone, so the text stays as stored: the website may have moved since.
            }

            $zone = $utc ? 'UTC' : $row['day_zone'];
            $seconds = $moment ? $row[substr((string) $column, 0, -3) . '_ts'] ?? null : null;
            $row[$column] = $table === LevelGrants::SOURCES && $column === 'updated_at'
                ? Times::latest($seconds, $value, $zone) : Times::utc($seconds, $value, $zone);
        }

        return $row;
    }

    /** @return list<string> */
    public static function tables(): array
    {
        return array_merge(self::DELETED, self::ANONYMISED);
    }

    private function rows(string $table, int $userId): Builder
    {
        return $this->db->table($table)->where('user_id', $userId);
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> the user's orders by key: source, id, environment */
    private function orders(int $userId): array
    {
        $orders = [];
        $rows = array_merge(
            $this->db->table(PurchaseOrders::TABLE)->where('user_id', $userId)->get(['order_source', 'order_id', 'environment'])->all(),
            $this->db->table(Entitlements::TABLE)->where('user_id', $userId)->where('origin', Entitlements::ORDER)
                ->get(['order_source', 'order_id', 'environment'])->all(),
        );

        foreach ($rows as $row) {
            $key = [(string) $row->order_source, (string) $row->order_id, (string) $row->environment];
            $orders[implode("\0", $key)] = $key;
        }

        return $orders;
    }
}
