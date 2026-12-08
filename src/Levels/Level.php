<?php

namespace Elcreator\aPaywall\Levels;

/** One access level from the configuration. */
final class Level
{
    /** @param list<string> $groups EVO user group names that grant the level */
    public function __construct(
        public readonly string $code,
        public readonly string $label,
        public readonly int $rank,
        public readonly array $groups,
    ) {
    }
}
