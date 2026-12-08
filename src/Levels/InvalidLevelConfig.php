<?php

namespace Elcreator\aPaywall\Levels;

/** The `levels` configuration cannot be used. The message lists every problem found. */
final class InvalidLevelConfig extends \InvalidArgumentException
{
    /** @param list<string> $problems */
    public function __construct(public readonly array $problems)
    {
        parent::__construct("aPaywall: invalid `levels` configuration:\n- " . implode("\n- ", $problems));
    }
}
