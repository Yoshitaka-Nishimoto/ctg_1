<?php

namespace App\Console\Commands;

use App\Models\Knowhow;
use App\Models\Source;
use App\Services\Okf\OkfExporter;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Export context graph sources and know-hows into OKF v0.3 files (contextGraph.md §4.8, D-0038).
 */
#[Signature('ctg:export-okf
    {--all : Export every source, know-how, and INDEX.md}
    {--source= : Export a single source ID and its know-hows}
    {--knowhow= : Export a single know-how ID}
    {--include-inactive : Include merged, rejected, and needs_review know-hows}
    {--dir= : Destination directory (defaults to config(ctg.okf.export_path))}')]
#[Description('Export sources and know-hows to OKF v0.3 (YAML frontmatter + Markdown)')]
class ExportOkfCommand extends Command
{
    public function handle(OkfExporter $exporter): int
    {
        $all = (bool) $this->option('all');
        $sourceId = $this->option('source');
        $knowhowId = $this->option('knowhow');
        $includeInactive = (bool) $this->option('include-inactive');
        $dir = $this->option('dir') !== null ? (string) $this->option('dir') : null;

        if (! $all && $sourceId === null && $knowhowId === null) {
            $this->error('Specify --all, --source=<id>, or --knowhow=<id>.');

            return self::FAILURE;
        }

        if ($all) {
            $result = $exporter->exportAll($dir, $includeInactive);
            $this->info(sprintf(
                'Exported %d source(s) and %d know-how(s) to %s (index: %s).',
                $result['sources'],
                $result['knowhows'],
                $result['directory'],
                $result['index'],
            ));

            return self::SUCCESS;
        }

        if ($sourceId !== null) {
            $source = Source::find($sourceId);

            if (! $source) {
                $this->error("Source #{$sourceId} not found.");

                return self::FAILURE;
            }

            $result = $exporter->exportSource($source, includeKnowhows: true, baseDir: $dir, includeNonActiveKnowhows: $includeInactive);
            $this->info(sprintf(
                'Exported source #%d and %d know-how(s) (%s).',
                $source->id,
                count($result['knowhows']),
                $result['source'],
            ));
        }

        if ($knowhowId !== null) {
            $knowhow = Knowhow::find($knowhowId);

            if (! $knowhow) {
                $this->error("Know-how #{$knowhowId} not found.");

                return self::FAILURE;
            }

            $path = $exporter->exportKnowhow($knowhow, $dir);
            $this->info("Exported know-how #{$knowhow->id} ({$path}).");
        }

        return self::SUCCESS;
    }
}
