<?php

namespace Tests\Feature;

use App\Actions\AnalyzeSource;
use App\Jobs\Ingest\LinkKnowhowsJob;
use App\Jobs\Ingest\SegmentAndEmbedJob;
use App\Jobs\Ingest\SummarizeJob;
use App\Models\DecisionTrace;
use App\Models\Source;
use App\Models\Summary;
use App\Models\TranscriptSegment;
use App\Models\User;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\File;
use Laravel\Ai\Embeddings;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Analysis is a separate step that only starts when asked (D-0036). */
class AnalyzeSourceTest extends TestCase
{
    use RefreshDatabase;

    private const CHAIN = [SummarizeJob::class, LinkKnowhowsJob::class];

    protected function setUp(): void
    {
        parent::setUp();

        Embeddings::fake();
        Bus::fake([SummarizeJob::class, LinkKnowhowsJob::class]);
    }

    private function source(string $status, bool $embedded = true): Source
    {
        $source = Source::create(['url' => 'https://www.youtube.com/watch?v=analyze001', 'video_id' => 'analyze001', 'title' => '分析する動画', 'status' => $status]);
        TranscriptSegment::create([
            'source_id' => $source->id, 'seq' => 0, 'start_sec' => 0, 'end_sec' => 30, 'text' => '字幕',
            'embedding' => $embedded ? array_fill(0, (int) config('ctg.embedding.dimensions'), 0.1) : null,
        ]);

        return $source;
    }

    private function addSummary(Source $source): void
    {
        Summary::create([
            'source_id' => $source->id, 'version' => 1, 'is_current' => true, 'tldr' => '前の要約', 'body_md' => '本文',
            'key_points' => [], 'model' => 'test', 'prompt_version' => 'v1',
        ]);
    }

    public function test_ingest_ends_as_ready_for_analysis(): void
    {
        $source = Source::create(['url' => 'https://www.youtube.com/watch?v=segment001', 'video_id' => 'segment001', 'status' => 'queued']);
        $dir = SegmentAndEmbedJob::workDir($source);
        File::ensureDirectoryExists($dir);
        File::put($dir.'/lines.json', json_encode([['start' => 0.0, 'end' => 5.0, 'text' => 'これは字幕です。']]));

        try {
            SegmentAndEmbedJob::dispatchSync($source);
        } finally {
            File::deleteDirectory($dir);
        }

        $this->assertSame('ready', $source->fresh()->status);
        $this->assertTrue($source->hasUsableTranscript());
    }

    public function test_the_button_on_the_ingest_list_starts_the_analysis(): void
    {
        $source = $this->source('ready');
        $user = User::factory()->create();

        Livewire::actingAs($user)->test('pages::home')
            ->assertSee(['未分析', '分析する'])
            ->call('analyze', $source->id)
            ->assertHasNoErrors()
            ->assertSee('待機中')
            ->assertDontSeeHtml('wire:click="analyze(');

        $this->assertSame('queued', $source->fresh()->status);
        $trace = DecisionTrace::where('action', 'analysis.accept')->sole();
        $this->assertSame([$source->id, [], $user->id], [$trace->subject_id, $trace->policy_ids, $trace->inputs['submitted_by']]);
        Bus::assertChained(self::CHAIN);
    }

    public function test_the_video_page_can_analyze_again_as_a_new_version(): void
    {
        $source = $this->source('done');
        $this->addSummary($source);

        Livewire::actingAs(User::factory()->create())->test('pages::sources.show', ['source' => $source])
            ->assertSee('再分析する')
            ->call('analyze')
            ->assertHasNoErrors()
            ->assertSee('待機中');

        $this->assertSame(['P-008'], DecisionTrace::where('action', 'analysis.accept')->sole()->policy_ids);
        Bus::assertChained(self::CHAIN);
    }

    public function test_a_failed_analysis_can_be_started_again(): void
    {
        $source = $this->source('failed');

        app(AnalyzeSource::class)($source);

        $this->assertSame('queued', $source->fresh()->status);
        Bus::assertChained(self::CHAIN);
    }

    #[DataProvider('refusedSources')]
    public function test_analysis_is_refused(string $status, bool $embedded): void
    {
        $source = $this->source($status, $embedded);

        try {
            app(AnalyzeSource::class)($source);
            $this->fail('should refuse');
        } catch (DomainException) {
        }

        $this->assertSame($status, $source->fresh()->status);
        $this->assertSame(0, DecisionTrace::count());
        Bus::assertNothingDispatched();
    }

    public static function refusedSources(): array
    {
        return [
            'already running' => ['summarizing', true],
            'ingest stopped before every segment was embedded' => ['failed', false],
        ];
    }

    public function test_linking_alone_skips_a_video_that_is_not_analyzed_yet(): void
    {
        $source = $this->source('ready');

        $this->artisan('ctg:link', ['source' => $source->id])->assertSuccessful();

        $this->assertSame('ready', $source->fresh()->status);
        Bus::assertNotDispatched(LinkKnowhowsJob::class);
    }
}
