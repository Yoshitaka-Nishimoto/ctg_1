<?php

namespace App\Jobs\Ingest;

use App\Ai\Agents\VideoSummarizer;
use App\Ai\PromptLibrary;
use App\Jobs\Ingest\Concerns\IngestStep;
use App\Models\Concept;
use App\Models\Knowhow;
use App\Models\Source;
use App\Models\Summary;
use App\Models\TranscriptSegment;
use App\Services\Ai\AiModelSettings;
use App\Services\ContextGraph\ConceptResolver;
use App\Services\ContextGraph\DecisionRecorder;
use App\Services\ContextGraph\EdgeWriter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Step 3: summary, know-how and concepts via VideoSummarizer (contextGraph.md §4.4).
 * Records summary.generate and knowhow.extract, and the edges they create.
 */
class SummarizeJob implements ShouldQueue
{
    use Dispatchable, IngestStep, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public Source $source) {}

    public function handle(DecisionRecorder $recorder, EdgeWriter $edges, ConceptResolver $concepts): void
    {
        $source = $this->source;
        $this->start($source, 'summarizing');

        $segments = TranscriptSegment::query()->where('source_id', $source->id)->orderBy('seq')->get();
        $tokens = (int) $segments->sum('token_estimate');
        $limit = (int) config('ctg.max_transcript_tokens');

        if ($tokens > $limit) {
            $this->stopChain($source, "{$source->kindLabel()}の内容が長すぎます（推定 {$tokens} トークン > 上限 {$limit}）。");

            return;
        }

        $model = app(AiModelSettings::class)->summaryModel();
        $summarizerKind = $source->usesParagraphPositions() ? ($source->isYoutube() ? 'web' : $source->kind) : 'youtube';
        $response = (new VideoSummarizer($summarizerKind, $source->genre))->prompt(
            $this->buildPrompt($source, $segments),
            provider: config('ctg.text_provider'),
            model: $model,
        );
        $result = $response->toArray();
        $usedModel = $response->meta->model ?? $model;

        // Everything in one transaction, nothing after it: a retry never duplicates a summary.
        // Know-how / concept embeddings are filled by LinkKnowhowsJob, which needs them anyway.
        DB::transaction(fn () => $this->persist($source, $segments, $result, $usedModel, $tokens, $recorder, $edges, $concepts));
    }

    private function buildPrompt(Source $source, Collection $segments): string
    {
        $usesParagraphs = $source->usesParagraphPositions();
        $lines = $segments->map(fn (TranscriptSegment $s) => sprintf('[%d|%s] %s', $s->seq, $usesParagraphs ? $source->positionLabel($s->start_sec) : $this->mmss($s->start_sec), $s->text));

        return implode("\n", [
            "タイトル: {$source->title}",
            ($source->isYoutube() ? 'チャンネル' : 'サイト名').": {$source->channel}",
            ...($source->genre !== null ? ["ジャンル: {$source->genreLabel()}"] : []),
            '説明文の冒頭: '.mb_substr((string) ($source->metadata['description'] ?? ''), 0, 500),
            ...($source->isYoutube() && ! $usesParagraphs ? ["字幕の言語: {$source->language}（{$source->transcript_kind}）"] : []),
            '',
            $usesParagraphs ? '## 本文のセグメント' : '## 字幕セグメント',
            ...$lines,
        ]);
    }

    /**
     * @return array{knowhows: list<Knowhow>, concepts: list<Concept>}
     */
    private function persist(Source $source, Collection $segments, array $result, string $model, int $tokens, DecisionRecorder $recorder, EdgeWriter $edges, ConceptResolver $resolver): array
    {
        $bySeq = $segments->keyBy('seq');
        $promptVersion = PromptLibrary::version();
        $quoteMax = (int) config('ctg.quote_max_chars');

        // --- summary (versioned, P-008) ---
        $version = (int) Summary::where('source_id', $source->id)->max('version') + 1;
        Summary::where('source_id', $source->id)->update(['is_current' => false]);

        $summary = Summary::create([
            'source_id' => $source->id,
            'version' => $version,
            'tldr' => $result['tldr'],
            'body_md' => $result['summary_md'],
            'key_points' => collect($result['key_points'] ?? [])
                ->map(fn ($p) => ['text' => $p['text'], 'start_sec' => max(0, min((int) $p['start_sec'], (int) ($source->duration_sec ?? PHP_INT_MAX)))])
                ->values()->all(),
            'model' => $model,
            'prompt_version' => $promptVersion,
            'is_current' => true,
        ]);

        $summaryTrace = $recorder->record(
            action: 'summary.generate',
            actorType: 'agent',
            actorId: VideoSummarizer::class,
            subject: $summary,
            rationale: sprintf('%s %d セグメント（推定 %d トークン、%s）から要約 v%d を生成した。論点 %d 件。', $source->isYoutube() ? '字幕' : '本文', $segments->count(), $tokens, implode(' / ', array_filter([$source->language, $source->transcript_kind])), $version, count($summary->key_points)),
            outcome: 'applied',
            inputs: ['source_id' => $source->id, 'genre' => $source->genre, 'segment_count' => $segments->count(), 'token_estimate' => $tokens, 'version' => $version],
            policyIds: ['P-006'],
            model: $model,
            promptVersion: $promptVersion,
        );
        $edges->write($source, $summary, 'summarized_as', $summaryTrace);

        // --- know-how ---
        $knowhows = [];
        foreach ($result['knowhows'] ?? [] as $i => $k) {
            $evidence = collect($k['evidence_segment_seqs'] ?? [])
                ->map(fn ($seq) => $bySeq->get((int) $seq))
                ->filter()
                ->unique('id')
                ->values()
                ->map(fn (TranscriptSegment $s, int $n) => [
                    'segment_id' => $s->id,
                    'start_sec' => $s->start_sec,
                    'end_sec' => $s->end_sec,
                    'quote_short' => $n === 0 ? mb_substr(trim((string) ($k['evidence_quote'] ?? '')), 0, $quoteMax) : null,
                ])->all();

            $knowhows[$i] = Knowhow::create([
                'source_id' => $source->id,
                'title' => mb_substr($k['title'], 0, 200),
                'body' => $k['body'],
                'diagram_mermaid' => $this->normalizeMermaid($k['diagram_mermaid'] ?? null),
                'category' => mb_substr($k['category'] ?: 'その他', 0, 64),
                'tags' => array_values(array_unique($k['tags'] ?? [])),
                'evidence' => $evidence,
                'confidence' => (float) $k['confidence'],
                'status' => 'active',
            ]);
        }

        $extractTrace = $recorder->record(
            action: 'knowhow.extract',
            actorType: 'agent',
            actorId: VideoSummarizer::class,
            subject: $source,
            rationale: sprintf('ノウハウを %d 件抽出した。除外したもの: %s', count($knowhows), $result['excluded_note'] ?? '（記載なし）'),
            outcome: 'applied',
            inputs: [
                'knowhow_ids' => array_values(array_map(fn (Knowhow $k) => $k->id, $knowhows)),
                'confidences' => array_values(array_map(fn (Knowhow $k) => $k->confidence, $knowhows)),
                'summary_id' => $summary->id,
                'genre' => $source->genre,
            ],
            policyIds: ['P-006', 'P-007'],
            model: $model,
            promptVersion: $promptVersion,
        );

        foreach ($knowhows as $knowhow) {
            $edges->write($knowhow, $source, 'extracted_from', $extractTrace, (float) $knowhow->confidence, ['evidence' => $knowhow->evidence]);
        }

        // --- concepts ---
        $conceptModels = [];
        foreach ($result['concepts'] ?? [] as $c) {
            if (trim($c['name'] ?? '') === '') {
                continue;
            }
            $conceptModels[ConceptResolver::normalize($c['name'])] = $resolver->resolve($c, $extractTrace);
        }

        foreach ($result['knowhow_concepts'] ?? [] as $link) {
            $knowhow = $knowhows[(int) $link['knowhow_index']] ?? null;
            $normalized = ConceptResolver::normalize($link['concept_name'] ?? '');
            $concept = $conceptModels[$normalized] ?? ($normalized !== '' ? $resolver->resolve(['name' => $link['concept_name']], $extractTrace) : null);

            if (! $knowhow || ! $concept) {
                continue;
            }

            match ($link['relation']) {
                'prerequisite_of' => $edges->write($concept, $knowhow, 'prerequisite_of', $extractTrace),
                'example_of' => $edges->write($knowhow, $concept, 'example_of', $extractTrace),
                default => $edges->write($knowhow, $concept, 'mentions', $extractTrace),
            };
        }

        return ['knowhows' => array_values($knowhows), 'concepts' => array_values($conceptModels)];
    }

    private function normalizeMermaid(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }

        // Strip accidental ```mermaid ... ``` fences if the model included them.
        if (preg_match('/^```(?:mermaid)?\s*\R(.*?)\R```$/s', $trimmed, $m) === 1) {
            $trimmed = trim($m[1]);
        }

        return $trimmed === '' ? null : $trimmed;
    }

    private function mmss(float $seconds): string
    {
        $s = (int) floor($seconds);

        return sprintf('%02d:%02d', intdiv($s, 60), $s % 60);
    }
}
