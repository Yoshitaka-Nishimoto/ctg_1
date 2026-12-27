<?php

namespace App\Services\Okf;

use App\Models\Assessment;
use App\Models\AssessmentOutcome;
use App\Models\DecisionTrace;
use App\Models\Knowhow;
use App\Models\Source;
use App\Models\User;
use App\Services\ContextGraph\DecisionRecorder;
use App\Services\ContextGraph\Embedder;
use DomainException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Decision learning loop: compares predicted cost / risk / benefit assessments against
 * real execution outcomes and feeds calibrated lessons into future estimates (OKF Stage 4, D-0041).
 */
class DecisionLearningService
{
    public const MIN_LESSONS_CHARS = 10;

    /** @var list<string> */
    public const ASPECT_FILTERS = ['all', 'cost', 'risk', 'benefit'];

    public function __construct(
        private readonly DecisionRecorder $recorder,
        private readonly Embedder $embedder,
    ) {}

    /**
     * Record an execution outcome against a completed assessment and store an `outcome.record` precedent trace.
     *
     * @param  array{
     *     verdict: string,
     *     actual_summary: string,
     *     lessons: string,
     *     observed_at?: ?string,
     *     predicted_value?: int|float|string|null,
     *     actual_value?: int|float|string|null,
     *     unit?: ?string
     * }  $input
     */
    public function recordOutcome(Assessment $assessment, User $user, array $input): AssessmentOutcome
    {
        if ($assessment->status !== 'done') {
            throw new DomainException('完了した予想（status=done）にだけ実績を記録できます。');
        }

        $verdict = trim((string) ($input['verdict'] ?? ''));
        if (! array_key_exists($verdict, AssessmentOutcome::VERDICTS)) {
            throw new DomainException('比較結果（verdict）を選んでください。');
        }

        $actualSummary = trim((string) ($input['actual_summary'] ?? ''));
        if ($actualSummary === '') {
            throw new DomainException('実際の実行結果（actual_summary）を入力してください。');
        }

        $lessons = trim((string) ($input['lessons'] ?? ''));
        if (mb_strlen($lessons) < self::MIN_LESSONS_CHARS) {
            throw new DomainException('教訓・振り返りは '.self::MIN_LESSONS_CHARS.' 字以上で入力してください。');
        }

        $observedAt = $this->parseObservedDate($input['observed_at'] ?? null);
        [$predicted, $actual] = $this->parseNumericPair($input['predicted_value'] ?? null, $input['actual_value'] ?? null);
        $unit = trim((string) ($input['unit'] ?? ''));
        if (mb_strlen($unit) > 32) {
            throw new DomainException('単位は 32 字以内にしてください。');
        }

        $variancePct = null;
        if ($predicted !== null && $actual !== null && abs($predicted) > 0.000001) {
            $variancePct = round((($actual - $predicted) / abs($predicted)) * 100.0, 1);
        }

        return DB::transaction(function () use ($assessment, $user, $verdict, $actualSummary, $lessons, $observedAt, $predicted, $actual, $unit, $variancePct): AssessmentOutcome {
            $assessment->loadMissing('source', 'reviewTrace.subject', 'decisionTrace');

            $outcome = AssessmentOutcome::create([
                'assessment_id' => $assessment->id,
                'verdict' => $verdict,
                'predicted_value' => $predicted,
                'actual_value' => $actual,
                'unit' => $unit !== '' ? $unit : null,
                'variance_pct' => $variancePct,
                'actual_summary' => $actualSummary,
                'lessons' => $lessons,
                'observed_at' => $observedAt->format('Y-m-d'),
                'recorded_by' => $user->id,
            ]);

            $subject = $this->resolveSubject($assessment);
            $targetTitle = $this->targetTitle($assessment);

            $trace = $this->recorder->record(
                action: 'outcome.record',
                actorType: 'human',
                actorId: (string) $user->id,
                subject: $subject,
                rationale: $lessons,
                outcome: 'applied',
                inputs: [
                    'assessment_id' => $assessment->id,
                    'outcome_id' => $outcome->id,
                    'aspect' => $assessment->aspect,
                    'verdict' => $verdict,
                    'predicted_value' => $predicted,
                    'actual_value' => $actual,
                    'unit' => $unit !== '' ? $unit : null,
                    'variance_pct' => $variancePct,
                    'source_id' => $assessment->source_id,
                    'review_trace_id' => $assessment->review_trace_id,
                    'observed_at' => $observedAt->format('Y-m-d'),
                ],
                parent: $assessment->decisionTrace,
                isPrecedent: true,
                embeddingText: trim("{$assessment->label()} {$targetTitle}\n{$actualSummary}\n{$lessons}"),
            );

            $outcome->update(['decision_trace_id' => $trace->id]);

            return $outcome->fresh(['assessment.source', 'decisionTrace', 'recorder']);
        });
    }

