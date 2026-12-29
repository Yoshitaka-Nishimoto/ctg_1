<?php

namespace App\Jobs\Ingest;

use App\Ai\Agents\KnowhowLinker;
use App\Ai\PromptLibrary;
use App\Jobs\Ingest\Concerns\IngestStep;
use App\Models\Concept;
use App\Models\DecisionTrace;
use App\Models\Knowhow;
use App\Models\RelationType;
use App\Models\Source;
use App\Services\Ai\AiModelSettings;
use App\Services\ContextGraph\DecisionRecorder;
use App\Services\ContextGraph\EdgeWriter;
use App\Services\ContextGraph\Embedder;
use App\Services\ContextGraph\PolicyGate;
use App\Services\ContextGraph\PrecedentFinder;
use App\Services\ContextGraph\ReingestPair;
use App\Services\ContextGraph\ReviewService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Step 4: relate each know-how of the source to other know-how (contextGraph.md §4.5, D-0027).
 *
 *  1. candidates: similar know-how from other videos, plus every know-how of the
 *     same video (active only); pairs judged before, in either direction, are left out
 *  2. similar human precedents
 *  3. KnowhowLinker judges every candidate
 *  4. PolicyGate decides applied / needs_review / skipped (P-002 – P-005, P-010)
 *     a re-ingest duplicate it applies is merged old → new right away (D-0031)
 *  5. one decision trace per judgement; edges only for "applied"
 */
class LinkKnowhowsJob implements ShouldQueue
{
    use Dispatchable, IngestStep, InteractsWithQueue, Queueable, SerializesModels;

    private const CANDIDATES = 8;

    // A video yields at most 15 know-hows (§4.4), so 14 covers every sibling.
    private const SAME_SOURCE_CANDIDATES = 14;

    public const LINK_ACTIONS = ['knowhow.link', 'knowhow.merge_proposal', 'relation.propose'];

    /** Pairs a human linked directly are settled too; the AI does not judge them (D-0028). */
    private const SETTLED_ACTIONS = [...self::LINK_ACTIONS, 'review.add_link'];

    private const PRECEDENTS = 5;

    private const BODY_CHARS = 400; // ≈ 4k tokens for 8 candidates (§6)

    public function __construct(public Source $source) {}

    public function handle(Embedder $embedder, PrecedentFinder $precedents, PolicyGate $gate, DecisionRecorder $recorder, EdgeWriter $edges, ReviewService $review): void
    {
        $source = $this->source;
        $this->start($source, 'linking');

        $this->embedMissing($source, $embedder);

        // Every usable key (to tell a real proposal from a known-but-misused key) and the
        // subset that may link two know-hows, which is all the linker is shown (D-0020).
        $allRelations = RelationType::query()->whereIn('status', ['core', 'accepted'])->pluck('key')->all();
        $relations = RelationType::query()
            ->where(fn ($q) => $q->whereIn('key', PolicyGate::KNOWHOW_PAIR_RELATIONS)->orWhere('status', 'accepted'))
            ->whereIn('status', ['core', 'accepted'])
            ->pluck('key')->all();

        $knowhows = Knowhow::query()
            ->where('source_id', $source->id)
            ->where('status', 'active')
            ->whereNotNull('embedding')
            ->orderBy('id')
            ->get();

        foreach ($knowhows as $knowhow) {
            // An earlier judgement in this run may have merged it (P-010, D-0031).
            if ($knowhow->fresh()?->status !== 'active') {
                continue;
            }

            // Idempotent on retry and on re-runs (ctg:link): each pair is judged once,
            // whichever side was the subject. Same-video pairs are thus judged only once too.
            $judged = self::judgedPartnerIds($knowhow->id);
            $candidates = $this->candidates($knowhow)->reject(fn (Knowhow $c) => in_array($c->id, $judged, true))->values();

            if ($candidates->isEmpty()) {
                continue; // nothing to judge, no AI call, no decision
            }

            $found = $precedents->find($knowhow->embedding, limit: self::PRECEDENTS);
            $model = app(AiModelSettings::class)->summaryModel();

            $response = (new KnowhowLinker($relations))->prompt(
                $this->buildPrompt($knowhow, $candidates, $found, $precedents),
                provider: config('ctg.text_provider'),
                model: $model,
            );
            $usedModel = $response->meta->model ?? $model;

            foreach ($response->toArray()['judgements'] ?? [] as $judgement) {
                $candidate = $candidates->firstWhere('id', (int) ($judgement['candidate_id'] ?? 0));

                if ($candidate === null) {
                    continue; // the model referred to something we did not offer
                }

                // Either side may have been merged by an earlier judgement of this prompt (P-010).
                if ($knowhow->fresh()?->status !== 'active' || $candidate->fresh()?->status !== 'active') {
                    continue;
                }

                DB::transaction(fn () => $this->apply($knowhow, $candidate, $judgement, $allRelations, $found, $usedModel, $gate, $precedents, $recorder, $edges, $review));
            }
        }

        $source->update(['status' => 'done', 'error' => null]);
    }

