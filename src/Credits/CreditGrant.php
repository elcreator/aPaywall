<?php

namespace Elcreator\aPaywall\Credits;

/** Download credits for one user and one period. */
final readonly class CreditGrant
{
    public function __construct(
        public string $allowanceId,
        public int $userId,
        public string $environment,
        public int $quantity,
        public \DateTimeImmutable $periodStart,
        public \DateTimeImmutable $periodEnd,
    ) {
    }
}
