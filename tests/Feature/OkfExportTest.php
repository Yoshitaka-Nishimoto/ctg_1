<?php

namespace Tests\Feature;

use App\Models\Assessment;
use App\Models\Concept;
use App\Models\DecisionTrace;
use App\Models\GraphEdge;
use App\Models\Knowhow;
use App\Models\Source;
use App\Models\Summary;
use App\Models\TranscriptSegment;
use App\Models\User;
use App\Services\Okf\OkfExporter;
use Database\Seeders\RelationTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * Stage 1 OKF (Open Knowledge Format v0.3) export: service, command, UI, and downloads (D-0038).
 */
class OkfExportTest extends TestCase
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
        $this->user = User::factory()->create();

        $this->tempDir = storage_path('framework/testing/okf-'.uniqid('', true));
        config(['ctg.okf.export_path' => $this->tempDir]);

        $this->source = Source::create([
            'kind' => 'youtube',
            'url' => 'https://www.youtube.com/watch?v=okf00000001',
            'video_id' => 'okf00000001',
            'title' => 'OKF と Context Graph の設計',
            'channel' => 'CTG Channel',
            'language' => 'ja',
            'transcript_kind' => 'manual',
            'status' => 'done',
        ]);

        Summary::create([
            'source_id' => $this->source->id,
            'version' => 1,
            'is_current' => true,
            'tldr' => 'DB を正本として OKF と併用する。',
            'body_md' => "## 方針\nPostgreSQL と OKF で役割分担する。",
            'key_points' => [
                ['text' => 'Export から段階導入する', 'start_sec' => 120],
            ],
            'model' => 'gemini-4-hydrogen',
            'prompt_version' => 'v9',
        ]);

        $segment = TranscriptSegment::create([
            'source_id' => $this->source->id,
            'seq' => 0,
            'start_sec' => 120,
            'end_sec' => 180,
            'text' => 'SECRET_FULL_TRANSCRIPT_BODY_SHOULD_NOT_BE_EXPORTED_PER_P007',
        ]);

        $this->knowhowA = Knowhow::create([
            'source_id' => $this->source->id,
            'title' => 'DB を置き換えずに OKF と併用する',
            'body' => '整合性と検索は PostgreSQL/pgvector に任せ、OKF で共有性を補う。',
            'category' => '設計',
            'tags' => ['OKF', 'PostgreSQL'],
            'evidence' => [[
                'segment_id' => $segment->id,
                'start_sec' => 120,
                'end_sec' => 180,
                'quote_short' => 'DB と OKF を組み合わせる',
            ]],
            'confidence' => 0.85,
            'status' => 'active',
            'verified_at' => now(),
            'verified_by' => $this->user->id,
            'stale_after' => now()->addDays(365)->format('Y-m-d'),
        ]);

        $this->knowhowB = Knowhow::create([
            'source_id' => $this->source->id,
            'title' => 'Export 機能から段階導入する',
            'body' => '最初は DB 正本の片方向出力から始める。',
            'category' => '運用',
            'tags' => ['OKF'],
            'evidence' => [],
            'confidence' => 0.72,
            'status' => 'active',
            'verified_at' => now(),
            'verified_by' => $this->user->id,
            'stale_after' => now()->addDays(180)->format('Y-m-d'),
        ]);

        $concept = Concept::create([
            'name' => 'OKF',
            'normalized_name' => 'okf',
            'kind' => 'concept',
        ]);

        $aiTrace = DecisionTrace::create([
            'action' => 'knowhow.link',
            'actor_type' => 'agent',
            'actor_id' => 'KnowhowLinker',
            'subject_type' => 'knowhow',
            'subject_id' => $this->knowhowA->id,
            'inputs' => ['candidate_id' => $this->knowhowB->id, 'relation' => 'supports'],
            'policy_ids' => ['P-004'],
            'rationale' => '段階導入の方針が併用設計を具体化しているため補強関係にある。',
            'outcome' => 'needs_review',
            'confidence' => 0.88,
            'is_precedent' => false,
        ]);

        $humanTrace = DecisionTrace::create([
            'action' => 'review.approve',
            'actor_type' => 'human',
            'actor_id' => (string) $this->user->id,
            'subject_type' => 'knowhow',
            'subject_id' => $this->knowhowA->id,
            'inputs' => ['candidate_id' => $this->knowhowB->id, 'relation' => 'supports'],
            'policy_ids' => ['P-004'],
            'rationale' => '実運用のリスク低減という観点で明確な補強関係と認める。',
            'outcome' => 'approved',
            'parent_trace_id' => $aiTrace->id,
            'is_precedent' => true,
        ]);

        GraphEdge::create([
            'from_type' => 'knowhow',
            'from_id' => $this->knowhowA->id,
            'to_type' => 'knowhow',
            'to_id' => $this->knowhowB->id,
            'relation' => 'supports',
            'weight' => 0.88,
            'decision_trace_id' => $humanTrace->id,
            'status' => 'active',
        ]);

        GraphEdge::create([
            'from_type' => 'knowhow',
            'from_id' => $this->knowhowA->id,
            'to_type' => 'concept',
            'to_id' => $concept->id,
            'relation' => 'mentions',
            'weight' => 1.0,
            'status' => 'active',
        ]);

        Assessment::create([
            'source_id' => $this->source->id,
            'aspect' => 'cost',
            'instruction' => '小規模チーム前提で',
            'status' => 'done',
            'summary' => '追加インフラ不要で低コスト。',
            'items' => [[
                'text' => 'Export 実装工数',
                'estimate' => '1〜2 人日',
                'basis' => 'inference',
                'segment_id' => null,
                'source_url' => null,
            ]],
            'web_sources' => [],
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->tempDir);

        parent::tearDown();
    }

    public function test_knowhow_export_produces_valid_okf_v03_yaml_and_respects_p007(): void
    {
        $markdown = app(OkfExporter::class)->formatKnowhow($this->knowhowA);

        $this->assertStringNotContainsString('SECRET_FULL_TRANSCRIPT_BODY_SHOULD_NOT_BE_EXPORTED_PER_P007', $markdown);

        [$frontmatter, $body] = $this->parseOkf($markdown);

        $this->assertSame('0.3', $frontmatter['okf']);
        $this->assertSame("ctg:knowhow:{$this->knowhowA->id}", $frontmatter['id']);
        $this->assertSame('knowhow', $frontmatter['type']);
        $this->assertSame('DB を置き換えずに OKF と併用する', $frontmatter['title']);
        $this->assertSame('設計', $frontmatter['category']);
        $this->assertSame(['OKF', 'PostgreSQL'], $frontmatter['tags']);
        $this->assertTrue($frontmatter['verified']);
        $this->assertArrayHasKey('verified_at', $frontmatter);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $frontmatter['stale_after']);
        $this->assertSame(0.85, $frontmatter['x-ctg-confidence']);
        $this->assertSame('fresh', $frontmatter['x-ctg-quality']['freshness']);

        $this->assertSame("ctg:source:{$this->source->id}", $frontmatter['sources'][0]['id']);
        $this->assertSame('DB と OKF を組み合わせる', $frontmatter['sources'][0]['evidence'][0]['quote']);
        $this->assertSame('https://www.youtube.com/watch?v=okf00000001&t=120s', $frontmatter['sources'][0]['evidence'][0]['link']);

        $this->assertSame('OKF', $frontmatter['x-ctg-concepts'][0]['name']);
        $this->assertSame('supports', $frontmatter['x-ctg-relations'][0]['relation']);
        $this->assertSame('outgoing', $frontmatter['x-ctg-relations'][0]['direction']);
        $this->assertSame("knowhow-{$this->knowhowB->id}.okf.md", $frontmatter['x-ctg-relations'][0]['target_file']);
        $this->assertSame('human', $frontmatter['x-ctg-relations'][0]['actor_type']);
        $this->assertNotEmpty($frontmatter['x-ctg-decisions']);

        $this->assertStringContainsString('# DB を置き換えずに OKF と併用する', $body);
        $this->assertStringContainsString("## 関連ノウハウ\n- → 補強する: [Export 機能から段階導入する](knowhow-{$this->knowhowB->id}.okf.md)", $body);
    }

    public function test_ai_only_knowhow_without_human_ruling_is_marked_unverified(): void
    {
        $unverified = Knowhow::create([
            'source_id' => $this->source->id,
            'title' => '未検証の知見',
            'body' => 'AI が抽出しただけの知見。',
            'category' => '設計',
            'confidence' => 0.55,
            'status' => 'active',
        ]);

        [$frontmatter] = $this->parseOkf(app(OkfExporter::class)->formatKnowhow($unverified));

        $this->assertFalse($frontmatter['verified']);
        $this->assertArrayNotHasKey('verified_at', $frontmatter);
    }

    public function test_source_export_includes_summary_knowhows_and_assessments(): void
    {
        Knowhow::create([
            'source_id' => $this->source->id,
            'title' => '統合済みの古い知見',
            'body' => '既定では含めない。',
            'category' => '設計',
            'confidence' => 0.5,
            'status' => 'merged',
            'merged_into_id' => $this->knowhowA->id,
        ]);

        $markdown = app(OkfExporter::class)->formatSource($this->source);
        [$frontmatter, $body] = $this->parseOkf($markdown);

        $this->assertSame('0.3', $frontmatter['okf']);
        $this->assertSame("ctg:source:{$this->source->id}", $frontmatter['id']);
        $this->assertSame('source', $frontmatter['type']);
        $this->assertTrue($frontmatter['verified']);
        $this->assertSame('DB を正本として OKF と併用する。', $frontmatter['x-ctg-summary']['tldr']);
        $this->assertCount(2, $frontmatter['x-ctg-knowhows']);
        $this->assertSame("../knowhows/knowhow-{$this->knowhowA->id}.okf.md", $frontmatter['x-ctg-knowhows'][0]['file']);
        $this->assertSame('cost', $frontmatter['x-ctg-assessments'][0]['aspect']);
        $this->assertSame('小規模チーム前提で', $frontmatter['x-ctg-assessments'][0]['instruction']);

        $this->assertStringContainsString('## 要約（v1）', $body);
        $this->assertStringContainsString('## 費用・リスク・利益の予想', $body);
        $this->assertStringNotContainsString('統合済みの古い知見', $body);
    }

    public function test_export_okf_command_writes_files_and_validates_options(): void
    {
        $this->artisan('ctg:export-okf')->assertFailed();
        $this->artisan('ctg:export-okf', ['--source' => 999999, '--dir' => $this->tempDir])->assertFailed();

        $this->artisan('ctg:export-okf', ['--all' => true, '--dir' => $this->tempDir])
            ->assertSuccessful();

        $sourceFile = "{$this->tempDir}/sources/source-{$this->source->id}.okf.md";
        $knowhowFile = "{$this->tempDir}/knowhows/knowhow-{$this->knowhowA->id}.okf.md";
        $indexFile = "{$this->tempDir}/INDEX.md";

        $this->assertFileExists($sourceFile);
        $this->assertFileExists($knowhowFile);
        $this->assertFileExists($indexFile);

        [$frontmatter] = $this->parseOkf(File::get($knowhowFile));
        $this->assertSame("ctg:knowhow:{$this->knowhowA->id}", $frontmatter['id']);
        $this->assertStringContainsString("sources/source-{$this->source->id}.okf.md", File::get($indexFile));
    }

    public function test_source_and_knowhow_pages_can_export_and_download_okf(): void
    {
        // Guests are redirected to login (D-0019).
        $this->get(route('sources.okf', $this->source))->assertRedirect(route('login'));
        $this->get(route('knowhows.okf', $this->knowhowA))->assertRedirect(route('login'));

        Livewire::actingAs($this->user)
            ->test('pages::sources.show', ['source' => $this->source])
            ->assertSee(['OKF 出力', 'OKF ダウンロード'])
            ->call('exportOkf')
            ->assertHasNoErrors()
            ->assertSee("sources/source-{$this->source->id}.okf.md");

        $this->assertFileExists("{$this->tempDir}/sources/source-{$this->source->id}.okf.md");
        $this->assertFileExists("{$this->tempDir}/knowhows/knowhow-{$this->knowhowA->id}.okf.md");

        Livewire::actingAs($this->user)
            ->test('pages::knowhows.show', ['knowhow' => $this->knowhowB])
            ->assertSee(['OKF 出力', 'OKF ダウンロード'])
            ->call('exportOkf')
            ->assertHasNoErrors()
            ->assertSee("knowhows/knowhow-{$this->knowhowB->id}.okf.md");

        $this->assertFileExists("{$this->tempDir}/knowhows/knowhow-{$this->knowhowB->id}.okf.md");

        $sourceDownload = $this->actingAs($this->user)->get(route('sources.okf', $this->source));
        $sourceDownload->assertOk();
        $sourceDownload->assertHeader('Content-Disposition', "attachment; filename=\"source-{$this->source->id}.okf.md\"");
        [$sourceMeta] = $this->parseOkf($sourceDownload->getContent());
        $this->assertSame("ctg:source:{$this->source->id}", $sourceMeta['id']);

        $knowhowDownload = $this->actingAs($this->user)->get(route('knowhows.okf', $this->knowhowA));
        $knowhowDownload->assertOk();
        $knowhowDownload->assertHeader('Content-Disposition', "attachment; filename=\"knowhow-{$this->knowhowA->id}.okf.md\"");
        [$knowhowMeta] = $this->parseOkf($knowhowDownload->getContent());
        $this->assertSame("ctg:knowhow:{$this->knowhowA->id}", $knowhowMeta['id']);
    }

    /**
     * @return array{0: array<string, mixed>, 1: string}
     */
    private function parseOkf(string $markdown): array
    {
        $parts = explode("---\n", $markdown, 3);
        $this->assertCount(3, $parts, 'OKF document must contain YAML frontmatter delimiters.');

        /** @var array<string, mixed> $parsed */
        $parsed = Yaml::parse($parts[1]);

        return [$parsed, $parts[2]];
    }
}
