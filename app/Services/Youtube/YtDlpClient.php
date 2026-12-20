<?php

namespace App\Services\Youtube;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Thin wrapper around the yt-dlp binary (contextGraph.md §4.2).
 * Arguments are always passed as an array, never concatenated into a shell string.
 */
class YtDlpClient
{
    public function __construct(
        private readonly string $binary = 'yt-dlp',
        private readonly int $timeout = 300,
    ) {}

    /**
     * Video metadata from `yt-dlp --dump-json`.
     *
     * @return array<string, mixed>
     */
    public function metadata(string $url): array
    {
        $output = $this->run(['--skip-download', '--dump-json', '--no-warnings', $url]);

        $json = json_decode($output, true);

        if (! is_array($json)) {
            throw new RuntimeException('yt-dlp returned metadata that is not JSON.');
        }

        return $json;
    }

    /**
     * Download one subtitle track as VTT and return its contents.
     *
     * @param  bool  $automatic  true for an automatic-caption track, false for an uploaded one
     */
    public function subtitle(string $url, string $videoId, string $lang, bool $automatic, string $directory): string
    {
        File::ensureDirectoryExists($directory);

        $this->run([
            '--skip-download',
            '--no-warnings',
            $automatic ? '--write-auto-subs' : '--write-subs',
            '--sub-langs', $lang,
            '--sub-format', 'vtt',
            '-o', $directory.'/%(id)s.%(ext)s',
            $url,
        ]);

        $path = "{$directory}/{$videoId}.{$lang}.vtt";

        if (! File::exists($path)) {
            throw new RuntimeException("yt-dlp did not write the subtitle file [{$lang}].");
        }

        return File::get($path);
    }

    /** @param  list<string>  $arguments */
    private function run(array $arguments): string
    {
        $result = Process::timeout($this->timeout)->run([$this->binary, ...$arguments]);

        if ($result->failed()) {
            throw new RuntimeException(sprintf(
                'yt-dlp failed (exit %s): %s',
                $result->exitCode(),
                mb_substr(trim($result->errorOutput()), -1000)
            ));
        }

        return $result->output();
    }
}
