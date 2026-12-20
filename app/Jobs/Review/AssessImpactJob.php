<?php

namespace App\Jobs\Review;

use App\Models\Assessment;
use App\Services\ContextGraph\ImpactAssessmentService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Runs one cost / risk / benefit estimate for the review screen (D-0024).
 * A single try: every attempt is a paid Gemini + search call; the user can press the button again.
 */
class AssessImpactJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 240;

    public function __construct(public int $assessmentId) {}

    public function handle(ImpactAssessmentService $service): void
    {
        $assessment = Assessment::find($this->assessmentId);

        if ($assessment && $assessment->status === 'running') {
            $service->run($assessment);
        }
    }

    public function failed(?Throwable $e): void
    {
        Assessment::query()->whereKey($this->assessmentId)->where('status', 'running')
            ->update(['status' => 'failed', 'error' => mb_substr((string) $e?->getMessage(), 0, 500)]);
    }
}
