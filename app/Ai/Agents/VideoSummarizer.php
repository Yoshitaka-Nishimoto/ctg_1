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
 * Summarizes a video, web page or LLM chat and extracts know-how and concepts (contextGraph.md §4.4).
 * Prompt: resources/prompts/video_summarizer.md, or page_summarizer.md for pages and chats (D-0037).
 * The name stays, because decision traces refer to it.
 */
#[Timeout(300)]
#[Temperature(0.2)]
class VideoSummarizer implements Agent, HasStructuredOutput
{
    use Promptable;

    /**
     * @param  string  $kind  sources.kind
     * @param  string|null  $genre  sources.genre (D-0049: market_research appends dedicated extraction guide)
     */
    public function __construct(
        private readonly string $kind = 'youtube',
        private readonly ?string $genre = null,
    ) {}

    public function instructions(): Stringable|string
    {
        $base = $this->kind === 'youtube'
            ? PromptLibrary::get('video_summarizer')
            : PromptLibrary::get('page_summarizer', ['kind_label' => $this->kind === 'chat' ? 'LLM とのチャット' : 'Web ページ']);

        if ($this->genre === 'market_research') {
            return $base."\n\n".PromptLibrary::get('market_research_addon');
        }

        return $base;
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'tldr' => $schema->string()->description('1〜2 文の要約（日本語）')->required(),
            'summary_md' => $schema->string()->description('見出しと箇条書きを含む日本語 Markdown の要約')->required(),
            'key_points' => $schema->array()->items($schema->object([
                'text' => $schema->string()->required(),
                'start_sec' => $schema->integer()->description($this->kind === 'youtube' ? 'その話題が始まる秒' : 'その話題が始まる段落の番号')->required(),
            ]))->required(),
            'knowhows' => $schema->array()->items($schema->object([
                'title' => $schema->string()->description('命令形または名詞句の簡潔なタイトル')->required(),
                'body' => $schema->string()->description('何を・いつ・なぜ・どうやって（比較や手順は Markdown の箇条書きや表を使ってよい）')->required(),
                'diagram_mermaid' => $schema->string()->description('構造・フロー・役割分担を図解する Mermaid コード（flowchart LR/TD や sequenceDiagram 等、フェンス記号なし）。図にする必然性がなければ空文字')->required(),
                'category' => $schema->string()->description(
                    $this->genre === 'market_research'
                        ? '例: 顧客ペイン, 競合・代替手段, 価格・支払意欲, 市場トレンド・規制, 獲得チャネル'
                        : '例: 設計, 運用, 学習法, ツール, ビジネス'
                )->required(),
                'tags' => $schema->array()->items($schema->string())->required(),
                'evidence_segment_seqs' => $schema->array()->items($schema->integer())->description('根拠のセグメント番号（入力の [seq|位置] の seq）')->required(),
                'evidence_quote' => $schema->string()->description('根拠となる部分の短い引用（原文のまま、'.config('ctg.quote_max_chars').' 字以内）')->required(),
                'confidence' => $schema->number()->min(0)->max(1)->required(),
            ]))->required(),
            'excluded_note' => $schema->string()->description('ノウハウとして採らなかったものの傾向と理由（日本語）')->required(),
            'concepts' => $schema->array()->items($schema->object([
                'name' => $schema->string()->required(),
                'kind' => $schema->string()->enum(['concept', 'tool', 'person', 'organization', 'method'])->required(),
                'description' => $schema->string()->required(),
            ]))->required(),
            'knowhow_concepts' => $schema->array()->items($schema->object([
                'knowhow_index' => $schema->integer()->description('knowhows 配列の 0 始まりの添字')->required(),
                'concept_name' => $schema->string()->required(),
                'relation' => $schema->string()->enum(['mentions', 'example_of', 'prerequisite_of'])->required(),
            ]))->required(),
        ];
    }
}
