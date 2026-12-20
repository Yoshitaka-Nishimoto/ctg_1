<?php

namespace App\Models;

use App\Exceptions\ImmutableDecisionTraceException;
use App\Models\Concerns\HasEmbedding;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Casts\AsVector;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * A decision trace: the "why" behind every edge and AI judgement (contextGraph.md §3.3).
 *
 * Append-only (D-0002): updates and deletes throw. Corrections are new traces
 * with parent_trace_id. Write traces only through App\Services\ContextGraph\DecisionRecorder.
 */
#[Unguarded]
class DecisionTrace extends Model
{
    use HasEmbedding;

    public const UPDATED_AT = null;

    public const ACTOR_TYPES = ['agent', 'job', 'human', 'system'];

    public const OUTCOMES = ['applied', 'skipped', 'needs_review', 'approved', 'rejected', 'overridden'];

    protected $hidden = ['embedding'];

    protected static function booted(): void
    {
        static::updating(function (DecisionTrace $trace) {
            throw ImmutableDecisionTraceException::forUpdate($trace);
        });

        static::deleting(function (DecisionTrace $trace) {
            throw ImmutableDecisionTraceException::forDelete($trace);
        });
    }

    protected function casts(): array
    {
        return [
            'inputs' => 'array',
            'policy_ids' => 'array',
            'confidence' => 'float',
            'is_precedent' => 'boolean',
            'embedding' => AsVector::class,
            'created_at' => 'datetime',
        ];
    }

    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    /** For a human ruling: the AI decision it ruled on. */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_trace_id');
    }

    /** Rulings and corrections made on this decision. */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_trace_id');
    }

    public function edges(): HasMany
    {
        return $this->hasMany(GraphEdge::class);
    }

    public function scopePrecedents($query)
    {
        return $query->where('is_precedent', true);
    }

    public function embeddingText(): string
    {
        return (string) $this->rationale;
    }
}
