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
 * Judges relations between a new know-how and its candidates — the core of the
 * context graph (contextGraph.md §4.5). Prompt: resources/prompts/knowhow_linker.md
 */
#[Timeout(180)]
#[Temperature(0.1)]
class KnowhowLinker implements Agent, HasStructuredOutput
{
    use Promptable;

    /** @param  list<string>  $relations  usable vocabulary keys (core + accepted) */
    public function __construct(private readonly array $relations = []) {}

    public function instructions(): Stringable|string
    {
        return PromptLibrary::get('knowhow_linker', [
            'relations' => implode(', ', $this->relations),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'judgements' => $schema->array()->items($schema->object([
                'candidate_id' => $schema->integer()->required(),
                'relation' => $schema->string()->description('語彙のキー、none、または other:<提案名>')->required(),
                'direction' => $schema->string()->enum(['new_to_candidate', 'candidate_to_new'])->description('有向の関係の向き')->required(),
                'confidence' => $schema->number()->min(0)->max(1)->required(),
                'rationale' => $schema->string()->description('判断理由（日本語、200〜600 字目安）')->required(),
                'used_precedent_ids' => $schema->array()->items($schema->integer())->required(),
                'conflicts_with_precedent' => $schema->boolean()->description('参照した人間の前例と異なる結論なら true')->required(),
            ]))->required(),
        ];
    }
}
