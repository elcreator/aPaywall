<?php

namespace Elcreator\aPaywall\Credits;

use Elcreator\aPaywall\Access\AccessRevision;
use Elcreator\aPaywall\Purchases\Catalog;
use Elcreator\aPaywall\Purchases\CourseMembership;
use Elcreator\aPaywall\Purchases\Entitlements;
use Elcreator\aPaywall\Purchases\Rights;
use Elcreator\aPaywall\Support\Locks;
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

        return $this->db->table(self::TABLE)->insertOrIgnore([
            'allowance_id' => $grant->allowanceId,
            'user_id' => $grant->userId,
            'environment' => $grant->environment,
            'quantity' => $grant->quantity,
            'spent' => 0,
            'period_start' => self::format($grant->periodStart),
            'period_end' => self::format($grant->periodEnd),
            'created_at' => self::format($this->now()),
        ]) > 0;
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

                if ($this->entitlements->has($userId, $product->sku, true) || $this->rights->byLevel($userId, $product)) {
                    throw new SpendAborted(self::ALREADY_AVAILABLE);
                }

                $groups = $product->group === null ? [] : $this->membership->lock($userId, [$product->group]);
                $grantIds = $this->open($userId)->whereColumn('spent', '<', 'quantity')->orderBy('period_end')->orderBy('id')->pluck('id')->all();

                foreach ($grantIds as $grantId) {
                    // Conditional: two requests never spend the same last credit.
                    $taken = $this->db->table(self::TABLE)->where('id', $grantId)->whereColumn('spent', '<', 'quantity')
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

    private function now(): \DateTimeImmutable
    {
        return ($this->clock !== null ? ($this->clock)() : new \DateTimeImmutable())->setTimezone(new \DateTimeZone('UTC'));
    }

    private static function format(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
