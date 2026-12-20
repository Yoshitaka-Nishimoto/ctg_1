<?php

namespace App\Services\ContextGraph;

use App\Models\DecisionTrace;
use App\Models\RelationType;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Human adoption of AI-proposed relation types (emergent schema, contextGraph.md §1, §3.2).
 * The decision is a review trace whose parent is the relation.propose trace.
 */
class RelationVocabulary
{
    public function __construct(private readonly DecisionRecorder $recorder) {}

    public function decide(RelationType $type, User $user, bool $accept, string $reason, ?string $labelJa = null, ?bool $directed = null): DecisionTrace
    {
        $reason = trim($reason);

        if ($type->status !== 'proposed') {
            throw new DomainException('この関係は提案中ではありません。');
        }
        if (mb_strlen($reason) < ReviewService::MIN_REASON_CHARS) {
            throw new DomainException('理由は '.ReviewService::MIN_REASON_CHARS.' 字以上で入力してください。');
        }

        return DB::transaction(function () use ($type, $user, $accept, $reason, $labelJa, $directed) {
            $trace = $this->recorder->record(
                action: $accept ? 'review.approve' : 'review.reject',
                actorType: 'human',
                actorId: (string) $user->id,
                subject: null, // relation_types has a string key and is not in the morph map
                rationale: $reason,
                outcome: $accept ? 'approved' : 'rejected',
                inputs: ['relation_type' => $type->key, 'label_ja' => $labelJa ?: $type->label_ja, 'directed' => $directed ?? $type->directed, 'decision' => 'vocabulary'],
                parent: $type->proposedByTrace,
                // Vocabulary rulings are not link precedents: keep them out of the linker prompt.
                isPrecedent: false,
            );

            $type->update([
                'status' => $accept ? 'accepted' : 'rejected',
                'label_ja' => $labelJa ?: $type->label_ja,
                'directed' => $directed ?? $type->directed,
            ]);

            return $trace;
        });
    }
}
