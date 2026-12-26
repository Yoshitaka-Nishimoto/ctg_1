<?php

namespace Tests\Feature;

use App\Models\Source;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** The ingest list and the video page show the video's YouTube thumbnail. */
class HomeThumbnailTest extends TestCase
{
    use RefreshDatabase;

    public function test_thumbnail_url_is_built_from_the_video_id(): void
    {
        $source = new Source(['video_id' => 'thumb00001']);

        $this->assertSame('https://i.ytimg.com/vi/thumb00001/hqdefault.jpg', $source->thumbnailUrl());
    }

    public function test_ingest_list_shows_thumbnails_linked_to_detail_or_youtube(): void
    {
        $done = Source::create(['url' => 'https://www.youtube.com/watch?v=thumb00001', 'video_id' => 'thumb00001', 'title' => '完了', 'status' => 'done']);
        Source::create(['url' => 'https://www.youtube.com/watch?v=thumb00002', 'video_id' => 'thumb00002', 'title' => '処理中', 'status' => 'summarizing']);

        Livewire::test('pages::home')
            ->assertSeeHtml('src="https://i.ytimg.com/vi/thumb00001/hqdefault.jpg"')
            ->assertSeeHtml('src="https://i.ytimg.com/vi/thumb00002/hqdefault.jpg"')
            ->assertSeeHtml('href="'.route('sources.show', $done).'"')
            ->assertSeeHtml('href="https://www.youtube.com/watch?v=thumb00002"');
    }

    public function test_video_page_shows_the_thumbnail(): void
    {
        $source = Source::create(['url' => 'https://www.youtube.com/watch?v=thumb00003', 'video_id' => 'thumb00003', 'title' => '未分析', 'status' => 'ready']);

        Livewire::test('pages::sources.show', ['source' => $source])
            ->assertSeeHtml('src="https://i.ytimg.com/vi/thumb00003/hqdefault.jpg"');
    }
}
