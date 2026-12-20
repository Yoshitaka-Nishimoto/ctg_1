<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Graph layer: relation vocabulary, an emergent schema (contextGraph.md §3.2).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('relation_types', function (Blueprint $table) {
            $table->string('key', 48)->primary();
            $table->string('label_ja', 100);
            $table->boolean('directed')->default(true);
            $table->string('status', 16)->default('proposed')->index(); // core, proposed, accepted, rejected
            $table->foreignId('proposed_by_trace_id')->nullable()->constrained('decision_traces');
            $table->integer('usage_count')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('relation_types');
    }
};
