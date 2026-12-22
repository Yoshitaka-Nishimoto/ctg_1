<?php

namespace Tests\Feature;

use App\Models\Source;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** The ingest list shows each video's YouTube thumbnail, linked like its title. */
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
}
