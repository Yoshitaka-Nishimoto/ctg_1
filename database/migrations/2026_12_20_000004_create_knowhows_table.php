<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fact layer: reusable know-how, the main node of the graph (contextGraph.md §3.1).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('knowhows', function (Blueprint $table) {
            $table->id();
            // First source the know-how was extracted from. Not cascaded: know-how outlives casual source cleanup.
            $table->foreignId('source_id')->constrained();
            $table->string('title', 200);
            $table->text('body');
            $table->string('category', 64)->index();
            $table->jsonb('tags')->default('[]');
            $table->jsonb('evidence')->default('[]'); // [{segment_id, start_sec, end_sec, quote_short}]
            $table->float('confidence', precision: 24)->nullable();
            $table->string('status', 16)->default('active')->index(); // active, merged, rejected, needs_review
            $table->foreignId('merged_into_id')->nullable()->constrained('knowhows')->nullOnDelete();
            $table->vector('embedding', dimensions: config('ctg.embedding.dimensions'))->nullable()->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('knowhows');
    }
};
