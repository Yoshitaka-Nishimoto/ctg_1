<?php

namespace App\Services\Okf;

use InvalidArgumentException;

/**
 * Dependency-free YAML 1.2 frontmatter serializer for OKF v0.3 documents (D-0038),
 * plus frontmatter splitting for OKF Import (D-0039).
 *
 * Preserves UTF-8 Japanese text natively while quoting ambiguous scalars and
 * using literal block scalars for clean multiline text.
 */
class YamlFrontmatter
{
    /** @var list<string> */
    private const RESERVED_SCALARS = [
        'true', 'false', 'null', 'yes', 'no', 'on', 'off', 'y', 'n', '~',
        '.nan', '.inf', '-.inf', '+.inf',
    ];

    /**
     * Split a Markdown document with YAML frontmatter into raw YAML and Markdown body.
     *
     * @return array{yaml: string, body: string}
     */
    public function split(string $markdown): array
    {
        $normalized = preg_replace('/^\xEF\xBB\xBF/', '', $markdown) ?? $markdown;
        $normalized = str_replace(["\r\n", "\r"], "\n", $normalized);

        if (! str_starts_with($normalized, "---\n")) {
            throw new InvalidArgumentException('OKF ファイルの先頭に YAML frontmatter（---）がありません。');
        }

        if (preg_match('/\A---\n(.*?)\n---(?:\n|\z)(.*)\z/s', $normalized, $matches) !== 1) {
            throw new InvalidArgumentException('YAML frontmatter の終了区切り（---）が見つかりません。');
        }

        return [
            'yaml' => $matches[1],
            'body' => ltrim($matches[2], "\n"),
        ];
    }

    /**
     * Render a complete Markdown document with YAML frontmatter.
     *
     * @param  array<string, mixed>  $frontmatter
     */
    public function render(array $frontmatter, string $body): string
    {
        $yaml = rtrim($this->dump($frontmatter));
        $trimmedBody = trim($body);

        if ($trimmedBody === '') {
            return "---\n{$yaml}\n---\n";
        }

        return "---\n{$yaml}\n---\n\n{$trimmedBody}\n";
    }

    /**
     * Serialize an associative array or list into YAML.
     *
     * @param  array<int|string, mixed>  $data
     */
    public function dump(array $data, int $indent = 0): string
    {
        if ($data === []) {
            return str_repeat(' ', $indent)."[]\n";
        }

        if (array_is_list($data)) {
            return $this->dumpList($data, $indent);
        }

        return $this->dumpMap($data, $indent);
    }

    /**
     * @param  list<mixed>  $list
     */
    private function dumpList(array $list, int $indent): string
    {
        $pad = str_repeat(' ', $indent);
        $lines = [];

        foreach ($list as $item) {
            if (is_array($item)) {
                if ($item === []) {
                    $lines[] = "{$pad}- []";
                } elseif (array_is_list($item)) {
                    $lines[] = "{$pad}-";
                    $lines[] = rtrim($this->dumpList($item, $indent + 2), "\n");
                } else {
                    $lines[] = $this->dumpMapListItem($item, $indent);
                }

                continue;
            }

            $lines[] = $this->formatPrefixedScalar("{$pad}- ", $item, $indent + 2);
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * @param  array<string, mixed>  $map
     */
    private function dumpMap(array $map, int $indent): string
    {
        $pad = str_repeat(' ', $indent);
        $lines = [];

        foreach ($map as $key => $value) {
            $encodedKey = $this->formatKey((string) $key);

            if (is_array($value)) {
                if ($value === []) {
                    $lines[] = "{$pad}{$encodedKey}: []";
                } else {
                    $lines[] = "{$pad}{$encodedKey}:";
                    $lines[] = rtrim($this->dump($value, $indent + 2), "\n");
                }

                continue;
            }

            $lines[] = $this->formatPrefixedScalar("{$pad}{$encodedKey}: ", $value, $indent + 2);
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * Render a map inside a YAML sequence, putting the first key on the "- " line.
     *
     * @param  array<string, mixed>  $map
     */
    private function dumpMapListItem(array $map, int $indent): string
    {
        $pad = str_repeat(' ', $indent);
        $childPad = str_repeat(' ', $indent + 2);
        $lines = [];
        $first = true;

        foreach ($map as $key => $value) {
            $encodedKey = $this->formatKey((string) $key);
            $prefix = $first ? "{$pad}- {$encodedKey}: " : "{$childPad}{$encodedKey}: ";
            $first = false;

            if (is_array($value)) {
                if ($value === []) {
                    $lines[] = rtrim($prefix).' []';
                } else {
                    $lines[] = rtrim($prefix);
                    $lines[] = rtrim($this->dump($value, $indent + 4), "\n");
                }

                continue;
            }

            $lines[] = $this->formatPrefixedScalar($prefix, $value, $indent + 4);
        }

        return implode("\n", $lines);
    }

    private function formatPrefixedScalar(string $prefix, mixed $value, int $blockIndent): string
    {
        if (is_string($value) && $this->canUseLiteralBlock($value)) {
            $blockPad = str_repeat(' ', $blockIndent);
            $normalized = str_replace(["\r\n", "\r"], "\n", $value);
            $blockLines = array_map(
                static fn (string $line): string => $line === '' ? '' : $blockPad.$line,
                explode("\n", $normalized),
            );

            return rtrim($prefix)." |-\n".implode("\n", $blockLines);
        }

        return $prefix.$this->formatScalar($value);
    }

    private function canUseLiteralBlock(string $value): bool
    {
        if (! str_contains($value, "\n") && ! str_contains($value, "\r")) {
            return false;
        }

        $normalized = str_replace(["\r\n", "\r"], "\n", $value);

        if (str_ends_with($normalized, "\n") || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F\t]/', $normalized) === 1) {
            return false;
        }

        $firstLine = explode("\n", $normalized, 2)[0];

        return $firstLine !== '' && ! str_starts_with($firstLine, ' ');
    }

    private function formatKey(string $key): string
    {
        if (preg_match('/^[A-Za-z0-9_-]+$/', $key) === 1 && ! $this->isReservedOrNumeric($key)) {
            return $key;
        }

        return $this->quoteString($key);
    }

    private function formatScalar(mixed $value): string
    {
        if ($value === null) {
            return 'null';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_int($value)) {
            return (string) $value;
        }

        if (is_float($value)) {
            if (! is_finite($value)) {
                return 'null';
            }

            $formatted = rtrim(rtrim(sprintf('%.6F', $value), '0'), '.');

            return str_contains($formatted, '.') ? $formatted : $formatted.'.0';
        }

        $string = (string) $value;

        if ($this->needsQuoting($string)) {
            return $this->quoteString($string);
        }

        return $string;
    }

    private function needsQuoting(string $value): bool
    {
        if ($value === '' || trim($value) !== $value) {
            return true;
        }

        if ($this->isReservedOrNumeric($value)) {
            return true;
        }

        if (preg_match('/[\x00-\x1F\x7F\\\\"\':#\[\]{},&*!|>%@`?]/', $value) === 1) {
            return true;
        }

        if (str_starts_with($value, '-')) {
            return true;
        }

        return false;
    }

    private function isReservedOrNumeric(string $value): bool
    {
        if (in_array(strtolower($value), self::RESERVED_SCALARS, true)) {
            return true;
        }

        if (is_numeric($value)) {
            return true;
        }

        if (preg_match('/^0[xXoObB][0-9A-Fa-f_]+$/', $value) === 1) {
            return true;
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}/', $value) === 1) {
            return true;
        }

        return false;
    }

    private function quoteString(string $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
