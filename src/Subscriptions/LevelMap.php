<?php

namespace Elcreator\aPaywall\Subscriptions;

use Elcreator\aPaywall\Levels\Levels;

/**
 * Which site level a published membership gives (`subscriptions` config): `from_plans` maps the plan
 * code and wins; else `from_levels` maps a published level code; a published level without an entry is
 * taken as the site level of the same code. A code that names no configured level is refused, never
 * resolved to some level.
 *
 * The publisher sends MembershipLevelChanged also when the plan changes within one level
 * (reason `plan_changed`), so a plan mapping stays current.
 */
final class LevelMap
{
    /**
     * @param array<string, string> $fromLevels
     * @param array<string, string> $fromPlans
     */
    public function __construct(
        private readonly Levels $levels,
        private readonly array $fromLevels = [],
        private readonly array $fromPlans = [],
    ) {
    }

    /** @param array<string, mixed> $config the `subscriptions` settings */
    public static function fromConfig(array $config, Levels $levels): self
    {
        $maps = [];

        // Keys are cast back: PHP turns an all-digit code such as "2026" into an integer key.
        foreach (['from_levels', 'from_plans'] as $key) {
            $maps[$key] = [];

            foreach (is_array($config[$key] ?? null) ? $config[$key] : [] as $from => $to) {
                $maps[$key][(string) $from] = is_string($to) ? trim($to) : '';
            }
        }

        return new self($levels, $maps['from_levels'], $maps['from_plans']);
    }

    /**
     * Problems of the configuration: entries whose target is not a configured level.
     *
     * @param array<string, mixed> $config
     * @return list<string>
     */
    public static function problems(array $config, Levels $levels): array
    {
        $problems = [];

        foreach (['from_levels', 'from_plans'] as $key) {
            $entries = $config[$key] ?? [];

            if (!is_array($entries)) {
                $problems[] = '`subscriptions.' . $key . '` must map codes to level codes';

                continue;
            }

            foreach ($entries as $from => $to) {
                if (!is_string($to) || !$levels->has(trim($to))) {
                    $problems[] = '`subscriptions.' . $key . '`: "' . $from . '" must map to one of the levels ' . implode(', ', $levels->codes());
                }
            }
        }

        return $problems;
    }

    /**
     * The site level code, or null when the membership gives no level.
     *
     * @throws UnmappedLevel when the code names no configured level
     */
    public function level(?string $publishedLevel, ?string $planCode = null): ?string
    {
        if ($publishedLevel === null) {
            return null;
        }

        $code = $planCode !== null && array_key_exists($planCode, $this->fromPlans) ? $this->fromPlans[$planCode]
            : (array_key_exists($publishedLevel, $this->fromLevels) ? $this->fromLevels[$publishedLevel] : $publishedLevel);

        if (!$this->levels->has($code)) {
            throw new UnmappedLevel($publishedLevel, $code);
        }

        return $code;
    }
}
