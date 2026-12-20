<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fact layer: concepts, tools, people, organizations, methods (contextGraph.md §3.1).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('concepts', function (Blueprint $table) {
            $table->id();
            $table->string('name', 200);
            $table->string('normalized_name', 200)->unique();
            $table->string('kind', 32)->default('concept'); // concept, tool, person, organization, method
            $table->text('description')->nullable();
            $table->jsonb('aliases')->default('[]');
            $table->vector('embedding', dimensions: config('ctg.embedding.dimensions'))->nullable()->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('concepts');
    }
};
