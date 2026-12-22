<?php

namespace App\Services\ContextGraph;

use App\Models\DecisionTrace;
use App\Models\GraphEdge;
use App\Models\Knowhow;
use App\Models\RelationType;
use App\Models\User;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Human rulings on AI decisions (contextGraph.md §4.6).
 *
 * A ruling is a new trace (actor_type=human, parent_trace_id=AI trace, is_precedent=true).
 * Approving creates the edge; approving duplicate_of merges the know-how and moves its
 * edges to the merge target, recorded as its own trace (knowhow.merge, D-0019).
 */
class ReviewService
{
    public const MIN_REASON_CHARS = 20;

    public const VERDICTS = ['approve', 'reject', 'edit'];

    public function __construct(
        private readonly DecisionRecorder $recorder,
        private readonly EdgeWriter $edges,
    ) {}

    /** AI decisions waiting for a human, oldest first. */
    public function pending(): Builder
    {
        return DecisionTrace::query()
            ->where('outcome', 'needs_review')
            ->where('actor_type', '!=', 'human')
            ->whereDoesntHave('children', fn ($q) => $q->where('actor_type', 'human'))
            ->orderBy('id');
    }

    /**
     * @param  string  $verdict  approve | reject | edit
     * @param  string|null  $relation  new relation key, required for "edit"
     */
    public function rule(DecisionTrace $aiTrace, User $user, string $verdict, string $reason, ?string $relation = null): DecisionTrace
    {
        [$reason, $final] = $this->validateRuling($aiTrace, $verdict, $reason, $relation);

        if ($aiTrace->outcome !== 'needs_review') {
            throw new DomainException('この判断はレビュー待ちではありません。');
        }

        return DB::transaction(function () use ($aiTrace, $user, $verdict, $reason, $final) {
            // Lock the AI trace row so two reviewers cannot rule on it twice.
            DecisionTrace::query()->whereKey($aiTrace->id)->lockForUpdate()->first();

            if ($aiTrace->children()->where('actor_type', 'human')->exists()) {
                throw new DomainException('この判断はすでに裁定済みです。修正する場合は「裁定済み」の一覧から修正してください。');
            }

            $ruling = $this->recordRuling($aiTrace, $user, $verdict, $reason, $final);

            if ($verdict !== 'reject') {
                $this->applyEdge($aiTrace, $ruling, $final);
            }

            return $ruling;
        });
    }

    /**
     * Correct an earlier human ruling (D-0022). Traces are append-only, so the correction
     * is a new ruling on the same AI decision (inputs.corrects_trace_id = the old ruling);
     * the latest ruling is the effective one. Edges made by the old ruling are retracted
     * and the new verdict is applied.
     */
    public function correct(DecisionTrace $ruling, User $user, string $verdict, string $reason, ?string $relation = null): DecisionTrace
    {
        if ($ruling->actor_type !== 'human' || ! str_starts_with($ruling->action, 'review.') || ! $ruling->parent_trace_id) {
            throw new DomainException('修正できるのは、レビュー画面での人間の裁定だけです。');
        }
        if (($ruling->inputs['decision'] ?? null) === 'vocabulary') {
            throw new DomainException('関係語彙の採用・却下はこの画面では修正できません。');
        }
        if ($ruling->outcome !== 'rejected' && ($ruling->inputs['relation'] ?? null) === 'duplicate_of') {
            throw new DomainException('重複として統合した裁定は修正できません（統合の取り消しは未対応です）。');
        }

        $aiTrace = $ruling->parent;
        [$reason, $final] = $this->validateRuling($aiTrace, $verdict, $reason, $relation);

        return DB::transaction(function () use ($ruling, $aiTrace, $user, $verdict, $reason, $final) {
            DecisionTrace::query()->whereKey($aiTrace->id)->lockForUpdate()->first();

            $latestId = $aiTrace->children()->where('actor_type', 'human')->max('id');
            if ((int) $latestId !== (int) $ruling->id) {
                throw new DomainException('この裁定には、より新しい裁定があります。最新の裁定を修正してください。');
            }

            // Keep the direction the corrected ruling used (a ruling added on the know-how page may
            // differ from the AI's, D-0028).
            $carry = array_intersect_key($ruling->inputs ?? [], array_flip(['direction', 'manual']));
            $correction = $this->recordRuling($aiTrace, $user, $verdict, $reason, $final, ['corrects_trace_id' => $ruling->id] + $carry);

            foreach (GraphEdge::query()->active()->where('decision_trace_id', $ruling->id)->get() as $edge) {
                $this->edges->retract($edge, $correction);
            }

            if ($verdict !== 'reject') {
                $this->applyEdge($aiTrace, $correction, $final);
            }

            return $correction;
        });
    }

