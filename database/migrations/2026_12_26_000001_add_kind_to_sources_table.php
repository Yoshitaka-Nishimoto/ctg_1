<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sources are no longer only YouTube videos: web pages and LLM chats too (contextGraph.md §3.1, D-0037).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sources', function (Blueprint $table) {
            $table->string('kind', 16)->default('youtube')->index(); // youtube / web / chat
            $table->text('pasted_text')->nullable(); // text a human pasted for a page the server cannot read
            $table->string('video_id', 32)->nullable()->change(); // the unique index stays
            $table->unique('url');
        });
    }

    /** Fails while web or chat sources exist: they have no video_id. */
    public function down(): void
    {
        Schema::table('sources', function (Blueprint $table) {
            $table->dropUnique(['url']);
            $table->string('video_id', 32)->nullable(false)->change();
            $table->dropColumn(['kind', 'pasted_text']);
        });
    }
};
