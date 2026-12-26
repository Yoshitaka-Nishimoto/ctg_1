<?php

namespace App\Actions;

use App\Jobs\Ingest\LinkKnowhowsJob;
use App\Jobs\Ingest\SummarizeJob;
use App\Models\Source;
use App\Models\User;
use App\Services\ContextGraph\DecisionRecorder;
use DomainException;
use Illuminate\Support\Facades\Bus;
use Throwable;

/**
 * Starts the analysis (summary, know-how, linking) of an ingested video (contextGraph.md §4.1, D-0036).
 * Running it again stores a new summary version (P-008).
 */
class AnalyzeSource
{
    public function __construct(private readonly DecisionRecorder $recorder) {}

    /**
     * @throws DomainException when the video is being processed or has no usable transcript
     */
    public function __invoke(Source $source, ?User $user = null): void
    {
        if (! $source->hasUsableTranscript()) {
            throw new DomainException('字幕の取り込みが終わっていないため、分析できません。先に取り込みを完了してください。');
        }

        // Claim in one statement, so that a double click cannot start two analyses.
        $claimed = Source::whereKey($source->id)
            ->whereNotIn('status', Source::RUNNING_STATUSES)
            ->update(['status' => 'queued', 'error' => null]);

        if ($claimed === 0) {
            throw new DomainException('この動画は処理中です。終わってからもう一度押してください。');
        }

        $source->refresh();
        $again = $source->summaries()->exists();

        $this->recorder->record(
            action: 'analysis.accept',
            actorType: 'job',
            actorId: self::class,
            subject: $source,
            rationale: $again
                ? "再分析が明示指定されたため、動画 {$source->video_id} を再度分析する。要約は新しい版として保存する（P-008）。"
                : "分析が明示指定されたため、動画 {$source->video_id} の要約・ノウハウ抽出・関係付けを行う。",
            outcome: 'applied',
            inputs: ['video_id' => $source->video_id, 'reanalysis' => $again, 'submitted_by' => $user?->id],
            policyIds: $again ? ['P-008'] : [],
        );

        $sourceId = $source->id;

        Bus::chain([
            new SummarizeJob($source),
            new LinkKnowhowsJob($source),
        ])->catch(function (Throwable $e) use ($sourceId) {
            Source::whereKey($sourceId)->update([
                'status' => 'failed',
                'error' => mb_substr($e->getMessage(), 0, 2000),
            ]);
        })->dispatch();
    }
}
