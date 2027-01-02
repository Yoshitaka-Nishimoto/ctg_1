<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MarketResearch Phase 2: research_themes table and sources.research_theme_id (D-0050).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('research_themes', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->string('target_segment', 120)->nullable();
            $table->string('status', 24)->default('exploring')->index();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('sources', function (Blueprint $table) {
            $table->foreignId('research_theme_id')
                ->nullable()
                ->after('genre')
                ->constrained('research_themes')
                ->nullOnDelete();
            $table->index('research_theme_id');
        });
    }

    public function down(): void
    {
        Schema::table('sources', function (Blueprint $table) {
            $table->dropConstrainedForeignId('research_theme_id');
        });

        Schema::dropIfExists('research_themes');
    }
};
