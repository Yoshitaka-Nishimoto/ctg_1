<?php

namespace App\Services\ContextGraph;

use App\Models\DecisionTrace;
use Illuminate\Support\Collection;

/**
 * Finds human precedents similar to the decision at hand (contextGraph.md §4.5 step 2)
 * and formats them for prompts (§6).
 */
class PrecedentFinder
{
    /** Actions whose precedents are relevant to link decisions. */
    public const LINK_ACTIONS = ['knowhow.link', 'knowhow.merge_proposal', 'review.approve', 'review.reject', 'review.edit', 'review.add_link'];

    /**
     * @param  list<float>  $vector
     * @param  list<string>  $actions
     * @return Collection<int, DecisionTrace> ordered by similarity, with ->similarity set
     */
    public function find(array $vector, array $actions = self::LINK_ACTIONS, int $limit = 5, float $minSimilarity = 0.5): Collection
    {
        return DecisionTrace::query()
            ->precedents()
            ->whereIn('action', $actions)
            ->whereNotNull('embedding')
            // A ruling corrected by a later ruling on the same AI decision is no longer a precedent (D-0022).
            ->whereNotExists(fn ($q) => $q->from('decision_traces as newer')
                ->whereColumn('newer.parent_trace_id', 'decision_traces.parent_trace_id')
                ->where('newer.actor_type', 'human')
                ->whereColumn('newer.id', '>', 'decision_traces.id'))
            // A link a human added and later took back is no longer a precedent (D-0028).
            ->whereDoesntHave('children', fn ($q) => $q->where('action', 'review.retract_link'))
            ->select('*')
            ->selectVectorDistance('embedding', $vector, 'distance')
            ->whereVectorSimilarTo('embedding', $vector, $minSimilarity)
            ->with('parent')
            ->limit($limit)
            ->get()
            ->each(fn (DecisionTrace $t) => $t->similarity = round(1 - (float) $t->distance, 3));
    }

    /**
     * §6 format, e.g.
     *   [前例 #123] 2026-12-20 人間が「却下」: AIは duplicate_of と判断(0.91)。
     *   理由: 「…」
     */
    public function format(DecisionTrace $precedent): string
    {
        $verdict = match ($precedent->action) {
            'review.approve' => '承認',
            'review.reject' => '却下',
            'review.edit' => ($precedent->inputs['manual'] ?? false) ? 'AI の見落としとして関係を追加' : '関係を変更して承認',
            'review.add_link' => '関係を追加',
            default => $precedent->outcome,
        };

        $ai = $precedent->parent;
        $aiPart = $ai
            ? sprintf('AIは %s と判断(%.2f)。', $ai->inputs['relation'] ?? $ai->action, (float) $ai->confidence)
            : '';
        $edited = match (true) {
            ! isset($precedent->inputs['relation']) => '',
            $precedent->action === 'review.edit' => "人間は {$precedent->inputs['relation']} に変更。",
            $precedent->action === 'review.add_link' => "人間が {$precedent->inputs['relation']} で結んだ。",
            default => '',
        };
        $pair = isset($precedent->inputs['pair_summary']) ? "\n対象: {$precedent->inputs['pair_summary']}" : '';

        return sprintf(
            "[前例 #%d] %s 人間が「%s」: %s%s\n理由: 「%s」%s",
            $precedent->id,
            $precedent->created_at?->format('Y-m-d'),
            $verdict,
            $aiPart,
            $edited,
            $precedent->rationale,
            $pair,
        );
    }

    /**
     * P-005 helper: does a human precedent reject (or change) the relation the AI now proposes?
     * Deterministic part of the conflict check; the linker also reports conflicts it notices.
     *
     * @param  Collection<int, DecisionTrace>  $precedents  only those the AI said it used
     */
    public function contradicts(Collection $precedents, string $relation): bool
    {
        return $precedents->contains(function (DecisionTrace $p) use ($relation) {
            $aiRelation = $p->parent?->inputs['relation'] ?? null;

            return $aiRelation === $relation && in_array($p->action, ['review.reject', 'review.edit'], true);
        });
    }
}
