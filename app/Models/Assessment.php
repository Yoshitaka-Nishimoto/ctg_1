<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A cost / risk / benefit estimate for a review item (D-0024).
 * Items carry their basis (video / web / inference) so web figures are never
 * mistaken for video evidence.
 */
#[Unguarded]
class Assessment extends Model
{
    public const ASPECTS = ['cost' => '費用', 'risk' => 'リスク', 'benefit' => '利益'];

    public const BASES = ['video' => '出典', 'web' => 'Web（一般的な目安）', 'inference' => '推定'];

    protected function casts(): array
    {
        return [
            'items' => 'array',
            'web_sources' => 'array',
        ];
    }

    public function reviewTrace(): BelongsTo
    {
        return $this->belongsTo(DecisionTrace::class, 'review_trace_id');
    }

    /** Set instead of reviewTrace when the estimate is about a whole video (D-0029). */
    public function source(): BelongsTo
    {
        return $this->belongsTo(Source::class);
    }

    public function decisionTrace(): BelongsTo
    {
        return $this->belongsTo(DecisionTrace::class, 'decision_trace_id');
    }

    public function outcomes(): HasMany
    {
        return $this->hasMany(AssessmentOutcome::class)->orderByDesc('observed_at')->orderByDesc('id');
    }

    public function label(): string
    {
        return self::ASPECTS[$this->aspect] ?? $this->aspect;
    }
}
