<?php

namespace App\Console\Commands;

use App\Models\Assessment;
use App\Models\AssessmentOutcome;
use App\Services\Okf\DecisionLearningService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Show prediction-vs-outcome calibration stats and learned lessons (OKF Stage 4, D-0041).
 */
#[Signature('ctg:learning-report
    {--aspect=all : Aspect filter (all|cost|risk|benefit)}
    {--json : Output report as JSON}')]
#[Description('Show prediction vs execution outcome calibration summary and lessons')]
class LearningReportCommand extends Command
{
    public function handle(DecisionLearningService $learning): int
    {
        $aspect = (string) $this->option('aspect');
        if (! in_array($aspect, DecisionLearningService::ASPECT_FILTERS, true)) {
            $this->error('不明な aspect です。指定可能: '.implode(', ', DecisionLearningService::ASPECT_FILTERS));

            return self::FAILURE;
        }

        $summary = $learning->calibrationSummary($aspect);
        $recent = $learning->recentOutcomes($aspect, 20);

        if ((bool) $this->option('json')) {
            $payload = [
                'aspect' => $aspect,
                'summary' => $summary,
                'recent_outcomes' => $recent->map(static fn (AssessmentOutcome $o): array => [
                    'id' => $o->id,
                    'assessment_id' => $o->assessment_id,
                    'aspect' => $o->assessment?->aspect,
                    'observed_at' => $o->observed_at?->format('Y-m-d'),
                    'verdict' => $o->verdict,
                    'predicted_value' => $o->predicted_value,
                    'actual_value' => $o->actual_value,
                    'unit' => $o->unit,
                    'variance_pct' => $o->variance_pct,
                    'actual_summary' => $o->actual_summary,
                    'lessons' => $o->lessons,
                ])->values()->all(),
            ];

            $this->line((string) json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $overall = $summary['overall'];
        $this->info(sprintf(
            '実績記録: %d 件（良好 %d / 予測どおり %d / 悪化 %d / 判定不能 %d）| 数値平均乖離: %s | 実績未記録の予想: %d 件',
            $overall['total'],
            $overall['verdicts']['better'],
            $overall['verdicts']['as_expected'],
            $overall['verdicts']['worse'],
            $overall['verdicts']['inconclusive'],
            $overall['avg_variance_pct'] !== null ? sprintf('%+.1f%%', $overall['avg_variance_pct']) : '—',
            $summary['pending_assessments_count'],
        ));

        $rows = [];
        foreach (Assessment::ASPECTS as $key => $label) {
            if ($aspect !== 'all' && $aspect !== $key) {
                continue;
            }
            $s = $summary['by_aspect'][$key];
            $rows[] = [
                $label,
                $s['total'],
                $s['verdicts']['better'],
                $s['verdicts']['as_expected'],
                $s['verdicts']['worse'],
                $s['avg_variance_pct'] !== null ? sprintf('%+.1f%%', $s['avg_variance_pct']) : '—',
            ];
        }
        $this->table(['観点', '件数', '良好', '予測どおり', '悪化', '平均乖離'], $rows);

        if ($recent->isNotEmpty()) {
            $this->table(
                ['ID', '確認日', '観点', '比較', '数値比較', '教訓'],
                $recent->map(static fn (AssessmentOutcome $o): array => [
                    $o->id,
                    $o->observed_at?->format('Y-m-d') ?? '',
                    $o->assessment?->label() ?? '',
                    $o->verdictLabel(),
                    $o->numericComparison() ?? '—',
                    $o->lessons,
                ])->all(),
            );
        }

        return self::SUCCESS;
    }
}
