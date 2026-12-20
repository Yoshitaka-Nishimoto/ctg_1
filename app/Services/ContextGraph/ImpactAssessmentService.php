<?php

namespace App\Services\ContextGraph;

use App\Ai\Agents\ImpactAssessor;
use App\Ai\PromptLibrary;
use App\Jobs\Review\AssessImpactJob;
use App\Models\Assessment;
use App\Models\DecisionTrace;
use App\Models\Knowhow;
use App\Models\TranscriptSegment;
use App\Models\User;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Cost / risk / benefit estimates for a review item (D-0024).
 *
 * Video evidence (the two know-hows' segments and summaries) comes first; Gemini's
 * Google Search grounding fills the gaps with general figures, kept labelled as
 * basis=web. Estimates never change know-hows or edges; they are reading material
 * for the human ruling, recorded as assessment.generate traces.
 */
class ImpactAssessmentService
{
    /** Segments around each evidence point given to the model. */
    private const MAX_SEGMENTS_PER_KNOWHOW = 4;

    public function __construct(private readonly DecisionRecorder $recorder) {}

    /** Max length of the reviewer's instruction. */
    public const MAX_INSTRUCTION_CHARS = 300;

    /**
     * Start an estimate on the queue; returns the running row.
     *
     * @param  string|null  $instruction  the reviewer's own request, e.g. "材料費を中国地方の相場で"
     */
    public function request(DecisionTrace $reviewTrace, string $aspect, ?User $user, ?string $instruction = null): Assessment
    {
        if (! array_key_exists($aspect, Assessment::ASPECTS)) {
            throw new DomainException("不明な観点です: {$aspect}");
        }
        $instruction = trim((string) $instruction);
        if (mb_strlen($instruction) > self::MAX_INSTRUCTION_CHARS) {
            throw new DomainException('指示は '.self::MAX_INSTRUCTION_CHARS.' 字以内にしてください。');
        }
        if ($reviewTrace->actor_type === 'human' || $this->knowhowsOf($reviewTrace)->isEmpty()) {
            throw new DomainException('予想できるのは、ノウハウどうしの関係についての AI の判断だけです。');
        }

        $running = Assessment::query()->where('review_trace_id', $reviewTrace->id)
            ->where('aspect', $aspect)->where('status', 'running')
            ->where('created_at', '>', now()->subMinutes(10))->first();
        if ($running) {
            return $running; // already being estimated
        }

        $assessment = Assessment::create([
            'review_trace_id' => $reviewTrace->id,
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
        $reviewTrace = $assessment->reviewTrace;
        $knowhows = $this->knowhowsOf($reviewTrace);
        $segments = $this->segmentsFor($knowhows);

        $webSearch = (bool) config('ctg.assessment.web_search');
        $maxSearches = (int) config('ctg.assessment.max_searches');
        $model = (string) config('ctg.summary_model');

        try {
            $response = (new ImpactAssessor($assessment->aspect, $webSearch, $maxSearches))->prompt(
                $this->buildPrompt($reviewTrace, $knowhows, $segments, $assessment->instruction),
                provider: config('ctg.text_provider'),
                model: $model,
            );
        } catch (Throwable $e) {
            $assessment->update(['status' => 'failed', 'error' => Str::limit($e->getMessage(), 500)]);

            throw $e;
        }

        $result = $response->toArray();
        $citations = collect($response->meta->citations ?? [])
            ->map(fn ($c) => ['url' => $c->url ?? null, 'title' => $c->title ?? null])
            ->filter(fn ($c) => $c['url'])->unique('url')->values();

        $items = $this->cleanItems($result['items'] ?? [], $segments, $citations);
        $webSources = $citations->map(fn ($c) => ['url' => $this->resolveUrl($c['url']), 'title' => $c['title']])->unique('url')->values()->all();

        $trace = $this->recorder->record(
            action: 'assessment.generate',
            actorType: 'agent',
            actorId: ImpactAssessor::class,
            subject: null,
            rationale: sprintf('判断 #%d の「%s」を見積もった（動画 %d 件・Web %d 件・推定 %d 件）。%s',
                $reviewTrace->id, $assessment->label(),
                collect($items)->where('basis', 'video')->count(),
                collect($items)->where('basis', 'web')->count(),
                collect($items)->where('basis', 'inference')->count(),
                Str::limit((string) ($result['summary'] ?? ''), 300)),
            outcome: 'applied',
            inputs: [
                'assessment_id' => $assessment->id,
                'aspect' => $assessment->aspect,
                'instruction' => $assessment->instruction,
                'knowhow_ids' => $knowhows->pluck('id')->all(),
                'segment_ids' => $segments->pluck('id')->all(),
                'web_search' => $webSearch,
                'web_sources' => array_column($webSources, 'url'),
            ],
            policyIds: ['P-009'],
            model: $response->meta->model ?? $model,
            promptVersion: PromptLibrary::version(),
            parent: $reviewTrace,
            isPrecedent: false,
        );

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
        return Assessment::query()->whereIn('review_trace_id', $reviewTraceIds)->orderBy('id')->get()
            ->groupBy('review_trace_id')
            ->map(fn ($rows) => $rows->keyBy('aspect'));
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
    private function segmentsFor(Collection $knowhows): Collection
    {
        $ids = $knowhows->flatMap(fn (Knowhow $k) => collect($k->evidence ?? [])
            ->pluck('segment_id')->filter()->take(self::MAX_SEGMENTS_PER_KNOWHOW))->unique();

        return TranscriptSegment::query()->whereKey($ids)->orderBy('source_id')->orderBy('seq')->get();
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
            $lines[] = '出典動画: '.$k->source?->title;
            $lines[] = '';
        }

        $lines[] = '## 根拠の字幕セグメント';
        foreach ($segments as $s) {
            $lines[] = "[S{$s->id}] ".Str::limit((string) $s->text, 2500);
        }

        $lines[] = '';
        $lines[] = '## 動画の要約';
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
