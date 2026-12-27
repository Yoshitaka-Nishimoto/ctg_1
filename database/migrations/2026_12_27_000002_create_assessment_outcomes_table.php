<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Execution outcomes compared against cost / risk / benefit assessments (OKF Stage 4, D-0041).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assessment_outcomes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('assessment_id')->constrained('assessments')->cascadeOnDelete();
            $table->string('verdict', 16)->index(); // better, as_expected, worse, inconclusive
            $table->decimal('predicted_value', 14, 2)->nullable();
            $table->decimal('actual_value', 14, 2)->nullable();
            $table->string('unit', 32)->nullable();
            $table->float('variance_pct', precision: 24)->nullable();
            $table->text('actual_summary');
            $table->text('lessons');
            $table->date('observed_at');
            $table->foreignId('decision_trace_id')->nullable()->constrained('decision_traces');
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['assessment_id', 'observed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assessment_outcomes');
    }
};
