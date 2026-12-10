<?php

namespace Elcreator\aPaywall\Subscriptions;

/** A published membership level (or its plan) that maps to no configured level. */
final class UnmappedLevel extends \RuntimeException
{
    public function __construct(public readonly string $publishedLevel, public readonly ?string $planCode, public readonly string $target)
    {
        parent::__construct('aPaywall: the membership level "' . $publishedLevel . '"' . ($planCode === null ? '' : ' (plan "' . $planCode . '")')
            . ' maps to "' . $target . '", which is not a configured level.');
    }
}
