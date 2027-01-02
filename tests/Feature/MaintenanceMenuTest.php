<?php

namespace Tests\Feature;

use App\Models\Concept;
use App\Models\GraphEdge;
use App\Models\Knowhow;
use App\Models\Source;
use App\Models\User;
use App\Services\Okf\OkfExporter;
use App\Services\Tunnel\TunnelManager;
use Database\Seeders\RelationTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Tests\TestCase;

class MaintenanceMenuTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RelationTypeSeeder::class);
        $this->user = User::factory()->create();
    }

    public function test_maintenance_requires_auth_and_shows_four_tabs_without_all_menu(): void
    {
        $this->get(route('maintenance'))->assertRedirect(route('login'));
        $this->get(route('maintenance.mindmap'))->assertRedirect(route('login'));

        $this->actingAs($this->user)
            ->get(route('maintenance'))
            ->assertOk()
            ->assertSee('メンテナンス')
            ->assertSee('メンテ')
            ->assertSee(['概念', '機構', 'マスター', 'OKF', '設定'])
            ->assertDontSee('全メニュー');
    }

    public function test_maintenance_tabs_and_architecture_mindmap_refresh_work(): void
    {
        Concept::create([
            'name' => 'PostgreSQL',
            'normalized_name' => 'postgresql',
            'kind' => 'tool',
            'description' => 'コンテキストグラフ基盤の RDB',
        ]);

        $page = Livewire::actingAs($this->user)->test('pages::maintenance')
            ->assertSet('tab', 'concepts')
            ->assertSee('PostgreSQL');

        $page->call('setTab', 'architecture')
            ->assertSet('tab', 'architecture')
            ->assertSee('機構（アーキテクチャ・マインドマップ）')
            ->assertSee(route('maintenance.mindmap'));

        $page->call('refreshMindmap')
            ->assertHasNoErrors()
            ->assertSee('マインドマップを最新コードから更新しました');

        $this->actingAs($this->user)
            ->get(route('maintenance.mindmap'))
            ->assertOk()
            ->assertHeader('Content-Type', 'text/html; charset=UTF-8')
            ->assertSee('/maintenance');

        $page->call('setTab', 'master')
            ->assertSet('tab', 'master')
            ->assertSee('関係語彙（relation_types）')
            ->assertSee('ソースジャンル定義（Source::GENRES）');

        $page->call('setTab', 'okf')
            ->assertSet('tab', 'okf')
            ->assertSee('OKF 取り込み画面を開く')
            ->assertSee(route('okf.import'));
    }

    public function test_okf_tab_shows_diff_badge_when_local_okf_differs_from_db(): void
    {
        $tmpDir = storage_path('framework/testing/okf-maint-'.uniqid());
        config(['ctg.okf.export_path' => $tmpDir]);

        try {
            $source = Source::create([
                'url' => 'https://example.com/okf-badge-test',
                'kind' => 'web',
                'title' => 'OKF テスト出典',
                'status' => 'done',
            ]);

            $knowhow = Knowhow::create([
                'source_id' => $source->id,
                'title' => '元のノウハウタイトル',
                'body' => '元の本文内容。',
                'category' => '設計',
                'status' => 'active',
            ]);

            $filePath = app(OkfExporter::class)->exportKnowhow($knowhow, $tmpDir);

            // Initially in sync: badge_count should be 0.
            $page = Livewire::actingAs($this->user)->test('pages::maintenance');
            $this->assertSame(0, $page->instance()->okfSummary['badge_count']);

            // Modify local OKF file body so it differs from DB (needs re-embedding too).
            $edited = str_replace('元の本文内容。', 'ローカルで編集した本文内容。', File::get($filePath));
            File::put($filePath, $edited);

            $page2 = Livewire::actingAs($this->user)->test('pages::maintenance');
            $summary = $page2->instance()->okfSummary;

            $this->assertSame(1, $summary['diff_count']);
            $this->assertSame(1, $summary['reembed_count']);
            $this->assertSame(1, $summary['badge_count']);
            $page2->assertSeeHtml('bg-amber-500');
        } finally {
            File::deleteDirectory($tmpDir);
        }
    }

    public function test_concept_edge_count_click_expands_edges_with_target_links(): void
    {
        $source = Source::create([
            'url' => 'https://example.com/concept-edge-test',
            'kind' => 'web',
            'title' => '概念エッジテスト出典',
            'status' => 'done',
        ]);

        $knowhow = Knowhow::create([
            'source_id' => $source->id,
            'title' => 'PostgreSQL をコンテキストグラフに使う',
            'body' => '再帰 CTE と pgvector で統合する。',
            'category' => '設計',
            'status' => 'active',
        ]);

        $concept = Concept::create([
            'name' => 'pgvector',
            'normalized_name' => 'pgvector',
            'kind' => 'tool',
            'description' => 'PostgreSQL のベクトル検索拡張',
        ]);

        GraphEdge::create([
            'from_type' => 'knowhow',
            'from_id' => $knowhow->id,
            'to_type' => 'concept',
            'to_id' => $concept->id,
            'relation' => 'mentions',
            'weight' => 1.0,
            'status' => 'active',
        ]);

        $page = Livewire::actingAs($this->user)->test('pages::maintenance')
            ->assertSee('pgvector')
            ->assertDontSee('PostgreSQL をコンテキストグラフに使う');

        $page->call('toggleConceptEdges', $concept->id)
            ->assertSet('expandedConceptId', $concept->id)
            ->assertSee('言及')
            ->assertSee('PostgreSQL をコンテキストグラフに使う')
            ->assertSee(route('knowhows.show', $knowhow));

        // Clicking again collapses the row.
        $page->call('toggleConceptEdges', $concept->id)
            ->assertSet('expandedConceptId', null)
            ->assertDontSee('PostgreSQL をコンテキストグラフに使う');
    }

    public function test_settings_tab_shows_start_button_when_stopped_and_starts_cloudflared(): void
    {
        $mock = $this->mock(TunnelManager::class);
        $mock->shouldReceive('status')->andReturn([
            'running' => false,
            'url' => null,
            'pid' => null,
            'managed' => false,
            'binary_available' => true,
            'target_url' => 'http://127.0.0.1:80',
            'metrics_address' => '127.0.0.1:20241',
        ], [
            'running' => true,
            'url' => 'https://started-via-ui.trycloudflare.com',
            'pid' => 4242,
            'managed' => true,
            'binary_available' => true,
            'target_url' => 'http://127.0.0.1:80',
            'metrics_address' => '127.0.0.1:20241',
        ]);
        $mock->shouldReceive('start')->once()->andReturn([
            'running' => true,
            'url' => 'https://started-via-ui.trycloudflare.com',
            'pid' => 4242,
            'managed' => true,
            'binary_available' => true,
            'target_url' => 'http://127.0.0.1:80',
            'metrics_address' => '127.0.0.1:20241',
        ]);

        $page = Livewire::actingAs($this->user)->test('pages::maintenance')
            ->call('setTab', 'settings')
            ->assertSet('tab', 'settings')
            ->assertSee('停止中')
            ->assertSee('cloudflared起動');

        $page->call('startCloudflared')
            ->assertHasNoErrors()
            ->assertSee('起動中')
            ->assertSee('https://started-via-ui.trycloudflare.com')
            ->assertSee('URL をメール送信');
    }
}
