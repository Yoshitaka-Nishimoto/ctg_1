<?php

namespace App\Services\ContextGraph;

use App\Ai\Agents\KnowledgeAnswerer;
use App\Ai\PromptLibrary;
use App\Models\DecisionTrace;
use App\Models\GraphEdge;
use App\Models\Knowhow;
use App\Models\TranscriptSegment;
use App\Models\User;
use App\Services\Ai\AiModelSettings;
use App\Services\Okf\KnowledgeQualityService;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Question answering over stored know-how (contextGraph.md §4.7).
 *
 *  1. embed the question, search know-how and transcript segments
 *  2. expand the top know-how one hop in the graph (contradicts always included)
 *  3. add related human precedents as cautions
 *  4. KnowledgeAnswerer answers with evidence ids
 *  5. record answer.generate with the evidence used
 */
class AskService
{
    private const KNOWHOWS = 6;

    private const SEGMENTS = 6;

    private const MIN_SIMILARITY = 0.55;

    public function __construct(
        private readonly Embedder $embedder,
        private readonly PrecedentFinder $precedents,
        private readonly DecisionRecorder $recorder,
        private readonly KnowledgeQualityService $quality,
    ) {}

    /**
     * @return array{answer: array, knowhows: Collection<int, Knowhow>, segments: Collection<int, TranscriptSegment>, trace: DecisionTrace}
     */
    public function ask(string $question, ?User $user = null): array
    {
        $vector = $this->embedder->embed($question);

        $knowhows = Knowhow::query()->with('source')
            ->where('status', 'active')->whereNotNull('embedding')
            ->select('*')->selectVectorDistance('embedding', $vector, 'distance')
            ->whereVectorSimilarTo('embedding', $vector, self::MIN_SIMILARITY)
            ->limit(self::KNOWHOWS)->get();

        $segments = TranscriptSegment::query()->with('source')
            ->whereNotNull('embedding')
            ->select('*')->selectVectorDistance('embedding', $vector, 'distance')
            ->whereVectorSimilarTo('embedding', $vector, self::MIN_SIMILARITY)
            ->limit(self::SEGMENTS)->get();

        [$related, $edges] = $this->expand($knowhows);
        $all = $knowhows->concat($related)->unique('id')->values();
        $precedents = $this->precedents->find($vector, limit: 3);

        $model = app(AiModelSettings::class)->summaryModel();
        $response = (new KnowledgeAnswerer)->prompt(
            $this->buildPrompt($question, $all, $edges, $segments, $precedents),
            provider: config('ctg.text_provider'),
            model: $model,
        );
        $answer = $response->toArray();

        // D-0023: three-level coverage instead of a yes/no "answerable".
        $answer['coverage'] = in_array($answer['coverage'] ?? null, ['full', 'partial', 'none'], true) ? $answer['coverage'] : 'partial';
        $answer['answerable'] = $answer['coverage'] !== 'none';

        // Keep only evidence we actually offered.
        $answer['used_knowhow_ids'] = array_values(array_intersect(array_map('intval', $answer['used_knowhow_ids'] ?? []), $all->pluck('id')->all()));
        $answer['used_segment_ids'] = array_values(array_intersect(array_map('intval', $answer['used_segment_ids'] ?? []), $segments->pluck('id')->all()));

        $trace = $this->recorder->record(
            action: 'answer.generate',
            actorType: 'agent',
            actorId: KnowledgeAnswerer::class,
            subject: null,
            rationale: match ($answer['coverage']) {
                'full' => sprintf('質問「%s」に、ノウハウ %d 件・字幕や本文 %d 件を根拠に回答した（根拠が直接答えている）。', Str::limit($question, 80), count($answer['used_knowhow_ids']), count($answer['used_segment_ids'])),
                'partial' => sprintf('質問「%s」に、ノウハウ %d 件・字幕や本文 %d 件を根拠に回答した（根拠は一部・関連する原則のみ）。', Str::limit($question, 80), count($answer['used_knowhow_ids']), count($answer['used_segment_ids'])),
                default => sprintf('質問「%s」に関係する根拠がなく、保存済みのノウハウからは答えられないと判断した。', Str::limit($question, 80)),
            },
            outcome: $answer['answerable'] ? 'applied' : 'skipped',
            inputs: [
                'question' => $question,
                'coverage' => $answer['coverage'],
                'answer_md' => (string) ($answer['answer_md'] ?? ''),
                'cautions' => array_values($answer['cautions'] ?? []),
                'asked_by' => $user?->id,
                'offered_knowhow_ids' => $all->pluck('id')->all(),
                'offered_segment_ids' => $segments->pluck('id')->all(),
                'used_knowhow_ids' => $answer['used_knowhow_ids'],
                'used_segment_ids' => $answer['used_segment_ids'],
                'precedent_ids' => $precedents->pluck('id')->all(),
            ],
            policyIds: ['P-006', 'P-007'],
            model: $response->meta->model ?? $model,
            promptVersion: PromptLibrary::version(),
        );

        return [
            'answer' => $answer,
            'knowhows' => $all->keyBy('id'),
            'segments' => $segments->keyBy('id'),
            'trace' => $trace,
            'has_answer' => true,
        ];
    }

