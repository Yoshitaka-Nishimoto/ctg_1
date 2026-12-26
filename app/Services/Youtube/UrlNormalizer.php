<?php

namespace App\Services\Youtube;

use InvalidArgumentException;

/**
 * Extracts the video id from the URL shapes YouTube uses and builds the
 * canonical https://www.youtube.com/watch?v={id} URL (contextGraph.md §3.1).
 *
 * Supported: watch?v=, youtu.be/, shorts/, embed/, live/, v/, m. and music. hosts.
 */
class UrlNormalizer
{
    private const ID_PATTERN = '/^[A-Za-z0-9_-]{11}$/';

    private const HOSTS = ['youtube.com', 'www.youtube.com', 'm.youtube.com', 'music.youtube.com', 'youtube-nocookie.com', 'www.youtube-nocookie.com'];

    public function isYoutubeHost(string $host): bool
    {
        return in_array($host, [...self::HOSTS, 'youtu.be', 'www.youtu.be'], true);
    }

    /**
     * @throws InvalidArgumentException when no valid video id can be found
     */
    public function videoId(string $url): string
    {
        $url = trim($url);

        if (! preg_match('#^https?://#i', $url)) {
            $url = 'https://'.$url;
        }

        $parts = parse_url($url);
        $host = strtolower($parts['host'] ?? '');
        $path = trim($parts['path'] ?? '', '/');
        $id = null;

        if ($host === 'youtu.be' || $host === 'www.youtu.be') {
            $id = explode('/', $path)[0] ?? null;
        } elseif (in_array($host, self::HOSTS, true)) {
            parse_str($parts['query'] ?? '', $query);
            $segments = explode('/', $path);

            if ($segments[0] === 'watch') {
                $id = $query['v'] ?? null;
            } elseif (in_array($segments[0], ['shorts', 'embed', 'live', 'v', 'e'], true)) {
                $id = $segments[1] ?? null;
            }
        }

        if (! is_string($id) || ! preg_match(self::ID_PATTERN, $id)) {
            throw new InvalidArgumentException('YouTube の動画 URL として認識できません。');
        }

        return $id;
    }

    public function canonicalUrl(string $videoId): string
    {
        return "https://www.youtube.com/watch?v={$videoId}";
    }

    /** @return array{video_id: string, url: string} */
    public function normalize(string $url): array
    {
        $id = $this->videoId($url);

        return ['video_id' => $id, 'url' => $this->canonicalUrl($id)];
    }
}
