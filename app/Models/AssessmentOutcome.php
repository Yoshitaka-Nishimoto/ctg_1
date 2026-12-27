<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Recorded execution outcome compared against an AI cost / risk / benefit estimate (D-0041).
 */
#[Unguarded]
class AssessmentOutcome extends Model
{
    /** @var array<string, string> */
    public const VERDICTS = [
        'better' => '予測より良好',
        'as_expected' => '予測どおり',
        'worse' => '予測より悪化',
        'inconclusive' => '判定不能',
    ];

    protected function casts(): array
    {
        return [
            'predicted_value' => 'float',
            'actual_value' => 'float',
            'variance_pct' => 'float',
            'observed_at' => 'date',
        ];
    }

    public function assessment(): BelongsTo
    {
        return $this->belongsTo(Assessment::class);
    }

    public function decisionTrace(): BelongsTo
    {
        return $this->belongsTo(DecisionTrace::class);
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function verdictLabel(): string
    {
        return self::VERDICTS[$this->verdict] ?? $this->verdict;
    }

    /** Formatted numeric comparison like "3,000 → 5,200 円/月（+73.3%）", or null if no numeric pair. */
    public function numericComparison(): ?string
    {
        if ($this->predicted_value === null || $this->actual_value === null) {
            return null;
        }

        $format = static function (float $v): string {
            $s = number_format($v, 2, '.', ',');

            return rtrim(rtrim($s, '0'), '.');
        };

        $unit = filled($this->unit) ? ' '.$this->unit : '';
        $variance = $this->variance_pct !== null
            ? sprintf('（%+.1f%%）', $this->variance_pct)
            : '';

        return sprintf('%s → %s%s%s', $format($this->predicted_value), $format($this->actual_value), $unit, $variance);
    }
}
