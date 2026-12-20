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

            $correction = $this->recordRuling($aiTrace, $user, $verdict, $reason, $final, ['corrects_trace_id' => $ruling->id]);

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
            inputs: [
                'relation' => $final,
                'original_relation' => $original,
                'candidate_type' => $inputs['candidate_type'] ?? 'knowhow',
                'candidate_id' => $inputs['candidate_id'] ?? null,
                'direction' => $inputs['direction'] ?? 'new_to_candidate',
                'similarity' => $inputs['similarity'] ?? null,
                'pair_summary' => $inputs['pair_summary'] ?? null,
            ] + $extraInputs,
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

        $candidateToNew = ($aiTrace->inputs['direction'] ?? '') === 'candidate_to_new' && $relation !== 'duplicate_of';
        [$from, $to] = $candidateToNew ? [$candidate, $subject] : [$subject, $candidate];

        $this->edges->write($from, $to, $relation, $ruling, 1.0, ['similarity' => $aiTrace->inputs['similarity'] ?? null]);

        if ($relation === 'duplicate_of') {
            $this->merge($from, $to, $ruling);
        }
    }

    /**
     * Merge $duplicate into $target: mark it merged and move its active edges (§4.6).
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
            rationale: "人間の裁定（#{$ruling->id}）により、ノウハウ #{$duplicate->id} を #{$target->id} に統合し、統合元のエッジ {$edges->count()} 本を統合先へ付け替えた。",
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
