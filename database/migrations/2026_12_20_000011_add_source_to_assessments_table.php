<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * An estimate can be about a whole video (its summary and know-how) as well as a
 * review item (D-0029). Exactly one of review_trace_id / source_id is set.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assessments', function (Blueprint $table) {
            $table->foreignId('review_trace_id')->nullable()->change();
            $table->foreignId('source_id')->nullable()->after('review_trace_id')->constrained('sources');
            $table->index(['source_id', 'aspect']);
        });

        DB::statement('ALTER TABLE assessments ADD CONSTRAINT assessments_one_target CHECK ((review_trace_id IS NULL) <> (source_id IS NULL))');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE assessments DROP CONSTRAINT IF EXISTS assessments_one_target');

        Schema::table('assessments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('source_id');
        });

        // Only valid while no video estimate exists (review_trace_id would be null).
        Schema::table('assessments', function (Blueprint $table) {
            $table->foreignId('review_trace_id')->nullable(false)->change();
        });
    }
};
