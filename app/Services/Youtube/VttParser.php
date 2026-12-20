<?php

namespace App\Services\Youtube;

/**
 * Parses WebVTT into timed lines (contextGraph.md §4.2).
 *
 * YouTube automatic captions are "rolling": every cue repeats the previous line
 * and adds a new one, with inline word-timing tags and 10 ms echo cues. This
 * parser strips tags and emits each distinct line once, timed by the cue in
 * which it first appeared.
 */
class VttParser
{
    /** How many recently emitted lines to compare against when de-duplicating. */
    private const WINDOW = 3;

    /**
     * @return list<array{start: float, end: float, text: string}>
     */
    public function parse(string $vtt): array
    {
        $vtt = str_replace(["\r\n", "\r"], "\n", $vtt);
        $blocks = preg_split("/\n{2,}/", trim($vtt));

        $lines = [];
        $recent = [];

        foreach ($blocks as $block) {
            $rows = explode("\n", $block);

            // Find the timing row (a cue may start with an identifier line).
            $timingIndex = null;
            foreach ($rows as $i => $row) {
                if (str_contains($row, '-->')) {
                    $timingIndex = $i;
                    break;
                }
            }

            if ($timingIndex === null) {
                continue; // header, NOTE, STYLE, REGION
            }

            if (! preg_match('/^\s*([\d:.]+)\s*-->\s*([\d:.]+)/', $rows[$timingIndex], $m)) {
                continue;
            }

            $start = $this->seconds($m[1]);
            $end = $this->seconds($m[2]);

            foreach (array_slice($rows, $timingIndex + 1) as $row) {
                $text = $this->clean($row);

                if ($text === '' || in_array($text, $recent, true)) {
                    continue;
                }

                $lines[] = ['start' => $start, 'end' => $end, 'text' => $text];
                $recent[] = $text;

                if (count($recent) > self::WINDOW) {
                    array_shift($recent);
                }
            }

            // A line that keeps showing in later cues is still being spoken: extend its end time.
            $last = array_key_last($lines);
            if ($last !== null && $end > $lines[$last]['end'] && in_array($lines[$last]['text'], array_map([$this, 'clean'], array_slice($rows, $timingIndex + 1)), true)) {
                $lines[$last]['end'] = $end;
            }
        }

        return $lines;
    }

    private function clean(string $row): string
    {
        $text = preg_replace('/<[^>]*>/', '', $row);            // <00:00:01.000>, <c>, </c>, <v Name>
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/\s+/u', ' ', $text);

        return trim($text);
    }

    private function seconds(string $timestamp): float
    {
        $parts = array_reverse(explode(':', $timestamp));
        $seconds = 0.0;

        foreach ($parts as $i => $part) {
            $seconds += (float) $part * (60 ** $i);
        }

        return round($seconds, 3);
    }
}
