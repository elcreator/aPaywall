<?php

namespace Elcreator\aPaywall\Subscriptions;

/** One `MembershipLevelChanged` as aPaywall applies it: the member's state after the change. */
final class MembershipChange
{
    public function __construct(
        public readonly int $userId,
        public readonly string $environment,
        public readonly ?string $level,
        public readonly ?string $planCode,
        public readonly bool $pastDue,
        public readonly string $reason,
        public readonly int $revision,
        public readonly \DateTimeImmutable $changedAt,
        public readonly ?\DateTimeImmutable $accessUntil,
        public readonly string $subscriptionId,
    ) {
    }
}
