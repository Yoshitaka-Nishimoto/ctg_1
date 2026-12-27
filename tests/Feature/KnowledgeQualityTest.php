<?php

namespace Tests\Feature;

use App\Ai\Agents\KnowledgeAnswerer;
use App\Models\DecisionTrace;
use App\Models\GraphEdge;
use App\Models\Knowhow;
use App\Models\Source;
use App\Models\User;
use App\Services\ContextGraph\AskService;
use App\Services\Okf\KnowledgeQualityService;
use App\Services\Okf\OkfExporter;
use App\Services\Okf\OkfImporter;
use Database\Seeders\RelationTypeSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\Embeddings;
use Livewire\Livewire;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * OKF Stage 3: quality and freshness management (sources / verified / stale_after, D-0040).
 */
class KnowledgeQualityTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Source $chatSource;

    private Source $youtubeSource;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RelationTypeSeeder::class);
        Embeddings::fake();

        $this->user = User::factory()->create();

        $this->chatSource = Source::create([
            'kind' => 'chat',
            'url' => 'https://chatgpt.com/c/quality-test-1',
            'title' => 'AI モデルの比較チャット',
            'channel' => 'ChatGPT',
            'transcript_kind' => 'pasted',
            'status' => 'done',
        ]);

        $this->youtubeSource = Source::create([
            'kind' => 'youtube',
            'url' => 'https://www.youtube.com/watch?v=qual0000001',
            'video_id' => 'qual0000001',
            'title' => 'コンテキストグラフ設計解説',
            'language' => 'ja',
            'transcript_kind' => 'manual',
            'status' => 'done',
        ]);
    }

    public function test_verify_refresh_and_flag_stale_update_knowhow_and_record_decision_traces(): void
    {
        $service = app(KnowledgeQualityService::class);

        $knowhow = Knowhow::create([
            'source_id' => $this->chatSource->id,
            'title' => 'AI モデルの価格比較を定期的に見直す',
            'body' => '四半期ごとに公式料金表を確認する。',
            'category' => 'AI活用',
            'confidence' => 0.55,
            'status' => 'active',
        ]);

        // Initial state: unverified, AI活用 defaults to 90 days.
        $this->assertFalse($knowhow->isVerified());
        $this->assertSame(90, $service->defaultStaleDaysFor($knowhow));

        // 1. Verify with default deadline.
        $verifyTrace = $service->verify($knowhow, $this->user, '公式ドキュメントで内容を確認した。');
        $knowhow->refresh();

        $this->assertTrue($knowhow->isVerified());
        $this->assertSame($this->user->id, $knowhow->verified_by);
        $this->assertNotNull($knowhow->stale_after);
        $this->assertSame('knowhow.verify', $verifyTrace->action);
        $this->assertSame('human', $verifyTrace->actor_type);
        $this->assertFalse($verifyTrace->is_precedent);

        // 2. Flag stale.
        $flagTrace = $service->flagStale($knowhow, $this->user, '料金体系が改定されたため要見直し。');
        $knowhow->refresh();

        $this->assertSame('stale', $service->freshness($knowhow));
        $this->assertSame('knowhow.flag_stale', $flagTrace->action);

        // 3. Refresh with explicit future deadline.
        $nextYear = now('Asia/Tokyo')->addDays(120)->format('Y-m-d');
        $refreshTrace = $service->refresh($knowhow, $this->user, '改定後の最新料金を確認して更新した。', $nextYear);
        $knowhow->refresh();

        $this->assertSame('fresh', $service->freshness($knowhow));
        $this->assertSame($nextYear, $knowhow->stale_after->format('Y-m-d'));
        $this->assertSame('knowhow.refresh', $refreshTrace->action);
    }

    public function test_verify_rejects_short_reason_and_past_stale_after_date(): void
    {
        $service = app(KnowledgeQualityService::class);
        $knowhow = Knowhow::create([
            'source_id' => $this->youtubeSource->id,
            'title' => '検証バリデーション用ノウハウ',
            'body' => '本文。',
            'category' => '設計',
            'confidence' => 0.8,
            'status' => 'active',
        ]);

        try {
            $service->verify($knowhow, $this->user, '短い');
            $this->fail('Expected DomainException for short reason.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('10 字以上', $e->getMessage());
        }

        try {
            $service->verify($knowhow, $this->user, '過去日付のエラー確認テスト。', '2020-01-01');
            $this->fail('Expected DomainException for past date.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('明日以降', $e->getMessage());
        }
    }

    public function test_audit_detects_freshness_and_source_quality_signals(): void
    {
        $chatUnverified = Knowhow::create([
            'source_id' => $this->chatSource->id,
            'title' => 'チャット由来の未検証ノウハウ',
            'body' => '検証されていない LLM 回答。',
            'category' => 'AI活用',
            'evidence' => [],
            'confidence' => 0.55,
            'status' => 'active',
            'stale_after' => now('Asia/Tokyo')->subDays(2)->format('Y-m-d'),
        ]);

        $expiringVerified = Knowhow::create([
            'source_id' => $this->youtubeSource->id,
            'title' => '期限間近の検証済みノウハウ',
            'body' => 'まもなく見直し時期。',
            'category' => '設計',
            'evidence' => [['segment_id' => 1, 'start_sec' => 10, 'end_sec' => 20, 'quote_short' => '引用']],
            'confidence' => 0.90,
            'status' => 'active',
            'verified_at' => now(),
            'verified_by' => $this->user->id,
            'stale_after' => now('Asia/Tokyo')->addDays(10)->format('Y-m-d'),
        ]);

        GraphEdge::create([
            'from_type' => 'knowhow',
            'from_id' => $chatUnverified->id,
            'to_type' => 'knowhow',
            'to_id' => $expiringVerified->id,
            'relation' => 'contradicts',
            'weight' => 0.9,
            'status' => 'active',
        ]);

        $report = app(KnowledgeQualityService::class)->audit();

        $this->assertSame(2, $report['counts']['total']);
        $this->assertSame(1, $report['counts']['verified']);
        $this->assertSame(1, $report['counts']['unverified']);
        $this->assertSame(1, $report['counts']['stale']);
        $this->assertSame(1, $report['counts']['expiring']);
        $this->assertSame(1, $report['counts']['chat_unverified']);
        $this->assertSame(1, $report['counts']['missing_evidence']);
        $this->assertSame(2, $report['counts']['contradicted']);
        $this->assertSame(1, $report['counts']['low_confidence']);

        // Stale item is sorted first.
        $this->assertSame($chatUnverified->id, $report['items']->first()['knowhow']->id);
    }

    public function test_okf_import_syncs_stale_after_and_agent_body_edit_resets_verification(): void
    {
        $exporter = app(OkfExporter::class);
        $importer = app(OkfImporter::class);

        $knowhow = Knowhow::create([
            'source_id' => $this->youtubeSource->id,
            'title' => '検証済み設計ノウハウ',
            'body' => '元の本文。',
            'category' => '設計',
            'confidence' => 0.9,
            'status' => 'active',
            'verified_at' => now(),
            'verified_by' => $this->user->id,
            'stale_after' => '2027-06-01',
        ]);

        // 1. Export reflects verified + stale_after + x-ctg-quality.
        $exported = $exporter->formatKnowhow($knowhow);
        [, $yaml] = explode("---\n", $exported, 3);
        $meta = Yaml::parse($yaml);
        $this->assertTrue($meta['verified']);
        $this->assertSame('2027-06-01', $meta['stale_after']);
        $this->assertSame('fresh', $meta['x-ctg-quality']['freshness']);

        // 2. Updating stale_after only syncs without re-embedding and keeps verified_at.
        $staleUpdated = str_replace('stale_after: "2027-06-01"', 'stale_after: "2027-09-30"', $exported);
        $staleResult = $importer->importString($staleUpdated, '設計原則のため鮮度期限を延長した。', actorType: 'human', actorId: (string) $this->user->id);

        $this->assertTrue($staleResult->isApplied());
        $this->assertFalse($staleResult->reembedded);
        $this->assertSame('2027-09-30', $knowhow->fresh()->stale_after->format('Y-m-d'));
        $this->assertTrue($knowhow->fresh()->isVerified());
        Embeddings::assertNothingGenerated();

        // 3. Agent editing body resets verified_at and emits a warning (D-0040).
        $agentEdited = str_replace('元の本文。', 'AI Agent が書き換えた本文。', $exporter->formatKnowhow($knowhow->fresh()));
        $agentResult = $importer->importString($agentEdited, '表現を整理して最新化した。', actorType: 'agent', actorId: 'claude-code');

        $this->assertTrue($agentResult->isApplied());
        $this->assertTrue($agentResult->reembedded);
        $this->assertFalse($knowhow->fresh()->isVerified());
        $this->assertNull($knowhow->fresh()->verified_by);
        $this->assertNotEmpty($agentResult->allWarnings());

        $trace = DecisionTrace::where('action', 'okf.import')->latest('id')->firstOrFail();
        $this->assertTrue((bool) ($trace->inputs['verification_reset'] ?? false));
    }

    public function test_quality_check_command_outputs_table_and_json(): void
    {
        Knowhow::create([
            'source_id' => $this->chatSource->id,
            'title' => '鮮度切れテスト対象',
            'body' => '期限が切れた知見。',
            'category' => 'ツール',
            'confidence' => 0.6,
            'status' => 'active',
            'stale_after' => now('Asia/Tokyo')->subDay()->format('Y-m-d'),
        ]);

        $this->artisan('ctg:quality-check', ['--filter' => 'stale'])
            ->assertSuccessful()
            ->expectsOutputToContain('鮮度切れテスト対象');

        $this->artisan('ctg:quality-check', ['--filter' => 'stale', '--json' => true])
            ->assertSuccessful()
            ->expectsOutputToContain('"freshness": "stale"');

        $this->artisan('ctg:quality-check', ['--filter' => 'unknown'])
            ->assertFailed();
    }

    public function test_quality_and_knowhow_pages_allow_verification_and_require_auth(): void
    {
        $this->get(route('quality'))->assertRedirect(route('login'));

        $knowhow = Knowhow::create([
            'source_id' => $this->chatSource->id,
            'title' => '画面から検証するノウハウ',
            'body' => '検証前の本文。',
            'category' => 'AI活用',
            'confidence' => 0.55,
            'status' => 'active',
        ]);

        Livewire::actingAs($this->user)
            ->test('pages::quality')
            ->assertSee(['品質・鮮度管理', '画面から検証するノウハウ', 'チャット由来・未検証'])
            ->set("reasons.{$knowhow->id}", '一次ソースと照合して正確性を確認した。')
            ->call('verifyKnowhow', $knowhow->id)
            ->assertHasNoErrors()
            ->assertSee('検証済みにしました');

        $this->assertTrue($knowhow->fresh()->isVerified());

        Livewire::actingAs($this->user)
            ->test('pages::knowhows.show', ['knowhow' => $knowhow->fresh()])
            ->assertSee(['検証済み', '品質・鮮度の更新'])
            ->set('qualityReason', '新しいバージョンが出て前提が変わった。')
            ->call('updateQuality', 'flag_stale')
            ->assertHasNoErrors()
            ->assertSee('鮮度切れ');

        $this->assertSame('stale', app(KnowledgeQualityService::class)->freshness($knowhow->fresh()));
    }

    public function test_ask_service_includes_verification_and_freshness_badges_in_prompt(): void
    {
        $vector = Embeddings::fakeEmbedding(config('ctg.embedding.dimensions'));
        Embeddings::fake([[$vector]]);

        Knowhow::create([
            'source_id' => $this->chatSource->id,
            'title' => '鮮度切れのチャット知見',
            'body' => '過去のバージョンでの手順。',
            'category' => 'AI活用',
            'confidence' => 0.55,
            'status' => 'active',
            'stale_after' => '2025-01-01',
            'embedding' => $vector,
        ]);

        $capturedPrompt = '';
        KnowledgeAnswerer::fake(function (string $prompt) use (&$capturedPrompt): array {
            $capturedPrompt = $prompt;

            return [
                'coverage' => 'partial',
                'answer_md' => '保存済みの手順がありますが鮮度切れです。',
                'used_knowhow_ids' => [],
                'used_segment_ids' => [],
                'cautions' => ['未検証・鮮度切れの知見を含みます。'],
            ];
        });

        app(AskService::class)->ask('最新の手順は？', $this->user);

        $this->assertStringContainsString('未検証 / チャット由来 / 鮮度切れ: 2025-01-01', $capturedPrompt);
    }
}
