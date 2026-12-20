<?php

namespace Tests\Unit;

use App\Services\ContextGraph\ConceptResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ConceptResolverNormalizeTest extends TestCase
{
    public static function names(): array
    {
        return [
            // "サ" (E3 82 B5) shares bytes with "。" (E3 80 82); a byte-wise trim broke it.
            'katakana head' => ['サブエージェント', 'サブエージェント'],
            'punctuation around' => ['・サブエージェント。', 'サブエージェント'],
            'nfkc and lower case' => ['ＲＡＧ　パイプライン', 'rag パイプライン'],
            'collapsed spaces' => ["  Claude   Code \n", 'claude code'],
            'inner punctuation kept' => ['A・B', 'a・b'],
        ];
    }

    #[DataProvider('names')]
    public function test_normalize(string $input, string $expected): void
    {
        $normalized = ConceptResolver::normalize($input);

        $this->assertSame($expected, $normalized);
        $this->assertTrue(mb_check_encoding($normalized, 'UTF-8'));
    }
}
