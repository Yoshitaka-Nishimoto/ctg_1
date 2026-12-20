<?php

namespace App\Services\ContextGraph;

use App\Models\GraphEdge;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Graph traversal over graph_edges with a recursive CTE (contextGraph.md §7, D-0001).
 */
class GraphQuery
{
    /**
     * Nodes within $depth hops of a node, following active edges in either direction.
     *
     * @return Collection<int, object{node_type: string, node_id: int, depth: int}>
     */
    public function neighbors(string $type, int $id, int $depth = 2): Collection
    {
        $sql = <<<'SQL'
            WITH RECURSIVE walk(node_type, node_id, depth, path) AS (
              SELECT ?::text, ?::bigint, 0, ARRAY[?::text]
              UNION ALL
              SELECT CASE WHEN e.from_type = w.node_type AND e.from_id = w.node_id THEN e.to_type ELSE e.from_type END,
                     CASE WHEN e.from_type = w.node_type AND e.from_id = w.node_id THEN e.to_id   ELSE e.from_id   END,
                     w.depth + 1,
                     w.path || (CASE WHEN e.from_type = w.node_type AND e.from_id = w.node_id
                                     THEN e.to_type || ':' || e.to_id ELSE e.from_type || ':' || e.from_id END)
              FROM walk w
              JOIN graph_edges e
                ON e.status = 'active'
               AND ((e.from_type = w.node_type AND e.from_id = w.node_id)
                 OR (e.to_type   = w.node_type AND e.to_id   = w.node_id))
              WHERE w.depth < ?
            )
            SELECT DISTINCT ON (node_type, node_id) node_type, node_id, depth
            FROM walk
            WHERE NOT (node_type = ? AND node_id = ?)
              AND array_length(path, 1) = array_length(ARRAY(SELECT DISTINCT unnest(path)), 1)
            ORDER BY node_type, node_id, depth
            SQL;

        return collect(DB::select($sql, [$type, $id, "{$type}:{$id}", $depth, $type, $id]))
            ->sortBy('depth')
            ->values();
    }

    /**
     * Active edges among a set of nodes (for showing a neighborhood with its relations).
     *
     * @param  list<array{0: string, 1: int}>  $nodes  [type, id] pairs
     * @return Collection<int, GraphEdge>
     */
    public function edgesAmong(array $nodes): Collection
    {
        if ($nodes === []) {
            return collect();
        }

        $byType = collect($nodes)->groupBy(0)->map(fn ($g) => $g->pluck(1)->all());

        return GraphEdge::query()->active()
            ->where(function ($q) use ($byType) {
                foreach ($byType as $type => $ids) {
                    $q->orWhere(fn ($q) => $q->where('from_type', $type)->whereIn('from_id', $ids));
                }
            })
            ->where(function ($q) use ($byType) {
                foreach ($byType as $type => $ids) {
                    $q->orWhere(fn ($q) => $q->where('to_type', $type)->whereIn('to_id', $ids));
                }
            })
            ->with('decisionTrace')
            ->get();
    }

    /**
     * Load the models for neighbor rows, keyed "type:id".
     *
     * @param  Collection<int, object{node_type: string, node_id: int, depth: int}>  $rows
     * @return Collection<string, \Illuminate\Database\Eloquent\Model>
     */
    public function hydrate(Collection $rows): Collection
    {
        return $rows->groupBy('node_type')->flatMap(function (Collection $group, string $type) {
            $class = Relation::getMorphedModel($type);

            return $class::query()->whereKey($group->pluck('node_id')->all())->get()
                ->mapWithKeys(fn ($model) => ["{$type}:{$model->getKey()}" => $model]);
        });
    }
}
