<?php

namespace App\Console\Commands;

use App\Actions\IngestUrl;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use InvalidArgumentException;

#[Signature('ctg:ingest
    {url : URL of a YouTube video, a web page or an LLM chat}
    {--reingest : Ingest again even if it is already stored (P-008)}')]
#[Description('Queue a YouTube video or web page for ingestion (text only; analyze it with ctg:analyze)')]
class IngestCommand extends Command
{
    public function handle(IngestUrl $ingest): int
    {
        try {
            ['source' => $source, 'queued' => $queued] = $ingest($this->argument('url'), reingest: (bool) $this->option('reingest'));
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($source->status === 'needs_text') {
            $this->warn("Source #{$source->id} cannot be read by the server. Paste its text at ".route('sources.show', $source));

            return self::SUCCESS;
        }

        if (! $queued) {
            $this->warn("Already ingested: source #{$source->id} ({$source->status}). Use --reingest to ingest again.");

            return self::SUCCESS;
        }

        $this->info("Queued source #{$source->id} ({$source->url}). When its status is \"ready\", run: sail artisan ctg:analyze {$source->id}");

        return self::SUCCESS;
    }
}
