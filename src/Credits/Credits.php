<?php

namespace Elcreator\aPaywall\Credits;

use Elcreator\aPaywall\Access\AccessRevision;
use Elcreator\aPaywall\Purchases\Catalog;
use Elcreator\aPaywall\Purchases\CourseMembership;
use Elcreator\aPaywall\Purchases\Entitlements;
use Elcreator\aPaywall\Purchases\Rights;
use Elcreator\aPaywall\Support\Locks;
use Elcreator\aPaywall\Support\Times;
use Illuminate\Database\ConnectionInterface;

/**
 * Download credits per user and period. A grant is counted once (by `allowance_id`); unused
 * credits lapse at the end of their period, which is computed on reading, so no job has to run.
 * A credit buys any product marked `credit`, and that right is kept for good: refunds of orders
 * never touch it and give no credit back.
 */
final class Credits
{
    public const TABLE = 'paywall_credit_grants';
    public const REVOCATIONS = 'paywall_credit_revocations';
    public const PENDING = 'paywall_credit_pending_revocations';

    public const REVOKED = 'revoked';
    public const EXISTING = 'existing';
    public const NO_GRANT = 'no_grant';
    public const PENDING_RESULT = 'pending';
    /** The grant's or held revocation's user was erased (user id 0): nothing is taken back for them now. */
    public const ERASED = 'erased';

    public const SPENT = 'spent';
    public const GUEST = 'guest';
    public const UNKNOWN = 'unknown_product';
    public const NOT_CREDITABLE = 'not_creditable';
    public const ALREADY_AVAILABLE = 'already_available';
    public const NO_CREDITS = 'no_credits';

    /**
     * @param Catalog|\Closure(): Catalog $catalog
     * @param \Closure(): \DateTimeImmutable|null $clock
     */
    public function __construct(
        private readonly ConnectionInterface $db,
        private Catalog|\Closure $catalog,
        private readonly Entitlements $entitlements,
        private readonly Rights $rights,
        private readonly CourseMembership $membership,
        private readonly Locks $locks,
        private readonly AccessRevision $revisions,
        private readonly ?\Closure $clock = null,
    ) {
    }

    /** @return bool whether the grant was new; never for an environment outside `orders.environments` */
    public function grant(CreditGrant $grant): bool
    {
        if ($grant->userId <= 0 || $grant->quantity <= 0 || !in_array($grant->environment, $this->entitlements->environments(), true)) {
            return false;
        }

        return $this->db->transaction(function () use ($grant): bool {
            // The levels lock first, as an erasure takes it: the grant runs wholly before or after an erasure of its user.
            $this->locks->take(Locks::levels($grant->userId));
            $this->locks->take(Locks::allowance($grant->environment, $grant->allowanceId));
            $new = $this->db->table(self::TABLE)->insertOrIgnore([
                'allowance_id' => $grant->allowanceId,
                'user_id' => $grant->userId,
                'environment' => $grant->environment,
                'quantity' => $grant->quantity,
                'spent' => 0,
                'period_start' => self::format($grant->periodStart),
                'period_end' => self::format($grant->periodEnd),
            ] + $this->recorded()) > 0;

            if ($new) {
                $this->applyPending($grant->allowanceId, $grant->environment, $grant->userId);
            }

            return $new;
        });
    }

    /** Revocations that came before their grant (the history lane is unordered) are applied once it is here. */
    private function applyPending(string $allowanceId, string $environment, int $userId): void
    {
        $rows = $this->db->table(self::PENDING)->where('allowance_id', $allowanceId)->where('environment', $environment)
            ->orderBy('revision')->get();

        foreach ($rows as $row) {
            // A row of an erased user (user id 0) is a tombstone: the refund it holds still applies to the grant.
            $owner = (int) $row->user_id > 0 ? (int) $row->user_id : $userId;

            // Held for another user: it never matches this grant, and only this user's levels lock is held.
            if ($owner !== $userId) {
                continue;
            }

            $outcome = $this->revokeHeld(new CreditRevocation($allowanceId, $owner, $environment, (int) $row->revision, (int) $row->asked, (int) $row->proposed));

            if ($outcome['result'] !== self::NO_GRANT) {
                $this->db->table(self::PENDING)->where('id', $row->id)->delete();
            }
        }
    }

