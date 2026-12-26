<?php

namespace App\Services\Web;

use App\Services\Youtube\UrlNormalizer;
use InvalidArgumentException;

/**
 * Tells what a submitted URL is (video, web page or LLM chat) and gives its canonical form (contextGraph.md §3.1).
 */
class SourceUrlClassifier
{
    public function __construct(private readonly UrlNormalizer $youtube) {}

    /**
     * @return array{kind: string, video_id: string|null, url: string}
     *
     * @throws InvalidArgumentException when it is not a usable URL
     */
    public function classify(string $input): array
    {
        $input = trim($input);
        $url = preg_match('#^[a-z][a-z0-9+.-]*://#i', $input) ? $input : 'https://'.$input;
        $parts = parse_url($url) ?: [];
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower($parts['host'] ?? '');

        if (! in_array($scheme, ['http', 'https'], true) || ! str_contains($host, '.') || preg_match('/\s/u', $url) || isset($parts['user'])) {
            throw new InvalidArgumentException('URL として認識できません。https:// で始まる URL を入力してください。');
        }

        // A YouTube URL that is not a video (channel, playlist) is refused rather than read as a page.
        if ($this->youtube->isYoutubeHost($host)) {
            return ['kind' => 'youtube', ...$this->youtube->normalize($url)];
        }

        $query = $this->withoutTracking($parts['query'] ?? '');
        $canonical = $scheme.'://'.$host
            .(isset($parts['port']) ? ':'.$parts['port'] : '')
            .($parts['path'] ?? '/')
            .($query !== '' ? '?'.$query : '');

        return [
            'kind' => array_key_exists($host, config('ctg.chat_hosts')) ? 'chat' : 'web',
            'video_id' => null,
            'url' => $canonical,
        ];
    }

    private function withoutTracking(string $query): string
    {
        return implode('&', array_filter(
            explode('&', $query),
            fn (string $pair) => $pair !== '' && ! preg_match('/^(utm_[a-z]+|gclid|fbclid)(=|$)/i', $pair),
        ));
    }
}
