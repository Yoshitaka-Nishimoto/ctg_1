<?php

namespace App\Console\Commands;

use App\Jobs\Ingest\LinkKnowhowsJob;
use App\Models\Source;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Re-run only the linking step (contextGraph.md §4.5) without summarizing again.
 * Pairs that were judged before are skipped, so only new pairs cost an AI call.
 */
#[Signature('ctg:link
    {source? : Source ID}
    {--all : Every source whose ingestion is done}')]
#[Description('Queue the know-how linking step again for a source (pairs judged before are skipped)')]
class LinkCommand extends Command
{
    public function handle(): int
    {
        $sources = match (true) {
            (bool) $this->option('all') => Source::where('status', 'done')->orderBy('id')->get(),
            $this->argument('source') !== null => Source::whereKey($this->argument('source'))->get(),
            default => collect(),
        };

        if ($sources->isEmpty()) {
            $this->error('Give a source ID, or --all.');

            return self::FAILURE;
        }

        foreach ($sources as $source) {
            if ($source->isRunning()) {
                $this->warn("Skipped source #{$source->id}: a job is still running ({$source->status}).");

                continue;
            }

            // Linking ends as "done", which would hide that the video still waits for its analysis.
            if ($source->status === 'ready') {
                $this->warn("Skipped source #{$source->id}: not analyzed yet. Run ctg:analyze {$source->id}.");

                continue;
            }

            LinkKnowhowsJob::dispatch($source);
            $this->info("Queued linking for source #{$source->id}.");
        }

        return self::SUCCESS;
    }
}
