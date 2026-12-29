<?php

namespace Tests\Feature;

use App\Ai\Agents\KnowledgeAnswerer;
use App\Models\DecisionTrace;
use App\Models\Knowhow;
use App\Models\Source;
use App\Models\TranscriptSegment;
use App\Models\User;
use App\Services\ContextGraph\DecisionRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\Embeddings;
use Livewire\Livewire;
use Tests\TestCase;

/** Ask history persistence, URL restoration, and return navigation from know-how links (D-0042). */
class AskHistoryTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Source $source;

    private Knowhow $knowhow;

    private TranscriptSegment $segment;

    protected function setUp(): void
    {
        parent::setUp();

        $dimensions = (int) config('ctg.embedding.dimensions', 1536);
        $vector = array_fill(0, $dimensions, 0.05);

        Embeddings::fake([[$vector]]);

        $this->user = User::factory()->create();
        $this->source = Source::create([
            'url' => 'https://www.youtube.com/watch?v=askhist0001',
            'video_id' => 'askhist0001',
            'title' => 'OKF と DB の役割分担',
            'status' => 'done',
        ]);
        $this->segment = TranscriptSegment::create([
            'source_id' => $this->source->id,
            'seq' => 0,
            'start_sec' => 45,
            'end_sec' => 75,
            'text' => 'PostgreSQL を正本にして OKF を共有層として併用します。',
            'embedding' => $vector,
        ]);
        $this->knowhow = Knowhow::create([
            'source_id' => $this->source->id,
            'title' => 'DB を正本として OKF を併用する',
            'body' => '整合性と検索は PostgreSQL、可読性と移植性は OKF が担う。',
            'category' => '設計',
            'status' => 'active',
            'confidence' => 0.9,
            'embedding' => $vector,
        ]);

        KnowledgeAnswerer::fake(fn (): array => [
            'coverage' => 'full',
            'answer_md' => "PostgreSQL が正本で、OKF が共有層です [K{$this->knowhow->id}] [S{$this->segment->id}]。",
            'used_knowhow_ids' => [$this->knowhow->id],
            'used_segment_ids' => [$this->segment->id],
            'cautions' => ['ファイル直編集時は必ず検証を通すこと。'],
        ]);
    }

    public function test_asking_persists_answer_and_links_back_via_query_params(): void
    {
        $page = Livewire::actingAs($this->user)->test('pages::ask')
            ->set('question', 'OKF と PostgreSQL の役割分担は？')
            ->call('ask');

        $trace = DecisionTrace::query()->where('action', 'answer.generate')->latest('id')->firstOrFail();

        $page->assertSet('traceId', $trace->id)
            ->assertSee('PostgreSQL が正本で、OKF が共有層です')
            ->assertSee('ファイル直編集時は必ず検証を通すこと。')
            ->assertSee('DB を正本として OKF を併用する')
            ->assertSeeHtml(route('knowhows.show', ['knowhow' => $this->knowhow->id, 'from_ask' => $trace->id]));

        $this->assertSame(
            "PostgreSQL が正本で、OKF が共有層です [K{$this->knowhow->id}] [S{$this->segment->id}]。",
            $trace->inputs['answer_md'] ?? null
        );
        $this->assertSame(['ファイル直編集時は必ず検証を通すこと。'], $trace->inputs['cautions'] ?? null);

        // Navigating back to /ask?trace=<id> restores the full answer from DB.
        Livewire::actingAs($this->user)
            ->withQueryParams(['trace' => $trace->id])
            ->test('pages::ask')
            ->assertSet('traceId', $trace->id)
            ->assertSee('OKF と PostgreSQL の役割分担は？')
            ->assertSee('PostgreSQL が正本で、OKF が共有層です')
            ->assertSee('ファイル直編集時は必ず検証を通すこと。')
            ->assertSee('DB を正本として OKF を併用する');
    }

    public function test_knowhow_page_shows_return_link_when_visited_from_ask(): void
    {
        $trace = app(DecisionRecorder::class)->record(
            action: 'answer.generate',
            actorType: 'agent',
            actorId: KnowledgeAnswerer::class,
            subject: null,
            rationale: '回答した。',
            outcome: 'applied',
            inputs: [
                'question' => 'OKF の役割は？',
                'coverage' => 'full',
                'answer_md' => "OKF は共有層です [K{$this->knowhow->id}]。",
                'cautions' => [],
                'used_knowhow_ids' => [$this->knowhow->id],
                'used_segment_ids' => [],
            ],
        );

        Livewire::actingAs($this->user)
            ->withQueryParams(['from_ask' => $trace->id])
            ->test('pages::knowhows.show', ['knowhow' => $this->knowhow])
            ->assertSet('fromAsk', $trace->id)
            ->assertSee("← 質問の回答（#{$trace->id}）へ戻る")
            ->assertSeeHtml(route('ask', ['trace' => $trace->id]));
    }

    public function test_legacy_trace_without_answer_md_displays_question_and_evidence(): void
    {
        $legacy = app(DecisionRecorder::class)->record(
            action: 'answer.generate',
            actorType: 'agent',
            actorId: KnowledgeAnswerer::class,
            subject: null,
            rationale: '旧仕様の記録。',
            outcome: 'applied',
            inputs: [
                'question' => '昔の質問テストです',
                'coverage' => 'partial',
                'used_knowhow_ids' => [$this->knowhow->id],
                'used_segment_ids' => [$this->segment->id],
            ],
        );

        Livewire::actingAs($this->user)
            ->withQueryParams(['trace' => $legacy->id])
            ->test('pages::ask')
            ->assertSet('traceId', $legacy->id)
            ->assertSee('昔の質問テストです')
            ->assertSee('この履歴は回答本文の保存機能より前に記録されたため、質問と根拠 ID のみ残っています。')
            ->assertSee('この質問で再回答する')
            ->assertSee('DB を正本として OKF を併用する')
            ->assertSee('根拠のみ');
    }

    public function test_unknown_or_non_ask_trace_id_is_ignored_safely(): void
    {
        $otherTrace = app(DecisionRecorder::class)->record(
            action: 'knowhow.extract',
            actorType: 'agent',
            actorId: 'test',
            subject: $this->knowhow,
            rationale: '別アクション',
            outcome: 'applied',
            inputs: [],
        );

        Livewire::actingAs($this->user)
            ->withQueryParams(['trace' => $otherTrace->id])
            ->test('pages::ask')
            ->assertSet('traceId', null)
            ->assertSet('result', null);

        Livewire::actingAs($this->user)
            ->withQueryParams(['trace' => 999999])
            ->test('pages::ask')
            ->assertSet('traceId', null)
            ->assertSet('result', null);
    }
}
