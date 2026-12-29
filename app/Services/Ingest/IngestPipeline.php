<?php

namespace App\Services\Ingest;

use App\Jobs\Ingest\FetchPageJob;
use App\Jobs\Ingest\FetchTranscriptJob;
use App\Jobs\Ingest\SegmentAndEmbedJob;
use App\Models\Source;
use Illuminate\Support\Facades\Bus;
use Throwable;

/** Queues the ingest chain that fits the kind of source (contextGraph.md §4.1). */
class IngestPipeline
{
    public function dispatch(Source $source): void
    {
        $sourceId = $source->id;

        Bus::chain([
            ($source->isYoutube() && $source->pasted_text === null) ? new FetchTranscriptJob($source) : new FetchPageJob($source),
            new SegmentAndEmbedJob($source),
        ])->catch(function (Throwable $e) use ($sourceId) {
            Source::whereKey($sourceId)->update([
                'status' => 'failed',
                'error' => mb_substr($e->getMessage(), 0, 2000),
            ]);
        })->dispatch();
    }
}
