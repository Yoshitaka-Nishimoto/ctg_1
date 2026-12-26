<?php

namespace App\Console\Commands;

use App\Actions\AnalyzeSource;
use App\Models\Source;
use DomainException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('ctg:analyze {source : Source ID}')]
#[Description('Queue the analysis (summary, know-how, linking) of an ingested video')]
class AnalyzeCommand extends Command
{
    public function handle(AnalyzeSource $analyze): int
    {
        $source = Source::find($this->argument('source'));

        if ($source === null) {
            $this->error("Source #{$this->argument('source')} was not found.");

            return self::FAILURE;
        }

        try {
            $analyze($source);
        } catch (DomainException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Queued analysis for source #{$source->id} ({$source->video_id}).");

        return self::SUCCESS;
    }
}
