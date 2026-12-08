<?php

namespace Elcreator\aPaywall\Levels;

/**
 * The ordered access levels of the site, lowest rank first. Codes, labels, ranks and groups all
 * come from the configuration; the code never names a level.
 *
 * The lowest level is everyone's: visitors who are not signed in and readers without a level
 * group. Every higher level is granted by membership in one of its EVO user groups.
 */
final class Levels
{
    public const CODE_PATTERN = '/^[a-z][a-z0-9_-]{0,31}$/';

    /** @var array<string, Level> by code, lowest rank first */
    private array $byCode = [];

    /** @param list<Level> $levels */
    private function __construct(array $levels)
    {
        usort($levels, static fn (Level $a, Level $b): int => $a->rank <=> $b->rank);

        foreach ($levels as $level) {
            $this->byCode[$level->code] = $level;
        }
    }

    /**
     * Builds the levels from `levels` config: a list of `['code', 'label', 'rank', 'group'|'groups']`,
     * or the same entries keyed by code.
     *
     * @throws InvalidLevelConfig with every problem found
     */
    public static function fromConfig(mixed $config): self
    {
        if (!is_array($config) || $config === []) {
            throw new InvalidLevelConfig(['`levels` must be a non-empty list of levels']);
        }

        $problems = [];
        $parsed = [];

        foreach ($config as $key => $entry) {
            $where = 'level ' . (is_string($key) ? '"' . $key . '"' : '#' . ((int) $key + 1));

            if (!is_array($entry)) {
                $problems[] = $where . ': must be an array with `code` and `rank`';
                continue;
            }

            $code = $entry['code'] ?? (is_string($key) ? $key : null);

            if (!is_string($code) || !preg_match(self::CODE_PATTERN, $code)) {
                $problems[] = $where . ': `code` must be a lowercase identifier (letters, digits, `_`, `-`, up to 32)';
                continue;
            }

            $where = 'level "' . $code . '"';
            $rank = $entry['rank'] ?? null;

            if (!is_int($rank) && !(is_string($rank) && preg_match('/^-?\d+$/', $rank))) {
                $problems[] = $where . ': `rank` must be an integer';
                continue;
            }

            $groups = $entry['groups'] ?? ($entry['group'] ?? []);
            $groups = is_string($groups) ? [$groups] : $groups;

            if (!is_array($groups) || array_filter($groups, static fn ($g) => !is_string($g) || trim($g) === '') !== []) {
                $problems[] = $where . ': `group` must be an EVO user group name, `groups` a list of them';
                continue;
            }

            $label = isset($entry['label']) && is_string($entry['label']) && trim($entry['label']) !== ''
                ? trim($entry['label'])
                : $code;

            $parsed[] = new Level($code, $label, (int) $rank, array_values(array_unique(array_map('trim', $groups))));
        }

        $codes = array_map(static fn (Level $l) => $l->code, $parsed);
        foreach (array_unique(array_diff_assoc($codes, array_unique($codes))) as $code) {
            $problems[] = 'code "' . $code . '" is used by more than one level';
        }

        $ranks = array_map(static fn (Level $l) => $l->rank, $parsed);
        foreach (array_unique(array_diff_assoc($ranks, array_unique($ranks))) as $rank) {
            $problems[] = 'rank ' . $rank . ' is used by more than one level';
        }

        if ($problems === [] && $parsed !== []) {
            $sorted = $parsed;
            usort($sorted, static fn (Level $a, Level $b): int => $a->rank <=> $b->rank);
            $owner = [];

            foreach (array_slice($sorted, 1) as $level) {
                if ($level->groups === []) {
                    $problems[] = 'level "' . $level->code . '": every level above the lowest needs an EVO user group';
                }
            }

            foreach ($sorted as $level) {
                foreach ($level->groups as $group) {
                    if (isset($owner[$group])) {
                        $problems[] = 'group "' . $group . '" is given to both "' . $owner[$group] . '" and "' . $level->code . '"';
                    }
                    $owner[$group] = $level->code;
                }
            }
        }

        if ($problems !== []) {
            throw new InvalidLevelConfig($problems);
        }

        return new self($parsed);
    }

