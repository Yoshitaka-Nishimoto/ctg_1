<?php

namespace Tests\Unit;

use App\Services\Youtube\VttParser;
use PHPUnit\Framework\TestCase;

class VttParserTest extends TestCase
{
    public function test_rolling_automatic_captions_yield_each_line_once(): void
    {
        // The shape of YouTube automatic captions: each cue repeats the previous line,
        // adds a new one with word-timing tags, and is followed by a 10 ms echo cue.
        $vtt = <<<'VTT'
        WEBVTT
        Kind: captions
        Language: ja

        00:00:00.000 --> 00:00:02.500 align:start position:0%
        こんにちは<00:00:00.800><c>今日は</c><00:00:01.200><c>Gemini</c>

        00:00:02.500 --> 00:00:02.510 align:start position:0%
        こんにちは今日はGemini

        00:00:02.510 --> 00:00:05.000 align:start position:0%
        こんにちは今日はGemini
        新しい<00:00:03.000><c>モデルの</c><00:00:03.500><c>話です</c>

        00:00:05.000 --> 00:00:05.010 align:start position:0%
        新しいモデルの話です

        00:00:05.010 --> 00:00:08.000 align:start position:0%
        新しいモデルの話です
        料金は&amp;据え置き
        VTT;

        $this->assertSame([
            ['start' => 0.0, 'end' => 2.51, 'text' => 'こんにちは今日はGemini'],
            ['start' => 2.51, 'end' => 5.01, 'text' => '新しいモデルの話です'],
            ['start' => 5.01, 'end' => 8.0, 'text' => '料金は&据え置き'],
        ], (new VttParser)->parse($vtt));
    }

    public function test_manual_captions_keep_cue_ids_hours_and_repeated_lines_far_apart(): void
    {
        $vtt = "WEBVTT\r\n\r\nNOTE a comment\r\n\r\n1\r\n01:00:01.000 --> 01:00:02.000\r\n<v Speaker>はい</v>\r\n\r\n2\r\n01:00:02.000 --> 01:00:03.000\r\n一つ目\r\n\r\n3\r\n01:00:03.000 --> 01:00:04.000\r\n二つ目\r\n\r\n4\r\n01:00:04.000 --> 01:00:05.000\r\n三つ目\r\n\r\n5\r\n01:00:05.000 --> 01:00:06.000\r\nはい\r\n";

        $lines = (new VttParser)->parse($vtt);

        $this->assertSame(['はい', '一つ目', '二つ目', '三つ目', 'はい'], array_column($lines, 'text'));
        $this->assertSame(3601.0, $lines[0]['start']);
        $this->assertSame(3606.0, $lines[4]['end']);
    }

    public function test_an_empty_or_header_only_file_has_no_lines(): void
    {
        $this->assertSame([], (new VttParser)->parse("WEBVTT\nKind: captions\n"));
        $this->assertSame([], (new VttParser)->parse(''));
    }
}
