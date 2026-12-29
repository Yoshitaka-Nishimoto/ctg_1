<?php

namespace App\Jobs\Ingest;

use App\Jobs\Ingest\Concerns\IngestStep;
use App\Models\Source;
use App\Services\ContextGraph\DecisionRecorder;
use App\Services\Youtube\SubtitleTrackSelector;
use App\Services\Youtube\VttParser;
use App\Services\Youtube\YtDlpClient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;

/**
 * Step 1: metadata + subtitle track (contextGraph.md §4.1, §4.2, P-001).
 * Writes the parsed, de-duplicated lines to {workDir}/lines.json for the next step.
 */
class FetchTranscriptJob implements ShouldQueue
{
    use Dispatchable, IngestStep, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public Source $source) {}

    public function handle(YtDlpClient $yt, SubtitleTrackSelector $selector, VttParser $parser, DecisionRecorder $recorder): void
    {
        $source = $this->source;
        $this->start($source, 'fetching');

        $meta = $yt->metadata($source->url);

        $source->update([
            'title' => $meta['title'] ?? null,
            'channel' => $meta['channel'] ?? ($meta['uploader'] ?? null),
            'channel_id' => $meta['channel_id'] ?? null,
            'published_at' => isset($meta['timestamp']) ? Carbon::createFromTimestamp($meta['timestamp'])
                : (isset($meta['upload_date']) ? Carbon::createFromFormat('Ymd', $meta['upload_date'])->startOfDay() : null),
            'duration_sec' => isset($meta['duration']) ? (int) $meta['duration'] : null,
            'metadata' => [
                'description' => mb_substr((string) ($meta['description'] ?? ''), 0, 2000),
                'tags' => $meta['tags'] ?? [],
                'categories' => $meta['categories'] ?? [],
                'language' => $meta['language'] ?? null,
                'chapters' => $meta['chapters'] ?? [],
                'view_count' => $meta['view_count'] ?? null,
            ],
        ]);

        $selection = $selector->select($meta);
        $choice = $selection['choice'];

        if ($choice === null) {
            $asr = (bool) config('ctg.asr_fallback_enabled');

            $recorder->record(
                action: $asr ? 'transcript.fallback_asr' : 'transcript.select_track',
                actorType: 'job',
                actorId: self::class,
                subject: $source,
                rationale: $asr
                    ? '利用できる字幕トラックがないため ASR に切り替えようとしたが、ASR はまだ実装されていない（D-0018）。'
                    : '利用できる字幕トラック（手動字幕・原語の自動字幕）がなく、ASR も無効のため、要約を行わない（P-001）。',
                outcome: 'skipped',
                inputs: $selection,
                policyIds: ['P-001'],
            );

            $source->update(['transcript_kind' => 'none']);
            $this->stopChain($source, '字幕がないため自動取得できませんでした。詳細画面から文字起こしや本文を貼り付けてください。');
            $source->update(['status' => 'needs_text']);

            return;
        }

        $vtt = $yt->subtitle($source->url, $source->video_id, $choice['lang'], $choice['automatic'], self::workDir($source));
        $lines = $parser->parse($vtt);

        if ($lines === []) {
            $source->update(['transcript_kind' => 'none']);
            $this->stopChain($source, "字幕トラック [{$choice['lang']}] が空でした。詳細画面から文字起こしや本文を貼り付けてください。");
            $source->update(['status' => 'needs_text']);

            return;
        }

        File::put(self::workDir($source).'/lines.json', json_encode($lines, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        $source->update([
            'language' => $choice['lang'],
            'transcript_kind' => $choice['kind'],
        ]);

        $recorder->record(
            action: 'transcript.select_track',
            actorType: 'job',
            actorId: self::class,
            subject: $source,
            rationale: sprintf(
                '%s に従い、字幕トラック「%s」（%s）を選択した。手動字幕の候補: %s。原語の自動字幕の候補: %s。機械翻訳の自動字幕 %d 件は対象外（D-0018）。解析後 %d 行。',
                $choice['rule'],
                $choice['lang'],
                $choice['automatic'] ? '自動字幕' : '手動字幕',
                $selection['candidates']['manual'] ? implode(', ', $selection['candidates']['manual']) : 'なし',
                $selection['candidates']['auto_original'] ? implode(', ', $selection['candidates']['auto_original']) : 'なし',
                $selection['candidates']['auto_translated_count'],
                count($lines),
            ),
            outcome: 'applied',
            inputs: $selection + ['line_count' => count($lines)],
            policyIds: ['P-001'],
        );
    }
}