    /**
     * A human links two know-hows from the know-how page (D-0028): a relation the AI missed.
     *
     * - The AI judged the pair and let it go (skipped, e.g. "none"): recorded as a ruling on that
     *   decision (review.edit), so it is listed and correctable on /review like any ruling.
     * - The AI never judged the pair (or applied another relation): recorded as review.add_link.
     * Both are precedents for later AI decisions.
     *
     * @param  bool  $fromSubject  true: $subject → $target, false: $target → $subject (ignored when undirected)
     */
    public function addLink(Knowhow $subject, Knowhow $target, string $relation, bool $fromSubject, string $reason, User $user): DecisionTrace
    {
        $reason = trim($reason);

        if ($subject->is($target)) {
            throw new DomainException('同じノウハウどうしは結べません。');
        }
        if ($subject->status !== 'active' || $target->status !== 'active') {
            throw new DomainException('統合・却下されたノウハウには関係を追加できません。');
        }
        if (mb_strlen($reason) < self::MIN_REASON_CHARS) {
            throw new DomainException('理由は '.self::MIN_REASON_CHARS.' 字以上で入力してください。');
        }
        if ($relation === 'duplicate_of') {
            throw new DomainException('「重複」はここでは追加できません（統合は、AI の提案をレビュー画面で承認して行います）。');
        }
        if (in_array($relation, PolicyGate::NOT_FOR_KNOWHOW_PAIRS, true)) {
            throw new DomainException("関係「{$relation}」はノウハウどうしの関係ではありません。");
        }
        $relation = $this->usableRelation($relation);

        if ($this->activeEdgeBetween($subject, $target, $relation)) {
            throw new DomainException('この 2 つのノウハウには、すでに同じ関係のエッジがあります。');
        }

        return DB::transaction(function () use ($subject, $target, $relation, $fromSubject, $reason, $user) {
            $aiTrace = $this->aiTraceForPair($subject, $target);

            if ($aiTrace) {
                DecisionTrace::query()->whereKey($aiTrace->id)->lockForUpdate()->first();

                if ($existing = $aiTrace->children()->where('actor_type', 'human')->latest('id')->first()) {
                    throw new DomainException("この組には裁定 #{$existing->id} があります。レビュー画面の「裁定済み」から修正してください。");
                }
                if ($aiTrace->outcome === 'needs_review') {
                    throw new DomainException("この組は AI の判断 #{$aiTrace->id} がレビュー待ちです。レビュー画面で裁定してください。");
                }
            }

            [$from, $to] = $fromSubject ? [$subject, $target] : [$target, $subject];

            if ($aiTrace && $aiTrace->outcome === 'skipped') {
                $direction = $from->is($aiTrace->subject) ? 'new_to_candidate' : 'candidate_to_new';
                $ruling = $this->recordRuling($aiTrace, $user, 'edit', $reason, $relation, ['direction' => $direction, 'manual' => true]);
                $this->applyEdge($aiTrace, $ruling, $relation);

                return $ruling;
            }

            $pair = "「{$subject->title}」と「{$target->title}」";
            $trace = $this->recorder->record(
                action: 'review.add_link',
                actorType: 'human',
                actorId: (string) $user->id,
                subject: $subject,
                rationale: $reason,
                outcome: 'applied',
                inputs: [
                    'relation' => $relation,
                    'candidate_type' => 'knowhow',
                    'candidate_id' => $target->id,
                    'direction' => $fromSubject ? 'new_to_candidate' : 'candidate_to_new',
                    'same_source' => $subject->source_id === $target->source_id,
                    'pair_summary' => $pair,
                    'related_trace_id' => $aiTrace?->id,
                ],
                isPrecedent: true,
                embeddingText: "{$pair} 人間が関係を追加: {$relation}",
            );

            $this->edges->write($from, $to, $relation, $trace, 1.0);

            return $trace;
        });
    }

