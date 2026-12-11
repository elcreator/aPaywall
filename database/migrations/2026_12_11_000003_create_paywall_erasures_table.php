<?php

use Elcreator\aPaywall\Privacy\SubjectData;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable(SubjectData::ERASURES)) {
            Schema::create(SubjectData::ERASURES, function (Blueprint $table) {
                $table->comment('aPaywall: subject erasures (who, why, what was kept), without the user id; a review while waivers are kept');
                $table->id();
                // aFina's erasure id, empty when the erasure did not come from aFina.
                $table->string('erasure_id', 64)->default('');
                $table->string('actor', 64);
                $table->string('reason', 191);
                $table->unsignedInteger('erased_rows')->default(0);
                // JSON list of the orders whose withdrawal waivers were kept: source, id, environment.
                $table->text('kept_waivers');
                $table->timestamp('created_at')->nullable();
                // resolved or dismissed, by whom and why; null while a kept waiver still waits for the owner.
                $table->string('review', 16)->nullable();
                $table->string('reviewed_by', 64)->default('');
                $table->string('review_reason', 191)->default('');
                $table->timestamp('reviewed_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists(SubjectData::ERASURES);
    }
};
