<?php

namespace App\Console\Commands;

use App\Services\Docs\MindmapGenerator;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Regenerates docs/ctg1_mindmap.md and docs/ctg1_mindmap.html from current source code (D-0048).
 */
#[Signature('ctg:generate-mindmap
    {--md-only : Generate only ctg1_mindmap.md}
    {--html-only : Generate only ctg1_mindmap.html}
    {--dir= : Destination directory (defaults to docs/)}')]
#[Description('Regenerate UI-to-function architecture mind maps (Markdown and interactive HTML)')]
class GenerateMindmapCommand extends Command
{
    public function handle(MindmapGenerator $generator): int
    {
        $mdOnly = (bool) $this->option('md-only');
        $htmlOnly = (bool) $this->option('html-only');
        $dir = $this->option('dir') !== null ? (string) $this->option('dir') : null;

        $writeMd = ! $htmlOnly;
        $writeHtml = ! $mdOnly;

        $result = $generator->generate($dir, $writeMd, $writeHtml);

        $this->info(sprintf('Generated ctg_1 mind map (%d nodes).', $result['nodes']));
        if ($writeMd) {
            $this->line('  MD  : '.$result['md']);
        }
        if ($writeHtml) {
            $this->line('  HTML: '.$result['html']);
        }

        return self::SUCCESS;
    }
}
