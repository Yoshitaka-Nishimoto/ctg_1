<?php

namespace Tests\Unit;

use App\Services\Youtube\UrlNormalizer;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class UrlNormalizerTest extends TestCase
{
    public static function validUrls(): array
    {
        return [
            'watch' => ['https://www.youtube.com/watch?v=SVUymPVBvfo'],
            'watch with extra params' => ['https://www.youtube.com/watch?list=PL1&v=SVUymPVBvfo&t=42s'],
            'youtu.be' => ['https://youtu.be/SVUymPVBvfo?si=abc'],
            'shorts' => ['https://www.youtube.com/shorts/SVUymPVBvfo'],
            'embed' => ['https://www.youtube-nocookie.com/embed/SVUymPVBvfo?start=10'],
            'live' => ['https://www.youtube.com/live/SVUymPVBvfo?feature=share'],
            'mobile' => ['https://m.youtube.com/watch?v=SVUymPVBvfo'],
            'music' => ['https://music.youtube.com/watch?v=SVUymPVBvfo'],
            'no scheme' => ['youtube.com/watch?v=SVUymPVBvfo'],
            'http and spaces' => ['  http://youtu.be/SVUymPVBvfo  '],
        ];
    }

    #[DataProvider('validUrls')]
    public function test_it_extracts_the_id_and_builds_the_canonical_url(string $url): void
    {
        $this->assertSame(
            ['video_id' => 'SVUymPVBvfo', 'url' => 'https://www.youtube.com/watch?v=SVUymPVBvfo'],
            (new UrlNormalizer)->normalize($url),
        );
    }

    public static function invalidUrls(): array
    {
        return [
            'other site' => ['https://vimeo.com/123456789'],
            'channel' => ['https://www.youtube.com/@somechannel'],
            'watch without v' => ['https://www.youtube.com/watch?list=PL1'],
            'id too short' => ['https://youtu.be/abc'],
            'id with bad chars' => ['https://www.youtube.com/watch?v=SVUymPVBv$o'],
            'look-alike host' => ['https://youtube.com.evil.example/watch?v=SVUymPVBvfo'],
            'empty' => [''],
        ];
    }

    #[DataProvider('invalidUrls')]
    public function test_it_rejects_urls_that_are_not_youtube_videos(string $url): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new UrlNormalizer)->normalize($url);
    }
}
