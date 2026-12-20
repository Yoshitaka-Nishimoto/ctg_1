<?php

namespace Tests\Feature;

use App\Actions\IngestYoutubeUrl;
use App\Jobs\Ingest\FetchTranscriptJob;
use App\Jobs\Ingest\LinkKnowhowsJob;
use App\Jobs\Ingest\SegmentAndEmbedJob;
use App\Jobs\Ingest\SummarizeJob;
use App\Models\DecisionTrace;
use App\Models\Source;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use InvalidArgumentException;
use Tests\TestCase;

/** URL intake (§4.1) and P-008 (re-ingest only when asked). */
class IngestYoutubeUrlTest extends TestCase
{
    use RefreshDatabase;

    private const CHAIN = [FetchTranscriptJob::class, SegmentAndEmbedJob::class, SummarizeJob::class, LinkKnowhowsJob::class];

    protected function setUp(): void
    {
        parent::setUp();

        Bus::fake();
    }

    public function test_a_new_video_is_accepted_and_the_pipeline_is_queued(): void
    {
        ['source' => $source, 'queued' => $queued] = app(IngestYoutubeUrl::class)('https://youtu.be/SVUymPVBvfo?si=x');

        $this->assertTrue($queued);
        $this->assertSame(['SVUymPVBvfo', 'https://www.youtube.com/watch?v=SVUymPVBvfo', 'queued'], [$source->video_id, $source->url, $source->status]);
        $this->assertSame(['ingest.accept'], DecisionTrace::pluck('action')->all());
        Bus::assertChained(self::CHAIN);
    }

    public function test_the_same_video_in_another_url_shape_is_skipped_and_recorded(): void
    {
        $ingest = app(IngestYoutubeUrl::class);
        $ingest('https://www.youtube.com/watch?v=SVUymPVBvfo');
        Bus::fake(); // forget the first dispatch

        ['source' => $source, 'queued' => $queued] = $ingest('https://www.youtube.com/shorts/SVUymPVBvfo');

        $this->assertFalse($queued);
        $this->assertSame(1, Source::count());
        Bus::assertNothingDispatched();

        $skip = DecisionTrace::where('action', 'ingest.skip_duplicate')->sole();
        $this->assertSame(['skipped', ['P-008'], $source->id], [$skip->outcome, $skip->policy_ids, $skip->subject_id]);
    }

    public function test_re_ingest_when_asked_reuses_the_source_and_queues_again(): void
    {
        $ingest = app(IngestYoutubeUrl::class);
        ['source' => $first] = $ingest('https://www.youtube.com/watch?v=SVUymPVBvfo');
        $first->update(['status' => 'failed', 'error' => 'boom']);
        Bus::fake();

        ['source' => $again, 'queued' => $queued] = $ingest('https://www.youtube.com/watch?v=SVUymPVBvfo', reingest: true);

        $this->assertTrue($queued);
        $this->assertSame($first->id, $again->id);
        $this->assertSame(['queued', null], [$again->fresh()->status, $again->fresh()->error]);
        $this->assertSame(['P-008'], DecisionTrace::where('action', 'ingest.accept')->latest('id')->first()->policy_ids);
        Bus::assertChained(self::CHAIN);
    }

    public function test_a_non_youtube_url_is_refused_without_a_record(): void
    {
        try {
            app(IngestYoutubeUrl::class)('https://vimeo.com/123');
            $this->fail('should refuse');
        } catch (InvalidArgumentException) {
        }

        $this->assertSame(0, Source::count());
        $this->assertSame(0, DecisionTrace::count());
    }
}
