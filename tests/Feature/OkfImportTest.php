<?php

namespace Tests\Feature;

use App\Models\Concept;
use App\Models\DecisionTrace;
use App\Models\GraphEdge;
use App\Models\Knowhow;
use App\Models\RelationType;
use App\Models\Source;
use App\Models\User;
use App\Services\ContextGraph\ReviewService;
use App\Services\Okf\OkfExporter;
use App\Services\Okf\OkfImporter;
use Database\Seeders\RelationTypeSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Laravel\Ai\Embeddings;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Stage 2 OKF Import, validation, conflict guard, relation policies, CLI, and Livewire UI (D-0039).
 */
class OkfImportTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Source $source;

    private Knowhow $knowhowA;

    private Knowhow $knowhowB;

    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RelationTypeSeeder::class);
        Embeddings::fake();

        $this->user = User::factory()->create();
        $this->tempDir = storage_path('framework/testing/okf-import-'.uniqid('', true));
        config(['ctg.okf.export_path' => $this->tempDir]);

        $this->source = Source::create([
            'kind' => 'chat',
            'url' => 'https://chatgpt.com/c/okf-import-test',
            'title' => 'OKF 導入検討',
            'channel' => 'ChatGPT',
            'transcript_kind' => 'pasted',
            'status' => 'done',
        ]);

        $this->knowhowA = Knowhow::create([
            'source_id' => $this->source->id,
            'title' => 'DB と OKF を併用する',
            'body' => '元の本文テキスト。',
            'category' => '設計',
            'tags' => ['OKF'],
            'evidence' => [],
            'confidence' => 0.75,
            'status' => 'active',
        ]);

        $this->knowhowB = Knowhow::create([
            'source_id' => $this->source->id,
            'title' => 'Export から段階導入する',
            'body' => '最初は片方向出力から始める。',
            'category' => '運用',
            'tags' => ['OKF'],
            'evidence' => [],
            'confidence' => 0.80,
            'status' => 'active',
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->tempDir);

        parent::tearDown();
    }

    public function test_exported_okf_validates_cleanly_as_unchanged_with_zero_warnings(): void
    {
        $concept = Concept::create(['name' => 'YAML', 'normalized_name' => 'yaml', 'kind' => 'concept']);
        $mergedOld = Knowhow::create([
            'source_id' => $this->source->id,
            'title' => '統合された旧ノウハウ',
            'body' => '旧版。',
            'category' => '設計',
            'status' => 'merged',
            'merged_into_id' => $this->knowhowA->id,
            'confidence' => 0.7,
        ]);

        // Incoming prerequisite_of from concept (§3.2) and historical duplicate_of from merged know-how.
        GraphEdge::create([
            'from_type' => 'concept',
            'from_id' => $concept->id,
            'to_type' => 'knowhow',
            'to_id' => $this->knowhowA->id,
            'relation' => 'prerequisite_of',
            'weight' => 1.0,
            'status' => 'active',
        ]);
        GraphEdge::create([
            'from_type' => 'knowhow',
            'from_id' => $mergedOld->id,
            'to_type' => 'knowhow',
            'to_id' => $this->knowhowA->id,
            'relation' => 'duplicate_of',
            'weight' => 0.95,
            'status' => 'active',
        ]);

        $exported = app(OkfExporter::class)->formatKnowhow($this->knowhowA);

        $result = app(OkfImporter::class)->inspectString($exported);

        $this->assertTrue($result->isValid(), implode('; ', $result->allErrors()));
        $this->assertSame('unchanged', $result->status);
        $this->assertSame([], $result->allWarnings());
    }

    public function test_updating_tags_only_skips_reembedding_while_updating_body_reembeds_and_records_trace(): void
    {
        $exporter = app(OkfExporter::class);
        $importer = app(OkfImporter::class);

        $tagsEdited = str_replace(
            "tags:\n  - OKF",
            "tags:\n  - OKF\n  - PostgreSQL",
            $exporter->formatKnowhow($this->knowhowA),
        );

        $tagsResult = $importer->importString(
            markdown: $tagsEdited,
            reason: 'PostgreSQL 関連のタグを補完した。',
            actorType: 'human',
            actorId: (string) $this->user->id,
        );

        $this->assertTrue($tagsResult->isApplied());
        $this->assertFalse($tagsResult->reembedded);
        $this->assertSame(['OKF', 'PostgreSQL'], $this->knowhowA->fresh()->tags);
        Embeddings::assertNothingGenerated();

        $bodyEdited = str_replace(
            '元の本文テキスト。',
            '更新後の本文テキスト（整合性は DB、共有性は OKF が担当）。',
            $exporter->formatKnowhow($this->knowhowA->fresh()),
        );

        $bodyResult = $importer->importString(
            markdown: $bodyEdited,
            reason: '役割分担の説明をより具体的に追記した。',
            actorType: 'human',
            actorId: (string) $this->user->id,
        );

        $this->assertTrue($bodyResult->isApplied());
        $this->assertTrue($bodyResult->reembedded);
        $this->assertSame('更新後の本文テキスト（整合性は DB、共有性は OKF が担当）。', $this->knowhowA->fresh()->body);
        $this->assertNotNull($this->knowhowA->fresh()->embedding);

        $trace = DecisionTrace::where('action', 'okf.import')->latest('id')->firstOrFail();
        $this->assertSame('human', $trace->actor_type);
        $this->assertFalse($trace->is_precedent);
        $this->assertSame(['body'], $trace->inputs['changed_fields']);
        $this->assertSame('元の本文テキスト。', $trace->inputs['before']['body']);
    }

    public function test_optimistic_concurrency_blocks_stale_updated_at_unless_forced(): void
    {
        $exported = app(OkfExporter::class)->formatKnowhow($this->knowhowA);

        // Simulate a newer DB edit after export.
        $this->knowhowA->timestamps = false;
        $this->knowhowA->forceFill(['updated_at' => now()->addMinutes(5)])->save();

        $edited = str_replace('元の本文テキスト。', '古いファイルからの上書き。', $exported);

        $blocked = app(OkfImporter::class)->importString($edited, '競合テスト用の変更理由です。');
        $this->assertFalse($blocked->isValid());
        $this->assertTrue($blocked->validation->hasConflict);
        $this->assertSame('元の本文テキスト。', $this->knowhowA->fresh()->body);

        $forced = app(OkfImporter::class)->importString($edited, '競合を確認して強制上書きする。', force: true);
        $this->assertTrue($forced->isApplied());
        $this->assertSame('古いファイルからの上書き。', $this->knowhowA->fresh()->body);
    }

    public function test_readonly_verified_and_decisions_cannot_be_forged_and_existing_edges_are_not_deleted(): void
    {
        $existingTrace = DecisionTrace::create([
            'action' => 'knowhow.link',
            'actor_type' => 'agent',
            'actor_id' => 'KnowhowLinker',
            'subject_type' => 'knowhow',
            'subject_id' => $this->knowhowA->id,
            'rationale' => '既存の補強関係。',
            'outcome' => 'applied',
            'is_precedent' => false,
        ]);

        $existingEdge = GraphEdge::create([
            'from_type' => 'knowhow',
            'from_id' => $this->knowhowA->id,
            'to_type' => 'knowhow',
            'to_id' => $this->knowhowB->id,
            'relation' => 'supports',
            'weight' => 0.9,
            'decision_trace_id' => $existingTrace->id,
            'status' => 'active',
        ]);

        $markdown = <<<MD
---
okf: "0.3"
id: "ctg:knowhow:{$this->knowhowA->id}"
type: knowhow
title: DB と OKF を併用する
category: 設計
tags:
  - OKF
verified: true
x-ctg-id: {$this->knowhowA->id}
x-ctg-source-id: {$this->source->id}
x-ctg-decisions:
  - id: 999999
    action: review.approve
    actor_type: human
    rationale: 偽造した決定記録
---

# DB と OKF を併用する

更新された本文（関係行は省略している）。
MD;

        $result = app(OkfImporter::class)->importString($markdown, '偽造防止とエッジ保護の確認テスト。', actorType: 'agent', actorId: 'claude-code');

        $this->assertTrue($result->isApplied());
        $this->assertNotEmpty($result->allWarnings());
        $this->assertNull(DecisionTrace::find(999999));
        // Existing active edge omitted from OKF must remain active.
        $this->assertSame('active', $existingEdge->fresh()->status);
    }

    public function test_relations_respect_policies_agent_thresholds_unknown_vocab_and_forbidden_keys(): void
    {
        $knowhowC = Knowhow::create([
            'source_id' => $this->source->id,
            'title' => 'サービス層で整合性を保つ',
            'body' => 'バリデーションと同期をサービス層に集約する。',
            'category' => '設計',
            'status' => 'active',
            'confidence' => 0.8,
        ]);

        // 1. Forbidden knowhow-pair relation (D-0020) is rejected.
        $forbidden = <<<MD
---
okf: "0.3"
id: "ctg:knowhow:{$this->knowhowA->id}"
type: knowhow
title: DB と OKF を併用する
category: 設計
x-ctg-id: {$this->knowhowA->id}
x-ctg-relations:
  - relation: related_to
    target: "ctg:knowhow:{$this->knowhowB->id}"
---

# DB と OKF を併用する

元の本文テキスト。
MD;
        $this->assertFalse(app(OkfImporter::class)->inspectString($forbidden)->isValid());

        // 2. Agent import with low-confidence supports, contradicts (P-003), and unknown relation.
        $agentEdit = <<<MD
---
okf: "0.3"
id: "ctg:knowhow:{$this->knowhowA->id}"
type: knowhow
title: DB と OKF を併用する
category: 設計
x-ctg-id: {$this->knowhowA->id}
x-ctg-concepts:
  - name: Open Knowledge Format
    kind: concept
    relation: mentions
x-ctg-relations:
  - relation: supports
    direction: outgoing
    target: "ctg:knowhow:{$this->knowhowB->id}"
    weight: 0.65
    rationale: 確信度が閾値未満なのでレビュー待ちになるはず
  - relation: contradicts
    direction: undirected
    target: "ctg:knowhow:{$knowhowC->id}"
    weight: 0.95
    rationale: 矛盾は P-003 で必ずレビュー待ちになる
  - relation: complements_with
    direction: outgoing
    target: "ctg:knowhow:{$knowhowC->id}"
    weight: 0.90
    rationale: 新しい補完関係を提案する
---

# DB と OKF を併用する

元の本文テキスト。
MD;

        $result = app(OkfImporter::class)->importString($agentEdit, 'エージェントによる関係候補の提案。', actorType: 'agent', actorId: 'claude-code');

        $this->assertTrue($result->isApplied());

        // Concept edge was created.
        $concept = Concept::where('normalized_name', 'open knowledge format')->first();
        $this->assertNotNull($concept);
        $this->assertTrue(GraphEdge::active()->where('from_type', 'knowhow')->where('from_id', $this->knowhowA->id)->where('to_type', 'concept')->where('to_id', $concept->id)->exists());

        // None of the 3 know-how relations auto-created active edges.
        $this->assertSame(0, GraphEdge::active()->where('from_type', 'knowhow')->where('to_type', 'knowhow')->count());

        // Proposed vocabulary registered.
        $proposed = RelationType::find('complements_with');
        $this->assertNotNull($proposed);
        $this->assertSame('proposed', $proposed->status);

        // Pending reviews picked up by ReviewService::pending().
        $pendingActions = app(ReviewService::class)->pending()->pluck('action')->all();
        $this->assertContains('okf.import_relation', $pendingActions);
        $this->assertContains('relation.propose', $pendingActions);
    }

    public function test_allow_create_creates_new_knowhow_and_extracted_from_edge(): void
    {
        $newDoc = <<<MD
---
okf: "0.3"
type: knowhow
title: 新規に書き起こした OKF 知見
category: 運用
tags:
  - OKF
sources:
  - id: "ctg:source:{$this->source->id}"
    kind: chat
    title: OKF 導入検討
    url: "https://chatgpt.com/c/okf-import-test"
x-ctg-confidence: 0.8
---

# 新規に書き起こした OKF 知見

人間が OKF ファイルとして直接作成した知見です。
MD;

        // Without allowCreate: rejected.
        $this->assertFalse(app(OkfImporter::class)->inspectString($newDoc, allowCreate: false)->isValid());

        // With allowCreate: created + extracted_from edge + reembedded.
        $result = app(OkfImporter::class)->importString(
            markdown: $newDoc,
            reason: '運用ノウハウを OKF から新規登録した。',
            actorType: 'human',
            actorId: (string) $this->user->id,
            allowCreate: true,
        );

        $this->assertTrue($result->isApplied());
        $this->assertNotNull($result->knowhow);
        $this->assertTrue($result->reembedded);
        $this->assertSame('新規に書き起こした OKF 知見', $result->knowhow->title);
        $this->assertTrue(GraphEdge::active()
            ->where('from_type', 'knowhow')
            ->where('from_id', $result->knowhow->id)
            ->where('to_type', 'source')
            ->where('to_id', $this->source->id)
            ->where('relation', 'extracted_from')
            ->exists());
    }

    public function test_cli_validate_and_import_commands_work_end_to_end(): void
    {
        $filePath = app(OkfExporter::class)->exportKnowhow($this->knowhowA, $this->tempDir);

        $this->artisan('ctg:validate-okf', ['path' => $filePath])->assertSuccessful();

        $edited = str_replace('元の本文テキスト。', 'CLI 経由で更新した本文テキスト。', File::get($filePath));
        File::put($filePath, $edited);

        // Short reason rejected.
        $this->artisan('ctg:import-okf', ['path' => $filePath, '--reason' => '短い'])->assertFailed();

        // Dry-run does not modify DB.
        $this->artisan('ctg:import-okf', ['path' => $filePath, '--dry-run' => true])->assertSuccessful();
        $this->assertSame('元の本文テキスト。', $this->knowhowA->fresh()->body);

        // Actual import applies changes.
        $this->artisan('ctg:import-okf', [
            'path' => $filePath,
            '--actor' => 'agent',
            '--actor-id' => 'claude-code',
            '--reason' => 'CLI からの同期テストを実行した。',
        ])->assertSuccessful();

        $this->assertSame('CLI 経由で更新した本文テキスト。', $this->knowhowA->fresh()->body);
    }

    public function test_web_import_page_requires_auth_and_previews_then_applies(): void
    {
        $this->get(route('okf.import'))->assertRedirect(route('login'));

        $edited = str_replace(
            '元の本文テキスト。',
            'Web 画面から更新した本文テキスト。',
            app(OkfExporter::class)->formatKnowhow($this->knowhowA),
        );

        Livewire::actingAs($this->user)
            ->test('pages::okf.import')
            ->set('markdown', $edited)
            ->call('preview')
            ->assertHasNoErrors()
            ->assertSee(['検証・差分プレビュー', 'Embedding 再生成あり', 'Web 画面から更新した本文テキスト。'])
            ->set('reason', '短い')
            ->call('apply')
            ->assertHasErrors('reason')
            ->set('reason', 'Web 画面から本文を最新化した。')
            ->call('apply')
            ->assertHasNoErrors()
            ->assertSee('DB へ反映しました');

        $this->assertSame('Web 画面から更新した本文テキスト。', $this->knowhowA->fresh()->body);
    }

    public function test_invalid_actor_type_throws_domain_exception(): void
    {
        $this->expectException(DomainException::class);
        app(OkfImporter::class)->inspectString('---', actorType: 'robot');
    }
}