    /**
     * Revokes, or holds the revocation until its grant arrives. The user's levels lock serializes this with an
     * erasure and the allowance lock with grant(), so a grant never scans the held revocations between the check and the hold; the recheck after holding
     * covers a grant that slipped in anyway.
     *
     * @return array{result: string, asked: int, revoked: int} result is REVOKED, EXISTING, ERASED or PENDING_RESULT
     */
    public function revokeOrHold(CreditRevocation $revocation): array
    {
        return $this->db->transaction(function () use ($revocation): array {
            $this->locks->take(Locks::levels($revocation->userId));
            $this->locks->take(Locks::allowance($revocation->environment, $revocation->allowanceId));
            $outcome = $this->revokeHeld($revocation);

            if ($outcome['result'] !== self::NO_GRANT) {
                return $outcome;
            }

            // A held revocation of the allowance was erased with its user: this one is kept without them too, for a late grant.
            if ($this->db->table(self::PENDING)->where('allowance_id', $revocation->allowanceId)->where('environment', $revocation->environment)
                ->where('user_id', 0)->exists()) {
                $this->holdRevocation(new CreditRevocation($revocation->allowanceId, 0, $revocation->environment, $revocation->revision, $revocation->asked, $revocation->proposed));

                return ['result' => self::ERASED, 'asked' => $revocation->asked, 'revoked' => 0];
            }

            $this->holdRevocation($revocation);
            $outcome = $this->revokeHeld($revocation);

            if ($outcome['result'] === self::NO_GRANT) {
                return ['result' => self::PENDING_RESULT, 'asked' => $revocation->asked, 'revoked' => 0];
            }

            $this->db->table(self::PENDING)->where('allowance_id', $revocation->allowanceId)->where('environment', $revocation->environment)
                ->where('revision', $revocation->revision)->delete();

            return $outcome;
        });
    }

    /** Keeps a revocation whose grant is not here yet until the grant arrives; a repeat of a revision changes nothing. */
    private function holdRevocation(CreditRevocation $revocation): void
    {
        $this->db->table(self::PENDING)->insertOrIgnore([
            'allowance_id' => $revocation->allowanceId,
            'environment' => $revocation->environment,
            'revision' => $revocation->revision,
            'user_id' => $revocation->userId,
            'asked' => $revocation->asked,
            'proposed' => $revocation->proposed,
        ] + $this->recorded());
    }

    /**
     * Takes back at most the unused credits of a grant (a lapsed period has none), once per (allowance_id,
     * environment, revision). What was spent stays spent and the balance never goes below 0. Both numbers are
     * recorded; a revocation of a grant that is not here (yet) records nothing (see holdRevocation).
     *
     * @return array{result: string, asked: int, revoked: int} result is REVOKED, EXISTING, ERASED or NO_GRANT
     */
    public function revoke(CreditRevocation $revocation): array
    {
        return $this->db->transaction(function () use ($revocation): array {
            $this->locks->take(Locks::levels($revocation->userId));

            return $this->revokeHeld($revocation);
        });
    }

    /**
     * revoke() for a caller inside a transaction that holds the revocation user's levels lock.
     *
     * @return array{result: string, asked: int, revoked: int}
     */
    private function revokeHeld(CreditRevocation $revocation): array
    {
        $grant = $this->db->table(self::TABLE)->where('allowance_id', $revocation->allowanceId)->where('environment', $revocation->environment)
            ->lockForUpdate()->first();

        if ($grant !== null && (int) $grant->user_id === 0) {
            return ['result' => self::ERASED, 'asked' => $revocation->asked, 'revoked' => 0];
        }

        if ($grant === null || (int) $grant->user_id !== $revocation->userId) {
            return ['result' => self::NO_GRANT, 'asked' => $revocation->asked, 'revoked' => 0];
        }

        $key = ['allowance_id' => $revocation->allowanceId, 'environment' => $revocation->environment, 'revision' => $revocation->revision];
        $row = $this->db->table(self::REVOCATIONS)->where($key)->first();

        if ($row !== null) {
            return ['result' => self::EXISTING, 'asked' => (int) $row->asked, 'revoked' => (int) $row->revoked];
        }

        $lapsed = $grant->period_end !== null && (string) $grant->period_end <= self::format($this->now());
        $revoked = $lapsed ? 0 : min($revocation->asked, max(0, (int) $grant->quantity - (int) $grant->spent));

        if ($revoked > 0) {
            $this->db->table(self::TABLE)->where('id', $grant->id)->update(['quantity' => $this->db->raw('quantity - ' . $revoked)]);
        }

        $this->db->table(self::REVOCATIONS)->insert($key + ['user_id' => $revocation->userId, 'asked' => $revocation->asked,
            'proposed' => $revocation->proposed, 'revoked' => $revoked] + $this->recorded());

        return ['result' => self::REVOKED, 'asked' => $revocation->asked, 'revoked' => $revoked];
    }

