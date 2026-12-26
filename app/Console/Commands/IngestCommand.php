<?php

namespace App\Console\Commands;

use App\Actions\IngestYoutubeUrl;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use InvalidArgumentException;

#[Signature('ctg:ingest
    {url : YouTube URL (watch?v= / youtu.be / shorts / embed / live)}
    {--reingest : Ingest again even if the video is already stored (P-008)}')]
#[Description('Queue a YouTube video for ingestion (transcript only; analyze it with ctg:analyze)')]
class IngestCommand extends Command
{
    public function handle(IngestYoutubeUrl $ingest): int
    {
        try {
            ['source' => $source, 'queued' => $queued] = $ingest($this->argument('url'), reingest: (bool) $this->option('reingest'));
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if (! $queued) {
            $this->warn("Already ingested: source #{$source->id} ({$source->status}). Use --reingest to ingest again.");

            return self::SUCCESS;
        }

        $this->info("Queued source #{$source->id} ({$source->video_id}). When its status is \"ready\", run: sail artisan ctg:analyze {$source->id}");

        return self::SUCCESS;
    }
}
