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
use App\Services\ContextGraph\DecisionRecorder;
use App\Services\ContextGraph\EdgeWriter;
use App\Services\ContextGraph\Embedder;
use App\Services\ContextGraph\PolicyGate;
use App\Services\ContextGraph\PrecedentFinder;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Step 4: relate each new know-how to know-how from other videos (contextGraph.md §4.5).
 *
 *  1. candidates by vector similarity (other sources, active only)
 *  2. similar human precedents
 *  3. KnowhowLinker judges every candidate
 *  4. PolicyGate decides applied / needs_review / skipped (P-002 – P-005)
 *  5. one decision trace per judgement; edges only for "applied"
 */
class LinkKnowhowsJob implements ShouldQueue
{
    use Dispatchable, IngestStep, InteractsWithQueue, Queueable, SerializesModels;

    private const CANDIDATES = 8;

    private const PRECEDENTS = 5;

    private const BODY_CHARS = 400; // ≈ 4k tokens for 8 candidates (§6)

    public function __construct(public Source $source) {}

    public function handle(Embedder $embedder, PrecedentFinder $precedents, PolicyGate $gate, DecisionRecorder $recorder, EdgeWriter $edges): void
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
        $linkActions = ['knowhow.link', 'knowhow.merge_proposal', 'relation.propose'];

        $knowhows = Knowhow::query()
            ->where('source_id', $source->id)
            ->where('status', 'active')
            ->whereNotNull('embedding')
            ->get();

        foreach ($knowhows as $knowhow) {
            // Idempotent on retry: a know-how that already has link decisions is done.
            $alreadyLinked = DecisionTrace::query()
                ->where('subject_type', 'knowhow')->where('subject_id', $knowhow->id)
                ->whereIn('action', $linkActions)->exists();

            if ($alreadyLinked) {
                continue;
            }

            $candidates = $this->candidates($knowhow);

            if ($candidates->isEmpty()) {
                continue; // nothing to judge, no AI call, no decision
            }

            $found = $precedents->find($knowhow->embedding, limit: self::PRECEDENTS);
            $model = (string) config('ctg.summary_model');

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

                DB::transaction(fn () => $this->apply($knowhow, $candidate, $judgement, $allRelations, $found, $usedModel, $gate, $precedents, $recorder, $edges));
            }
        }

        $source->update(['status' => 'done', 'error' => null]);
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

    /** @return Collection<int, Knowhow> with ->similarity */
    private function candidates(Knowhow $knowhow): Collection
    {
        return Knowhow::query()
            ->with('source:id,title,video_id')
            ->where('source_id', '!=', $knowhow->source_id)
            ->where('status', 'active')
            ->whereNotNull('embedding')
            ->select('*')
            ->selectVectorDistance('embedding', $knowhow->embedding, 'distance')
            ->whereVectorSimilarTo('embedding', $knowhow->embedding, (float) config('ctg.candidate_min_similarity'))
            ->limit(self::CANDIDATES)
            ->get()
            ->each(fn (Knowhow $c) => $c->similarity = round(1 - (float) $c->distance, 3));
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
            $parts[] = sprintf("- ID %d（類似度 %.2f）出典: %s\n  タイトル: %s\n  本文: %s", $c->id, $c->similarity, $c->source?->title, $c->title, Str::limit($c->body, self::BODY_CHARS));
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
    private function apply(Knowhow $knowhow, Knowhow $candidate, array $judgement, array $relations, Collection $found, string $model, PolicyGate $gate, PrecedentFinder $precedents, DecisionRecorder $recorder, EdgeWriter $edges): void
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

        $decision = $gate->decideLink($relation, $confidence, (float) $candidate->similarity, $conflict);

        $action = match (true) {
            $relation === 'duplicate_of' => 'knowhow.merge_proposal',
            str_starts_with($relation, 'other:') => 'relation.propose',
            default => 'knowhow.link',
        };

        $direction = ($judgement['direction'] ?? 'new_to_candidate') === 'candidate_to_new' && $relation !== 'duplicate_of'
            ? 'candidate_to_new' : 'new_to_candidate';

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
