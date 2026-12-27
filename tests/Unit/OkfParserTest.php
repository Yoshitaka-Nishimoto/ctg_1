<?php

namespace Tests\Unit;

use App\Services\Okf\OkfParser;
use App\Services\Okf\YamlFrontmatter;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for OKF v0.3 YAML frontmatter + Markdown parsing (D-0039).
 */
class OkfParserTest extends TestCase
{
    private OkfParser $parser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->parser = new OkfParser(new YamlFrontmatter);
    }

    public function test_it_parses_handwritten_yaml_and_extracts_title_and_lead_body(): void
    {
        $markdown = <<<'MD'
---
# 手書きコメント付き YAML
okf: 0.3
id: ctg:knowhow:15
type: knowhow
title: OKF と DB を併用する
category: 設計
tags: [OKF, PostgreSQL, OKF, " "]
x-ctg-id: 15
x-ctg-source-id: 3
x-ctg-confidence: 0.85
---

# 見出しのタイトル

本文の 1 段落目です。

本文の 2 段落目です。

## 根拠
- ここは本文に含めない
MD;

        $doc = $this->parser->parseString($markdown, 'sample.okf.md');

        $this->assertSame('0.3', $doc->okfVersion());
        $this->assertSame('knowhow', $doc->type());
        $this->assertSame(15, $doc->knowhowId());
        $this->assertSame(3, $doc->sourceId());
        $this->assertSame('OKF と DB を併用する', $doc->resolvedTitle());
        $this->assertSame("本文の 1 段落目です。\n\n本文の 2 段落目です。", $doc->resolvedBody());
        $this->assertSame(['OKF', 'PostgreSQL'], $doc->resolvedTags());
        $this->assertSame(0.85, $doc->resolvedConfidence());
        $this->assertSame('sample.okf.md', $doc->sourcePath);
        $this->assertSame(64, strlen($doc->contentHash));
    }

    public function test_it_rejects_documents_without_frontmatter(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->parser->parseString("# Frontmatter なし\n\n本文");
    }

    public function test_it_rejects_invalid_yaml_syntax(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->parser->parseString("---\nokf: [unclosed\n---\n\n# タイトル\n\n本文");
    }
}
