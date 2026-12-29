<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adds Mermaid diagram and on-demand AI visual image columns to knowhows (D-0045).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('knowhows', function (Blueprint $table) {
            $table->text('diagram_mermaid')->nullable()->after('body');
            $table->string('visual_path', 255)->nullable()->after('diagram_mermaid');
            $table->timestampTz('visual_generated_at')->nullable()->after('visual_path');
        });
    }

    public function down(): void
    {
        Schema::table('knowhows', function (Blueprint $table) {
            $table->dropColumn(['diagram_mermaid', 'visual_path', 'visual_generated_at']);
        });
    }
};
