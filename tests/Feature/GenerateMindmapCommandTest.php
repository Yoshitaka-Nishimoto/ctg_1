<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/** Auto-regeneration of docs/ctg1_mindmap.{md,html} from current source code (D-0048). */
class GenerateMindmapCommandTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempDir = storage_path('framework/testing/mindmap-'.uniqid());
        File::ensureDirectoryExists($this->tempDir);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->tempDir);

        parent::tearDown();
    }

    public function test_command_generates_valid_markdown_and_html_mindmaps(): void
    {
        $this->artisan('ctg:generate-mindmap', ['--dir' => $this->tempDir])
            ->assertExitCode(0);

        $mdPath = $this->tempDir.'/ctg1_mindmap.md';
        $htmlPath = $this->tempDir.'/ctg1_mindmap.html';

        $this->assertFileExists($mdPath);
        $this->assertFileExists($htmlPath);

        $md = (string) file_get_contents($mdPath);
        $html = (string) file_get_contents($htmlPath);

        // UI routes, downstream methods, CLI, and Blade templates are included.
        foreach ([
            '/ 取り込み',
            'IngestUrl::__invoke()',
            'AskService::ask()',
            'auth/login.blade.php',
            'ctg:generate-mindmap',
        ] as $expected) {
            $this->assertStringContainsString($expected, $md);
            $this->assertStringContainsString($expected, $html);
        }

        // Every Markdown relative link must point to an existing file and valid line number.
        preg_match_all('/\]\(\.\.\/([^)#]+)(?:#L(\d+))?\)/', $md, $matches, PREG_SET_ORDER);
        $this->assertNotEmpty($matches);

        foreach ($matches as $m) {
            $target = base_path($m[1]);
            $this->assertFileExists($target, "Broken mindmap link: {$m[1]}");

            if (! empty($m[2])) {
                $lineCount = count(file($target) ?: []);
                $this->assertLessThanOrEqual($lineCount, (int) $m[2], "Line out of range: {$m[1]}#L{$m[2]}");
            }
        }
    }
}
