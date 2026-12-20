<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * An edge of the context graph (contextGraph.md §3.2).
 * Write edges through App\Services\ContextGraph\EdgeWriter so undirected
 * relations are normalized (from_id < to_id) and linked to a decision trace.
 */
#[Unguarded]
class GraphEdge extends Model
{
    protected function casts(): array
    {
        return [
            'weight' => 'float',
            'evidence' => 'array',
        ];
    }

    public function from(): MorphTo
    {
        return $this->morphTo('from');
    }

    public function to(): MorphTo
    {
        return $this->morphTo('to');
    }

    public function relationType(): BelongsTo
    {
        return $this->belongsTo(RelationType::class, 'relation', 'key');
    }

    /** The decision that created this edge: the entry point to "why". */
    public function decisionTrace(): BelongsTo
    {
        return $this->belongsTo(DecisionTrace::class);
    }

    public function scopeActive($query)
    {
        return $query->where('status', 'active');
    }
}
