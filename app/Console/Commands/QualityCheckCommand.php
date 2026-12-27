<?php

namespace App\Console\Commands;

use App\Services\Okf\KnowledgeQualityService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Audit active know-hows for verification status, freshness (stale_after), and source quality signals (D-0040).
 */
#[Signature('ctg:quality-check
    {--filter=all : Filter (all|stale|expiring|unverified|verified|chat_unverified|missing_evidence|contradicted|low_confidence)}
    {--json : Output report as JSON}')]
#[Description('Audit know-how quality, verification status, and stale_after freshness')]
class QualityCheckCommand extends Command
{
    public function handle(KnowledgeQualityService $quality): int
    {
        $filter = (string) $this->option('filter');
        if (! in_array($filter, KnowledgeQualityService::FILTERS, true)) {
            $this->error('不明な filter です。指定可能: '.implode(', ', KnowledgeQualityService::FILTERS));

            return self::FAILURE;
        }

        $report = $quality->audit($filter);

        if ((bool) $this->option('json')) {
            $payload = [
                'filter' => $filter,
                'counts' => $report['counts'],
                'items' => $report['items']->map(static function (array $row): array {
                    $k = $row['knowhow'];
                    $a = $row['assessment'];

                    return [
                        'id' => $k->id,
                        'title' => $k->title,
                        'category' => $k->category,
                        'source_id' => $k->source_id,
                        'source_kind' => $k->source?->kind,
                        'verified' => $a['verified'],
                        'verified_at' => $a['verified_at']?->copy()->utc()->toIso8601String(),
                        'freshness' => $a['freshness'],
                        'stale_after' => $a['effective_stale_after'],
                        'issues' => $a['issues'],
                    ];
                })->values()->all(),
            ];

            $this->line((string) json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $c = $report['counts'];
        $this->info(sprintf(
            'Active: %d | 検証済み: %d / 未検証: %d | 鮮度良好: %d / 期限間近: %d / 鮮度切れ: %d',
            $c['total'],
            $c['verified'],
            $c['unverified'],
            $c['fresh'],
            $c['expiring'],
            $c['stale'],
        ));
        $this->line(sprintf(
            '品質シグナル — チャット未検証: %d / 根拠なし: %d / 矛盾あり: %d / 低確信度: %d',
            $c['chat_unverified'],
            $c['missing_evidence'],
            $c['contradicted'],
            $c['low_confidence'],
        ));

        if ($report['items']->isEmpty()) {
            $this->line("フィルタ「{$filter}」に該当するノウハウはありません。");

            return self::SUCCESS;
        }

        $this->table(
            ['ID', '検証', '鮮度', '期限', 'カテゴリ', 'シグナル', 'タイトル'],
            $report['items']->map(static function (array $row): array {
                $k = $row['knowhow'];
                $a = $row['assessment'];

                return [
                    $k->id,
                    $a['verified'] ? '済' : '未',
                    KnowledgeQualityService::FRESHNESS_LABELS[$a['freshness']] ?? $a['freshness'],
                    $a['effective_stale_after'],
                    $k->category,
                    implode(', ', $a['issues']) ?: '—',
                    $k->title,
                ];
            })->all(),
        );

        return self::SUCCESS;
    }
}
