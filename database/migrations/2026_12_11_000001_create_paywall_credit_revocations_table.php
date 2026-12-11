<?php

use Elcreator\aPaywall\Credits\Credits;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable(Credits::REVOCATIONS)) {
            Schema::create(Credits::REVOCATIONS, function (Blueprint $table) {
                $table->comment('aPaywall: credits taken back after a refund (AllowanceRevoked), one row per allowance revision');
                $table->id();
                $table->string('allowance_id', 128);
                $table->string('environment', 8)->default('live');
                $table->unsignedInteger('revision');
                $table->unsignedInteger('user_id');
                // What the manager decided, what the producer proposed, what was still unused and so taken back.
                $table->unsignedInteger('asked');
                $table->unsignedInteger('proposed')->default(0);
                $table->unsignedInteger('revoked')->default(0);
                $table->timestamp('created_at')->nullable();
                $table->unique(['allowance_id', 'environment', 'revision'], 'paywall_credit_revocations_unique');
                $table->index('user_id', 'paywall_credit_revocations_user_index');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists(Credits::REVOCATIONS);
    }
};
