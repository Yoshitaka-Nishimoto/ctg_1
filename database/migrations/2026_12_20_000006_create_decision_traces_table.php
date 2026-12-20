<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Decision layer (Why): append-only decision traces (contextGraph.md §3.3).
 * Created before relation_types and graph_edges because both reference it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('decision_traces', function (Blueprint $table) {
            $table->id();
            $table->string('action', 48)->index();
            $table->string('actor_type', 16); // agent, job, human, system
            $table->string('actor_id', 100)->nullable();
            // Nullable: some actions (e.g. answer.generate) have no stored subject (D-0017).
            $table->nullableMorphs('subject');
            $table->jsonb('inputs')->default('{}');
            $table->jsonb('policy_ids')->default('[]');
            $table->text('rationale');
            $table->string('outcome', 32)->index(); // applied, skipped, needs_review, approved, rejected, overridden
            $table->float('confidence', precision: 24)->nullable();
            $table->string('model', 100)->nullable();
            $table->string('prompt_version', 32)->nullable();
            $table->foreignId('parent_trace_id')->nullable()->constrained('decision_traces');
            $table->boolean('is_precedent')->default(false)->index();
            $table->vector('embedding', dimensions: config('ctg.embedding.dimensions'))->nullable()->index();
            $table->timestampTz('created_at')->useCurrent(); // append-only: no updated_at
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('decision_traces');
    }
};
