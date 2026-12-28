<?php

namespace Elcreator\aPaywall\Support;

use EvolutionCMS\Support\SiteTimezone;

/**
 * A moment is stored as whole seconds since 1970 UTC (`<name>_ts`), the zone it was recorded in beside it
 * (`day_zone`). The older text columns are still written as before; while the seconds are NULL the text is
 * read in the row's zone, else the website's.
 */
final class Times
{
    public const RECORDED = 'recorded';
    public const ASSUMED = 'assumed';

    /** @var (\Closure(): int)|null for tests */
    public static ?\Closure $clock = null;

    public static function now(): int
    {
        return self::$clock !== null ? (self::$clock)() : time();
    }

    /** The website's zone (`site_timezone`), an IANA name. */
    public static function zone(): string
    {
        $saved = function_exists('evo') ? evo()->getConfig('site_timezone') : null;

        return class_exists(SiteTimezone::class) ? SiteTimezone::resolve($saved) : date_default_timezone_get();
    }

    /** @return array{day_zone: string, day_zone_from: string} */
    public static function zoneColumns(string $from = self::RECORDED): array
    {
        return ['day_zone' => self::zone(), 'day_zone_from' => $from];
    }

    /**
     * The old site wall time text and the seconds of one instant.
     *
     * @return array<string, int|string> `<name>_at` and `<name>_ts`
     */
    public static function stamp(string $name, ?int $at = null): array
    {
        $at ??= self::now();

        return [$name . '_at' => date('Y-m-d H:i:s', $at), $name . '_ts' => $at];
    }

    /** Whether the wall time happened twice in the zone (the hour the clocks repeat). */
    public static function ambiguous(string $wall, string $zone): bool
    {
        return count(self::moments($wall, $zone)) > 1;
    }

    /**
     * The moments a wall time can mean, earliest first: two in the hour (or more) the clocks repeat.
     *
     * @return non-empty-list<int>
     */
    public static function moments(string $wall, string $zone): array
    {
        $at = new \DateTimeImmutable($wall, new \DateTimeZone($zone));
        $text = $at->format('Y-m-d H:i:s');
        $utc = $at->getTimestamp() + $at->getOffset();
        $moments = [$at->getTimestamp()];

        // Every offset in force around that time.
        foreach ($at->getTimezone()->getTransitions($utc - 172800, $utc + 172800) ?: [] as $transition) {
            $moment = $utc - $transition['offset'];

            if ($at->setTimestamp($moment)->format('Y-m-d H:i:s') === $text) {
                $moments[] = $moment;
            }
        }

        $moments = array_values(array_unique($moments));
        sort($moments);

        return $moments;
    }

    /** The seconds of a stored wall time, null when it cannot be told apart. */
    public static function seconds(string $wall, string $zone): ?int
    {
        return self::ambiguous($wall, $zone) ? null : (new \DateTimeImmutable($wall, new \DateTimeZone($zone)))->getTimestamp();
    }

    /**
     * RFC 3339 with `Z`. A repeated-hour text without seconds is answered as stored: it is not settled silently.
     *
     * @param mixed $seconds the `<name>_ts` value
     * @param mixed $stored the old column's value
     * @param ?string $zone the zone of the old column: the row's, 'UTC' for a UTC column, null for the website's
     */
    public static function utc(mixed $seconds, mixed $stored, ?string $zone = null): ?string
    {
        if ($seconds === null) {
            if ($stored === null) {
                return null;
            }

            $seconds = self::seconds((string) $stored, $zone ?: self::zone());

            if ($seconds === null) {
                return (string) $stored;
            }
        }

        return gmdate('Y-m-d\TH:i:s\Z', (int) $seconds);
    }

    /**
     * utc() for a column that is rewritten: a worker of the previous version updates the text only, so the newer
     * of the two counts.
     */
    public static function latest(mixed $seconds, mixed $stored, ?string $zone = null): ?string
    {
        $old = $seconds !== null && $stored !== null ? self::moments((string) $stored, $zone ?: self::zone()) : [];

        // Written with the seconds, or before them.
        if ($old === [] || in_array((int) $seconds, $old, true) || max($old) < (int) $seconds) {
            return self::utc($seconds, $stored, $zone);
        }

        return self::utc(null, $stored, $zone);
    }
}
