<?php

namespace App\Models;

use App\Models\Concerns\HasEmbedding;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Casts\AsVector;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A time-coded transcript chunk (contextGraph.md §3.1, §4.3).
 */
#[Unguarded]
class TranscriptSegment extends Model
{
    use HasEmbedding;

    protected $hidden = ['embedding'];

    protected function casts(): array
    {
        return [
            'seq' => 'integer',
            'start_sec' => 'float',
            'end_sec' => 'float',
            'token_estimate' => 'integer',
            'embedding' => AsVector::class,
        ];
    }

    public function source(): BelongsTo
    {
        return $this->belongsTo(Source::class);
    }

    public function embeddingText(): string
    {
        return (string) $this->text;
    }
}
