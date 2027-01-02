<?php

namespace App\Models;

use App\Support\Display;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * An ingested YouTube video, web page or LLM chat (contextGraph.md §3.1, D-0037).
 */
#[Unguarded]
class Source extends Model
{
    public const KIND_LABELS = ['youtube' => '動画', 'web' => 'Web ページ', 'chat' => 'チャット'];

    public const GENRES = [
        'ai' => 'AI関連',
        'market_research' => '市場調査',
        'video' => '動画関連',
        'investment' => '投資',
        'health' => '健康',
        'food' => '食事',
        'table_tennis' => '卓球',
        'other' => 'その他',
    ];

    /**
     * `ready`: ingested, waiting for a human to start the analysis (D-0036).
     * `needs_text`: the server cannot read the page, waiting for pasted text (D-0037).
     */
    public const STATUSES = ['queued', 'fetching', 'segmenting', 'ready', 'summarizing', 'linking', 'done', 'failed', 'needs_review', 'needs_text'];

    /** A job is queued or running for the video. */
    public const RUNNING_STATUSES = ['queued', 'fetching', 'segmenting', 'summarizing', 'linking'];

    protected $attributes = ['kind' => 'youtube'];

    protected function casts(): array
    {
        return [
            'published_at' => 'datetime',
            'duration_sec' => 'integer',
            'metadata' => 'array',
        ];
    }

    public function segments(): HasMany
    {
        return $this->hasMany(TranscriptSegment::class)->orderBy('seq');
    }

    public function summaries(): HasMany
    {
        return $this->hasMany(Summary::class);
    }

    public function currentSummary(): HasOne
    {
        return $this->hasOne(Summary::class)->where('is_current', true);
    }

    public function knowhows(): HasMany
    {
        return $this->hasMany(Knowhow::class);
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function researchTheme(): BelongsTo
    {
        return $this->belongsTo(ResearchTheme::class);
    }

    public function isRunning(): bool
    {
        return in_array($this->status, self::RUNNING_STATUSES, true);
    }

    /** Whether ingest finished: segments exist and every one is embedded. */
    public function hasUsableTranscript(): bool
    {
        return $this->segments()->exists() && $this->segments()->whereNull('embedding')->doesntExist();
    }

    public function isYoutube(): bool
    {
        return $this->kind === 'youtube';
    }

    public function isMarketResearch(): bool
    {
        return $this->genre === 'market_research';
    }

    public function kindLabel(): string
    {
        return self::KIND_LABELS[$this->kind] ?? $this->kind;
    }

    public function genreLabel(): string
    {
        return $this->genre === null ? '選択無し' : (self::GENRES[$this->genre] ?? $this->genre);
    }

    /** Title, or something that still identifies the source before it is fetched. */
    public function label(): string
    {
        return (string) ($this->title ?? $this->video_id ?? $this->url);
    }

    /** Whether this source accepts manually pasted text (pages, chats, or videos without subtitles, D-0047). */
    public function canAcceptPastedText(): bool
    {
        if (! $this->isYoutube()) {
            return true;
        }

        return $this->status === 'needs_text'
            || in_array($this->transcript_kind, ['none', 'pasted'], true)
            || $this->pasted_text !== null;
    }

    /** Whether segment positions represent paragraph numbers rather than video seconds. */
    public function usesParagraphPositions(): bool
    {
        return ! $this->isYoutube() || $this->transcript_kind === 'pasted';
    }

    /** Whether the detail page has something to do or show (a video still being ingested has nothing). */
    public function hasDetailPage(): bool
    {
        return ! $this->isYoutube()
            || in_array($this->status, ['ready', 'done', 'needs_text'], true)
            || ($this->status === 'failed' && $this->transcript_kind === 'none');
    }

    /**
     * Link to the evidence in the original (P-007): the second of a video; for a web page the
     * quote, as a text fragment that browsers scroll to and highlight when it matches.
     */
    public function linkAt(int|float|null $position, ?string $quote = null): string
    {
        return match (true) {
            $this->isYoutube() && $this->transcript_kind === 'pasted' => $this->watchUrl(null),
            $this->isYoutube() => $this->watchUrl($position),
            $this->kind === 'web' && filled($quote) => $this->url.'#:~:text='.str_replace('-', '%2D', rawurlencode($quote)),
            default => $this->url,
        };
    }

    /** start_sec / end_sec for people: a time in a video, a paragraph number elsewhere. */
    public function positionLabel(int|float|null $position): string
    {
        return $this->usesParagraphPositions() ? '段落 '.(int) $position : '▶ '.Display::mmss($position);
    }

    /** YouTube link to a given second (P-007: send users to the original video). */
    public function watchUrl(int|float|null $seconds = null): string
    {
        $url = "https://www.youtube.com/watch?v={$this->video_id}";

        return $seconds === null ? $url : $url.'&t='.(int) floor($seconds).'s';
    }

    /**
     * YouTube's "high" thumbnail (480x360), the same image video_manager shows.
     * Built from the video ID, so no API call or stored column is needed.
     * A web page has its og:image, if any.
     */
    public function thumbnailUrl(): ?string
    {
        if (! $this->isYoutube()) {
            return $this->metadata['image_url'] ?? null;
        }

        return "https://i.ytimg.com/vi/{$this->video_id}/hqdefault.jpg";
    }
}
