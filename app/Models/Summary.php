<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A versioned summary of a source (contextGraph.md §3.1).
 */
#[Unguarded]
class Summary extends Model
{
    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'key_points' => 'array',
            'is_current' => 'boolean',
        ];
    }

    public function source(): BelongsTo
    {
        return $this->belongsTo(Source::class);
    }
}
