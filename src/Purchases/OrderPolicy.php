<?php

namespace Elcreator\aPaywall\Purchases;

/** The `orders` configuration: what an order's statuses mean for its rights. */
final readonly class OrderPolicy
{
    public const GRANT = 'grant';
    public const REVOKE = 'revoke';
    public const WAIT = 'wait';

    /**
     * @param list<string> $environments
     * @param list<int> $paidStatuses
     * @param list<int> $revokePaymentStatuses
     * @param list<int> $revokeStatuses
     * @param list<int> $disputePaymentStatuses
     */
    public function __construct(
        public string $source = 'scommerce',
        public array $environments = ['live'],
        public array $paidStatuses = [3],
        public array $revokePaymentStatuses = [6, 7],
        public array $revokeStatuses = [0, 9, 12, 13],
        public bool $revokeOnChargeback = false,
        public array $disputePaymentStatuses = [8],
    ) {
    }

    /** @param array<string, mixed> $config the `orders` section */
    public static function fromConfig(array $config): self
    {
        $ints = static fn (string $key, array $default): array => array_values(array_map('intval', (array) ($config[$key] ?? $default)));

        return new self(
            trim((string) ($config['source'] ?? 'scommerce')) ?: 'scommerce',
            array_values(array_intersect(['live', 'test'], array_map('strval', (array) ($config['environments'] ?? ['live'])))),
            $ints('paid_statuses', [3]),
            $ints('revoke_payment_statuses', [6, 7]),
            $ints('revoke_statuses', [0, 9, 12, 13]),
            ($config['revoke_on_chargeback'] ?? false) === true,
            $ints('dispute_payment_statuses', [8]),
        );
    }

    /**
     * Grant only a paid order that nothing ended; revoke an ended or refunded one, and a disputed one
     * with `revoke_on_chargeback`; anything else (pending, partly paid, disputed, on hold) waits for
     * the next event and keeps the rights granted so far.
     */
    public function verdict(PurchaseOrder $order): string
    {
        if ($order->deleted || in_array($order->status, $this->revokeStatuses, true)
            || in_array($order->paymentStatus, $this->revokePaymentStatuses, true)
            || ($this->revokeOnChargeback && in_array($order->paymentStatus, $this->disputePaymentStatuses, true))) {
            return self::REVOKE;
        }

        return in_array($order->paymentStatus, $this->paidStatuses, true) ? self::GRANT : self::WAIT;
    }
}
