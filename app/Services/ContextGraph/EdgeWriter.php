<?php

namespace App\Services\ContextGraph;

use App\Models\DecisionTrace;
use App\Models\GraphEdge;
use App\Models\RelationType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Writes graph edges (contextGraph.md §3.2).
 *
 * - Undirected relations are normalized so that (from_type:from_id) < (to_type:to_id),
 *   so A–B and B–A are the same row.
 * - The unique key makes writes idempotent: an existing edge is returned, a retracted
 *   one is re-activated under the new decision.
 * - Every edge points at the decision trace that created it.
 */
class EdgeWriter
{
    /** @var array<string, RelationType> */
    private array $relations = [];

    /**
     * @param  array<string, mixed>  $evidence
     */
    public function write(Model $from, Model $to, string $relation, DecisionTrace $trace, float $weight = 1.0, array $evidence = []): GraphEdge
    {
        $type = $this->relation($relation);

        [$from, $to] = $type->directed ? [$from, $to] : $this->normalize($from, $to);

        $key = [
            'from_type' => $from->getMorphClass(),
            'from_id' => $from->getKey(),
            'to_type' => $to->getMorphClass(),
            'to_id' => $to->getKey(),
            'relation' => $relation,
        ];

        if ($key['from_type'] === $key['to_type'] && $key['from_id'] === $key['to_id']) {
            throw new InvalidArgumentException('An edge cannot connect a node to itself.');
        }

        return DB::transaction(function () use ($key, $trace, $weight, $evidence, $type) {
            $edge = GraphEdge::query()->where($key)->lockForUpdate()->first();

            if ($edge === null) {
                $edge = GraphEdge::create($key + [
                    'weight' => $weight,
                    'evidence' => $evidence,
                    'decision_trace_id' => $trace->getKey(),
                    'status' => 'active',
                ]);
                $type->increment('usage_count');
            } elseif ($edge->status !== 'active') {
                $edge->update([
                    'status' => 'active',
                    'weight' => $weight,
                    'evidence' => $evidence,
                    'decision_trace_id' => $trace->getKey(),
                ]);
            }

            return $edge;
        });
    }

    /** Mark an edge as retracted (rows are never deleted, so the history stays visible). */
    public function retract(GraphEdge $edge, DecisionTrace $trace): GraphEdge
    {
        $edge->update(['status' => 'retracted', 'decision_trace_id' => $trace->getKey()]);

        return $edge;
    }

    /**
     * Order two nodes canonically for undirected relations.
     *
     * @return array{0: Model, 1: Model}
     */
    public function normalize(Model $a, Model $b): array
    {
        $ka = [$a->getMorphClass(), (int) $a->getKey()];
        $kb = [$b->getMorphClass(), (int) $b->getKey()];

        return $ka <= $kb ? [$a, $b] : [$b, $a];
    }

    private function relation(string $key): RelationType
    {
        $type = $this->relations[$key] ??= RelationType::find($key)
            ?? throw new InvalidArgumentException("Unknown relation [{$key}].");

        if (! $type->isUsable()) {
            throw new InvalidArgumentException("Relation [{$key}] is {$type->status} and cannot be used for edges yet.");
        }

        return $type;
    }
}
