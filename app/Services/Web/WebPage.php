<?php

namespace App\Services\Web;

use Illuminate\Support\Carbon;

/** A fetched page: its main text and what the source list shows about it. */
final readonly class WebPage
{
    public function __construct(
        public string $text,
        public bool $truncated,
        public string $title,
        public string $siteName,
        public ?string $description = null,
        public ?string $imageUrl = null,
        public ?Carbon $publishedAt = null,
    ) {}
}
