<?php

namespace Tests\Feature;

use App\Ai\Agents\VideoSummarizer;
use App\Jobs\Ingest\SummarizeJob;
use App\Models\DecisionTrace;
use App\Models\Knowhow;
use App\Models\Source;
use App\Models\TranscriptSegment;
use App\Models\User;
use App\Services\Ai\KnowhowVisualService;
use App\Services\ContextGraph\ConceptResolver;
use App\Services\ContextGraph\DecisionRecorder;
use App\Services\ContextGraph\EdgeWriter;
use Database\Seeders\RelationTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Ai\Embeddings;
use Laravel\Ai\Image;
use Livewire\Livewire;
use Tests\TestCase;

/** Mermaid diagrams, Markdown tables, and on-demand AI visual images (D-0045). */
class KnowhowVisualTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Source $source;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RelationTypeSeeder::class);
        Embeddings::fake();
        $this->user = User::factory()->create();
        $this->source = Source::create([
            'kind' => 'chat',
            'url' => 'https://chatgpt.com/c/visual-test-1',
            'title' => '図解テスト用チャット',
            'status' => 'ready',
        ]);
    }

    public function test_summarize_job_stores_mermaid_diagram_and_strips_fences(): void
    {
        TranscriptSegment::create([
            'source_id' => $this->source->id,
            'seq' => 0,
            'start_sec' => 1,
            'end_sec' => 2,
            'text' => 'PostgreSQL が正本で、OKF を共有層として併用します。',
            'token_estimate' => 30,
        ]);

        VideoSummarizer::fake([
            [
                'tldr' => 'PostgreSQL と OKF を併用する。',
                'summary_md' => "## 構成\n\n| 技術 | 役割 |\n|---|---|\n| PostgreSQL | 正本 |\n| OKF | 共有 |",
                'key_points' => [['text' => '併用方針', 'start_sec' => 1]],
                'knowhows' => [
                    [
                        'title' => 'DB と OKF を役割分担する',
                        'body' => "| 技術 | 役割 |\n|---|---|\n| PostgreSQL | 正本 |\n| OKF | 共有 |",
                        'diagram_mermaid' => "```mermaid\nflowchart LR\n  DB[\"PostgreSQL\"] --> OKF[\"OKF\"]\n```",
                        'category' => '設計',
                        'tags' => ['OKF', 'PostgreSQL'],
                        'evidence_segment_seqs' => [0],
                        'evidence_quote' => 'PostgreSQL が正本で、OKF を共有層として併用します。',
                        'confidence' => 0.85,
                    ],
                ],
                'excluded_note' => 'なし',
                'concepts' => [],
                'knowhow_concepts' => [],
            ],
        ]);

        (new SummarizeJob($this->source))->handle(
            app(DecisionRecorder::class),
            app(EdgeWriter::class),
            app(ConceptResolver::class),
        );

        $knowhow = Knowhow::query()->where('source_id', $this->source->id)->firstOrFail();

        $this->assertSame("flowchart LR\n  DB[\"PostgreSQL\"] --> OKF[\"OKF\"]", $knowhow->diagram_mermaid);

        Livewire::actingAs($this->user)
            ->test('pages::knowhows.show', ['knowhow' => $knowhow])
            ->assertSeeHtml('<table>')
            ->assertSeeHtml('js-mermaid')
            ->assertSee('図解（Mermaid）');
    }

    public function test_knowhow_visual_image_can_be_generated_served_and_removed(): void
    {
        Storage::fake(KnowhowVisualService::DISK);
        Image::fake();

        $knowhow = Knowhow::create([
            'source_id' => $this->source->id,
            'title' => 'DB と OKF を併用する',
            'body' => '正本を DB に置き、共有層として OKF を出力する。',
            'diagram_mermaid' => "flowchart LR\n  DB --> OKF",
            'category' => '設計',
            'status' => 'active',
            'confidence' => 0.9,
        ]);

        Livewire::actingAs($this->user)
            ->test('pages::knowhows.show', ['knowhow' => $knowhow])
            ->call('generateVisual')
            ->assertHasNoErrors()
            ->assertSee('図解画像を生成しました。')
            ->assertSee('図解画像を再生成');

        $knowhow->refresh();
        $this->assertTrue($knowhow->hasVisual());
        Storage::disk(KnowhowVisualService::DISK)->assertExists((string) $knowhow->visual_path);

        $this->assertTrue(
            DecisionTrace::query()
                ->where('action', 'knowhow.generate_visual')
                ->where('subject_id', $knowhow->id)
                ->exists()
        );

        $this->actingAs($this->user)
            ->get(route('knowhows.visual', $knowhow))
            ->assertOk();

        // Removing the visual deletes the stored file and clears columns.
        $oldPath = (string) $knowhow->visual_path;
        Livewire::actingAs($this->user)
            ->test('pages::knowhows.show', ['knowhow' => $knowhow])
            ->call('removeVisual')
            ->assertSee('図解画像を削除しました。');

        $knowhow->refresh();
        $this->assertFalse($knowhow->hasVisual());
        Storage::disk(KnowhowVisualService::DISK)->assertMissing($oldPath);
    }

    public function test_review_page_renders_markdown_diagram_and_visual_preview(): void
    {
        Storage::fake(KnowhowVisualService::DISK);
        Storage::disk(KnowhowVisualService::DISK)->put('knowhow-visuals/sample.png', 'fake-png');

        $a = Knowhow::create([
            'source_id' => $this->source->id,
            'title' => '左ノウハウ',
            'body' => "| A | B |\n|---|---|\n| 1 | 2 |",
            'diagram_mermaid' => "flowchart LR\n  A --> B",
            'visual_path' => 'knowhow-visuals/sample.png',
            'visual_generated_at' => now(),
            'category' => '設計',
            'status' => 'active',
        ]);
        $b = Knowhow::create([
            'source_id' => $this->source->id,
            'title' => '右ノウハウ',
            'body' => '右側の説明',
            'category' => '設計',
            'status' => 'active',
        ]);

        app(DecisionRecorder::class)->record(
            action: 'knowhow.link',
            actorType: 'agent',
            actorId: 'test',
            subject: $a,
            rationale: '比較テスト',
            outcome: 'needs_review',
            inputs: [
                'candidate_type' => 'knowhow',
                'candidate_id' => $b->id,
                'relation' => 'contradicts',
                'direction' => 'new_to_candidate',
                'similarity' => 0.82,
            ],
            confidence: 0.75,
        );

        Livewire::actingAs($this->user)
            ->test('pages::review')
            ->assertSeeHtml('<table>')
            ->assertSee('図解（Mermaid）を表示')
            ->assertSeeHtml(route('knowhows.visual', $a))
            ->assertSee('75%')
            ->assertSee('82%');
    }
}
