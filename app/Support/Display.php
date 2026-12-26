<?php

namespace App\Support;

use App\Models\Knowhow;
use App\Models\TranscriptSegment;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Small formatting helpers shared by the Livewire pages.
 */
class Display
{
    public const STATUS_LABELS = [
        'queued' => '待機中',
        'fetching' => '字幕取得中',
        'segmenting' => '分割・埋め込み中',
        'ready' => '未分析',
        'summarizing' => '要約中',
        'linking' => '関係付け中',
        'done' => '完了',
        'failed' => '失敗',
        'needs_review' => '要確認',
    ];

    public const OUTCOME_LABELS = [
        'applied' => '適用',
        'skipped' => '見送り',
        'needs_review' => 'レビュー待ち',
        'approved' => '承認',
        'rejected' => '却下',
        'overridden' => '変更して承認',
    ];

    public const ACTOR_LABELS = ['agent' => 'AI', 'job' => 'ジョブ', 'human' => '人間', 'system' => 'システム'];

    public static function status(string $status): string
    {
        return self::STATUS_LABELS[$status] ?? $status;
    }

    public static function outcome(string $outcome): string
    {
        return self::OUTCOME_LABELS[$outcome] ?? $outcome;
    }

    public static function actor(string $actorType): string
    {
        return self::ACTOR_LABELS[$actorType] ?? $actorType;
    }

    /** Stored UTC timestamp shown in config('ctg.display_timezone'). */
    public static function datetime(?\DateTimeInterface $value, string $format = 'Y-m-d H:i'): string
    {
        return $value === null
            ? ''
            : Carbon::instance($value)->setTimezone(config('ctg.display_timezone'))->format($format);
    }

    /** Know-how ids written in AI text, e.g. "ID 8", "（ID 12）", "ID: 3". */
    public const KNOWHOW_ID_PATTERN = '/ID[\s:：]*(\d+)/u';

    /** @return list<int> */
    public static function knowhowIdsIn(?string $text): array
    {
        preg_match_all(self::KNOWHOW_ID_PATTERN, (string) $text, $m);

        return array_values(array_unique(array_map('intval', $m[1])));
    }

    /**
     * Escape $text and turn each known "ID n" into a link with a hover card
     * showing that know-how's title and body.
     *
     * @param  Collection<int, Knowhow>  $knowhows  keyed by id
     */
    public static function withKnowhowTooltips(?string $text, Collection $knowhows): string
    {
        $parts = preg_split(self::KNOWHOW_ID_PATTERN, (string) $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_OFFSET_CAPTURE);
        preg_match_all(self::KNOWHOW_ID_PATTERN, (string) $text, $labels);

        $html = '';
        foreach ($parts as $i => [$chunk]) {
            if ($i % 2 === 0) {
                $html .= e($chunk);

                continue;
            }

            $label = $labels[0][intdiv($i, 2)];
            $knowhow = $knowhows->get((int) $chunk);

            if (! $knowhow) {
                $html .= e($label);

                continue;
            }

            $html .= sprintf(
                '<span class="group relative inline-block">'
                    .'<a href="%s" class="font-medium text-sky-700 underline decoration-dotted underline-offset-2 dark:text-sky-400">%s</a>'
                    .'<span class="pointer-events-none invisible absolute bottom-full left-0 z-20 mb-1 w-80 whitespace-normal rounded-lg border border-zinc-200 bg-white p-3 text-left text-xs font-normal text-zinc-700 opacity-0 shadow-lg transition group-hover:visible group-hover:opacity-100 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-300">'
                    .'<span class="block font-semibold text-zinc-900 dark:text-zinc-100">%s</span>'
                    .'<span class="mt-1 block">%s</span>'
                    .'<span class="mt-1 block text-zinc-500">出典: %s</span>'
                    .'</span></span>',
                e(route('knowhows.show', $knowhow)),
                e($label),
                e($knowhow->title),
                e(Str::limit($knowhow->body, 220)),
                e($knowhow->source?->title ?? ''),
            );
        }

        return $html;
    }

    public static function mmss(int|float|null $seconds): string
    {
        $s = (int) floor((float) $seconds);

        return $s >= 3600
            ? sprintf('%d:%02d:%02d', intdiv($s, 3600), intdiv($s % 3600, 60), $s % 60)
            : sprintf('%d:%02d', intdiv($s, 60), $s % 60);
    }

    /** https://www.youtube.com/watch?v={id}&t={sec}s (CLAUDE.md Phase 7) */
    public static function youtube(string $videoId, int|float|null $seconds = null): string
    {
        $url = "https://www.youtube.com/watch?v={$videoId}";

        return $seconds === null ? $url : $url.'&t='.(int) floor((float) $seconds).'s';
    }

    /** Markdown from the AI, rendered without raw HTML or unsafe links. */
    public static function markdown(?string $markdown): string
    {
        return Str::markdown((string) $markdown, [
            'html_input' => 'escape',
            'allow_unsafe_links' => false,
        ]);
    }

    /**
     * Turn [K12] into a know-how link and [S34] into a time-coded video link.
     *
     * @param  Collection<int, TranscriptSegment>  $segments  keyed by id, with source loaded
     */
    public static function citations(string $html, Collection $segments): string
    {
        $html = preg_replace_callback('/\[K(\d+)\]/', fn ($m) => sprintf(
            '<a href="%s" class="font-mono text-sky-700 hover:underline dark:text-sky-400">[K%d]</a>',
            e(route('knowhows.show', (int) $m[1])),
            (int) $m[1],
        ), $html);

        return preg_replace_callback('/\[S(\d+)\]/', function ($m) use ($segments) {
            $segment = $segments->get((int) $m[1]);

            if (! $segment?->source) {
                return $m[0];
            }

            return sprintf(
                '<a href="%s" target="_blank" rel="noopener" class="font-mono text-rose-700 hover:underline dark:text-rose-400">[%s %s]</a>',
                e(self::youtube($segment->source->video_id, $segment->start_sec)),
                'S'.$segment->id,
                self::mmss($segment->start_sec),
            );
        }, $html);
    }
}
