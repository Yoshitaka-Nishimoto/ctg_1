<?php

namespace Tests\Feature;

use App\Ai\Agents\MarketBriefGenerator;
use App\Models\Concept;
use App\Models\DecisionTrace;
use App\Models\GraphEdge;
use App\Models\Knowhow;
use App\Models\ResearchTheme;
use App\Models\Source;
use App\Models\User;
use App\Services\MarketResearch\MarketResearchService;
use Database\Seeders\RelationTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** MarketResearch Phase 2: research_themes, comparison table, pain ranking, competitor matrix, and brief generation (D-0050). */
class MarketResearchPhase2Test extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RelationTypeSeeder::class);
        $this->user = User::factory()->create();
    }

    public function test_research_page_requires_auth(): void
    {
        $this->get(route('research'))->assertRedirect(route('login'));
        $this->actingAs($this->user)->get(route('research'))->assertOk()->assertSee('市場調査（MarketResearch）');
    }

    public function test_compare_themes_scores_and_ranks_multiple_market_candidates(): void
    {
        $service = app(MarketResearchService::class);
        $strong = $service->createTheme('個人開発者向けインボイス自動化', '日本のソロ開発者', '月額2,000円想定', $this->user);
        $weak = $service->createTheme('汎用メモアプリ', '一般消費者', null, $this->user);

        // Strong theme: 2 sources (YouTube + Chat), verified pain + pricing + competitor + supporting edge
        $s1 = Source::create(['url' => 'https://www.youtube.com/watch?v=mrp20000001', 'video_id' => 'mrp20000001', 'kind' => 'youtube', 'title' => '個人開発インボイス体験談', 'genre' => 'market_research', 'research_theme_id' => $strong->id, 'status' => 'done']);
        $s2 = Source::create(['url' => 'https://perplexity.ai/search/mrp2-1', 'kind' => 'chat', 'title' => 'インボイス相場調査', 'genre' => 'market_research', 'research_theme_id' => $strong->id, 'status' => 'done']);

        $pain = Knowhow::create(['source_id' => $s1->id, 'title' => 'Stripe決済後のインボイス発行に毎月3時間かかる', 'body' => '手動発行が負担。', 'category' => '顧客ペイン', 'confidence' => 0.9, 'status' => 'active', 'verified_at' => now(), 'verified_by' => $this->user->id]);
        $price = Knowhow::create(['source_id' => $s2->id, 'title' => '月額1,980円なら即導入したい声が多い', 'body' => '支払意欲あり。', 'category' => '価格・支払意欲', 'confidence' => 0.85, 'status' => 'active', 'verified_at' => now(), 'verified_by' => $this->user->id]);
        $comp = Knowhow::create(['source_id' => $s1->id, 'title' => '既存会計ソフトはStripe連携が弱い', 'body' => '手動CSVが必要。', 'category' => '競合・代替手段', 'confidence' => 0.8, 'status' => 'active']);

        GraphEdge::create([
            'from_type' => 'knowhow', 'from_id' => $price->id,
            'to_type' => 'knowhow', 'to_id' => $pain->id,
            'relation' => 'evidences_demand', 'weight' => 0.9, 'status' => 'active',
        ]);

        // Weak theme: 1 unverified chat source only
        $s3 = Source::create(['url' => 'https://perplexity.ai/search/mrp2-2', 'kind' => 'chat', 'title' => 'メモアプリ市場', 'genre' => 'market_research', 'research_theme_id' => $weak->id, 'status' => 'done']);
        Knowhow::create(['source_id' => $s3->id, 'title' => 'メモアプリは競合が多い', 'body' => 'レッドオーシャン。', 'category' => '競合・代替手段', 'confidence' => 0.5, 'status' => 'active']);

        $comparison = $service->compareThemes();

        $this->assertCount(2, $comparison);
        $this->assertSame($strong->id, $comparison[0]['theme']->id);
        $this->assertGreaterThan($comparison[1]['evidence_score'], $comparison[0]['evidence_score']);
        $this->assertSame(1, $comparison[0]['pain_count']);
        $this->assertSame(1, $comparison[0]['pricing_count']);
        $this->assertSame(1, $comparison[0]['demand_edges_count']);
        $this->assertSame(1, $comparison[1]['chat_unverified_count']);
    }

    public function test_theme_detail_ranks_pains_and_builds_competitor_matrix(): void
    {
        $service = app(MarketResearchService::class);
        $theme = $service->createTheme('工務店向け見積もりAI', '中小工務店', null, $this->user);

        $s1 = Source::create(['url' => 'https://www.youtube.com/watch?v=mrp20000002', 'video_id' => 'mrp20000002', 'kind' => 'youtube', 'title' => '工務店DX事例', 'genre' => 'market_research', 'research_theme_id' => $theme->id, 'status' => 'done']);
        $s2 = Source::create(['url' => 'https://perplexity.ai/search/mrp2-3', 'kind' => 'chat', 'title' => '見積もりソフト比較', 'genre' => 'market_research', 'research_theme_id' => $theme->id, 'status' => 'done']);

        $topPain = Knowhow::create(['source_id' => $s1->id, 'title' => '図面からの拾い出しに1案件2日かかる', 'body' => '熟練者の属人化。', 'category' => '顧客ペイン', 'confidence' => 0.9, 'status' => 'active', 'verified_at' => now()]);
        $minorPain = Knowhow::create(['source_id' => $s2->id, 'title' => 'Excelテンプレートが古い', 'body' => '見た目が古い。', 'category' => '顧客ペイン', 'confidence' => 0.6, 'status' => 'active']);
        $support = Knowhow::create(['source_id' => $s2->id, 'title' => '見積もり遅延で相見積もりに負ける事例多数', 'body' => '失注原因になる。', 'category' => '価格・支払意欲', 'confidence' => 0.85, 'status' => 'active']);

        GraphEdge::create([
            'from_type' => 'knowhow', 'from_id' => $support->id,
            'to_type' => 'knowhow', 'to_id' => $topPain->id,
            'relation' => 'evidences_demand', 'weight' => 0.9, 'status' => 'active',
        ]);

        $excel = Concept::create(['name' => 'Excel', 'normalized_name' => 'excel', 'kind' => 'tool', 'description' => '表計算ソフト']);
        GraphEdge::create([
            'from_type' => 'knowhow', 'from_id' => $minorPain->id,
            'to_type' => 'concept', 'to_id' => $excel->id,
            'relation' => 'mentions', 'weight' => 1.0, 'status' => 'active',
        ]);

        $detail = $service->themeDetail($theme);

        $this->assertCount(2, $detail['pain_ranking']);
        $this->assertSame($topPain->id, $detail['pain_ranking'][0]['knowhow']->id);
        $this->assertSame(2, $detail['pain_ranking'][0]['independent_sources_count']);
        $this->assertCount(1, $detail['competitor_matrix']);
        $this->assertSame('Excel', $detail['competitor_matrix'][0]['concept']->name);
    }

    public function test_livewire_research_page_creates_theme_attaches_source_and_generates_brief(): void
    {
        $unassigned = Source::create([
            'url' => 'https://perplexity.ai/search/mrp2-4',
            'kind' => 'chat',
            'title' => 'ソロプレナー向け市場調査チャット',
            'genre' => 'market_research',
            'status' => 'done',
        ]);

        $kh = Knowhow::create([
            'source_id' => $unassigned->id,
            'title' => '個人開発者はLP検証に時間をかけすぎる',
            'body' => '検証前の作り込みが失敗要因。',
            'category' => '顧客ペイン',
            'confidence' => 0.85,
            'status' => 'active',
        ]);

        MarketBriefGenerator::fake([
            [
                'go_signal' => 'promising',
                'summary_md' => "## 1. 最も痛みが強いターゲットと課題\n[K{$kh->id}] が強いペインを示している。",
                'key_risks' => ['一次ヒアリングがまだ不足している'],
                'next_experiments' => ['Xで課題共感ポストを3本出して反応を測る'],
                'used_knowhow_ids' => [$kh->id],
            ],
        ]);

        $page = Livewire::actingAs($this->user)->test('pages::research')
            ->set('newName', 'LP高速検証ツール')
            ->set('newTargetSegment', 'ソロプレナー')
            ->call('createTheme')
            ->assertHasNoErrors()
            ->assertSee('LP高速検証ツール');

        $theme = ResearchTheme::where('name', 'LP高速検証ツール')->firstOrFail();

        $page->call('attachSource', $unassigned->id)
            ->assertHasNoErrors();

        $this->assertSame($theme->id, $unassigned->fresh()->research_theme_id);

        $page->set('focusInstruction', '初期費用ゼロで試せる案を重視')
            ->call('generateBrief')
            ->assertHasNoErrors()
            ->assertSee('判定: 有望')
            ->assertSee('Xで課題共感ポストを3本出して反応を測る');

        $trace = DecisionTrace::where('action', 'research.brief')
            ->where('subject_type', 'research_theme')
            ->where('subject_id', $theme->id)
            ->first();

        $this->assertNotNull($trace);
        $this->assertSame('promising', $trace->inputs['go_signal'] ?? null);
        $this->assertSame([$kh->id], $trace->inputs['used_knowhow_ids'] ?? null);
    }
}
