<?php

namespace App\Support;

use App\Models\TranscriptSegment;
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
