<?php

namespace App\Services\Youtube;

/**
 * Policy P-001: choose the subtitle track (contextGraph.md §5).
 *
 *   manual ja -> manual en -> auto ja -> auto en -> other manual -> (ASR when enabled)
 *
 * "auto" means the original-language speech recognition track only. YouTube also
 * offers machine-translated automatic tracks (e.g. auto "ja" for an English video);
 * those are never selected, because translating a recognition result twice loses
 * accuracy and the summarizer writes Japanese anyway (D-0018).
 */
class SubtitleTrackSelector
{
    /** Pseudo tracks yt-dlp lists under "subtitles" that are not transcripts. */
    private const IGNORED = ['live_chat', 'rechat'];

    /**
     * @param  array<string, mixed>  $metadata  yt-dlp --dump-json output
     * @return array{choice: array{lang: string, automatic: bool, kind: string, rule: string}|null, candidates: array{manual: list<string>, auto_original: list<string>, auto_translated_count: int}, original_language: string|null}
     */
    public function select(array $metadata): array
    {
        $manual = array_values(array_diff(array_keys($metadata['subtitles'] ?? []), self::IGNORED));
        $autoAll = array_keys($metadata['automatic_captions'] ?? []);
        $original = $this->baseLang($metadata['language'] ?? null);

        // Original-language recognition tracks: "<lang>-orig", or the plain track of the video's own language.
        $autoOriginal = array_values(array_filter($autoAll, function (string $lang) use ($original) {
            return str_ends_with($lang, '-orig') || ($original !== null && $lang === $original);
        }));

        $candidates = [
            'manual' => $manual,
            'auto_original' => $autoOriginal,
            'auto_translated_count' => count($autoAll) - count($autoOriginal),
        ];

        $choice = $this->pickManual($manual, 'ja', 'P-001: 手動字幕 ja')
            ?? $this->pickManual($manual, 'en', 'P-001: 手動字幕 en')
            ?? $this->pickAuto($autoOriginal, 'ja', 'P-001: 自動字幕 ja（原語）')
            ?? $this->pickAuto($autoOriginal, 'en', 'P-001: 自動字幕 en（原語）')
            ?? ($manual !== [] ? ['lang' => $manual[0], 'automatic' => false, 'kind' => 'manual', 'rule' => 'P-001: その他の手動字幕'] : null);

        return ['choice' => $choice, 'candidates' => $candidates, 'original_language' => $original];
    }

    /** @param  list<string>  $langs */
    private function pickManual(array $langs, string $base, string $rule): ?array
    {
        foreach ($langs as $lang) {
            if ($this->baseLang($lang) === $base) {
                return ['lang' => $lang, 'automatic' => false, 'kind' => 'manual', 'rule' => $rule];
            }
        }

        return null;
    }

    /** @param  list<string>  $langs */
    private function pickAuto(array $langs, string $base, string $rule): ?array
    {
        // Prefer the explicit "-orig" track when both exist.
        usort($langs, fn ($a, $b) => str_ends_with($b, '-orig') <=> str_ends_with($a, '-orig'));

        foreach ($langs as $lang) {
            if ($this->baseLang($lang) === $base) {
                return ['lang' => $lang, 'automatic' => true, 'kind' => 'auto', 'rule' => $rule];
            }
        }

        return null;
    }

    /** "en-US" / "en-orig" / "ja" -> "en" / "en" / "ja" */
    private function baseLang(?string $lang): ?string
    {
        if ($lang === null || $lang === '') {
            return null;
        }

        return strtolower(preg_split('/[-_]/', $lang)[0]);
    }
}
