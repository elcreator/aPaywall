<?php

namespace Elcreator\aPaywall\Purchases;

/** What one reconciliation did: counts and ids only, never personal data. */
final readonly class GrantReport
{
    public function __construct(
        public int $granted = 0,
        public int $existing = 0,
        public int $revoked = 0,
        public string $skipped = '',
    ) {
    }

    public static function skipped(string $reason): self
    {
        return new self(skipped: $reason);
    }

    public function plus(self $other): self
    {
        return new self(
            $this->granted + $other->granted,
            $this->existing + $other->existing,
            $this->revoked + $other->revoked,
            $this->skipped !== '' && $this->skipped === $other->skipped ? $this->skipped : '',
        );
    }

    /** @return array<string, int|string> */
    public function receipt(): array
    {
        if ($this->skipped !== '' && $this->granted + $this->existing + $this->revoked === 0) {
            return ['skipped' => $this->skipped];
        }

        return ['granted' => $this->granted, 'existing' => $this->existing, 'revoked' => $this->revoked];
    }
}
