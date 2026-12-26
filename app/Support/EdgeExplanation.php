<?php

namespace App\Support;

use App\Models\Concept;
use App\Models\GraphEdge;
use App\Models\Knowhow;
use App\Models\Source;

/**
 * Explains one edge for the "なぜ？" button.
 *
 * Edges made by a per-pair decision (knowhow.link, a human ruling) are explained by that
 * decision's own rationale. Edges made in bulk while summarizing (knowhow.extract,
 * summary.generate) share one trace whose rationale describes the whole extraction, so
 * this builds a sentence about the edge itself from what was recorded. No AI call.
 */
class EdgeExplanation
{
    /** Trace actions that create many edges at once. */
    public const BULK_ACTIONS = ['knowhow.extract', 'summary.generate'];

    /** The sentence about this edge, or null when its trace already explains it. */
    public static function for(GraphEdge $edge): ?string
    {
        $trace = $edge->decisionTrace;

        if (! $trace || ! in_array($trace->action, self::BULK_ACTIONS, true)) {
            return null;
        }

        $from = $edge->from;
        $to = $edge->to;

        $sentence = match (true) {
            $edge->relation === 'mentions' && $to instanceof Concept => sprintf('要約 AI がノウハウを抽出するとき、ノウハウ「%s」が%s「%s」に言及していると判定した。', self::name($from), self::kind($to), $to->name),
            $edge->relation === 'example_of' && $to instanceof Concept => sprintf('要約 AI がノウハウを抽出するとき、ノウハウ「%s」を%s「%s」の具体例と判定した。', self::name($from), self::kind($to), $to->name),
            $edge->relation === 'prerequisite_of' && $from instanceof Concept => sprintf('要約 AI がノウハウを抽出するとき、%s「%s」がノウハウ「%s」の前提になると判定した。', self::kind($from), $from->name, self::name($to)),
            $edge->relation === 'extracted_from' => sprintf('ノウハウ「%s」は、この%sから抽出された（根拠 %d か所）。', self::name($from), self::content($to), count($edge->evidence['evidence'] ?? [])),
            $edge->relation === 'summarized_as' => self::content($from).'から要約を生成した。',
            default => null,
        };

        if ($sentence === null) {
            return null;
        }

        $concept = $from instanceof Concept ? $from : ($to instanceof Concept ? $to : null);
        if ($concept?->description) {
            $sentence .= "\n{$concept->name}: {$concept->description}";
        }

        return $sentence;
    }

    private static function name(mixed $node): string
    {
        return match (true) {
            $node instanceof Knowhow => $node->title,
            $node instanceof Concept => $node->name,
            $node instanceof Source => $node->label(),
            default => '?',
        };
    }

    /** e.g. 動画の字幕 */
    private static function content(mixed $source): string
    {
        return $source instanceof Source ? $source->kindLabel().($source->isYoutube() ? 'の字幕' : 'の本文') : '出典';
    }

    private static function kind(Concept $concept): string
    {
        return [
            'concept' => '概念',
            'tool' => 'ツール',
            'person' => '人物',
            'organization' => '組織',
            'method' => '手法',
        ][$concept->kind] ?? '概念';
    }
}
