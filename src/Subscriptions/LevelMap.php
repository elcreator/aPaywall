<?php

namespace Elcreator\aPaywall\Subscriptions;

use Elcreator\aPaywall\Levels\Levels;

/**
 * Which site level a published membership gives (`subscriptions` config): `from_levels` maps a
 * published level code; a published level without an entry is taken as the site level of the same
 * code. A code that names no configured level is refused, never resolved to some level.
 *
 * Plans are not mapped: the publisher sends MembershipLevelChanged only when the level or past due
 * changes, so a plan switch within one level would leave a plan-based level stale.
 */
final class LevelMap
{
    /** @param array<string, string> $fromLevels */
    public function __construct(
        private readonly Levels $levels,
        private readonly array $fromLevels = [],
    ) {
    }

    /** @param array<string, mixed> $config the `subscriptions` settings */
    public static function fromConfig(array $config, Levels $levels): self
    {
        $out = [];

        // Keys are cast back: PHP turns an all-digit code such as "2026" into an integer key.
        foreach (is_array($config['from_levels'] ?? null) ? $config['from_levels'] : [] as $from => $to) {
            $out[(string) $from] = is_string($to) ? trim($to) : '';
        }

        return new self($levels, $out);
    }

    /**
     * Problems of the configuration: entries whose target is not a configured level, and plan mappings.
     *
     * @param array<string, mixed> $config
     * @return list<string>
     */
    public static function problems(array $config, Levels $levels): array
    {
        $problems = [];

        if (($config['from_plans'] ?? []) !== []) {
            $problems[] = '`subscriptions.from_plans` is not supported: MembershipLevelChanged is published only when the level'
                . ' or past due changes, not when a member switches plans within a level, so a plan mapping would go stale;'
                . ' remove it and map published levels in `subscriptions.from_levels`';
        }

        $entries = $config['from_levels'] ?? [];

        if (!is_array($entries)) {
            return [...$problems, '`subscriptions.from_levels` must map codes to level codes'];
        }

        foreach ($entries as $from => $to) {
            if (!is_string($to) || !$levels->has(trim($to))) {
                $problems[] = '`subscriptions.from_levels`: "' . $from . '" must map to one of the levels ' . implode(', ', $levels->codes());
            }
        }

        return $problems;
    }

    /**
     * The site level code, or null when the membership gives no level.
     *
     * @throws UnmappedLevel when the code names no configured level
     */
    public function level(?string $publishedLevel): ?string
    {
        if ($publishedLevel === null) {
            return null;
        }

        $code = array_key_exists($publishedLevel, $this->fromLevels) ? $this->fromLevels[$publishedLevel] : $publishedLevel;

        if (!$this->levels->has($code)) {
            throw new UnmappedLevel($publishedLevel, $code);
        }

        return $code;
    }
}