    /**
     * Recent question-answering traces (newest first).
     *
     * @return Collection<int, DecisionTrace>
     */
    public function history(int $limit = 30): Collection
    {
        return DecisionTrace::query()
            ->where('action', 'answer.generate')
            ->latest('id')
            ->limit($limit)
            ->get();
    }

    /**
     * Reconstruct a past answer view from a stored answer.generate trace.
     *
     * @return array{answer: array, knowhows: Collection<int, Knowhow>, segments: Collection<int, TranscriptSegment>, trace: DecisionTrace, has_answer: bool}|null
     */
    public function findHistory(int $traceId): ?array
    {
        $trace = DecisionTrace::query()
            ->where('action', 'answer.generate')
            ->find($traceId);

        if (! $trace) {
            return null;
        }

        $inputs = is_array($trace->inputs) ? $trace->inputs : [];
        $usedKnowhowIds = array_values(array_map('intval', $inputs['used_knowhow_ids'] ?? []));
        $usedSegmentIds = array_values(array_map('intval', $inputs['used_segment_ids'] ?? []));
        $offeredSegmentIds = array_values(array_map('intval', $inputs['offered_segment_ids'] ?? []));

        $knowhows = $usedKnowhowIds === []
            ? collect()
            : Knowhow::query()->with('source')->whereKey($usedKnowhowIds)->get()->keyBy('id');

        $segmentIds = array_values(array_unique(array_merge($usedSegmentIds, $offeredSegmentIds)));
        $segments = $segmentIds === []
            ? collect()
            : TranscriptSegment::query()->with('source')->whereKey($segmentIds)->get()->keyBy('id');

        $coverage = $inputs['coverage'] ?? ($trace->outcome === 'applied' ? 'partial' : 'none');
        if (! in_array($coverage, ['full', 'partial', 'none'], true)) {
            $coverage = 'partial';
        }

        $hasAnswer = array_key_exists('answer_md', $inputs);

        return [
            'answer' => [
                'coverage' => $coverage,
                'answerable' => $coverage !== 'none',
                'answer_md' => (string) ($inputs['answer_md'] ?? ''),
                'cautions' => array_values($inputs['cautions'] ?? []),
                'used_knowhow_ids' => $usedKnowhowIds,
                'used_segment_ids' => $usedSegmentIds,
            ],
            'knowhows' => $knowhows,
            'segments' => $segments,
            'trace' => $trace,
            'has_answer' => $hasAnswer,
        ];
    }

    /**
     * One hop from the top know-how over active know-how ↔ know-how edges.
     *
     * @return array{0: Collection<int, Knowhow>, 1: Collection<int, GraphEdge>}
     */
    private function expand(Collection $knowhows): array
    {
        $ids = $knowhows->pluck('id')->all();

        if ($ids === []) {
            return [collect(), collect()];
        }

        $edges = GraphEdge::query()->active()
            ->where('from_type', 'knowhow')->where('to_type', 'knowhow')
            ->where(fn ($q) => $q->whereIn('from_id', $ids)->orWhereIn('to_id', $ids))
            ->get();

        $otherIds = $edges->flatMap(fn ($e) => [$e->from_id, $e->to_id])->unique()->diff($ids)->values()->all();
        $related = Knowhow::query()->with('source')->whereKey($otherIds)->where('status', 'active')->get();

        return [$related, $edges];
    }

    private function buildPrompt(string $question, Collection $knowhows, Collection $edges, Collection $segments, Collection $precedents): string
    {
        $parts = ["## 質問\n{$question}", '', '## ノウハウ'];

        $contradictedIds = $edges
            ->where('relation', 'contradicts')
            ->flatMap(static fn (GraphEdge $e): array => [$e->from_id, $e->to_id])
            ->flip()
            ->all();

        foreach ($knowhows as $k) {
            $badge = $this->quality->promptBadge($k, isset($contradictedIds[$k->id]));
            $parts[] = sprintf("[K%d] %s（%s）\n%s\n出典（%s）: %s", $k->id, $k->title, $badge, Str::limit($k->body, 600), $k->source?->kindLabel(), $k->source?->title);
        }
        if ($knowhows->isEmpty()) {
            $parts[] = '（該当なし）';
        }

        $parts[] = '';
        $parts[] = '## ノウハウ間の関係';
        foreach ($edges as $e) {
            $parts[] = "K{$e->from_id} --{$e->relation}--> K{$e->to_id}";
        }
        if ($edges->isEmpty()) {
            $parts[] = '（なし）';
        }

        $parts[] = '';
        $parts[] = '## セグメント';
        foreach ($segments as $s) {
            $parts[] = sprintf('[S%d] (%s「%s」, %s〜) %s', $s->id, $s->source?->kindLabel(), $s->source?->title, $s->source?->positionLabel($s->start_sec), Str::limit($s->text, 700));
        }
        if ($segments->isEmpty()) {
            $parts[] = '（該当なし）';
        }

        $parts[] = '';
        $parts[] = '## 人間の前例（注意事項）';
        $parts[] = $precedents->isEmpty() ? '（なし）' : $precedents->map(fn ($p) => $this->precedents->format($p))->implode("\n\n");

        return implode("\n", $parts);
    }
}
