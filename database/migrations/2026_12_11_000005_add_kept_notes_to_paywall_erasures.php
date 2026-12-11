<?php

use Elcreator\aPaywall\Privacy\SubjectData;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn(SubjectData::ERASURES, 'kept_notes')) {
            Schema::table(SubjectData::ERASURES, function (Blueprint $table) {
                // JSON list of the manual-level notes the user had (source, ref, note): free text that may name the person.
                $table->text('kept_notes')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn(SubjectData::ERASURES, 'kept_notes')) {
            Schema::table(SubjectData::ERASURES, function (Blueprint $table) {
                $table->dropColumn('kept_notes');
            });
        }
    }
};
