<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Relation vocabulary, an emergent schema (contextGraph.md §3.2).
 * status: core (seeded) / proposed (by AI) / accepted / rejected (by humans).
 */
#[Unguarded]
#[Table(key: 'key', keyType: 'string', incrementing: false)]
class RelationType extends Model
{
    public const STATUSES = ['core', 'proposed', 'accepted', 'rejected'];

    protected function casts(): array
    {
        return [
            'directed' => 'boolean',
            'usage_count' => 'integer',
        ];
    }

    public function proposedByTrace(): BelongsTo
    {
        return $this->belongsTo(DecisionTrace::class, 'proposed_by_trace_id');
    }

    /** Usable for new edges: seeded or adopted by a human. */
    public function isUsable(): bool
    {
        return in_array($this->status, ['core', 'accepted'], true);
    }
}
