<?php

namespace Tests\Feature;

use App\Ai\Agents\ImpactAssessor;
use App\Models\Assessment;
use App\Models\DecisionTrace;
use App\Models\Knowhow;
use App\Models\Source;
use App\Models\Summary;
use App\Models\TranscriptSegment;
use App\Models\User;
use App\Services\ContextGraph\ImpactAssessmentService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\Embeddings;
use Livewire\Livewire;
use Tests\TestCase;

/** Cost / risk / benefit estimates for a whole video on its detail page (D-0029). */
class SourceAssessmentTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Source $source;

    private TranscriptSegment $segment;

    /** @var list<string> prompts the assessor received */
    private array $prompts = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['ctg.assessment.web_search' => false]);
        Embeddings::fake();
        $this->user = User::factory()->create();
        $this->source = Source::create(['url' => 'https://www.youtube.com/watch?v=assess0001', 'video_id' => 'assess0001', 'title' => '新モデルの発表', 'status' => 'done']);
        Summary::create([
            'source_id' => $this->source->id, 'version' => 1, 'is_current' => true,
            'tldr' => '新モデルが公開された', 'body_md' => '料金は従来と同じ。', 'key_points' => [['text' => '料金は据え置き', 'start_sec' => 30]],
            'model' => 'test', 'prompt_version' => 'v7',
        ]);
        $this->segment = TranscriptSegment::create(['source_id' => $this->source->id, 'seq' => 0, 'start_sec' => 30, 'end_sec' => 60, 'text' => '料金は 100 万トークンあたり 1 ドルです']);
        Knowhow::create([
            'source_id' => $this->source->id, 'title' => '実質コストを評価する', 'body' => '出力トークン量も含めて比べる', 'category' => 'test', 'status' => 'active', 'confidence' => 0.9,
            'evidence' => [['segment_id' => $this->segment->id, 'start_sec' => 30, 'end_sec' => 60, 'quote_short' => '1 ドル']],
        ]);

        $this->prompts = [];
        ImpactAssessor::fake(function (string $prompt) {
            $this->prompts[] = $prompt;

            return [
                'summary' => '利用料は月 1,000〜3,000 円程度。',
                'items' => [
                    ['text' => 'API 料金', 'estimate' => '100 万トークン 1 ドル', 'basis' => 'video', 'segment_id' => $this->segment->id, 'source_url' => ''],
                    ['text' => '存在しないセグメントを指す', 'estimate' => '', 'basis' => 'video', 'segment_id' => 999999, 'source_url' => ''],
                ],
            ];
        });
    }

    public function test_an_estimate_for_a_video_uses_its_summary_know_how_and_evidence(): void
    {
        $assessment = app(ImpactAssessmentService::class)->requestForSource($this->source, 'cost', $this->user, '5 人のチームで');

        $assessment->refresh();
        $this->assertSame('done', $assessment->status);
        $this->assertSame($this->source->id, $assessment->source_id);
        $this->assertNull($assessment->review_trace_id);

        // The prompt carries the instruction, summary, know-how and evidence segment.
        $this->assertCount(1, $this->prompts);
        foreach (['5 人のチームで', '新モデルが公開された', '料金は据え置き', '実質コストを評価する', "[S{$this->segment->id}]"] as $part) {
            $this->assertStringContainsString($part, $this->prompts[0]);
        }

        // A "video" item must point at a segment it was given.
        $this->assertSame(['video', 'inference'], array_column($assessment->items, 'basis'));

        $trace = DecisionTrace::findOrFail($assessment->decision_trace_id);
        $this->assertSame(['assessment.generate', 'source', $this->source->id, false], [$trace->action, $trace->subject_type, $trace->subject_id, $trace->is_precedent]);
        $this->assertNull($trace->parent_trace_id);
    }

    public function test_a_video_without_a_summary_cannot_be_estimated(): void
    {
        $bare = Source::create(['url' => 'https://www.youtube.com/watch?v=assess0002', 'video_id' => 'assess0002', 'status' => 'failed']);

        $this->expectException(DomainException::class);
        app(ImpactAssessmentService::class)->requestForSource($bare, 'cost', $this->user);
    }

    public function test_the_video_page_has_three_buttons_and_an_instruction(): void
    {
        Livewire::actingAs($this->user)
            ->test('pages::sources.show', ['source' => $this->source])
            ->assertSee(['費用・リスク・利益の予想', '予想の指示', '費用予想', 'リスク予想', '利益予想'])
            ->set("instructions.{$this->source->id}", '中国地方の相場で')
            ->call('assess', $this->source->id, 'risk')
            ->assertHasNoErrors()
            ->assertSee(['リスクの予想', '指示: 中国地方の相場で', '利用料は月 1,000〜3,000 円程度。', 'リスクを再予想']);

        $this->assertSame(1, Assessment::where('source_id', $this->source->id)->where('aspect', 'risk')->count());
    }
}