    /**
     * Undo a link a human added with addLink() when the AI had never judged the pair (review.add_link).
     * Rulings on AI decisions are corrected on /review instead. The undone link stops being a precedent.
     */
    public function retractManualLink(GraphEdge $edge, User $user, string $reason): DecisionTrace
    {
        $reason = trim($reason);
        $added = $edge->decisionTrace;

        if ($edge->status !== 'active' || $added?->action !== 'review.add_link') {
            throw new DomainException('取り消せるのは、この画面で人間が追加した関係だけです（レビューの裁定はレビュー画面で修正します）。');
        }
        if (mb_strlen($reason) < self::MIN_REASON_CHARS) {
            throw new DomainException('理由は '.self::MIN_REASON_CHARS.' 字以上で入力してください。');
        }

        return DB::transaction(function () use ($edge, $added, $user, $reason) {
            $trace = $this->recorder->record(
                action: 'review.retract_link',
                actorType: 'human',
                actorId: (string) $user->id,
                subject: $added->subject,
                rationale: $reason,
                outcome: 'rejected',
                inputs: array_intersect_key($added->inputs ?? [], array_flip(['relation', 'candidate_type', 'candidate_id', 'direction', 'pair_summary'])) + ['edge_id' => $edge->id],
                parent: $added,
                isPrecedent: false,
            );

            $this->edges->retract($edge, $trace);

            return $trace;
        });
    }

