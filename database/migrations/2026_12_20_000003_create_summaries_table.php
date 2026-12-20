<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fact layer: versioned summaries (contextGraph.md §3.1).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('summaries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('source_id')->constrained()->cascadeOnDelete();
            $table->integer('version');
            $table->text('tldr');
            $table->text('body_md');
            $table->jsonb('key_points')->default('[]'); // [{text, start_sec}]
            $table->string('model', 100)->nullable();
            $table->string('prompt_version', 32)->nullable();
            $table->boolean('is_current')->default(false);
            $table->timestamps();

            $table->unique(['source_id', 'version']);
        });

        // At most one current summary per source.
        DB::statement('create unique index summaries_one_current_per_source on summaries (source_id) where is_current');
    }

    public function down(): void
    {
        Schema::dropIfExists('summaries');
    }
};
