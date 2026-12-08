<?php

use Elcreator\aPaywall\Access\AccessRevision;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable(AccessRevision::TABLE)) {
            return;
        }

        Schema::create(AccessRevision::TABLE, function (Blueprint $table) {
            $table->comment('aPaywall: access revision per web user; 0 = site-wide');
            $table->unsignedInteger('user_id')->primary();
            $table->unsignedBigInteger('revision')->default(0);
            $table->timestamp('updated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(AccessRevision::TABLE);
    }
};
