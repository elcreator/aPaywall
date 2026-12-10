<?php

use Elcreator\aPaywall\Subscriptions\LevelGrants;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable(LevelGrants::SOURCES)) {
            Schema::create(LevelGrants::SOURCES, function (Blueprint $table) {
                $table->comment('aPaywall: where a web user\'s levels come from, one row per source');
                $table->id();
                $table->unsignedInteger('user_id');
                // subscription, manual, later bmc
                $table->string('source', 16);
                // The environment of a subscription; empty for a manual level.
                $table->string('ref', 64)->default('');
                // Null: the source gives no level (kept, so its revision still orders later events).
                $table->string('level', 32)->nullable();
                $table->unsignedBigInteger('revision')->default(0);
                $table->boolean('past_due')->default(false);
                $table->dateTime('access_until')->nullable();
                $table->string('reason', 32)->default('');
                $table->string('note', 255)->default('');
                $table->string('actor', 64)->default('');
                $table->string('subscription_id', 64)->default('');
                $table->string('plan_code', 64)->default('');
                $table->dateTime('changed_at')->nullable();
                $table->timestamp('updated_at')->nullable();
                $table->unique(['user_id', 'source', 'ref'], 'paywall_level_sources_unique');
            });
        }

        if (!Schema::hasTable(LevelGrants::GROUPS)) {
            Schema::create(LevelGrants::GROUPS, function (Blueprint $table) {
                $table->comment('aPaywall: level group memberships the package added, and may therefore remove');
                $table->unsignedInteger('user_id');
                $table->string('group_name', 191);
                $table->unsignedInteger('group_id')->default(0);
                $table->timestamp('added_at')->nullable();
                $table->primary(['user_id', 'group_name']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists(LevelGrants::GROUPS);
        Schema::dropIfExists(LevelGrants::SOURCES);
    }
};
