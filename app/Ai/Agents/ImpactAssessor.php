<?php

namespace App\Ai\Agents;

use App\Ai\PromptLibrary;
use App\Models\Assessment;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Attributes\Temperature;
use Laravel\Ai\Attributes\Timeout;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasStructuredOutput;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Promptable;
use Laravel\Ai\Providers\Tools\WebSearch;
use Stringable;

/**
 * Estimates one aspect (cost / risk / benefit) of a review item (D-0024).
 * Video evidence first; Google Search grounding (laravel/ai WebSearch) fills gaps
 * with general figures, labelled basis=web. Prompt: resources/prompts/impact_assessor.md.
 */
#[Timeout(180)]
#[Temperature(0.2)]
class ImpactAssessor implements Agent, HasStructuredOutput, HasTools
{
    use Promptable;

    /** @param  string  $prompt  impact_assessor (a review item) or impact_assessor_source (a whole video, D-0029) */
    public function __construct(
        private readonly string $aspect,
        private readonly bool $webSearch,
        private readonly int $maxSearches = 3,
        private readonly string $prompt = 'impact_assessor',
    ) {}

    public function instructions(): Stringable|string
    {
        return PromptLibrary::get($this->prompt, [
            'aspect' => Assessment::ASPECTS[$this->aspect] ?? $this->aspect,
            'web_rule' => $this->webSearch
                ? '出典に数値や具体的な記述がない項目は、Web 検索で一般的な目安（相場・統計・報告値）を調べて補ってください。その項目は basis=web とし、source_url に出典 URL を入れます。'
                : 'Web 検索は使えません。出典にない項目は basis=inference（あなたの推定）とし、推定であることが分かる書き方にしてください。',
        ]);
    }

    public function tools(): iterable
    {
        return $this->webSearch ? [new WebSearch(maxSearches: $this->maxSearches)] : [];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'summary' => $schema->string()->description('この観点の要点（日本語 1〜2 文、主要な数値を含める）')->required(),
            'items' => $schema->array()->items($schema->object([
                'text' => $schema->string()->description('項目の説明（日本語）')->required(),
                'estimate' => $schema->string()->description('数値の目安（単位・幅付き。例: 月 2〜5 時間、10〜30%）。数値がなければ空文字')->required(),
                'basis' => $schema->string()->enum(['video', 'web', 'inference'])->description('video=出典（動画・Web ページ・チャット）の根拠 / web=Web 検索の一般的な目安 / inference=推定')->required(),
                'segment_id' => $schema->integer()->description('basis=video のときの根拠セグメント ID。それ以外は 0')->required(),
                'source_url' => $schema->string()->description('basis=web のときの出典 URL。それ以外は空文字')->required(),
            ]))->required(),
        ];
    }
}