    /** @return list<Level> lowest first */
    public function all(): array
    {
        return array_values($this->byCode);
    }

    /** @return list<string> */
    public function codes(): array
    {
        return array_keys($this->byCode);
    }

    public function lowest(): Level
    {
        return $this->byCode[array_key_first($this->byCode)];
    }

    public function highest(): Level
    {
        return $this->byCode[array_key_last($this->byCode)];
    }

    public function has(string $code): bool
    {
        return isset($this->byCode[$code]);
    }

    public function get(string $code): ?Level
    {
        return $this->byCode[$code] ?? null;
    }

    /**
     * A stored level code (a TV value, a snippet parameter) as a level. Empty means the lowest
     * level. An unknown code fails closed: it means the highest level, so a typo never opens content.
     */
    public function resolve(?string $code): Level
    {
        $code = trim((string) $code);

        if ($code === '') {
            return $this->lowest();
        }

        return $this->byCode[$code] ?? $this->highest();
    }

    /** True when a reader at `$have` may see what needs `$need`. Unknown codes resolve as in resolve(). */
    public function allows(string $have, string $need): bool
    {
        $haveLevel = $this->byCode[$have] ?? $this->lowest();

        return $haveLevel->rank >= $this->resolve($need)->rank;
    }

    /** The highest of the given levels. */
    public function max(Level ...$levels): Level
    {
        $max = $this->lowest();

        foreach ($levels as $level) {
            if ($level->rank > $max->rank) {
                $max = $level;
            }
        }

        return $max;
    }

    /**
     * A reader's level from the names of their EVO user groups: the highest level that one of the
     * groups grants; the lowest level when none does. Groups of no level are ignored.
     *
     * @param list<string> $groupNames
     */
    public function forGroupNames(array $groupNames): Level
    {
        $names = array_flip(array_map('strval', $groupNames));

        foreach (array_reverse($this->all()) as $level) {
            foreach ($level->groups as $group) {
                if (isset($names[$group])) {
                    return $level;
                }
            }
        }

        return $this->lowest();
    }

    /**
     * The lowest level one of whose groups is in `$groupNames`, or null. Used for a private document:
     * the cheapest level whose group may read it.
     *
     * @param list<string> $groupNames
     */
    public function lowestGrantedBy(array $groupNames): ?Level
    {
        $names = array_flip(array_map('strval', $groupNames));

        foreach ($this->all() as $level) {
            foreach ($level->groups as $group) {
                if (isset($names[$group])) {
                    return $level;
                }
            }
        }

        return null;
    }

    /** The level right above `$code`, or null at the top. */
    public function above(string $code): ?Level
    {
        $codes = $this->codes();
        $index = array_search($code, $codes, true);

        return $index === false || !isset($codes[$index + 1]) ? null : $this->byCode[$codes[$index + 1]];
    }

    /** @return list<string> every group of every level */
    public function groupNames(): array
    {
        $names = [];

        foreach ($this->byCode as $level) {
            array_push($names, ...$level->groups);
        }

        return array_values(array_unique($names));
    }

    /** Options of the access level TV in EVO's dropdown format: `Label==code||...`, lowest first. */
    public function tvElements(): string
    {
        return implode('||', array_map(
            static fn (Level $l): string => str_replace(['||', '=='], ' ', $l->label) . '==' . $l->code,
            $this->all()
        ));
    }

    /**
     * Problems with groups that do not exist in EVO. A level whose group is missing can never be
     * reached, so this is reported (`apaywall:check`), not thrown at runtime.
     *
     * @param list<string> $existingGroupNames names in `membergroup_names`
     * @return list<string>
     */
    public function missingGroups(array $existingGroupNames): array
    {
        $existing = array_flip(array_map('strval', $existingGroupNames));
        $problems = [];

        foreach ($this->byCode as $level) {
            foreach ($level->groups as $group) {
                if (!isset($existing[$group])) {
                    $problems[] = 'level "' . $level->code . '": EVO user group "' . $group . '" does not exist';
                }
            }
        }

        return $problems;
    }
}
