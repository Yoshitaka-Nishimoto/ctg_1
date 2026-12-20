<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fact layer: ingested YouTube videos (contextGraph.md §3.1).
 * The first context-graph migration also ensures the pgvector extension.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::ensureVectorExtensionExists();

        Schema::create('sources', function (Blueprint $table) {
            $table->id();
            $table->text('url');
            $table->string('video_id', 32)->unique();
            $table->text('title')->nullable();
            $table->text('channel')->nullable();
            $table->text('channel_id')->nullable();
            $table->timestampTz('published_at')->nullable();
            $table->integer('duration_sec')->nullable();
            $table->string('language', 16)->nullable();
            $table->string('transcript_kind', 16)->nullable(); // manual / auto / asr / none
            $table->string('status', 24)->default('queued')->index();
            $table->text('error')->nullable();
            $table->jsonb('metadata')->default('{}');
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sources');
    }
};
