<?php

namespace App\Jobs\Ingest\Concerns;

use App\Models\Source;

/**
 * Shared behaviour of the ingest chain (contextGraph.md §4.1): each step sets
 * sources.status when it starts; a step that decides the pipeline cannot go on
 * marks the source failed and stops the rest of the chain.
 */
trait IngestStep
{
    public int $tries = 3;

    public int $timeout = 600;

    /** @var list<int> */
    public array $backoff = [30, 120];

    protected function start(Source $source, string $status): void
    {
        $source->update(['status' => $status, 'error' => null]);
    }

    /** Stop the pipeline without throwing (the reason is a result, not a crash). */
    protected function stopChain(Source $source, string $error): void
    {
        $source->update(['status' => 'failed', 'error' => $error]);
        $this->chained = [];
    }

    public static function workDir(Source $source): string
    {
        return storage_path('app/private/yt/'.($source->video_id ?? "source-{$source->id}"));
    }
}
