<?php

namespace Elcreator\aPaywall\Credits;

/** One `AllowanceRevoked` as aPaywall applies it. */
final class CreditRevocation
{
    public function __construct(
        public readonly string $allowanceId,
        public readonly int $userId,
        public readonly string $environment,
        public readonly int $revision,
        public readonly int $asked,
        public readonly int $proposed,
    ) {
    }
}
