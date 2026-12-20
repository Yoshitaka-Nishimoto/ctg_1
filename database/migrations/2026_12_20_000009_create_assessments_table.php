<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cost / risk / benefit estimates shown next to a review item (D-0024).
 * Kept apart from know-how evidence: web-sourced figures are general estimates,
 * not facts from the video. Each finished estimate is also an assessment.generate trace.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assessments', function (Blueprint $table) {
            $table->id();
            // The AI decision under review (knowhow.link / knowhow.merge_proposal).
            $table->foreignId('review_trace_id')->constrained('decision_traces');
            $table->string('aspect', 16); // cost, risk, benefit
            $table->string('status', 16)->default('running'); // running, done, failed
            $table->text('summary')->nullable();
            $table->jsonb('items')->default('[]'); // [{text, estimate, basis: video|web|inference, segment_id, source_url}]
            $table->jsonb('web_sources')->default('[]'); // [{url, title}]
            $table->text('error')->nullable();
            $table->foreignId('decision_trace_id')->nullable()->constrained('decision_traces');
            $table->foreignId('requested_by')->nullable()->constrained('users');
            $table->timestamps();

            $table->index(['review_trace_id', 'aspect']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assessments');
    }
};
