<?php

namespace Tests\Unit;

use App\Services\Web\SourceUrlClassifier;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SourceUrlClassifierTest extends TestCase
{
    public static function urls(): array
    {
        return [
            'video' => ['https://youtu.be/SVUymPVBvfo', 'youtube', 'https://www.youtube.com/watch?v=SVUymPVBvfo'],
            'page without tracking or fragment' => ['https://Example.com/Post?id=3&utm_source=x#top', 'web', 'https://example.com/Post?id=3'],
            'site root without scheme' => ['example.com', 'web', 'https://example.com/'],
            'ChatGPT' => ['https://chatgpt.com/share/abc', 'chat', 'https://chatgpt.com/share/abc'],
            'Claude' => ['https://claude.ai/chat/abc', 'chat', 'https://claude.ai/chat/abc'],
            'look-alike chat host' => ['https://claude.ai.example.com/chat', 'web', 'https://claude.ai.example.com/chat'],
        ];
    }

    #[DataProvider('urls')]
    public function test_it_tells_the_kind_and_canonical_url(string $input, string $kind, string $url): void
    {
        $result = app(SourceUrlClassifier::class)->classify($input);

        $this->assertSame([$kind, $url], [$result['kind'], $result['url']]);
    }

    public static function unusable(): array
    {
        return [
            'empty' => [''],
            'words' => ['ただの 文章です。'],
            'other scheme' => ['file:///etc/passwd'],
            'script' => ['javascript:alert(1)'],
            'container name' => ['http://pgsql:5432'],
            'credentials' => ['https://user:secret@example.com/'],
            'YouTube channel' => ['https://www.youtube.com/@somechannel'],
        ];
    }

    #[DataProvider('unusable')]
    public function test_it_refuses_unusable_input(string $input): void
    {
        $this->expectException(InvalidArgumentException::class);

        app(SourceUrlClassifier::class)->classify($input);
    }
}
