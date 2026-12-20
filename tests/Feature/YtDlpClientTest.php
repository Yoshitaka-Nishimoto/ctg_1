<?php

namespace Tests\Feature;

use App\Services\Youtube\YtDlpClient;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use RuntimeException;
use Tests\TestCase;

/** yt-dlp is run with an argument array and its failures surface as exceptions (§4.2). */
class YtDlpClientTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = storage_path('framework/testing/yt-'.uniqid());
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);

        parent::tearDown();
    }

    public function test_metadata_runs_dump_json_with_an_argument_array(): void
    {
        Process::fake(['*' => Process::result(output: json_encode(['id' => 'SVUymPVBvfo', 'title' => 'T']))]);

        $meta = (new YtDlpClient)->metadata('https://www.youtube.com/watch?v=SVUymPVBvfo; rm -rf /');

        $this->assertSame('T', $meta['title']);
        Process::assertRan(fn (PendingProcess $p) => $p->command === ['yt-dlp', '--skip-download', '--dump-json', '--no-warnings', 'https://www.youtube.com/watch?v=SVUymPVBvfo; rm -rf /']);
    }

    public function test_metadata_that_is_not_json_is_an_error(): void
    {
        Process::fake(['*' => Process::result(output: 'not json')]);

        $this->expectException(RuntimeException::class);
        (new YtDlpClient)->metadata('https://youtu.be/SVUymPVBvfo');
    }

    public function test_a_failed_run_reports_the_exit_code_and_stderr(): void
    {
        Process::fake(['*' => Process::result(errorOutput: 'ERROR: Video unavailable', exitCode: 1)]);

        $this->expectExceptionMessage('yt-dlp failed (exit 1): ERROR: Video unavailable');
        (new YtDlpClient)->metadata('https://youtu.be/SVUymPVBvfo');
    }

    public function test_subtitle_asks_for_the_track_and_reads_the_written_file(): void
    {
        Process::fake(function (PendingProcess $p) {
            File::put("{$this->dir}/SVUymPVBvfo.ja.vtt", "WEBVTT\n");

            return Process::result();
        });

        $vtt = (new YtDlpClient)->subtitle('https://youtu.be/SVUymPVBvfo', 'SVUymPVBvfo', 'ja', true, $this->dir);

        $this->assertSame("WEBVTT\n", $vtt);
        Process::assertRan(fn (PendingProcess $p) => array_slice($p->command, 0, 7) === ['yt-dlp', '--skip-download', '--no-warnings', '--write-auto-subs', '--sub-langs', 'ja', '--sub-format']);
    }

    public function test_a_missing_subtitle_file_is_an_error(): void
    {
        Process::fake(['*' => Process::result()]);

        $this->expectExceptionMessage('did not write the subtitle file [en]');
        (new YtDlpClient)->subtitle('https://youtu.be/SVUymPVBvfo', 'SVUymPVBvfo', 'en', false, $this->dir);
    }
}
