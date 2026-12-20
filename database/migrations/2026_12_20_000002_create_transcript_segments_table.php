<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fact layer: time-coded transcript chunks used for search and evidence (contextGraph.md §3.1).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transcript_segments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('source_id')->constrained()->cascadeOnDelete();
            $table->integer('seq');
            $table->decimal('start_sec', 10, 2);
            $table->decimal('end_sec', 10, 2);
            $table->text('text');
            $table->integer('token_estimate')->default(0);
            // Nullable so ctg:reembed can recreate the column (D-0017). HNSW / cosine.
            $table->vector('embedding', dimensions: config('ctg.embedding.dimensions'))->nullable()->index();
            $table->timestamps();

            $table->unique(['source_id', 'seq']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transcript_segments');
    }
};
