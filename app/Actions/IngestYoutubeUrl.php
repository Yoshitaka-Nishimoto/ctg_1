<?php

namespace App\Actions;

use App\Jobs\Ingest\FetchTranscriptJob;
use App\Jobs\Ingest\LinkKnowhowsJob;
use App\Jobs\Ingest\SegmentAndEmbedJob;
use App\Jobs\Ingest\SummarizeJob;
use App\Models\Source;
use App\Models\User;
use App\Services\ContextGraph\DecisionRecorder;
use App\Services\Youtube\UrlNormalizer;
use Illuminate\Support\Facades\Bus;
use Throwable;

/**
 * Accepts a YouTube URL and starts the ingest chain (contextGraph.md §4.1).
 *
 * - Invalid URL: InvalidArgumentException (validation error for the UI).
 * - Known video_id: ingest.skip_duplicate, unless re-ingest is requested (P-008).
 */
class IngestYoutubeUrl
{
    public function __construct(
        private readonly UrlNormalizer $normalizer,
        private readonly DecisionRecorder $recorder,
    ) {}

    /**
     * @return array{source: Source, queued: bool}
     *
     * @throws \InvalidArgumentException
     */
    public function __invoke(string $url, ?User $user = null, bool $reingest = false): array
    {
        ['video_id' => $videoId, 'url' => $canonical] = $this->normalizer->normalize($url);

        $existing = Source::where('video_id', $videoId)->first();

        if ($existing && ! $reingest) {
            $this->recorder->record(
                action: 'ingest.skip_duplicate',
                actorType: 'job',
                actorId: self::class,
                subject: $existing,
                rationale: "動画 {$videoId} は取り込み済み（source #{$existing->id}、状態 {$existing->status}）のため、再取り込みは行わない。再取り込みは明示指定時のみ（P-008）。",
                outcome: 'skipped',
                inputs: ['url' => $url, 'video_id' => $videoId, 'submitted_by' => $user?->id],
                policyIds: ['P-008'],
            );

            return ['source' => $existing, 'queued' => false];
        }

        if ($existing) {
            $existing->update(['status' => 'queued', 'error' => null, 'submitted_by' => $user?->id ?? $existing->submitted_by]);
            $source = $existing;
        } else {
            $source = Source::create([
                'url' => $canonical,
                'video_id' => $videoId,
                'status' => 'queued',
                'submitted_by' => $user?->id,
            ]);
        }

        $this->recorder->record(
            action: 'ingest.accept',
            actorType: 'job',
            actorId: self::class,
            subject: $source,
            rationale: $existing
                ? "再取り込みが明示指定されたため、動画 {$videoId} を再度取り込む。要約は新しい版として保存する（P-008）。"
                : "新しい動画 {$videoId} として受け付けた。",
            outcome: 'applied',
            inputs: ['url' => $url, 'canonical_url' => $canonical, 'video_id' => $videoId, 'reingest' => (bool) $existing, 'submitted_by' => $user?->id],
            policyIds: $existing ? ['P-008'] : [],
        );

        $sourceId = $source->id;

        Bus::chain([
            new FetchTranscriptJob($source),
            new SegmentAndEmbedJob($source),
            new SummarizeJob($source),
            new LinkKnowhowsJob($source),
        ])->catch(function (Throwable $e) use ($sourceId) {
            Source::whereKey($sourceId)->update([
                'status' => 'failed',
                'error' => mb_substr($e->getMessage(), 0, 2000),
            ]);
        })->dispatch();

        return ['source' => $source, 'queued' => true];
    }
}