    /** Also covers runs outside the ingest chain (ctg:link), which have no chain catch. */
    public function failed(?\Throwable $e): void
    {
        $this->source->update(['status' => 'failed', 'error' => mb_substr((string) $e?->getMessage(), 0, 2000)]);
    }

    /** Fill embeddings for this source's know-how and concepts (moved here from SummarizeJob, see D-0018). */
    private function embedMissing(Source $source, Embedder $embedder): void
    {
        $queries = [
            Knowhow::query()->where('source_id', $source->id)->whereNull('embedding'),
            // All concepts, not only linked ones: concepts without know-how links are still searchable nodes.
            Concept::query()->whereNull('embedding'),
        ];

        foreach ($queries as $query) {
            $query->chunkById(50, function (Collection $chunk) use ($embedder) {
                $chunk = $chunk->values();
                $vectors = $embedder->embedMany($chunk->map->embeddingText()->all());
                $chunk->each(fn ($model, int $i) => $model->update(['embedding' => $vectors[$i]]));
            });
        }
    }

    /**
     * IDs of know-how already judged against $knowhowId by the linker, in either direction.
     *
     * @return list<int>
     */
    public static function judgedPartnerIds(int $knowhowId): array
    {
        return DecisionTrace::query()
            ->where('subject_type', 'knowhow')
            ->whereIn('action', self::SETTLED_ACTIONS)
            ->where(fn ($q) => $q->where('subject_id', $knowhowId)->orWhere('inputs->candidate_id', (string) $knowhowId))
            ->get(['subject_id', 'inputs'])
            ->map(fn (DecisionTrace $t) => (int) $t->subject_id === $knowhowId ? (int) ($t->inputs['candidate_id'] ?? 0) : (int) $t->subject_id)
            ->unique()->values()->all();
    }

    /**
     * Similar know-how from other videos (above the similarity floor), then every
     * know-how of the same video regardless of similarity: within one video, ideas
     * that build on each other often read differently (D-0027).
     *
     * @return Collection<int, Knowhow> with ->similarity and ->same_source
     */
    private function candidates(Knowhow $knowhow): Collection
    {
        $base = fn () => Knowhow::query()
            ->with('source:id,title,video_id')
            ->whereKeyNot($knowhow->id)
            ->where('status', 'active')
            ->whereNotNull('embedding')
            ->select('*')
            ->selectVectorDistance('embedding', $knowhow->embedding, 'distance');

        $others = $base()
            ->where('source_id', '!=', $knowhow->source_id)
            ->whereVectorSimilarTo('embedding', $knowhow->embedding, (float) config('ctg.candidate_min_similarity'))
            ->limit(self::CANDIDATES)
            ->get();

        $siblings = $base()
            ->where('source_id', $knowhow->source_id)
            ->orderBy('distance')
            ->limit(self::SAME_SOURCE_CANDIDATES)
            ->get();

        return $others->concat($siblings)->each(function (Knowhow $c) use ($knowhow) {
            $c->similarity = round(1 - (float) $c->distance, 3);
            $c->same_source = $c->source_id === $knowhow->source_id;
        });
    }

    private function buildPrompt(Knowhow $knowhow, Collection $candidates, Collection $found, PrecedentFinder $precedents): string
    {
        $parts = [
            '## 新しいノウハウ',
            "タイトル: {$knowhow->title}",
            "本文: {$knowhow->body}",
            "出典: {$this->source->title}",
            '',
            '## 候補ノウハウ',
        ];

        foreach ($candidates as $c) {
            $origin = $c->same_source ? '同じ出典' : '別の出典';
            $parts[] = sprintf("- ID %d（%s・類似度 %.2f）出典: %s\n  タイトル: %s\n  本文: %s", $c->id, $origin, $c->similarity, $c->source?->title, $c->title, Str::limit($c->body, self::BODY_CHARS));
        }

        $parts[] = '';
        $parts[] = '## 人間の前例';
        $parts[] = $found->isEmpty() ? '（該当なし）' : $found->map(fn ($p) => $precedents->format($p))->implode("\n\n");

        return implode("\n", $parts);
    }

