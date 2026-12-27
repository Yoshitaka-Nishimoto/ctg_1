<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Add OKF Stage 3 quality and freshness columns to knowhows (contextGraph.md §3.1, §4.10, D-0040).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('knowhows', function (Blueprint $table) {
            $table->timestampTz('verified_at')->nullable()->after('merged_into_id')->index();
            $table->foreignId('verified_by')->nullable()->after('verified_at')->constrained('users')->nullOnDelete();
            $table->date('stale_after')->nullable()->after('verified_by')->index();
        });
    }

    public function down(): void
    {
        Schema::table('knowhows', function (Blueprint $table) {
            $table->dropIndex(['verified_at']);
            $table->dropConstrainedForeignId('verified_by');
            $table->dropIndex(['stale_after']);
            $table->dropColumn(['verified_at', 'stale_after']);
        });
    }
};
