<?php

use Elcreator\aPaywall\Credits\Credits;
use Elcreator\aPaywall\Privacy\SubjectData;
use Elcreator\aPaywall\Purchases\Entitlements;
use Elcreator\aPaywall\Subscriptions\LevelGrants;
use Elcreator\aPaywall\Support\EvoSite;
use Elcreator\aPaywall\Support\Site;
use Elcreator\aPaywall\Support\Times;
use Elcreator\aPaywall\Withdrawal\Consents;
use Illuminate\Container\Container;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Seconds since 1970 UTC beside the text times, and the zone each row was recorded in (Support\Times). No old
 * value is changed. Existing rows get the website's present zone, `assumed`, and their text is read in it (UTC
 * text in UTC). In the hour the clocks repeat in autumn the seconds stay NULL and the row is named in the log.
 * Only empty columns are filled, so a run that stopped halfway continues.
 */
return new class extends Migration {
    /** table => text column => [seconds column, whether the text is UTC] */
    private const TABLES = [
        Entitlements::TABLE => ['granted_at' => ['granted_ts', false], 'revoked_at' => ['revoked_ts', false]],
        Consents::TABLE => ['accepted_at' => ['accepted_ts', true], 'created_at' => ['created_ts', false]],
        SubjectData::ERASURES => ['created_at' => ['created_ts', false], 'reviewed_at' => ['reviewed_ts', false]],
        Credits::TABLE => ['created_at' => ['created_ts', true]],
        Credits::REVOCATIONS => ['created_at' => ['created_ts', true]],
        Credits::PENDING => ['created_at' => ['created_ts', true]],
        LevelGrants::SOURCES => ['updated_at' => ['updated_ts', false]],
    ];

    public function up(): void
    {
        $zone = Times::zone();
        $filled = 0;
        $repeated = [];

        foreach (self::TABLES as $table => $columns) {
            if (!Schema::hasTable($table)) {
                continue;
            }

            foreach ($columns as [$seconds]) {
                if (!Schema::hasColumn($table, $seconds)) {
                    Schema::table($table, static fn (Blueprint $t) => $t->bigInteger($seconds)->nullable());
                }
            }

            foreach (['day_zone' => 64, 'day_zone_from' => 8] as $column => $length) {
                if (!Schema::hasColumn($table, $column)) {
                    Schema::table($table, static fn (Blueprint $t) => $t->string($column, $length)->nullable());
                }
            }

            $filled += DB::table($table)->whereNull('day_zone')->update(['day_zone' => $zone, 'day_zone_from' => Times::ASSUMED]);

            foreach ($columns as $column => [$seconds, $utc]) {
                DB::table($table)->whereNull($seconds)->whereNotNull($column)->chunkById(500, static function ($rows) use ($table, $column, $seconds, $utc, &$repeated) {
                    foreach ($rows as $row) {
                        $at = Times::seconds((string) $row->$column, $utc ? 'UTC' : (string) $row->day_zone);

                        if ($at === null) {
                            $repeated[] = "{$table}.{$column} id {$row->id}";
                        } else {
                            DB::table($table)->where('id', $row->id)->whereNull($seconds)->update([$seconds => $at]);
                        }
                    }
                });
            }
        }

        if ($filled > 0) {
            $this->log("aPaywall: the times of {$filled} earlier rows were read in the website's present zone {$zone}.");
        }

        if ($repeated !== []) {
            $this->log('aPaywall: times in the hour the clocks repeat cannot be told apart and have no UTC value; check them: '
                . implode(', ', array_slice($repeated, 0, 200)) . (count($repeated) > 200 ? ' and ' . (count($repeated) - 200) . ' more.' : '.'));
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table => $columns) {
            foreach (array_merge(array_column($columns, 0), ['day_zone', 'day_zone_from']) as $column) {
                if (Schema::hasTable($table) && Schema::hasColumn($table, $column)) {
                    Schema::table($table, static fn (Blueprint $t) => $t->dropColumn($column));
                }
            }
        }
    }

    private function log(string $message): void
    {
        $container = Container::getInstance();
        ($container->bound(Site::class) ? $container->make(Site::class) : new EvoSite())->logWarning($message);
    }
};