    /** @return list<array<string, mixed>> the user's revocations, newest first */
    public function revocations(int $userId): array
    {
        return $userId <= 0 ? [] : $this->db->table(self::REVOCATIONS)->where('user_id', $userId)->orderByDesc('id')->limit(50)
            ->get()->map(static fn ($row): array => [
                'allowance_id' => (string) $row->allowance_id,
                'environment' => (string) $row->environment,
                'revision' => (int) $row->revision,
                'asked' => (int) $row->asked,
                'proposed' => (int) $row->proposed,
                'revoked' => (int) $row->revoked,
                'created_at' => Times::utc($row->created_ts, $row->created_at, 'UTC'),
            ])->all();
    }

    /** Unused credits of periods that have not ended. */
    public function balance(int $userId): int
    {
        if ($userId <= 0) {
            return 0;
        }

        return (int) $this->open($userId)->sum($this->db->raw('quantity - spent'));
    }

    /** The end of the open period whose credits lapse first, null without credits. */
    public function nextExpiry(int $userId): ?\DateTimeImmutable
    {
        $end = $userId > 0 ? $this->open($userId)->whereColumn('spent', '<', 'quantity')->min('period_end') : null;

        return $end === null ? null : new \DateTimeImmutable((string) $end, new \DateTimeZone('UTC'));
    }

    /**
     * Exchanges one credit for a product. The credit that lapses first is used; a product the user
     * can already have costs nothing and spends nothing.
     *
     * @return string one of the class constants
     */
    public function spend(int $userId, string $sku): string
    {
        if ($userId <= 0) {
            return self::GUEST;
        }

        $catalog = $this->catalog instanceof \Closure ? ($this->catalog = ($this->catalog)()) : $this->catalog;
        $product = $catalog->get($sku);

        if ($product === null) {
            return self::UNKNOWN;
        }

        if (!$product->credit) {
            return self::NOT_CREDITABLE;
        }

        if ($this->rights->can($userId, $product)) {
            return self::ALREADY_AVAILABLE;
        }

        try {
            $this->db->transaction(function () use ($userId, $product): void {
                // One product per user, whatever environment the credit comes from: spends of it run one by one.
                $this->locks->take(Locks::spend($userId, $product->sku));
                // The levels lock also without a group: an erasure holds it, so a spend never runs half before it.
                $groups = $this->membership->lock($userId, $product->group === null ? [] : [$product->group]);

                if ($this->entitlements->has($userId, $product->sku, true) || $this->rights->byLevel($userId, $product)) {
                    throw new SpendAborted(self::ALREADY_AVAILABLE);
                }

                $grantIds = $this->open($userId)->whereColumn('spent', '<', 'quantity')->orderBy('period_end')->orderBy('id')->pluck('id')->all();

                foreach ($grantIds as $grantId) {
                    // Conditional: two requests never spend the same last credit, nor one of a grant erased since the read.
                    $taken = $this->db->table(self::TABLE)->where('id', $grantId)->where('user_id', $userId)->whereColumn('spent', '<', 'quantity')
                        ->update(['spent' => $this->db->raw('spent + 1')]);

                    if ($taken === 0) {
                        continue;
                    }

                    $environment = (string) $this->db->table(self::TABLE)->where('id', $grantId)->value('environment');

                    if (!$this->entitlements->grantCredit($userId, $product, (int) $grantId, $environment, (string) $product->group)) {
                        throw new SpendAborted(self::ALREADY_AVAILABLE);
                    }

                    foreach ($groups as $group) {
                        if ($this->membership->sync($userId, $group)) {
                            $this->revisions->bump($userId);
                        }
                    }

                    return;
                }

                throw new SpendAborted(self::NO_CREDITS);
            });
        } catch (SpendAborted $aborted) {
            return $aborted->result;
        }

        return self::SPENT;
    }

    private function open(int $userId): \Illuminate\Database\Query\Builder
    {
        return $this->db->table(self::TABLE)->where('user_id', $userId)->whereIn('environment', $this->entitlements->environments())
            ->where('period_end', '>', self::format($this->now()))
            ->where('period_start', '<=', self::format($this->now()));
    }

    /** @return array<string, int|string> when a row is made: UTC text, seconds and the website's zone */
    private function recorded(): array
    {
        $now = $this->now();

        return ['created_at' => self::format($now), 'created_ts' => $now->getTimestamp()] + Times::zoneColumns();
    }

    private function now(): \DateTimeImmutable
    {
        return ($this->clock !== null ? ($this->clock)() : new \DateTimeImmutable())->setTimezone(new \DateTimeZone('UTC'));
    }

    private static function format(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
