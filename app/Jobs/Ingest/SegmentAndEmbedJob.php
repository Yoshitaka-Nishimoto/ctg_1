<?php

namespace App\Jobs\Ingest;

use App\Jobs\Ingest\Concerns\IngestStep;
use App\Models\Source;
use App\Models\TranscriptSegment;
use App\Services\ContextGraph\Embedder;
use App\Services\Ingest\Segmenter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * Step 2: time-coded chunks + embeddings (contextGraph.md §4.3).
 * Last step of ingest: the video then waits for its analysis (D-0036).
 */
class SegmentAndEmbedJob implements ShouldQueue
{
    use Dispatchable, IngestStep, InteractsWithQueue, Queueable, SerializesModels;

    private const EMBED_BATCH = 50;

    public function __construct(public Source $source) {}

    public function handle(Segmenter $segmenter, Embedder $embedder): void
    {
        $source = $this->source;
        $this->start($source, 'segmenting');

        $lines = json_decode(File::get(self::workDir($source).'/lines.json'), true, flags: JSON_THROW_ON_ERROR);
        $segments = $segmenter->segment($lines, $source->usesParagraphPositions() ? "\n" : null);

        DB::transaction(function () use ($source, $segments) {
            // Re-ingest (P-008) replaces the segments; knowhow evidence keeps its own start/end times.
            $source->segments()->delete();

            foreach ($segments as $segment) {
                $source->segments()->create($segment);
            }
        });

        TranscriptSegment::query()->where('source_id', $source->id)->whereNull('embedding')->chunkById(self::EMBED_BATCH, function ($chunk) use ($embedder) {
            $vectors = $embedder->embedMany($chunk->map->embeddingText()->all());

            $chunk->values()->each(fn (TranscriptSegment $s, int $i) => $s->update(['embedding' => $vectors[$i]]));
        });

        $source->update(['status' => 'ready']);
    }
}
