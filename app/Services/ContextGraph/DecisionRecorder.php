<?php

namespace App\Services\ContextGraph;

use App\Models\DecisionTrace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The only write path to decision_traces (contextGraph.md §3.3, D-0002).
 *
 * Every AI or job decision calls record() at the moment it is made, with the
 * context it used (inputs), the policies applied and the rationale.
 */
class DecisionRecorder
{
    public function __construct(private readonly Embedder $embedder) {}

    /**
     * @param  string  $action  e.g. knowhow.link (see §3.3)
     * @param  string  $actorType  agent | job | human | system
     * @param  array<string, mixed>  $inputs
     * @param  list<string>  $policyIds
     * @param  string|null  $embeddingText  extra subject text embedded with the rationale (precedent search)
     */
    public function record(
        string $action,
        string $actorType,
        ?string $actorId,
        ?Model $subject,
        string $rationale,
        string $outcome,
        array $inputs = [],
        array $policyIds = [],
        ?float $confidence = null,
        ?string $model = null,
        ?string $promptVersion = null,
        ?DecisionTrace $parent = null,
        ?bool $isPrecedent = null,
        ?string $embeddingText = null,
    ): DecisionTrace {
        $isPrecedent ??= $actorType === 'human'; // human rulings are precedents by default (§1)

        return DecisionTrace::create([
            'action' => $action,
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'subject_type' => $subject?->getMorphClass(),
            'subject_id' => $subject?->getKey(),
            'inputs' => $inputs,
            'policy_ids' => array_values(array_unique($policyIds)),
            'rationale' => $rationale,
            'outcome' => $outcome,
            'confidence' => $confidence,
            'model' => $model,
            'prompt_version' => $promptVersion,
            'parent_trace_id' => $parent?->getKey(),
            'is_precedent' => $isPrecedent,
            // Only precedents are searched by similarity (§4.5 step 2), so only they are embedded now.
            // Others can be filled later with `ctg:reembed --table=decision_traces --missing`.
            'embedding' => $isPrecedent ? $this->embedSafely(trim(($embeddingText ? $embeddingText."\n" : '').$rationale)) : null,
        ]);
    }

    /** A failed embedding must not lose the decision itself (D-0017). */
    private function embedSafely(string $text): ?array
    {
        try {
            return $this->embedder->embed($text);
        } catch (Throwable $e) {
            Log::warning('Decision trace embedding failed; stored without embedding.', ['error' => $e->getMessage()]);

            return null;
        }
    }
}
