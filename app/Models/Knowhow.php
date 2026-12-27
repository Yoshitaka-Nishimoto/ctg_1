<?php

namespace App\Models;

use App\Models\Concerns\HasEmbedding;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Casts\AsVector;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * Reusable know-how: the main node of the context graph (contextGraph.md §3.1).
 */
#[Unguarded]
class Knowhow extends Model
{
    use HasEmbedding;

    public const STATUSES = ['active', 'merged', 'rejected', 'needs_review'];

    protected $hidden = ['embedding'];

    protected function casts(): array
    {
        return [
            'tags' => 'array',
            'evidence' => 'array',
            'confidence' => 'float',
            'embedding' => AsVector::class,
            'verified_at' => 'datetime',
            'stale_after' => 'date',
        ];
    }

    public function source(): BelongsTo
    {
        return $this->belongsTo(Source::class);
    }

    public function mergedInto(): BelongsTo
    {
        return $this->belongsTo(self::class, 'merged_into_id');
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function isVerified(): bool
    {
        return $this->verified_at !== null;
    }

    public function outgoingEdges(): MorphMany
    {
        return $this->morphMany(GraphEdge::class, 'from');
    }

    public function incomingEdges(): MorphMany
    {
        return $this->morphMany(GraphEdge::class, 'to');
    }

    public function decisionTraces(): MorphMany
    {
        return $this->morphMany(DecisionTrace::class, 'subject');
    }

    public function embeddingText(): string
    {
        return trim($this->title."\n".$this->body);
    }
}