    /**
     * Find past execution outcomes and lessons relevant to the same aspect,
     * preferring pgvector similarity on `outcome.record` traces and falling back to most recent.
     *
     * @return Collection<int, AssessmentOutcome>
     */
    public function relevantLessons(string $contextText, string $aspect, int $limit = 3): Collection
    {
        if ($limit < 1) {
            return collect();
        }

        $hasAny = AssessmentOutcome::query()
            ->whereHas('assessment', fn ($q) => $q->where('aspect', $aspect))
            ->exists();

        if (! $hasAny) {
            return collect();
        }

        $matched = collect();

        try {
            $vector = $this->embedder->embed(Str::limit($contextText, 2000));

            $traceIds = DecisionTrace::query()
                ->precedents()
                ->where('action', 'outcome.record')
                ->whereNotNull('embedding')
                ->whereRaw("inputs->>'aspect' = ?", [$aspect])
                ->whereVectorSimilarTo('embedding', $vector, 0.45)
                ->limit($limit)
                ->pluck('id');

            if ($traceIds->isNotEmpty()) {
                $byTrace = AssessmentOutcome::query()
                    ->with('assessment.source')
                    ->whereIn('decision_trace_id', $traceIds)
                    ->get()
                    ->keyBy('decision_trace_id');

                foreach ($traceIds as $id) {
                    if ($found = $byTrace->get($id)) {
                        $matched->push($found);
                    }
                }
            }
        } catch (Throwable $e) {
            Log::warning('DecisionLearningService similarity search failed; falling back to latest outcomes.', [
                'aspect' => $aspect,
                'error' => $e->getMessage(),
            ]);
        }

        if ($matched->count() < $limit) {
            $remaining = $limit - $matched->count();
            $excludeIds = $matched->pluck('id')->all();

            $fallback = AssessmentOutcome::query()
                ->with('assessment.source')
                ->whereHas('assessment', fn ($q) => $q->where('aspect', $aspect))
                ->when($excludeIds !== [], fn ($q) => $q->whereNotIn('id', $excludeIds))
                ->orderByDesc('observed_at')
                ->orderByDesc('id')
                ->limit($remaining)
                ->get();

            $matched = $matched->concat($fallback);
        }

        return $matched->values();
    }

    /**
     * Format retrieved outcomes as a concise prompt block for ImpactAssessmentService.
     *
     * @param  Collection<int, AssessmentOutcome>  $outcomes
     */
    public function formatLessonsForPrompt(Collection $outcomes): string
    {
        return $outcomes->map(function (AssessmentOutcome $o): string {
            $date = $o->observed_at?->format('Y-m-d') ?? '';
            $aspect = $o->assessment?->label() ?? '';
            $comparison = $o->numericComparison();
            $header = sprintf(
                '[実績 #%d] %s %s（%s）%s',
                $o->id,
                $date,
                $aspect,
                $o->verdictLabel(),
                $comparison !== null ? ': '.$comparison : '',
            );

            return implode("\n", [
                $header,
                '実績: '.Str::limit($o->actual_summary, 200),
                '教訓: 「'.Str::limit($o->lessons, 300).'」',
            ]);
        })->implode("\n\n");
    }

    /**
     * Aggregate calibration stats per aspect and overall (verdict distribution, mean variance, basis breakdown).
     *
     * @return array{
     *     overall: array<string, mixed>,
     *     by_aspect: array<string, array<string, mixed>>,
     *     pending_assessments_count: int
     * }
     */
    public function calibrationSummary(?string $aspectFilter = null): array
    {
        $outcomes = AssessmentOutcome::query()
            ->with('assessment')
            ->when(
                $aspectFilter !== null && $aspectFilter !== 'all' && array_key_exists($aspectFilter, Assessment::ASPECTS),
                fn ($q) => $q->whereHas('assessment', fn ($a) => $a->where('aspect', $aspectFilter)),
            )
            ->get();

        $byAspect = [];
        foreach (array_keys(Assessment::ASPECTS) as $aspect) {
            $subset = $outcomes->filter(static fn (AssessmentOutcome $o): bool => $o->assessment?->aspect === $aspect);
            $byAspect[$aspect] = $this->summarizeGroup($subset);
        }

        $pendingCount = Assessment::query()
            ->where('status', 'done')
            ->doesntHave('outcomes')
            ->count();

        return [
            'overall' => $this->summarizeGroup($outcomes),
            'by_aspect' => $byAspect,
            'pending_assessments_count' => $pendingCount,
        ];
    }

