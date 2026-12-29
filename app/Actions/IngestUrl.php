<?php

namespace App\Actions;

use App\Models\Source;
use App\Models\User;
use App\Services\ContextGraph\DecisionRecorder;
use App\Services\Ingest\IngestPipeline;
use App\Services\Web\SourceUrlClassifier;

/**
 * Accepts the URL of a YouTube video, a web page or an LLM chat and starts the ingest chain
 * (contextGraph.md §4.1): text and segments only. The analysis is started separately by
 * AnalyzeSource (D-0036).
 *
 * - Invalid URL: InvalidArgumentException (validation error for the UI).
 * - Known URL: ingest.skip_duplicate, unless re-ingest is requested (P-008).
 * - LLM chat: never fetched; the source waits for pasted text (P-011).
 */
class IngestUrl
{
    public function __construct(
        private readonly SourceUrlClassifier $classifier,
        private readonly DecisionRecorder $recorder,
        private readonly IngestPipeline $pipeline,
    ) {}

    /**
     * @return array{source: Source, queued: bool}
     *
     * @throws \InvalidArgumentException
     */
    public function __invoke(string $url, ?User $user = null, bool $reingest = false, ?string $genre = null): array
    {
        $genre = ($genre !== null && $genre !== '' && array_key_exists($genre, Source::GENRES)) ? $genre : null;
        ['kind' => $kind, 'video_id' => $videoId, 'url' => $canonical] = $this->classifier->classify($url);

        $existing = $videoId !== null
            ? Source::where('video_id', $videoId)->first()
            : Source::where('url', $canonical)->first();
        $inputs = ['url' => $url, 'canonical_url' => $canonical, 'kind' => $kind, 'video_id' => $videoId, 'submitted_by' => $user?->id];

        if ($existing && ! $reingest) {
            $this->recorder->record(
                action: 'ingest.skip_duplicate',
                actorType: 'job',
                actorId: self::class,
                subject: $existing,
                rationale: "{$existing->kindLabel()} {$canonical} は取り込み済み（source #{$existing->id}、状態 {$existing->status}）のため、再取り込みは行わない。再取り込みは明示指定時のみ（P-008）。",
                outcome: 'skipped',
                inputs: $inputs,
                policyIds: ['P-008'],
            );

            return ['source' => $existing, 'queued' => false];
        }

        $waitsForText = $kind === 'chat' && $existing?->pasted_text === null;
        $status = $waitsForText ? 'needs_text' : 'queued';

        if ($existing) {
            $existing->update([
                'status' => $status,
                'error' => null,
                'submitted_by' => $user?->id ?? $existing->submitted_by,
                ...($genre !== null ? ['genre' => $genre] : []),
            ]);
            $source = $existing;
        } else {
            $source = Source::create([
                'kind' => $kind,
                'genre' => $genre,
                'url' => $canonical,
                'video_id' => $videoId,
                'status' => $status,
                'submitted_by' => $user?->id,
                ...($kind === 'chat' ? $this->chatAttributes($canonical) : []),
            ]);
        }

        $this->recorder->record(
            action: 'ingest.accept',
            actorType: 'job',
            actorId: self::class,
            subject: $source,
            rationale: ($existing
                ? "再取り込みが明示指定されたため、{$source->kindLabel()} {$canonical} を再度取り込む。要約は、次の分析で新しい版として保存する（P-008）。"
                : "新しい{$source->kindLabel()} {$canonical} として受け付けた。")
                .($waitsForText ? 'チャットはサーバーから読めないため、本文の貼り付けを待つ（P-011）。' : ''),
            outcome: 'applied',
            inputs: [...$inputs, 'reingest' => (bool) $existing],
            policyIds: [...($existing ? ['P-008'] : []), ...($waitsForText ? ['P-011'] : [])],
        );

        if (! $waitsForText) {
            $this->pipeline->dispatch($source);
        }

        return ['source' => $source, 'queued' => ! $waitsForText];
    }

    /** @return array{title: string, channel: string} */
    private function chatAttributes(string $url): array
    {
        $service = config('ctg.chat_hosts')[parse_url($url, PHP_URL_HOST)];

        return ['title' => "{$service} の会話", 'channel' => $service];
    }
}
