<?php

namespace App\Services\ContextGraph;

/**
 * Decides what may be applied automatically (contextGraph.md §5, P-002 – P-005).
 * Pure: no I/O, so every rule is unit-testable.
 */
class PolicyGate
{
    public const APPLIED = 'applied';

    public const NEEDS_REVIEW = 'needs_review';

    public const SKIPPED = 'skipped';

    /** P-004: relations that may be applied automatically above auto_link_confidence. */
    public const AUTO_RELATIONS = ['supports', 'extends', 'prerequisite_of', 'example_of'];

    /**
     * Core relations that make sense between two know-hows (D-0020). Accepted (human-adopted)
     * relations are also allowed, since they were proposed from know-how pairs.
     */
    public const KNOWHOW_PAIR_RELATIONS = ['supports', 'extends', 'prerequisite_of', 'contradicts', 'duplicate_of'];

    /** Core relations whose endpoints are not two know-hows (contextGraph.md §3.2). */
    public const NOT_FOR_KNOWHOW_PAIRS = ['extracted_from', 'summarized_as', 'mentions', 'related_to', 'example_of'];

    public function __construct(
        private readonly ?float $dupReviewThreshold = null,
        private readonly ?float $autoLinkConfidence = null,
    ) {}

    /**
     * @param  string  $relation  vocabulary key, "none", or "other:<name>"
     * @param  float  $confidence  AI confidence for this verdict (0–1)
     * @param  float  $similarity  cosine similarity of the two know-hows (0–1)
     * @param  bool  $conflictsWithPrecedent  a similar human precedent reached a different conclusion
     * @return array{outcome: string, policy_ids: list<string>, reason: string}
     */
    public function decideLink(string $relation, float $confidence, float $similarity, bool $conflictsWithPrecedent = false): array
    {
        $dupThreshold = $this->dupReviewThreshold ?? (float) config('ctg.dup_review_threshold');
        $autoConfidence = $this->autoLinkConfidence ?? (float) config('ctg.auto_link_confidence');

        // A vocabulary key meant for other node types (e.g. related_to is concept ↔ concept) is
        // not a know-how link, whatever the confidence or precedents say (D-0020).
        if (in_array($relation, self::NOT_FOR_KNOWHOW_PAIRS, true)) {
            return $this->result(self::SKIPPED, [], "関係 [{$relation}] はノウハウどうしの関係ではないため、エッジを作らず見送る（D-0020）。");
        }

        // P-005 overrides everything else: disagreement with a human precedent always goes to a human.
        // This includes "none": a human who linked a pair the AI let go is the precedent (D-0028).
        if ($conflictsWithPrecedent) {
            return $this->result(self::NEEDS_REVIEW, ['P-005'], '類似する人間の前例と結論が異なるため、確信度にかかわらずレビューに回す。');
        }

        if ($relation === 'none') {
            return $this->result(self::SKIPPED, [], '関係なしと判定したため、エッジを作らない。');
        }

        if (str_starts_with($relation, 'other:')) {
            return $this->result(self::NEEDS_REVIEW, [], '語彙にない関係の提案のため、エッジを作らずレビューに回す（§4.5 手順 6）。');
        }

        if ($relation === 'duplicate_of') {
            return $similarity >= $dupThreshold
                ? $this->result(self::NEEDS_REVIEW, ['P-002'], sprintf('重複判定は自動適用しない。類似度 %.2f ≥ %.2f のためレビューに回す。', $similarity, $dupThreshold))
                : $this->result(self::SKIPPED, ['P-002'], sprintf('重複判定だが類似度 %.2f < %.2f のため、重複とはみなさない。', $similarity, $dupThreshold));
        }

        if ($relation === 'contradicts') {
            return $this->result(self::NEEDS_REVIEW, ['P-003'], '矛盾の判定は誤りの影響が大きいため、自動適用せずレビューに回す。');
        }

        if (in_array($relation, self::AUTO_RELATIONS, true)) {
            return $confidence >= $autoConfidence
                ? $this->result(self::APPLIED, ['P-004'], sprintf('確信度 %.2f ≥ %.2f のため自動適用する。', $confidence, $autoConfidence))
                : $this->result(self::NEEDS_REVIEW, ['P-004'], sprintf('確信度 %.2f < %.2f のためレビューに回す。', $confidence, $autoConfidence));
        }

        // Accepted vocabulary outside P-004, or relations not meant for know-how pairs.
        return $this->result(self::NEEDS_REVIEW, [], "関係 [{$relation}] は自動適用の対象外のため、レビューに回す。");
    }

    /** @return array{outcome: string, policy_ids: list<string>, reason: string} */
    private function result(string $outcome, array $policyIds, string $reason): array
    {
        return ['outcome' => $outcome, 'policy_ids' => $policyIds, 'reason' => $reason];
    }
}
