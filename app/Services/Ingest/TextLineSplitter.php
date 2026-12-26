<?php

namespace App\Services\Ingest;

/**
 * Turns page or chat text into the lines Segmenter groups. Text has no time code, so
 * start and end hold the paragraph number (1, 2, …) instead of seconds (D-0037).
 */
class TextLineSplitter
{
    /** Longer paragraphs are split, so that a segment stays near its target size. */
    private const MAX_CHARS = 500;

    /** @return list<array{start: float, end: float, text: string}> */
    public function split(string $text): array
    {
        $lines = [];
        $paragraph = 0;

        foreach (preg_split('/\R/u', $text) as $line) {
            $line = trim($line);

            if ($line === '') {
                continue;
            }

            $paragraph++;

            foreach ($this->pieces($line) as $piece) {
                $lines[] = ['start' => (float) $paragraph, 'end' => (float) $paragraph, 'text' => $piece];
            }
        }

        return $lines;
    }

    /** @return list<string> */
    private function pieces(string $line): array
    {
        if (mb_strlen($line) <= self::MAX_CHARS) {
            return [$line];
        }

        $pieces = [];

        foreach (preg_split('/(?<=[。！？])|(?<=[.!?])\s+/u', $line, flags: PREG_SPLIT_NO_EMPTY) as $sentence) {
            array_push($pieces, ...mb_str_split($sentence, self::MAX_CHARS));
        }

        return $pieces;
    }
}
