<?php

namespace Tests\Feature;

use App\Actions\IngestUrl;
use App\Ai\Agents\KnowhowLinker;
use App\Ai\Agents\VideoSummarizer;
use App\Models\DecisionTrace;
use App\Models\Source;
use App\Models\User;
use App\Services\Web\HostGuard;
use Database\Seeders\RelationTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Embeddings;
use Livewire\Livewire;
use Tests\TestCase;

/** Web pages and LLM chats as sources (D-0037, P-011). The queue runs synchronously in tests. */
class WebSourceTest extends TestCase
{
    use RefreshDatabase;

    private const PAGE = <<<'HTML'
        <html><head><title>判断を残す方法</title>
        <meta property="og:site_name" content="設計ブログ"><meta property="og:image" content="/cover.png"></head>
        <body><nav>メニュー項目</nav><main><h1>判断を残す方法</h1>
        <p>判断の理由は、判断したその場で記録する。後からまとめて書くと、理由は失われる。</p>
        <p>記録には、採らなかった案とその理由も含める。次の判断の材料になるからだ。</p></main>
        <script>alert('x')</script></body></html>
        HTML;

    private User $user;

    /** @var list<string> prompts the summarizer received */
    private array $prompts = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RelationTypeSeeder::class);
        $this->user = User::factory()->create();
        Http::preventStrayRequests();
        Embeddings::fake();
        KnowhowLinker::fake()->preventStrayPrompts();
        $this->app->instance(HostGuard::class, new HostGuard(fn (string $host) => [$host === 'intranet.example.com' ? '192.168.0.10' : '93.184.216.34']));
    }

    protected function tearDown(): void
    {
        Source::pluck('id')->each(fn (int $id) => File::deleteDirectory(storage_path("app/private/yt/source-{$id}")));

        parent::tearDown();
    }

    private function fakeSummarizer(): void
    {
        VideoSummarizer::fake(function (string $prompt) {
            $this->prompts[] = $prompt;

            return [
                'tldr' => '判断はその場で残す', 'summary_md' => '## 要点', 'key_points' => [['text' => '理由を残す', 'start_sec' => 2]],
                'knowhows' => [[
                    'title' => '判断の理由をその場で記録する', 'body' => '本文', 'category' => '運用', 'tags' => ['記録'],
                    'evidence_segment_seqs' => [0], 'evidence_quote' => '判断したその場で記録する', 'confidence' => 0.9,
                ]],
                'excluded_note' => '', 'concepts' => [], 'knowhow_concepts' => [],
            ];
        });
    }

    public function test_a_web_page_is_ingested_then_analyzed_with_the_same_button(): void
    {
        Http::fake(['https://example.com/post' => Http::response(self::PAGE, 200, ['Content-Type' => 'text/html; charset=utf-8'])]);
        $this->fakeSummarizer();

        Livewire::actingAs($this->user)->test('pages::home')
            ->set('url', 'https://example.com/post#comments')
            ->call('ingest')
            ->assertHasNoErrors()
            ->assertSee(['判断を残す方法', 'Web ページ', '未分析', '分析する'])
            ->assertSeeHtml('src="https://example.com/cover.png"');

        $source = Source::sole();
        $this->assertSame(['web', null, 'ready', '設計ブログ', 'page'], [$source->kind, $source->video_id, $source->status, $source->channel, $source->transcript_kind]);
        $text = $source->segments()->sole()->text;
        $this->assertStringContainsString("# 判断を残す方法\n判断の理由は", $text);
        $this->assertStringNotContainsString('メニュー項目', $text);
        $this->assertStringNotContainsString('alert', $text);
        $this->assertSame([], $this->prompts, 'ingest must not summarize');

        Livewire::actingAs($this->user)->test('pages::sources.show', ['source' => $source])
            ->call('analyze')
            ->assertHasNoErrors()
            ->assertSee(['判断はその場で残す', '段落 2', '元のページを開く'])
            ->assertSeeHtml('https://example.com/post#:~:text='.rawurlencode('判断したその場で記録する'));

        $this->assertSame('done', $source->fresh()->status);
        $this->assertStringContainsString('[0|段落 1]', $this->prompts[0]);
    }

    public function test_a_chat_is_not_fetched_and_is_ingested_from_pasted_text(): void
    {
        Http::fake();
        $this->fakeSummarizer();

        Livewire::actingAs($this->user)->test('pages::home')
            ->set('url', 'https://chatgpt.com/c/abc')
            ->call('ingest')
            ->assertRedirect(route('sources.show', Source::sole()));

        $source = Source::sole();
        $this->assertSame(['chat', 'needs_text', 'ChatGPT の会話'], [$source->kind, $source->status, $source->title]);
        Http::assertNothingSent();

        Livewire::actingAs($this->user)->test('pages::sources.show', ['source' => $source])
            ->assertSee('本文を貼り付ける')
            ->set('pastedTitle', '判断の記録について')
            ->set('pastedText', "あなた: 理由はいつ書く？\n\nChatGPT: 判断したその場で記録するのがよいです。")
            ->call('paste')
            ->assertHasNoErrors()
            ->assertSee(['判断の記録について', '未分析'])
            ->call('analyze')
            ->assertSee('判断はその場で残す');

        $this->assertSame(['done', 'pasted'], [$source->fresh()->status, $source->fresh()->transcript_kind]);
        $this->assertSame(1, DecisionTrace::where('action', 'content.paste')->count());
        Http::assertNothingSent();
    }

    public function test_an_unreadable_page_waits_for_pasted_text(): void
    {
        Http::fake([
            'https://example.com/login' => Http::response('', 403),
            'https://example.com/app' => Http::response('<html><body><div id="app"></div></body></html>', 200, ['Content-Type' => 'text/html']),
        ]);

        foreach (['https://example.com/login', 'https://example.com/app'] as $url) {
            ['source' => $source] = app(IngestUrl::class)($url);

            $this->assertSame('needs_text', $source->fresh()->status, $url);
            $this->assertStringContainsString('貼り付け', $source->fresh()->error);
            $this->assertSame(0, $source->segments()->count());
        }
    }

    public function test_a_missing_page_fails(): void
    {
        Http::fake(['https://example.com/gone' => Http::response('', 404)]);

        ['source' => $source] = app(IngestUrl::class)('https://example.com/gone');

        $this->assertSame('failed', $source->fresh()->status);
    }

    public function test_an_address_in_the_local_network_is_never_requested(): void
    {
        Http::fake();

        ['source' => $source] = app(IngestUrl::class)('http://intranet.example.com/');

        $this->assertSame('needs_text', $source->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_the_same_page_is_ingested_once(): void
    {
        Http::fake(['https://example.com/post' => Http::response(self::PAGE, 200, ['Content-Type' => 'text/html; charset=utf-8'])]);

        app(IngestUrl::class)('https://example.com/post');
        ['queued' => $queued] = app(IngestUrl::class)('https://example.com/post?utm_source=mail');

        $this->assertFalse($queued);
        $this->assertSame(1, Source::count());
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://example.com/post');
    }

    public function test_a_video_with_subtitles_takes_no_pasted_text(): void
    {
        $video = Source::create([
            'url' => 'https://www.youtube.com/watch?v=paste000001',
            'video_id' => 'paste000001',
            'status' => 'ready',
            'transcript_kind' => 'manual',
        ]);

        Livewire::actingAs($this->user)->test('pages::sources.show', ['source' => $video])
            ->assertDontSee('文字起こし・本文を貼り付ける')
            ->set('pastedText', '本文')
            ->call('paste')
            ->assertHasErrors('pastedText');

        $this->assertNull($video->fresh()->pasted_text);
    }

    public function test_a_video_without_subtitles_accepts_pasted_text_and_analyzes(): void
    {
        $this->fakeSummarizer();

        $video = Source::create([
            'url' => 'https://www.youtube.com/watch?v=OmO8IKC-85g',
            'video_id' => 'OmO8IKC-85g',
            'title' => '字幕なし動画',
            'status' => 'failed',
            'transcript_kind' => 'none',
        ]);

        $this->assertTrue($video->hasDetailPage());
        $this->assertTrue($video->canAcceptPastedText());

        Livewire::actingAs($this->user)->test('pages::sources.show', ['source' => $video])
            ->assertSee('文字起こし・本文を貼り付ける')
            ->set('pastedText', "段落1: 粒高対策の基本。\n\n段落2: 判断したその場で記録する。")
            ->call('paste')
            ->assertHasNoErrors()
            ->assertSee('未分析')
            ->call('analyze')
            ->assertSee('判断はその場で残す');

        $video->refresh();
        $this->assertSame(['done', 'pasted'], [$video->status, $video->transcript_kind]);
        $this->assertSame('段落 1', $video->positionLabel(1));
        $this->assertSame('https://www.youtube.com/watch?v=OmO8IKC-85g', $video->linkAt(1));
    }
}
