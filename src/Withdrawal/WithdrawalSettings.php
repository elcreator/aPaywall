<?php

namespace Elcreator\aPaywall\Withdrawal;

/** The `withdrawal` configuration. */
final readonly class WithdrawalSettings
{
    public function __construct(
        public int $periodDays = 14,
        public string $textVersion = '1',
        public string $field = 'paywall_withdrawal_waiver',
    ) {
    }

    /** @param array<string, mixed> $config */
    public static function fromConfig(array $config): self
    {
        $field = (string) ($config['field'] ?? 'paywall_withdrawal_waiver');

        return new self(
            max(0, (int) ($config['period_days'] ?? 14)),
            trim((string) ($config['text_version'] ?? '1')) ?: '1',
            preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $field) ? $field : 'paywall_withdrawal_waiver',
        );
    }

    /** Whether a submitted checkbox value means yes. */
    public static function accepted(mixed $value): bool
    {
        return $value === true || $value === 1 || (is_string($value) && in_array(strtolower(trim($value)), ['1', 'on', 'yes', 'true'], true));
    }
}
