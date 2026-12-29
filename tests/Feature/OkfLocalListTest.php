<?php

namespace Tests\Feature;

use App\Models\Knowhow;
use App\Models\Source;
use App\Models\User;
use App\Services\Okf\OkfExporter;
use Database\Seeders\RelationTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Laravel\Ai\Embeddings;
use Livewire\Livewire;
use Tests\TestCase;

/** Local exported OKF know-how list with diff status and one-click preview/apply (D-0046). */
class OkfLocalListTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Source $source;

    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RelationTypeSeeder::class);
        Embeddings::fake();
        $this->user = User::factory()->create();
        $this->source = Source::create([
            'url' => 'https://www.youtube.com/watch?v=okflist0001',
            'video_id' => 'okflist0001',
            'title' => 'OKF 一覧テスト動画',
            'status' => 'done',
        ]);

        $this->tempDir = storage_path('framework/testing/okf-list-'.uniqid());
        File::ensureDirectoryExists($this->tempDir);
        config(['ctg.okf.export_path' => $this->tempDir]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->tempDir);

        parent::tearDown();
    }

    public function test_local_knowhow_files_are_listed_with_diff_status_and_can_be_applied(): void
    {
        $same = Knowhow::create([
            'source_id' => $this->source->id,
            'title' => '変更なしノウハウ',
            'body' => 'そのままの本文です。',
            'category' => '設計',
            'tags' => ['OKF'],
            'status' => 'active',
            'confidence' => 0.85,
        ]);
        $edited = Knowhow::create([
            'source_id' => $this->source->id,
            'title' => '編集前タイトル',
            'body' => '編集前の本文です。',
            'category' => '運用',
            'tags' => ['OKF'],
            'status' => 'active',
            'confidence' => 0.80,
        ]);

        $exporter = app(OkfExporter::class);
        $exporter->exportKnowhow($same, $this->tempDir);
        $editedPath = $exporter->exportKnowhow($edited, $this->tempDir);

        // Simulate an external edit to one exported OKF file.
        $content = str_replace('編集前タイトル', '編集後タイトル', (string) file_get_contents($editedPath));
        file_put_contents($editedPath, $content);

        $page = Livewire::actingAs($this->user)->test('pages::okf.import')
            ->assertSee('全 2 件')
            ->assertSee('差分あり 1 件')
            ->assertSee('差分なし 1 件')
            ->assertSee("knowhow-{$same->id}.okf.md")
            ->assertSee("knowhow-{$edited->id}.okf.md");

        // Filter to changed only.
        $page->set('listFilter', 'changed')
            ->assertSee("knowhow-{$edited->id}.okf.md")
            ->assertDontSee("knowhow-{$same->id}.okf.md");

        // Click "確認・反映" on the edited file, then apply with reason.
        $page->call('selectLocalFile', "knowhow-{$edited->id}.okf.md")
            ->assertSee('検証・差分プレビュー')
            ->assertSee('編集前タイトル')
            ->assertSee('編集後タイトル')
            ->set('reason', 'OKF ファイルの表現をより明確に修正したため反映します。')
            ->call('apply')
            ->assertHasNoErrors()
            ->assertSee('DB へ反映しました');

        $this->assertSame('編集後タイトル', $edited->fresh()->title);
    }

    public function test_path_traversal_filename_is_rejected(): void
    {
        Livewire::actingAs($this->user)->test('pages::okf.import')
            ->call('selectLocalFile', '../INDEX.md')
            ->assertHasErrors(['markdown']);
    }

    public function test_sync_from_db_reexports_active_and_removes_merged_files(): void
    {
        $active = Knowhow::create([
            'source_id' => $this->source->id,
            'title' => '最新の有効ノウハウ',
            'body' => '最新の本文です。',
            'category' => '設計',
            'status' => 'active',
        ]);
        $merged = Knowhow::create([
            'source_id' => $this->source->id,
            'title' => '統合済み旧ノウハウ',
            'body' => '古い本文です。',
            'category' => '設計',
            'status' => 'active',
        ]);

        $exporter = app(OkfExporter::class);
        $exporter->exportKnowhow($active, $this->tempDir);
        $mergedPath = $exporter->exportKnowhow($merged, $this->tempDir);

        $merged->update(['status' => 'merged', 'merged_into_id' => $active->id]);

        Livewire::actingAs($this->user)->test('pages::okf.import')
            ->assertSee('競合・エラー 1 件')
            ->call('syncFromDb')
            ->assertSee('DB の最新状態で OKF を再出力しました')
            ->assertSee('差分なし 1 件')
            ->assertDontSee("knowhow-{$merged->id}.okf.md");

        $this->assertFileDoesNotExist($mergedPath);
    }
}