    /**
     * @param  list<string>  $relations  every usable vocabulary key; misused keys are judged by PolicyGate
     * @param  Collection<int, DecisionTrace>  $found
     */
    private function apply(Knowhow $knowhow, Knowhow $candidate, array $judgement, array $relations, Collection $found, string $model, PolicyGate $gate, PrecedentFinder $precedents, DecisionRecorder $recorder, EdgeWriter $edges, ReviewService $review): void
    {
        $relation = Str::of((string) ($judgement['relation'] ?? 'none'))->trim()->lower()->toString();

        // A key outside the usable vocabulary is treated as a proposal (§4.5 step 6).
        if ($relation !== 'none' && ! str_starts_with($relation, 'other:') && ! in_array($relation, $relations, true)) {
            $relation = "other:{$relation}";
        }

        $confidence = max(0.0, min(1.0, (float) ($judgement['confidence'] ?? 0)));
        $usedIds = array_values(array_map('intval', $judgement['used_precedent_ids'] ?? []));
        $used = $found->whereIn('id', $usedIds);
        $conflict = (bool) ($judgement['conflicts_with_precedent'] ?? false) || $precedents->contradicts($used, $relation);

        // P-010 (D-0031): a re-ingest duplicate whose old version no human has touched may merge on its own.
        $reingest = $relation === 'duplicate_of' && ReingestPair::isReingest($knowhow, $candidate);
        [$old, $new] = $reingest ? ReingestPair::oldAndNew($knowhow, $candidate) : [null, null];
        $oldTouched = $reingest && ReingestPair::hasHumanTouch($old);

        $decision = $gate->decideLink($relation, $confidence, (float) $candidate->similarity, $conflict, $reingest && ! $oldTouched);

        $action = match (true) {
            $relation === 'duplicate_of' => 'knowhow.merge_proposal',
            str_starts_with($relation, 'other:') => 'relation.propose',
            default => 'knowhow.link',
        };

        $direction = ($judgement['direction'] ?? 'new_to_candidate') === 'candidate_to_new' && $relation !== 'duplicate_of'
            ? 'candidate_to_new' : 'new_to_candidate';

        // A re-ingest duplicate always merges the old version into the new one (D-0031).
        if ($reingest) {
            $direction = $old->is($knowhow) ? 'new_to_candidate' : 'candidate_to_new';
        }

        $trace = $recorder->record(
            action: $action,
            actorType: 'agent',
            actorId: KnowhowLinker::class,
            subject: $knowhow,
            rationale: trim(($judgement['rationale'] ?? '')."\n【適用】".$decision['reason']),
            outcome: $decision['outcome'],
            inputs: [
                'candidate_type' => 'knowhow',
                'candidate_id' => $candidate->id,
                'relation' => $relation,
                'direction' => $direction,
                'similarity' => $candidate->similarity,
                'same_source' => (bool) $candidate->same_source,
                ...($reingest ? ['reingest' => true, 'old_has_human_touch' => $oldTouched] : []),
                'used_precedent_ids' => $usedIds,
                'offered_precedent_ids' => $found->pluck('id')->all(),
                'conflicts_with_precedent' => $conflict,
                'pair_summary' => "「{$knowhow->title}」と「{$candidate->title}」",
            ],
            policyIds: $decision['policy_ids'],
            confidence: $confidence,
            model: $model,
            promptVersion: PromptLibrary::version(),
        );

        if (str_starts_with($relation, 'other:')) {
            $this->propose(Str::after($relation, 'other:'), $trace);
        }

        if ($decision['outcome'] === PolicyGate::APPLIED) {
            [$from, $to] = $direction === 'candidate_to_new' ? [$candidate, $knowhow] : [$knowhow, $candidate];
            $edges->write($from, $to, $relation, $trace, $confidence, ['similarity' => $candidate->similarity]);

            // Only P-010 applies a duplicate: merge the old version into the new one, as an approved review would.
            if ($relation === 'duplicate_of') {
                $review->merge($from, $to, $trace);
            }
        }
    }

    /** Register an AI-proposed relation for human adoption on /relations (emergent schema, §1). */
    private function propose(string $name, DecisionTrace $trace): void
    {
        $key = Str::of($name)->snake()->replaceMatches('/[^a-z0-9_]/', '')->limit(48, '')->toString();

        if ($key === '') {
            return;
        }

        RelationType::firstOrCreate(
            ['key' => $key],
            ['label_ja' => Str::limit($name, 100, ''), 'directed' => true, 'status' => 'proposed', 'proposed_by_trace_id' => $trace->id],
        );
    }
}
