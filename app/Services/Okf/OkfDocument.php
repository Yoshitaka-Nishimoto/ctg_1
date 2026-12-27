<?php

namespace App\Services\Okf;

use Illuminate\Support\Carbon;
use Throwable;

/**
 * Immutable parsed representation of an OKF v0.3 Markdown document (D-0039).
 */
class OkfDocument
{
    /**
     * @param  array<string, mixed>  $frontmatter
     */
    public function __construct(
        public readonly array $frontmatter,
        public readonly string $body,
        public readonly ?string $markdownTitle,
        public readonly string $knowhowBody,
        public readonly ?string $sourcePath,
        public readonly string $contentHash,
    ) {}

    public function okfVersion(): string
    {
        $version = $this->frontmatter['okf'] ?? null;

        return is_scalar($version) ? trim((string) $version) : '';
    }

    public function type(): string
    {
        $type = $this->frontmatter['type'] ?? null;

        return is_string($type) ? trim($type) : '';
    }

    /** Extract the integer know-how ID from `x-ctg-id` or `id` (`ctg:knowhow:{id}`). */
    public function knowhowId(): ?int
    {
        if (isset($this->frontmatter['x-ctg-id']) && is_int($this->frontmatter['x-ctg-id'])) {
            return $this->frontmatter['x-ctg-id'];
        }

        return self::parseTypedId($this->frontmatter['id'] ?? null, 'knowhow');
    }

    /** Extract the integer source ID from `x-ctg-source-id`, `sources[0].id`, or `id` (`ctg:source:{id}`). */
    public function sourceId(): ?int
    {
        if ($this->type() === 'source') {
            if (isset($this->frontmatter['x-ctg-id']) && is_int($this->frontmatter['x-ctg-id'])) {
                return $this->frontmatter['x-ctg-id'];
            }

            return self::parseTypedId($this->frontmatter['id'] ?? null, 'source');
        }

        if (isset($this->frontmatter['x-ctg-source-id']) && is_int($this->frontmatter['x-ctg-source-id'])) {
            return $this->frontmatter['x-ctg-source-id'];
        }

        $sources = $this->frontmatter['sources'] ?? null;
        if (is_array($sources) && isset($sources[0]) && is_array($sources[0])) {
            return self::parseTypedId($sources[0]['id'] ?? null, 'source');
        }

        return null;
    }

    public function resolvedTitle(): string
    {
        $title = $this->frontmatter['title'] ?? null;

        if (is_string($title) && trim($title) !== '') {
            return trim($title);
        }

        return trim((string) ($this->markdownTitle ?? ''));
    }

    public function resolvedBody(): string
    {
        return trim($this->knowhowBody);
    }

    public function resolvedCategory(): string
    {
        $category = $this->frontmatter['category'] ?? null;

        return is_string($category) ? trim($category) : '';
    }

    /** @return list<string> */
    public function resolvedTags(): array
    {
        $tags = $this->frontmatter['tags'] ?? null;
        if (! is_array($tags)) {
            return [];
        }

        $clean = [];
        foreach ($tags as $tag) {
            if (! is_scalar($tag)) {
                continue;
            }
            $trimmed = trim((string) $tag);
            if ($trimmed !== '' && ! in_array($trimmed, $clean, true)) {
                $clean[] = $trimmed;
            }
        }

        return $clean;
    }

    public function resolvedConfidence(): ?float
    {
        $confidence = $this->frontmatter['x-ctg-confidence'] ?? null;

        if (is_int($confidence) || is_float($confidence)) {
            return round((float) $confidence, 2);
        }

        return null;
    }

    public function resolvedStatus(): ?string
    {
        $status = $this->frontmatter['x-ctg-status'] ?? null;

        return is_string($status) && trim($status) !== '' ? trim($status) : null;
    }

    public function parsedUpdatedAt(): ?Carbon
    {
        return self::parseTimestamp($this->frontmatter['updated_at'] ?? null);
    }

    public function resolvedStaleAfter(): ?string
    {
        $raw = $this->frontmatter['stale_after'] ?? null;

        if ($raw === null || $raw === '') {
            return null;
        }

        if (is_int($raw)) {
            return Carbon::createFromTimestampUTC($raw)->format('Y-m-d');
        }

        if ($raw instanceof \DateTimeInterface) {
            return Carbon::instance($raw)->format('Y-m-d');
        }

        if (is_string($raw) && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($raw)) === 1) {
            return trim($raw);
        }

        return null;
    }

    public static function parseTypedId(mixed $value, string $expectedType): ?int
    {
        if (! is_string($value)) {
            return null;
        }

        if (preg_match('/^ctg:'.preg_quote($expectedType, '/').':([1-9]\d*)$/', trim($value), $matches) === 1) {
            return (int) $matches[1];
        }

        return null;
    }

    public static function parseTimestamp(mixed $value): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            if (is_int($value)) {
                return Carbon::createFromTimestampUTC($value);
            }

            if ($value instanceof \DateTimeInterface) {
                return Carbon::instance($value)->utc();
            }

            if (is_string($value)) {
                return Carbon::parse($value)->utc();
            }
        } catch (Throwable) {
            return null;
        }

        return null;
    }
}
