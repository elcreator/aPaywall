<?php

use Elcreator\aPaywall\Credits\Credits;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable(Credits::PENDING)) {
            Schema::create(Credits::PENDING, function (Blueprint $table) {
                $table->comment('aPaywall: AllowanceRevoked that arrived before its AllowanceGranted, applied when the grant arrives');
                $table->id();
                $table->string('allowance_id', 128);
                $table->string('environment', 8)->default('live');
                $table->unsignedInteger('revision');
                $table->unsignedInteger('user_id');
                $table->unsignedInteger('asked');
                $table->unsignedInteger('proposed')->default(0);
                $table->timestamp('created_at')->nullable();
                $table->unique(['allowance_id', 'environment', 'revision'], 'paywall_credit_pending_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists(Credits::PENDING);
    }
};
