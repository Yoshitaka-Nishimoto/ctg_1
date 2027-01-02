<?php

namespace Tests\Feature;

use App\Ai\Agents\VideoSummarizer;
use App\Jobs\Ingest\SummarizeJob;
use App\Models\DecisionTrace;
use App\Models\Knowhow;
use App\Models\RelationType;
use App\Models\Source;
use App\Models\TranscriptSegment;
use App\Services\ContextGraph\PolicyGate;
use App\Services\Okf\KnowledgeQualityService;
use Database\Seeders\RelationTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** MarketResearch Phase 1: genre, summarizer prompt addon, stale days, and relation vocabulary (D-0049). */
class MarketResearchPhase1Test extends TestCase
{
    use RefreshDatabase;

    public function test_market_research_genre_is_available_on_source(): void
    {
        $source = Source::create([
            'url' => 'https://perplexity.ai/search/market-research-1',
            'kind' => 'chat',
            'title' => '工務店向け見積もりAIの市場調査',
            'genre' => 'market_research',
            'status' => 'ready',
        ]);

        $this->assertTrue($source->isMarketResearch());
        $this->assertSame('市場調査', $source->genreLabel());
        $this->assertArrayHasKey('market_research', Source::GENRES);
    }

    public function test_video_summarizer_appends_market_research_addon_only_for_market_research_genre(): void
    {
        $youtubeMarket = (string) (new VideoSummarizer('youtube', 'market_research'))->instructions();
        $chatMarket = (string) (new VideoSummarizer('chat', 'market_research'))->instructions();
        $youtubeAi = (string) (new VideoSummarizer('youtube', 'ai'))->instructions();
        $chatDefault = (string) (new VideoSummarizer('chat'))->instructions();

        $this->assertStringContainsString('市場調査モード', $youtubeMarket);
        $this->assertStringContainsString('顧客ペイン', $youtubeMarket);
        $this->assertStringContainsString('市場調査モード', $chatMarket);
        $this->assertStringContainsString('AI 推測・要一次確認', $chatMarket);

        $this->assertStringNotContainsString('市場調査モード', $youtubeAi);
        $this->assertStringNotContainsString('市場調査モード', $chatDefault);
    }

    public function test_summarize_job_passes_market_research_genre_and_records_it_on_traces(): void
    {
        $this->seed(RelationTypeSeeder::class);

        $source = Source::create([
            'url' => 'https://perplexity.ai/search/mr-summarize-1',
            'kind' => 'chat',
            'channel' => 'Perplexity',
            'title' => '個人開発SaaS課金管理の市場調査',
            'genre' => 'market_research',
            'transcript_kind' => 'pasted',
            'status' => 'ready',
        ]);

        TranscriptSegment::create([
            'source_id' => $source->id,
            'seq' => 0,
            'start_sec' => 1,
            'end_sec' => 1,
            'text' => '個人開発者はStripeの請求書対応と日本のインボイス対応に毎月数時間を費やしている。',
            'token_estimate' => 40,
        ]);

        VideoSummarizer::fake([
            [
                'tldr' => '個人開発者のインボイス対応ペインを整理した。',
                'summary_md' => "## 要点\n- インボイス対応の負担が大きい",
                'key_points' => [['text' => 'インボイス対応の工数', 'start_sec' => 1]],
                'knowhows' => [[
                    'title' => '個人開発者はStripeのインボイス対応に毎月数時間を費やしている',
                    'body' => '日本のソロ開発者はStripe決済後のインボイス発行に毎月数時間かかり不満が強い。',
                    'diagram_mermaid' => '',
                    'category' => '顧客ペイン',
                    'tags' => ['個人開発SaaS', 'ソロプレナー', 'インボイス'],
                    'evidence_segment_seqs' => [0],
                    'evidence_quote' => '個人開発者はStripeの請求書対応と日本のインボイス対応に毎月数時間を費やしている。',
                    'confidence' => 0.85,
                ]],
                'excluded_note' => '一般論のみ除外した。',
                'concepts' => [[
                    'name' => 'Stripe',
                    'kind' => 'tool',
                    'description' => 'オンライン決済プラットフォーム。',
                ]],
                'knowhow_concepts' => [[
                    'knowhow_index' => 0,
                    'concept_name' => 'Stripe',
                    'relation' => 'mentions',
                ]],
            ],
        ]);

        app()->call([new SummarizeJob($source), 'handle']);

        VideoSummarizer::assertPrompted(function ($prompt) {
            return str_contains($prompt->prompt, 'ジャンル: 市場調査');
        });

        $summaryTrace = DecisionTrace::where('action', 'summary.generate')->latest('id')->first();
        $extractTrace = DecisionTrace::where('action', 'knowhow.extract')->latest('id')->first();

        $this->assertSame('market_research', $summaryTrace?->inputs['genre'] ?? null);
        $this->assertSame('market_research', $extractTrace?->inputs['genre'] ?? null);
        $this->assertSame(config('ctg.prompt_version'), $extractTrace?->prompt_version);
    }

    public function test_market_research_categories_use_configured_stale_days(): void
    {
        $source = Source::create([
            'url' => 'https://example.com/mr-stale',
            'kind' => 'web',
            'title' => '競合価格調査',
            'genre' => 'market_research',
            'status' => 'done',
        ]);

        $createdAt = Carbon::parse('2026-10-01 00:00:00', 'Asia/Tokyo');
        $pricing = Knowhow::create([
            'source_id' => $source->id,
            'title' => '競合Aの月額料金は2,980円',
            'body' => '競合Aの標準プランは月額2,980円。',
            'category' => '価格・支払意欲',
            'status' => 'active',
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);

        $quality = app(KnowledgeQualityService::class);
        $effective = $quality->effectiveStaleAfter($pricing);

        $this->assertSame('2026-11-30', $effective->toDateString());
    }

    public function test_market_research_relation_types_exist_and_require_review(): void
    {
        foreach (['solves_pain', 'competes_with', 'evidences_demand'] as $key) {
            $type = RelationType::find($key);
            $this->assertNotNull($type, "RelationType [{$key}] should be present from migration.");
            $this->assertSame('core', $type->status);
            $this->assertContains($key, PolicyGate::KNOWHOW_PAIR_RELATIONS);

            $decision = (new PolicyGate)->decideLink($key, 0.95, 0.90);
            $this->assertSame(PolicyGate::NEEDS_REVIEW, $decision['outcome']);
        }
    }
}
