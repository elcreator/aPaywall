<?php

use Elcreator\aPaywall\Subscriptions\LevelGrants;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable(LevelGrants::ERASED)) {
            Schema::create(LevelGrants::ERASED, function (Blueprint $table) {
                $table->comment('aPaywall: newest revision of each erased subscription, without the user, so a replayed change gives no level');
                $table->string('environment', 64);
                $table->string('subscription_id', 64);
                $table->unsignedBigInteger('revision');
                $table->primary(['environment', 'subscription_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists(LevelGrants::ERASED);
    }
};
