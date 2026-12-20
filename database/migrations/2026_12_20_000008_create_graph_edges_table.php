<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Graph layer: polymorphic edges between source / summary / knowhow / concept (contextGraph.md §3.2).
 * Undirected relations are stored once, normalized to from_id < to_id (EdgeWriter).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('graph_edges', function (Blueprint $table) {
            $table->id();
            $table->string('from_type', 32);
            $table->unsignedBigInteger('from_id');
            $table->string('to_type', 32);
            $table->unsignedBigInteger('to_id');
            $table->string('relation', 48);
            $table->float('weight', precision: 24)->default(1.0);
            $table->jsonb('evidence')->default('{}');
            $table->foreignId('decision_trace_id')->nullable()->constrained('decision_traces');
            $table->string('status', 16)->default('active'); // active, retracted
            $table->timestamps();

            $table->foreign('relation')->references('key')->on('relation_types');
            $table->unique(['from_type', 'from_id', 'to_type', 'to_id', 'relation'], 'graph_edges_unique_edge');
            $table->index(['to_type', 'to_id']);
            $table->index(['relation', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('graph_edges');
    }
};
