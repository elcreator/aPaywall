<?php

namespace Elcreator\aPaywall\Subscriptions;

use Elcreator\aPaywall\Levels\Levels;

/**
 * Which site level a published membership gives (`subscriptions` config): `from_plans` maps a plan
 * code, `from_levels` a published level code; a plan entry wins. A published level without an entry
 * is taken as the site level of the same code. A code that names no configured level is refused,
 * never resolved to some level.
 */
final class LevelMap
{
    /**
     * @param array<string, string> $fromPlans
     * @param array<string, string> $fromLevels
     */
    public function __construct(
        private readonly Levels $levels,
        private readonly array $fromPlans = [],
        private readonly array $fromLevels = [],
    ) {
    }

    /** @param array<string, mixed> $config the `subscriptions` settings */
    public static function fromConfig(array $config, Levels $levels): self
    {
        $map = static function (mixed $value): array {
            $out = [];

            // Keys are cast back: PHP turns an all-digit code such as "2026" into an integer key.
            foreach (is_array($value) ? $value : [] as $from => $to) {
                $out[(string) $from] = is_string($to) ? trim($to) : '';
            }

            return $out;
        };

        return new self($levels, $map($config['from_plans'] ?? []), $map($config['from_levels'] ?? []));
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

        foreach (['from_plans', 'from_levels'] as $key) {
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
    public function level(?string $publishedLevel, ?string $planCode): ?string
    {
        if ($publishedLevel === null) {
            return null;
        }

        $code = $planCode !== null && array_key_exists($planCode, $this->fromPlans)
            ? $this->fromPlans[$planCode]
            : (array_key_exists($publishedLevel, $this->fromLevels) ? $this->fromLevels[$publishedLevel] : $publishedLevel);

        if (!$this->levels->has($code)) {
            throw new UnmappedLevel($publishedLevel, $planCode, $code);
        }

        return $code;
    }
}
