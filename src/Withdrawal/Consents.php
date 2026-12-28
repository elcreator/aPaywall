<?php

namespace Elcreator\aPaywall\Withdrawal;

use Elcreator\aPaywall\Support\Locks;
use Elcreator\aPaywall\Support\Times;
use Illuminate\Database\ConnectionInterface;

/**
 * Right of withdrawal waivers, one per order and environment: when, which text version, which period, which products.
 * LB-EU-WAIVER-CONFIRMATION, LB-SK-WAIVER-CONFIRMATION (docs/legal-basis.md).
 */
final class Consents
{
    public const TABLE = 'paywall_withdrawal_consents';

    public function __construct(private readonly ConnectionInterface $db, private readonly Locks $locks)
    {
    }

    /**
     * @param list<string> $skus
     * @return bool whether it was new
     */
    public function record(string $orderSource, string $orderId, int $userId, string $textVersion, int $periodDays, array $skus, string $acceptedAt, string $environment = 'live'): bool
    {
        return $this->db->transaction(function () use ($orderSource, $orderId, $userId, $textVersion, $periodDays, $skus, $acceptedAt, $environment): bool {
            // An erasure holds the user's levels lock: the waiver is kept wholly before it (and anonymised) or after it.
            if ($userId > 0) {
                $this->locks->take(Locks::levels($userId));
            }

            return $this->db->table(self::TABLE)->insertOrIgnore([
                'order_source' => $orderSource,
                'order_id' => $orderId,
                'environment' => $environment,
                'user_id' => max(0, $userId),
                'text_version' => substr($textVersion, 0, 32),
                'period_days' => max(0, $periodDays),
                'skus' => json_encode(array_values($skus), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                'accepted_at' => $acceptedAt,
                'accepted_ts' => (new \DateTimeImmutable($acceptedAt, new \DateTimeZone('UTC')))->getTimestamp(),
            ] + Times::stamp('created') + Times::zoneColumns()) > 0;
        });
    }

    /** @return array{user_id: int, text_version: string, period_days: int, skus: list<string>, accepted_at: string}|null */
    public function forOrder(string $orderSource, string $orderId, string $environment = 'live'): ?array
    {
        $row = $this->db->table(self::TABLE)->where('order_source', $orderSource)->where('order_id', $orderId)
            ->where('environment', $environment)->first();

        if ($row === null) {
            return null;
        }

        return [
            'user_id' => (int) $row->user_id,
            'text_version' => (string) $row->text_version,
            'period_days' => (int) $row->period_days,
            'skus' => array_values(array_map('strval', (array) json_decode((string) $row->skus, true))),
            // UTC, from the seconds where the row has them.
            'accepted_at' => $row->accepted_ts === null ? (string) $row->accepted_at : gmdate('Y-m-d H:i:s', (int) $row->accepted_ts),
        ];
    }
}