    /**
     * Completed assessments that do not have any recorded execution outcome yet.
     *
     * @return Collection<int, Assessment>
     */
    public function pendingAssessments(int $limit = 30): Collection
    {
        return Assessment::query()
            ->with(['source', 'reviewTrace.subject'])
            ->where('status', 'done')
            ->doesntHave('outcomes')
            ->latest('id')
            ->limit($limit)
            ->get();
    }

    /**
     * Recent recorded outcomes, optionally filtered by aspect.
     *
     * @return Collection<int, AssessmentOutcome>
     */
    public function recentOutcomes(?string $aspectFilter = null, int $limit = 50): Collection
    {
        return AssessmentOutcome::query()
            ->with(['assessment.source', 'assessment.reviewTrace.subject', 'recorder:id,name'])
            ->when(
                $aspectFilter !== null && $aspectFilter !== 'all' && array_key_exists($aspectFilter, Assessment::ASPECTS),
                fn ($q) => $q->whereHas('assessment', fn ($a) => $a->where('aspect', $aspectFilter)),
            )
            ->orderByDesc('observed_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();
    }

    /**
     * @param  Collection<int, AssessmentOutcome>  $group
     * @return array<string, mixed>
     */
    private function summarizeGroup(Collection $group): array
    {
        $verdicts = array_fill_keys(array_keys(AssessmentOutcome::VERDICTS), 0);
        $variances = [];
        $basisWorse = ['video' => 0, 'web' => 0, 'inference' => 0];
        $basisTotal = ['video' => 0, 'web' => 0, 'inference' => 0];

        foreach ($group as $outcome) {
            if (isset($verdicts[$outcome->verdict])) {
                $verdicts[$outcome->verdict]++;
            }

            if ($outcome->variance_pct !== null) {
                $variances[] = (float) $outcome->variance_pct;
            }

            $basesInAssessment = collect($outcome->assessment?->items ?? [])
                ->pluck('basis')
                ->filter(static fn (mixed $b): bool => is_string($b) && array_key_exists($b, $basisTotal))
                ->unique();

            foreach ($basesInAssessment as $basis) {
                $basisTotal[$basis]++;
                if ($outcome->verdict === 'worse') {
                    $basisWorse[$basis]++;
                }
            }
        }

        $total = $group->count();
        $avgVariance = $variances !== [] ? round(array_sum($variances) / count($variances), 1) : null;
        $worseRate = $total > 0 ? round(($verdicts['worse'] / $total) * 100.0, 1) : null;

        return [
            'total' => $total,
            'verdicts' => $verdicts,
            'numeric_count' => count($variances),
            'avg_variance_pct' => $avgVariance,
            'worse_rate_pct' => $worseRate,
            'basis_total' => $basisTotal,
            'basis_worse' => $basisWorse,
        ];
    }

    private function resolveSubject(Assessment $assessment): ?Model
    {
        if ($assessment->source instanceof Source) {
            return $assessment->source;
        }

        $reviewSubject = $assessment->reviewTrace?->subject;

        return $reviewSubject instanceof Knowhow || $reviewSubject instanceof Source ? $reviewSubject : null;
    }

    private function targetTitle(Assessment $assessment): string
    {
        if ($assessment->source) {
            return $assessment->source->label();
        }

        $reviewSubject = $assessment->reviewTrace?->subject;
        if ($reviewSubject instanceof Knowhow) {
            return (string) $reviewSubject->title;
        }

        return (string) ($assessment->summary ?? '');
    }

    private function parseObservedDate(?string $raw): Carbon
    {
        $tz = (string) config('ctg.display_timezone', 'Asia/Tokyo');

        if ($raw === null || trim($raw) === '') {
            return now($tz)->startOfDay();
        }

        $trimmed = trim($raw);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed) !== 1) {
            throw new DomainException('確認日（observed_at）は YYYY-MM-DD 形式で指定してください。');
        }

        $parsed = Carbon::createFromFormat('!Y-m-d', $trimmed, $tz);
        if ($parsed === false || $parsed->format('Y-m-d') !== $trimmed) {
            throw new DomainException('確認日（observed_at）に存在しない日付が指定されました。');
        }

        return $parsed;
    }

    /**
     * @return array{0: ?float, 1: ?float}
     */
    private function parseNumericPair(mixed $predictedRaw, mixed $actualRaw): array
    {
        $pStr = $predictedRaw === null ? '' : trim((string) $predictedRaw);
        $aStr = $actualRaw === null ? '' : trim((string) $actualRaw);

        if ($pStr === '' && $aStr === '') {
            return [null, null];
        }

        if ($pStr === '' || $aStr === '') {
            throw new DomainException('予測値と実績値は両方セットで入力するか、両方とも空欄にしてください。');
        }

        if (! is_numeric($pStr) || ! is_numeric($aStr)) {
            throw new DomainException('予測値と実績値は数値で入力してください。');
        }

        return [round((float) $pStr, 2), round((float) $aStr, 2)];
    }
}
