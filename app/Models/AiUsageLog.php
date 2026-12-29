<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

/**
 * Append-only log of AI API calls made via Laravel AI SDK (D-0044).
 */
#[Unguarded]
class AiUsageLog extends Model
{
    public const UPDATED_AT = null;

    public const FEATURE_LABELS = [
        'summarize' => '要約・ノウハウ抽出',
        'link' => '関係付け',
        'ask' => '質問応答',
        'assessment' => '費用・リスク・利益の予想',
        'embedding' => '埋め込み',
        'visual' => '図解画像生成',
        'other' => 'その他',
    ];

    protected function casts(): array
    {
        return [
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'estimated_cost' => 'decimal:6',
            'succeeded' => 'boolean',
            'created_at' => 'datetime',
        ];
    }

    public static function featureLabel(string $feature): string
    {
        return self::FEATURE_LABELS[$feature] ?? $feature;
    }
}
