<?php

namespace Tests\Unit;

use App\Services\Okf\YamlFrontmatter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Verifies that our dependency-free YAML serializer round-trips cleanly
 * through Symfony's YAML parser across Japanese text and edge-case scalars.
 */
class YamlFrontmatterTest extends TestCase
{
    public function test_it_renders_valid_yaml_frontmatter_and_round_trips_through_symfony_yaml(): void
    {
        $formatter = new YamlFrontmatter;

        $data = [
            'okf' => '0.3',
            'id' => 'ctg:knowhow:42',
            'title' => '既存のDBとOKFを併用する: "役割分担" #設計',
            'verified' => false,
            'stale_after' => '2027-06-25',
            'empty_tags' => [],
            'tags' => ['設計', 'true', 'null', '123', '-dash', '  padded  '],
            'x-ctg-confidence' => 0.85,
            'x-ctg-id' => 42,
            'nullable' => null,
            'x-ctg-relations' => [
                [
                    'relation' => 'supports',
                    'label_ja' => '補強する',
                    'rationale' => "1行目の理由\n2行目の理由（詳細）",
                    'weight' => 1.0,
                ],
                [
                    'relation' => 'extends',
                    'rationale' => "  先頭に空白がある複数行\n\tタブあり\n",
                    'nested' => ['a', 'b'],
                ],
            ],
        ];

        $markdown = $formatter->render($data, "# 見出し\n\n本文テキスト");

        $this->assertStringStartsWith("---\n", $markdown);
        $this->assertStringEndsWith("# 見出し\n\n本文テキスト\n", $markdown);

        [, $yamlBlock, $body] = explode("---\n", $markdown, 3);
        $parsed = Yaml::parse($yamlBlock);

        $this->assertSame($data, $parsed);
        $this->assertSame("\n# 見出し\n\n本文テキスト\n", $body);
        $this->assertStringContainsString('既存のDBとOKFを併用する', $yamlBlock);
    }
}
