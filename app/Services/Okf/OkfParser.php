<?php

namespace App\Services\Okf;

use Illuminate\Support\Facades\File;
use InvalidArgumentException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Parses an OKF v0.3 Markdown file or string into an OkfDocument (D-0039).
 */
class OkfParser
{
    public function __construct(private readonly YamlFrontmatter $frontmatter) {}

    public function parseFile(string $path): OkfDocument
    {
        if (! File::isFile($path)) {
            throw new InvalidArgumentException("ファイルが見つかりません: {$path}");
        }

        return $this->parseString(File::get($path), $path);
    }

    public function parseString(string $markdown, ?string $sourcePath = null): OkfDocument
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $markdown);
        $hash = hash('sha256', $normalized);

        ['yaml' => $yamlText, 'body' => $body] = $this->frontmatter->split($normalized);

        try {
            $parsed = Yaml::parse($yamlText);
        } catch (ParseException $e) {
            throw new InvalidArgumentException('YAML frontmatter の構文エラー: '.$e->getMessage(), previous: $e);
        }

        if (! is_array($parsed) || array_is_list($parsed)) {
            throw new InvalidArgumentException('YAML frontmatter はキーと値のマップである必要があります。');
        }

        [$markdownTitle, $knowhowBody] = $this->extractTitleAndLeadBody($body);

        return new OkfDocument(
            frontmatter: $parsed,
            body: $body,
            markdownTitle: $markdownTitle,
            knowhowBody: $knowhowBody,
            sourcePath: $sourcePath,
            contentHash: $hash,
        );
    }

    /**
     * Extract the first H1 heading and the body prose before the first H2 section.
     *
     * @return array{0: ?string, 1: string}
     */
    private function extractTitleAndLeadBody(string $body): array
    {
        $lines = explode("\n", $body);
        $title = null;
        $bodyLines = [];
        $seenContent = false;

        foreach ($lines as $line) {
            if (! $seenContent && trim($line) === '') {
                continue;
            }

            if (! $seenContent && preg_match('/^#\s+(.+)$/u', $line, $matches) === 1) {
                $title = trim($matches[1]);
                $seenContent = true;

                continue;
            }

            $seenContent = true;

            if (preg_match('/^##\s+/u', $line) === 1) {
                break;
            }

            $bodyLines[] = $line;
        }

        return [$title, trim(implode("\n", $bodyLines))];
    }
}
