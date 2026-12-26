<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * An ingested YouTube video (contextGraph.md §3.1).
 */
#[Unguarded]
class Source extends Model
{
    /** `ready`: ingested, waiting for a human to start the analysis (D-0036). */
    public const STATUSES = ['queued', 'fetching', 'segmenting', 'ready', 'summarizing', 'linking', 'done', 'failed', 'needs_review'];

    /** A job is queued or running for the video. */
    public const RUNNING_STATUSES = ['queued', 'fetching', 'segmenting', 'summarizing', 'linking'];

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

    public function isRunning(): bool
    {
        return in_array($this->status, self::RUNNING_STATUSES, true);
    }

    /** Whether ingest finished: segments exist and every one is embedded. */
    public function hasUsableTranscript(): bool
    {
        return $this->segments()->exists() && $this->segments()->whereNull('embedding')->doesntExist();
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
     */
    public function thumbnailUrl(): string
    {
        return "https://i.ytimg.com/vi/{$this->video_id}/hqdefault.jpg";
    }
}
