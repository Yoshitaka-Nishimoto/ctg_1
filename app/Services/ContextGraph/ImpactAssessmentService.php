<?php

namespace App\Services\ContextGraph;

use App\Ai\Agents\ImpactAssessor;
use App\Ai\PromptLibrary;
use App\Jobs\Review\AssessImpactJob;
use App\Models\Assessment;
use App\Models\DecisionTrace;
use App\Models\Knowhow;
use App\Models\Source;
use App\Models\TranscriptSegment;
use App\Models\User;
use App\Services\Ai\AiModelSettings;
use App\Services\Okf\DecisionLearningService;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Cost / risk / benefit estimates for a review item (D-0024) or a whole video (D-0029).
 *
 * Video evidence (the know-hows' segments and summaries) comes first; Gemini's
 * Google Search grounding fills the gaps with general figures, kept labelled as
 * basis=web. Estimates never change know-hows or edges; they are reading material
 * for the human ruling, recorded as assessment.generate traces.
 */
class ImpactAssessmentService
{
    /** Segments around each evidence point given to the model. */
    private const MAX_SEGMENTS_PER_KNOWHOW = 4;

    // A video has up to 15 know-hows; fewer segments each keeps the prompt near the review one.
    private const MAX_KNOWHOWS_PER_SOURCE = 15;

    private const MAX_SEGMENTS_PER_SOURCE_KNOWHOW = 2;

    public function __construct(
        private readonly DecisionRecorder $recorder,
        private readonly DecisionLearningService $learning,
    ) {}

    /** Max length of the reviewer's instruction. */
    public const MAX_INSTRUCTION_CHARS = 300;

    /**
     * Start an estimate on the queue; returns the running row.
     *
     * @param  string|null  $instruction  the reviewer's own request, e.g. "材料費を中国地方の相場で"
     */
    public function request(DecisionTrace $reviewTrace, string $aspect, ?User $user, ?string $instruction = null): Assessment
    {
        $instruction = $this->validate($aspect, $instruction);
        if ($reviewTrace->actor_type === 'human' || $this->knowhowsOf($reviewTrace)->isEmpty()) {
            throw new DomainException('予想できるのは、ノウハウどうしの関係についての AI の判断だけです。');
        }

        return $this->start(['review_trace_id' => $reviewTrace->id], $aspect, $user, $instruction);
    }

    /** Start an estimate about a whole video: its summary and know-how (D-0029). */
    public function requestForSource(Source $source, string $aspect, ?User $user, ?string $instruction = null): Assessment
    {
        $instruction = $this->validate($aspect, $instruction);
        if (! $source->currentSummary()->exists()) {
            throw new DomainException('要約がまだないため予想できません。');
        }

        return $this->start(['source_id' => $source->id], $aspect, $user, $instruction);
    }

    /** @return string the trimmed instruction */
    private function validate(string $aspect, ?string $instruction): string
    {
        if (! array_key_exists($aspect, Assessment::ASPECTS)) {
            throw new DomainException("不明な観点です: {$aspect}");
        }
        $instruction = trim((string) $instruction);
        if (mb_strlen($instruction) > self::MAX_INSTRUCTION_CHARS) {
            throw new DomainException('指示は '.self::MAX_INSTRUCTION_CHARS.' 字以内にしてください。');
        }

        return $instruction;
    }

    /** @param  array{review_trace_id?: int, source_id?: int}  $target */
    private function start(array $target, string $aspect, ?User $user, string $instruction): Assessment
    {
        $running = Assessment::query()->where($target)
            ->where('aspect', $aspect)->where('status', 'running')
            ->where('created_at', '>', now()->subMinutes(10))->first();
        if ($running) {
            return $running; // already being estimated
        }

        $assessment = Assessment::create($target + [
            'aspect' => $aspect,
            'instruction' => $instruction !== '' ? $instruction : null,
            'status' => 'running',
            'requested_by' => $user?->id,
        ]);

        AssessImpactJob::dispatch($assessment->id);

        return $assessment;
    }

    /** Run the estimate (called by AssessImpactJob). */
    public function run(Assessment $assessment): void
    {
        if ($assessment->source_id) {
            $this->runForSource($assessment);

            return;
        }

        $reviewTrace = $assessment->reviewTrace;
        $knowhows = $this->knowhowsOf($reviewTrace);
        $segments = $this->segmentsFor($knowhows);

        $basePrompt = $this->buildPrompt($reviewTrace, $knowhows, $segments, $assessment->instruction);
        [$prompt, $usedOutcomeIds] = $this->withLearnedLessons($basePrompt, $assessment->aspect);

        [$response, $model, $webSearch] = $this->ask($assessment, 'impact_assessor', $prompt);
        [$result, $items, $webSources] = $this->parse($response, $segments);

        $trace = $this->recorder->record(
            action: 'assessment.generate',
            actorType: 'agent',
            actorId: ImpactAssessor::class,
            subject: null,
            rationale: $this->rationale("判断 #{$reviewTrace->id}", $assessment, $items, $result),
            outcome: 'applied',
            inputs: [
                'assessment_id' => $assessment->id,
                'aspect' => $assessment->aspect,
                'instruction' => $assessment->instruction,
                'knowhow_ids' => $knowhows->pluck('id')->all(),
                'segment_ids' => $segments->pluck('id')->all(),
                'web_search' => $webSearch,
                'web_sources' => array_column($webSources, 'url'),
                'used_outcome_ids' => $usedOutcomeIds,
            ],
            policyIds: ['P-009'],
            model: $response->meta->model ?? $model,
            promptVersion: PromptLibrary::version(),
            parent: $reviewTrace,
            isPrecedent: false,
        );

        $this->finish($assessment, $result, $items, $webSources, $trace);
    }

    /** A whole video: summary, key points, its active know-how and their evidence (D-0029). */
    private function runForSource(Assessment $assessment): void
    {
        $source = $assessment->source()->with('currentSummary')->first();
        $knowhows = Knowhow::query()->where('source_id', $source->id)->where('status', 'active')
            ->orderByDesc('confidence')->limit(self::MAX_KNOWHOWS_PER_SOURCE)->get();
        $segments = $this->segmentsFor($knowhows, self::MAX_SEGMENTS_PER_SOURCE_KNOWHOW);

        $basePrompt = $this->buildSourcePrompt($source, $knowhows, $segments, $assessment->instruction);
        [$prompt, $usedOutcomeIds] = $this->withLearnedLessons($basePrompt, $assessment->aspect);

        [$response, $model, $webSearch] = $this->ask($assessment, 'impact_assessor_source', $prompt);
        [$result, $items, $webSources] = $this->parse($response, $segments);

        $trace = $this->recorder->record(
            action: 'assessment.generate',
            actorType: 'agent',
            actorId: ImpactAssessor::class,
            subject: $source,
            rationale: $this->rationale("{$source->kindLabel()} #{$source->id}", $assessment, $items, $result),
            outcome: 'applied',
            inputs: [
                'assessment_id' => $assessment->id,
                'aspect' => $assessment->aspect,
                'instruction' => $assessment->instruction,
                'summary_id' => $source->currentSummary?->id,
                'knowhow_ids' => $knowhows->pluck('id')->all(),
                'segment_ids' => $segments->pluck('id')->all(),
                'web_search' => $webSearch,
                'web_sources' => array_column($webSources, 'url'),
                'used_outcome_ids' => $usedOutcomeIds,
            ],
            policyIds: ['P-009'],
            model: $response->meta->model ?? $model,
            promptVersion: PromptLibrary::version(),
            isPrecedent: false,
        );

        $this->finish($assessment, $result, $items, $webSources, $trace);
    }

    /** @return array{0: mixed, 1: string, 2: bool} response, requested model, web search on */
    private function ask(Assessment $assessment, string $prompt, string $input): array
    {
        $webSearch = (bool) config('ctg.assessment.web_search');
        $maxSearches = (int) config('ctg.assessment.max_searches');
        $model = app(AiModelSettings::class)->summaryModel();

        try {
            $response = (new ImpactAssessor($assessment->aspect, $webSearch, $maxSearches, $prompt))->prompt(
                $input,
                provider: config('ctg.text_provider'),
                model: $model,
            );
        } catch (Throwable $e) {
            $assessment->update(['status' => 'failed', 'error' => Str::limit($e->getMessage(), 500)]);

            throw $e;
        }

        return [$response, $model, $webSearch];
    }

    /** @return array{0: array, 1: list<array>, 2: list<array{url: string, title: ?string}>} */
    private function parse(mixed $response, Collection $segments): array
    {
        $result = $response->toArray();
        $citations = collect($response->meta->citations ?? [])
            ->map(fn ($c) => ['url' => $c->url ?? null, 'title' => $c->title ?? null])
            ->filter(fn ($c) => $c['url'])->unique('url')->values();

        $items = $this->cleanItems($result['items'] ?? [], $segments, $citations);
        $webSources = $citations->map(fn ($c) => ['url' => $this->resolveUrl($c['url']), 'title' => $c['title']])->unique('url')->values()->all();

        return [$result, $items, $webSources];
    }

    private function rationale(string $target, Assessment $assessment, array $items, array $result): string
    {
        return sprintf('%sの「%s」を見積もった（出典 %d 件・Web %d 件・推定 %d 件）。%s',
            $target, $assessment->label(),
            collect($items)->where('basis', 'video')->count(),
            collect($items)->where('basis', 'web')->count(),
            collect($items)->where('basis', 'inference')->count(),
            Str::limit((string) ($result['summary'] ?? ''), 300));
    }

    private function finish(Assessment $assessment, array $result, array $items, array $webSources, DecisionTrace $trace): void
    {
        $assessment->update([
            'status' => 'done',
            'summary' => (string) ($result['summary'] ?? ''),
            'items' => $items,
            'web_sources' => $webSources,
            'decision_trace_id' => $trace->id,
            'error' => null,
        ]);
    }

    /** Latest estimate per review trace and aspect: [trace_id => [aspect => Assessment]]. */
    public function latestFor(Collection $reviewTraceIds): Collection
    {
        return Assessment::query()->with('outcomes')->whereIn('review_trace_id', $reviewTraceIds)->orderBy('id')->get()
            ->groupBy('review_trace_id')
            ->map(fn ($rows) => $rows->keyBy('aspect'));
    }

    /** Latest estimate per video and aspect: [source_id => [aspect => Assessment]] (D-0029). */
    public function latestForSources(Collection $sourceIds): Collection
    {
        return Assessment::query()->with('outcomes')->whereIn('source_id', $sourceIds)->orderBy('id')->get()
            ->groupBy('source_id')
            ->map(fn ($rows) => $rows->keyBy('aspect'));
    }

    /**
     * Append calibrated lessons from past execution outcomes of the same aspect (D-0041).
     *
     * @return array{0: string, 1: list<int>}
     */
    private function withLearnedLessons(string $prompt, string $aspect): array
    {
        if (! (bool) config('ctg.learning.inject_into_assessments', true)) {
            return [$prompt, []];
        }

        $limit = max(1, (int) config('ctg.learning.max_lessons_per_prompt', 3));
        $outcomes = $this->learning->relevantLessons($prompt, $aspect, $limit);

        if ($outcomes->isEmpty()) {
            return [$prompt, []];
        }

        $block = "## 過去の実績と予測との乖離（評価ルールへの反映）\n".$this->learning->formatLessonsForPrompt($outcomes);

        return [$prompt."\n\n".$block, $outcomes->pluck('id')->map(static fn ($id): int => (int) $id)->all()];
    }

    /** @return Collection<int, Knowhow> subject and candidate of the AI decision */
    private function knowhowsOf(DecisionTrace $trace): Collection
    {
        $ids = array_filter([
            $trace->subject_type === 'knowhow' ? $trace->subject_id : null,
            $trace->inputs['candidate_id'] ?? null,
        ]);

        return Knowhow::with('source.currentSummary')->whereKey($ids)->get();
    }

    /** Evidence segments of the know-hows (and their neighbours). */
    private function segmentsFor(Collection $knowhows, int $perKnowhow = self::MAX_SEGMENTS_PER_KNOWHOW): Collection
    {
        $ids = $knowhows->flatMap(fn (Knowhow $k) => collect($k->evidence ?? [])
            ->pluck('segment_id')->filter()->take($perKnowhow))->unique();

        return TranscriptSegment::query()->whereKey($ids)->orderBy('source_id')->orderBy('seq')->get();
    }

    private function buildSourcePrompt(Source $source, Collection $knowhows, Collection $segments, ?string $instruction = null): string
    {
        $summary = $source->currentSummary;
        $lines = $instruction ? ['## 人間からの指示', $instruction, ''] : [];

        array_push($lines,
            '## 出典（'.$source->kindLabel().'）',
            'タイトル: '.$source->label(),
            '一言要約: '.$summary?->tldr,
            '',
            '### 要約',
            Str::limit((string) $summary?->body_md, 6000),
            '',
            '### 重要な論点',
        );
        foreach ($summary?->key_points ?? [] as $point) {
            $lines[] = '- '.($point['text'] ?? '');
        }

        $lines[] = '';
        $lines[] = '## ノウハウ';
        foreach ($knowhows as $k) {
            $lines[] = "### [K{$k->id}] {$k->title}";
            $lines[] = Str::limit((string) $k->body, 600);
            $lines[] = '';
        }

        $lines[] = '## 根拠のセグメント';
        foreach ($segments as $s) {
            $lines[] = "[S{$s->id}] ".Str::limit((string) $s->text, 1500);
        }

        return implode("\n", $lines);
    }

    private function buildPrompt(DecisionTrace $trace, Collection $knowhows, Collection $segments, ?string $instruction = null): string
    {
        $lines = $instruction ? ['## 人間からの指示', $instruction, ''] : [];

        array_push($lines,
            '## AI の判定',
            sprintf('関係: %s（確信度 %.2f）', $trace->inputs['relation'] ?? '?', (float) $trace->confidence),
            '理由: '.$trace->rationale,
            '',
            '## ノウハウ',
        );

        foreach ($knowhows as $k) {
            $lines[] = "### [K{$k->id}] {$k->title}";
            $lines[] = (string) $k->body;
            $lines[] = '出典: '.$k->source?->title;
            $lines[] = '';
        }

        $lines[] = '## 根拠のセグメント';
        foreach ($segments as $s) {
            $lines[] = "[S{$s->id}] ".Str::limit((string) $s->text, 2500);
        }

        $lines[] = '';
        $lines[] = '## 出典の要約';
        foreach ($knowhows->pluck('source')->filter()->unique('id') as $source) {
            $lines[] = "### {$source->title}";
            $lines[] = Str::limit((string) $source->currentSummary?->body_md, 3000);
        }

        return implode("\n", $lines);
    }

    /** Keep only well-formed items; drop video claims without a real segment. */
    private function cleanItems(array $items, Collection $segments, Collection $citations): array
    {
        $segmentIds = $segments->pluck('id')->all();

        return collect($items)->map(function ($item) use ($segmentIds, $citations) {
            $basis = in_array($item['basis'] ?? '', ['video', 'web', 'inference'], true) ? $item['basis'] : 'inference';
            $segmentId = (int) ($item['segment_id'] ?? 0);
            if ($basis === 'video' && ! in_array($segmentId, $segmentIds, true)) {
                $basis = 'inference'; // a "video" figure must point at a segment we gave it
                $segmentId = 0;
            }

            $url = trim((string) ($item['source_url'] ?? ''));
            if (! preg_match('#^https?://#i', $url)) {
                $url = ''; // model output: only plain web links are rendered
            }
            if ($basis === 'web' && $url === '' && $citations->isNotEmpty()) {
                $url = (string) $citations->first()['url'];
            }

            return [
                'text' => trim((string) ($item['text'] ?? '')),
                'estimate' => trim((string) ($item['estimate'] ?? '')),
                'basis' => $basis,
                'segment_id' => $basis === 'video' ? $segmentId : null,
                'source_url' => $basis === 'web' && $url !== '' ? $this->resolveUrl($url) : null,
            ];
        })->filter(fn ($i) => $i['text'] !== '')->values()->all();
    }

    /**
     * Gemini grounding cites temporary redirect URLs (vertexaisearch.cloud.google.com);
     * store the page they point to, falling back to the redirect itself.
     */
    private function resolveUrl(string $url): string
    {
        static $cache = [];
        if (! str_contains($url, 'grounding-api-redirect')) {
            return $url;
        }

        return $cache[$url] ??= (function () use ($url) {
            try {
                $location = Http::withoutRedirecting()->timeout(5)->get($url)->header('Location');

                return preg_match('#^https?://#i', $location) ? $location : $url;
            } catch (Throwable) {
                return $url;
            }
        })();
    }
}
