<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * A market candidate / research theme for solopreneur market comparison (D-0050).
 */
#[Unguarded]
class ResearchTheme extends Model
{
    public const STATUSES = [
        'exploring' => '調査中',
        'shortlisted' => '有力候補',
        'testing' => '検証中',
        'go' => '採用',
        'dropped' => '見送り',
    ];

    public const GO_SIGNAL_LABELS = [
        'strong_go' => '強いGo',
        'promising' => '有望',
        'cautious' => '慎重検討',
        'no_go' => '見送り推奨',
    ];

    public function sources(): HasMany
    {
        return $this->hasMany(Source::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function decisionTraces(): MorphMany
    {
        return $this->morphMany(DecisionTrace::class, 'subject');
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }
}
