<?php

namespace App\Services\ContextGraph;

use App\Models\DecisionTrace;
use App\Models\GraphEdge;
use App\Models\Knowhow;

/**
 * Tells a "duplicate" between the old and new version of a re-ingested video (P-008)
 * from other duplicates (D-0030, D-0031).
 */
class ReingestPair
{
    /** Seconds between two know-hows' creation beyond which they came from different extractions. */
    public const SEPARATE_EXTRACTION_SECONDS = 60;

    /** Same video, different extractions: the old and new version after a re-ingest. */
    public static function isReingest(Knowhow $a, Knowhow $b): bool
    {
        return $a->source_id === $b->source_id
            && $a->created_at && $b->created_at
            && abs($a->created_at->diffInSeconds($b->created_at)) >= self::SEPARATE_EXTRACTION_SECONDS;
    }

    /** @return array{0: Knowhow, 1: Knowhow} [older, newer] */
    public static function oldAndNew(Knowhow $a, Knowhow $b): array
    {
        return $a->created_at->lte($b->created_at) ? [$a, $b] : [$b, $a];
    }

    /**
     * Whether a human has had a hand in this know-how: any human trace about it (rulings,
     * links added or retracted), or an active edge not made by the AI alone (a human
     * ruling, or a merge that moved such an edge here). Such know-how is never merged
     * without a human (D-0031).
     */
    public static function hasHumanTouch(Knowhow $knowhow): bool
    {
        $id = $knowhow->id;

        $humanTrace = DecisionTrace::query()
            ->where('actor_type', 'human')
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('subject_type', 'knowhow')->where('subject_id', $id))
                ->orWhere('inputs->candidate_id', (string) $id))
            ->exists();

        if ($humanTrace) {
            return true;
        }

        return GraphEdge::query()->active()
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('from_type', 'knowhow')->where('from_id', $id))
                ->orWhere(fn ($q) => $q->where('to_type', 'knowhow')->where('to_id', $id)))
            ->whereHas('decisionTrace', fn ($q) => $q->where('actor_type', '!=', 'agent'))
            ->exists();
    }
}
