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
 * Answers questions from stored know-how with evidence links (contextGraph.md §4.7).
 * Prompt: resources/prompts/knowledge_answerer.md. Used by the /ask screen (Phase 7).
 */
#[Timeout(120)]
#[Temperature(0.2)]
class KnowledgeAnswerer implements Agent, HasStructuredOutput
{
    use Promptable;

    public function instructions(): Stringable|string
    {
        return PromptLibrary::get('knowledge_answerer');
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'coverage' => $schema->string()->enum(['full', 'partial', 'none'])->description('根拠のカバー範囲: full=直接答えている / partial=一部・関連する原則から答えられる / none=関係する根拠がない')->required(),
            'answer_md' => $schema->string()->description('日本語 Markdown の回答。根拠を [K12] [S34] の形で本文中に示す')->required(),
            'used_knowhow_ids' => $schema->array()->items($schema->integer())->required(),
            'used_segment_ids' => $schema->array()->items($schema->integer())->required(),
            'cautions' => $schema->array()->items($schema->string())->description('矛盾する知見や人間の前例に基づく注意事項')->required(),
        ];
    }
}