    /** The latest AI link decision on this pair, whichever know-how was the subject. */
    public function aiTraceForPair(Knowhow $a, Knowhow $b): ?DecisionTrace
    {
        return DecisionTrace::query()
            ->where('subject_type', 'knowhow')
            ->where('actor_type', '!=', 'human')
            ->whereIn('action', \App\Jobs\Ingest\LinkKnowhowsJob::LINK_ACTIONS)
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('subject_id', $a->id)->where('inputs->candidate_id', (string) $b->id))
                ->orWhere(fn ($q) => $q->where('subject_id', $b->id)->where('inputs->candidate_id', (string) $a->id)))
            ->latest('id')
            ->first();
    }

    private function activeEdgeBetween(Knowhow $a, Knowhow $b, string $relation): bool
    {
        return GraphEdge::query()->active()->where('relation', $relation)
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('from_type', 'knowhow')->where('from_id', $a->id)->where('to_type', 'knowhow')->where('to_id', $b->id))
                ->orWhere(fn ($q) => $q->where('from_type', 'knowhow')->where('from_id', $b->id)->where('to_type', 'knowhow')->where('to_id', $a->id)))
            ->exists();
    }

    /**
     * Rulings currently in effect: the latest human ruling on each AI decision.
     */
    public function effectiveRulings(): Builder
    {
        return DecisionTrace::query()
            ->where('actor_type', 'human')
            ->where('action', 'like', 'review.%')
            ->whereNotNull('parent_trace_id')
            ->whereRaw("coalesce(inputs->>'decision', '') <> 'vocabulary'")
            ->whereNotExists(fn ($q) => $q->from('decision_traces as newer')
                ->whereColumn('newer.parent_trace_id', 'decision_traces.parent_trace_id')
                ->where('newer.actor_type', 'human')
                ->whereColumn('newer.id', '>', 'decision_traces.id'));
    }

    /** @return array{0: string, 1: string} trimmed reason and the relation to apply */
    private function validateRuling(?DecisionTrace $aiTrace, string $verdict, string $reason, ?string $relation): array
    {
        $reason = trim($reason);

        if (! $aiTrace) {
            throw new DomainException('元の判断が見つかりません。');
        }
        if (! in_array($verdict, self::VERDICTS, true)) {
            throw new DomainException("不明な裁定です: {$verdict}");
        }
        if (mb_strlen($reason) < self::MIN_REASON_CHARS) {
            throw new DomainException('理由は '.self::MIN_REASON_CHARS.' 字以上で入力してください。');
        }

        $original = (string) ($aiTrace->inputs['relation'] ?? '');
        $final = $verdict === 'edit' ? (string) $relation : $original;

        return [$reason, $verdict === 'reject' ? $original : $this->usableRelation($final)];
    }

    /** @param  array<string, mixed>  $extraInputs */
    private function recordRuling(DecisionTrace $aiTrace, User $user, string $verdict, string $reason, string $final, array $extraInputs = []): DecisionTrace
    {
        $inputs = $aiTrace->inputs ?? [];
        $original = (string) ($inputs['relation'] ?? '');

        return $this->recorder->record(
            action: "review.{$verdict}",
            actorType: 'human',
            actorId: (string) $user->id,
            subject: $aiTrace->subject,
            rationale: $reason,
            outcome: match ($verdict) {
                'approve' => 'approved',
                'reject' => 'rejected',
                'edit' => 'overridden',
            },
            // $extraInputs wins, so a ruling can carry its own direction (D-0028).
            inputs: array_merge([
                'relation' => $final,
                'original_relation' => $original,
                'candidate_type' => $inputs['candidate_type'] ?? 'knowhow',
                'candidate_id' => $inputs['candidate_id'] ?? null,
                'direction' => $inputs['direction'] ?? 'new_to_candidate',
                'similarity' => $inputs['similarity'] ?? null,
                'pair_summary' => $inputs['pair_summary'] ?? null,
            ], $extraInputs),
            policyIds: $aiTrace->policy_ids ?? [],
            parent: $aiTrace,
            isPrecedent: true,
            embeddingText: trim(($inputs['pair_summary'] ?? '')." AIの判断: {$original}"),
        );
    }

    private function applyEdge(DecisionTrace $aiTrace, DecisionTrace $ruling, string $relation): void
    {
        $subject = $aiTrace->subject;
        $candidate = Knowhow::find($aiTrace->inputs['candidate_id'] ?? null);

        if (! $subject instanceof Knowhow || ! $candidate) {
            throw new DomainException('対象のノウハウが見つかりません。');
        }

        $direction = $ruling->inputs['direction'] ?? $aiTrace->inputs['direction'] ?? '';
        $candidateToNew = $direction === 'candidate_to_new' && $relation !== 'duplicate_of';
        [$from, $to] = $candidateToNew ? [$candidate, $subject] : [$subject, $candidate];

        $this->edges->write($from, $to, $relation, $ruling, 1.0, ['similarity' => $aiTrace->inputs['similarity'] ?? null]);

        if ($relation === 'duplicate_of') {
            $this->merge($from, $to, $ruling);
        }
    }

    /**
     * Merge $duplicate into $target: mark it merged and move its active edges (§4.6).
     * $ruling is the human ruling, or the AI decision for a P-010 automatic merge (D-0031).
     */
    public function merge(Knowhow $duplicate, Knowhow $target, DecisionTrace $ruling): DecisionTrace
    {
        $moved = [];

        $edges = GraphEdge::query()->active()
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('from_type', 'knowhow')->where('from_id', $duplicate->id))
                ->orWhere(fn ($q) => $q->where('to_type', 'knowhow')->where('to_id', $duplicate->id)))
            ->where('relation', '!=', 'duplicate_of')
            ->get();

        $mergeTrace = $this->recorder->record(
            action: 'knowhow.merge',
            actorType: 'system',
            actorId: self::class,
            subject: $duplicate,
            rationale: ($ruling->actor_type === 'human' ? "人間の裁定（#{$ruling->id}）" : "AI の判断（#{$ruling->id}、P-010 の自動統合）")
                ."により、ノウハウ #{$duplicate->id} を #{$target->id} に統合し、統合元のエッジ {$edges->count()} 本を統合先へ付け替えた。",
            outcome: 'applied',
            inputs: ['duplicate_id' => $duplicate->id, 'target_id' => $target->id, 'edge_ids' => $edges->pluck('id')->all()],
            parent: $ruling,
            isPrecedent: false,
        );

        foreach ($edges as $edge) {
            $from = $edge->from_type === 'knowhow' && $edge->from_id === $duplicate->id ? $target : $edge->from;
            $to = $edge->to_type === 'knowhow' && $edge->to_id === $duplicate->id ? $target : $edge->to;

            $this->edges->retract($edge, $mergeTrace);

            if ($from && $to && ! ($from->is($to))) {
                $new = $this->edges->write($from, $to, $edge->relation, $mergeTrace, (float) $edge->weight, $edge->evidence ?? []);
                $moved[$edge->id] = $new->id;
            }
        }

        $duplicate->update(['status' => 'merged', 'merged_into_id' => $target->id]);

        return $mergeTrace;
    }

    /** Resolve "other:<name>" to an accepted vocabulary key, or fail with a message for the reviewer. */
    private function usableRelation(string $relation): string
    {
        if ($relation === '' || $relation === 'none') {
            throw new DomainException('関係を選んでください（関係なしにする場合は「却下」を選びます）。');
        }

        $key = str_starts_with($relation, 'other:')
            ? Str::of(Str::after($relation, 'other:'))->snake()->replaceMatches('/[^a-z0-9_]/', '')->limit(48, '')->toString()
            : $relation;

        $type = RelationType::find($key);

        if (! $type || ! $type->isUsable()) {
            throw new DomainException("関係「{$key}」はまだ語彙として採用されていません。/relations で採用するか、既存の関係に変更してください。");
        }

        return $key;
    }
}
