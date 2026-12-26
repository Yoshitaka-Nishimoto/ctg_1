<?php

namespace App\Services\Ingest;

/**
 * Groups timed transcript lines into search/evidence segments (contextGraph.md §4.3).
 *
 * - Target 400–700 tokens per segment; cut at a sentence end once past the minimum,
 *   force a cut at the maximum.
 * - Overlap: the last line of a segment is repeated as the first line of the next.
 * - start_sec / end_sec come from the first / last line (seconds, or paragraph numbers for text).
 */
class Segmenter
{
    public function __construct(
        private readonly int $minTokens = 400,
        private readonly int $maxTokens = 700,
    ) {}

    /**
     * @param  list<array{start: float, end: float, text: string}>  $lines
     * @param  string|null  $glue  put between lines; null joins spoken lines into sentences
     * @return list<array{seq: int, start_sec: float, end_sec: float, text: string, token_estimate: int}>
     */
    public function segment(array $lines, ?string $glue = null): array
    {
        $segments = [];
        $current = [];
        $tokens = 0;
        $onlyOverlap = false; // $current holds nothing but the line carried over from the previous segment

        foreach ($lines as $line) {
            $lineTokens = self::estimateTokens($line['text']);

            if ($current !== [] && ! $onlyOverlap && $tokens + $lineTokens > $this->maxTokens) {
                $segments[] = $current;
                $current = [$current[array_key_last($current)]]; // overlap
                $tokens = self::estimateTokens($current[0]['text']);
            }

            $current[] = $line;
            $tokens += $lineTokens;
            $onlyOverlap = false;

            if ($tokens >= $this->minTokens && $this->endsSentence($line['text'])) {
                $segments[] = $current;
                $current = [$line]; // overlap
                $tokens = $lineTokens;
                $onlyOverlap = true;
            }
        }

        if ($current !== [] && ! $onlyOverlap) {
            $segments[] = $current;
        }

        return array_map(function (array $group, int $seq) use ($glue) {
            $texts = array_column($group, 'text');
            $text = $glue === null ? $this->join($texts) : implode($glue, $texts);

            return [
                'seq' => $seq,
                'start_sec' => (float) $group[0]['start'],
                'end_sec' => (float) max(array_column($group, 'end')),
                'text' => $text,
                'token_estimate' => self::estimateTokens($text),
            ];
        }, $segments, array_keys($segments));
    }

    /**
     * Rough token estimate: ~4 ASCII characters per token, ~2 CJK characters per token
     * (§4.3: 400–700 tokens ≈ 800–1,400 Japanese characters).
     */
    public static function estimateTokens(string $text): int
    {
        $total = mb_strlen($text);
        $ascii = strlen(preg_replace('/[^\x00-\x7F]/', '', $text));

        return (int) ceil($ascii / 4 + ($total - $ascii) / 2);
    }

    private function endsSentence(string $text): bool
    {
        return (bool) preg_match('/[.!?。！？」』]$/u', $text);
    }

    /** @param  list<string>  $texts */
    private function join(array $texts): string
    {
        $out = '';

        foreach ($texts as $text) {
            if ($out === '') {
                $out = $text;
            } elseif (preg_match('/[\x{3000}-\x{30FF}\x{4E00}-\x{9FFF}\x{FF00}-\x{FFEF}]$/u', $out) || preg_match('/^[\x{3000}-\x{30FF}\x{4E00}-\x{9FFF}\x{FF00}-\x{FFEF}]/u', $text)) {
                $out .= $text; // no spaces between Japanese lines
            } else {
                $out .= ' '.$text;
            }
        }

        return $out;
    }
}
