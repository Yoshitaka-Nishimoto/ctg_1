<?php

namespace App\Models;

use App\Models\Concerns\HasEmbedding;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Casts\AsVector;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * A concept, tool, person, organization or method (contextGraph.md §3.1).
 */
#[Unguarded]
class Concept extends Model
{
    use HasEmbedding;

    public const KINDS = ['concept', 'tool', 'person', 'organization', 'method'];

    protected $hidden = ['embedding'];

    protected function casts(): array
    {
        return [
            'aliases' => 'array',
            'embedding' => AsVector::class,
        ];
    }

    public function outgoingEdges(): MorphMany
    {
        return $this->morphMany(GraphEdge::class, 'from');
    }

    public function incomingEdges(): MorphMany
    {
        return $this->morphMany(GraphEdge::class, 'to');
    }

    public function embeddingText(): string
    {
        return trim($this->name.($this->description ? "\n".$this->description : ''));
    }
}
