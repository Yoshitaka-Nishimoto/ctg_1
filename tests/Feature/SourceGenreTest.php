<?php

namespace Tests\Feature;

use App\Models\Source;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Livewire\Livewire;
use Tests\TestCase;

/** Genre selection, filtering, and 3-column card grid on the ingest list (D-0043). */
class SourceGenreTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
    }

    public function test_ingest_saves_selected_genre_or_null(): void
    {
        Bus::fake();

        Livewire::actingAs($this->user)->test('pages::home')
            ->set('url', 'https://www.youtube.com/watch?v=genre000001')
            ->set('ingestGenre', 'ai')
            ->call('ingest')
            ->assertHasNoErrors();

        Livewire::actingAs($this->user)->test('pages::home')
            ->set('url', 'https://www.youtube.com/watch?v=genre000002')
            ->call('ingest')
            ->assertHasNoErrors();

        $this->assertSame('ai', Source::where('video_id', 'genre000001')->value('genre'));
        $this->assertNull(Source::where('video_id', 'genre000002')->value('genre'));
    }

    public function test_home_renders_three_column_grid_with_all_genres_and_filters(): void
    {
        $ai = Source::create(['url' => 'https://www.youtube.com/watch?v=genre00003', 'video_id' => 'genre00003', 'title' => 'AI 動画', 'genre' => 'ai', 'status' => 'done']);
        Source::create(['url' => 'https://www.youtube.com/watch?v=genre00004', 'video_id' => 'genre00004', 'title' => '卓球動画', 'genre' => 'table_tennis', 'status' => 'done']);
        Source::create(['url' => 'https://www.youtube.com/watch?v=genre00005', 'video_id' => 'genre00005', 'title' => '未設定動画', 'genre' => null, 'status' => 'done']);

        $page = Livewire::actingAs($this->user)->test('pages::home')
            ->assertSeeHtml('lg:grid-cols-3')
            ->assertSee(['選択無し', 'AI関連', '市場調査', '動画関連', '投資', '健康', '食事', '卓球', 'その他'])
            ->assertSee(['AI 動画', '卓球動画', '未設定動画']);

        $page->set('genre', 'table_tennis')
            ->assertSee('卓球動画')
            ->assertDontSee(['AI 動画', '未設定動画']);

        $page->set('genre', 'none')
            ->assertSee('未設定動画')
            ->assertDontSee(['AI 動画', '卓球動画']);

        // Unknown filter resets to all.
        $page->set('genre', 'unknown')->assertSet('genre', '');

        // Changing genre from a card updates the DB immediately.
        $page->call('setGenre', $ai->id, 'health')->assertHasNoErrors();
        $this->assertSame('health', $ai->fresh()->genre);

        $page->call('setGenre', $ai->id, '')->assertHasNoErrors();
        $this->assertNull($ai->fresh()->genre);
    }

    public function test_source_detail_page_updates_genre(): void
    {
        $source = Source::create(['url' => 'https://www.youtube.com/watch?v=genre00006', 'video_id' => 'genre00006', 'title' => '健康動画', 'genre' => null, 'status' => 'ready']);

        Livewire::actingAs($this->user)
            ->test('pages::sources.show', ['source' => $source])
            ->call('setGenre', 'food')
            ->assertHasNoErrors();

        $this->assertSame('food', $source->fresh()->genre);
        $this->assertSame('食事', $source->fresh()->genreLabel());

        Livewire::actingAs($this->user)
            ->test('pages::sources.show', ['source' => $source])
            ->call('setGenre', 'invalid')
            ->assertHasErrors(['genre']);
    }

    public function test_home_paginates_sources_twelve_per_page(): void
    {
        foreach (range(1, 13) as $i) {
            Source::create([
                'url' => sprintf('https://www.youtube.com/watch?v=page%07d', $i),
                'video_id' => sprintf('page%07d', $i),
                'title' => sprintf('ページ動画-%02d', $i),
                'status' => 'done',
            ]);
        }

        $page = Livewire::actingAs($this->user)->test('pages::home');

        $this->assertCount(12, $page->instance()->sources->items());
        $this->assertSame(13, $page->instance()->sources->total());
        $page->assertSee('ページ動画-13')
            ->assertDontSee('ページ動画-01');

        $page->call('gotoPage', 2)
            ->assertSee('ページ動画-01')
            ->assertDontSee('ページ動画-13');
    }
}
