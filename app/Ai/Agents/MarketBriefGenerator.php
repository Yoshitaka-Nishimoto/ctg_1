<?php

namespace App\Ai\Agents;

use App\Ai\PromptLibrary;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Attributes\Temperature;
use Laravel\Ai\Attributes\Timeout;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasStructuredOutput;
use Laravel\Ai\Promptable;
use Stringable;

/**
 * Generates a structured solopreneur market research brief for a ResearchTheme (D-0050).
 * Prompt: resources/prompts/market_brief.md.
 */
#[Timeout(180)]
#[Temperature(0.2)]
class MarketBriefGenerator implements Agent, HasStructuredOutput
{
    use Promptable;

    public function instructions(): Stringable|string
    {
        return PromptLibrary::get('market_brief');
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'go_signal' => $schema->string()
                ->enum(['strong_go', 'promising', 'cautious', 'no_go'])
                ->description('現時点の市場選定シグナル')
                ->required(),
            'summary_md' => $schema->string()
                ->description('5 セクション構成の日本語 Markdown ブリーフ（根拠は [K12] 形式で明示）')
                ->required(),
            'key_risks' => $schema->array()->items($schema->string())
                ->description('主要なリスク・反証（2〜5 件）')
                ->required(),
            'next_experiments' => $schema->array()->items($schema->string())
                ->description('1 週間以内に実行できる最小検証アクション（2〜4 件）')
                ->required(),
            'used_knowhow_ids' => $schema->array()->items($schema->integer())
                ->description('ブリーフの根拠として引用したノウハウ ID 一覧')
                ->required(),
        ];
    }
}
