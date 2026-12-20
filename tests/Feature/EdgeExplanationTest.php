<?php

namespace Tests\Feature;

use App\Models\Concept;
use App\Models\Knowhow;
use App\Models\Source;
use App\Models\User;
use App\Services\ContextGraph\DecisionRecorder;
use App\Services\ContextGraph\EdgeWriter;
use App\Support\EdgeExplanation;
use Database\Seeders\RelationTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** "なぜ？" on an edge made in bulk explains the edge itself, not the whole extraction. */
class EdgeExplanationTest extends TestCase
{
    use RefreshDatabase;

    public function test_bulk_made_edges_get_a_sentence_and_pair_decisions_keep_their_own_reason(): void
    {
        $this->seed(RelationTypeSeeder::class);
        $source = Source::create(['url' => 'https://www.youtube.com/watch?v=explain001', 'video_id' => 'explain001', 'title' => 'v', 'status' => 'done']);
        $k = Knowhow::create(['source_id' => $source->id, 'title' => '実質コストを評価する', 'body' => 'b', 'category' => 'c', 'status' => 'active']);
        $other = Knowhow::create(['source_id' => $source->id, 'title' => '別のノウハウ', 'body' => 'b', 'category' => 'c', 'status' => 'active']);
        $tool = Concept::create(['name' => 'Gemini Helium', 'normalized_name' => 'gemini helium', 'kind' => 'tool', 'description' => 'Google の新モデル', 'aliases' => []]);
        $method = Concept::create(['name' => '並列処理', 'normalized_name' => '並列処理', 'kind' => 'method', 'aliases' => []]);

        $recorder = app(DecisionRecorder::class);
        $edges = app(EdgeWriter::class);
        $extract = $recorder->record(action: 'knowhow.extract', actorType: 'agent', actorId: 'x', subject: $source, rationale: 'ノウハウを 2 件抽出した。除外したもの: 宣伝。', outcome: 'applied');
        $link = $recorder->record(action: 'knowhow.link', actorType: 'agent', actorId: 'x', subject: $k, rationale: '補強している理由', outcome: 'applied');

        $mentions = $edges->write($k, $tool, 'mentions', $extract);
        $example = $edges->write($k, $method, 'example_of', $extract);
        $prereq = $edges->write($method, $other, 'prerequisite_of', $extract);
        $from = $edges->write($k, $source, 'extracted_from', $extract, 1.0, ['evidence' => [['start_sec' => 1], ['start_sec' => 9]]]);
        $pair = $edges->write($k, $other, 'supports', $link);

        $this->assertSame("要約 AI がノウハウを抽出するとき、ノウハウ「実質コストを評価する」がツール「Gemini Helium」に言及していると判定した。\nGemini Helium: Google の新モデル", EdgeExplanation::for($mentions->fresh()));
        $this->assertSame('要約 AI がノウハウを抽出するとき、ノウハウ「実質コストを評価する」を手法「並列処理」の具体例と判定した。', EdgeExplanation::for($example->fresh()));
        $this->assertSame('要約 AI がノウハウを抽出するとき、手法「並列処理」がノウハウ「別のノウハウ」の前提になると判定した。', EdgeExplanation::for($prereq->fresh()));
        $this->assertSame('ノウハウ「実質コストを評価する」は、この動画の字幕から抽出された（根拠の時刻 2 か所）。', EdgeExplanation::for($from->fresh()));
        $this->assertNull(EdgeExplanation::for($pair->fresh()));

        // On the video page the sentence comes first; the extraction record stays as background.
        Livewire::actingAs(User::factory()->create())
            ->test('pages::sources.show', ['source' => $source])
            ->assertSeeInOrder(['ツール「Gemini Helium」に言及していると判定した', '補足: このつながりを作った判断', 'ノウハウを 2 件抽出した'])
            ->assertSee('補強している理由');
    }
}
