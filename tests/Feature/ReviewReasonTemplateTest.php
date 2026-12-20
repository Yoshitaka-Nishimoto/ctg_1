<?php

namespace Tests\Feature;

use App\Models\DecisionTrace;
use App\Models\Knowhow;
use App\Models\Source;
use App\Models\User;
use App\Services\ContextGraph\DecisionRecorder;
use Database\Seeders\RelationTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\Embeddings;
use Livewire\Livewire;
use Tests\TestCase;

/** D-0030: a duplicate between the old and new version of a re-ingested video comes with a reason. */
class ReviewReasonTemplateTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RelationTypeSeeder::class);
        Embeddings::fake();
        $this->user = User::factory()->create();
    }

    private function source(string $id): Source
    {
        return Source::create(['url' => "https://www.youtube.com/watch?v={$id}", 'video_id' => $id, 'status' => 'done']);
    }

    private function knowhow(Source $source, string $title, $createdAt): Knowhow
    {
        return Knowhow::create(['source_id' => $source->id, 'title' => $title, 'body' => 'b', 'category' => 'c', 'status' => 'active', 'created_at' => $createdAt]);
    }

    private function duplicate(Knowhow $subject, Knowhow $candidate): DecisionTrace
    {
        return app(DecisionRecorder::class)->record(
            action: 'knowhow.merge_proposal', actorType: 'agent', actorId: 'x', subject: $subject, rationale: 'ほぼ同じ', outcome: 'needs_review',
            inputs: ['candidate_type' => 'knowhow', 'candidate_id' => $candidate->id, 'relation' => 'duplicate_of', 'direction' => 'new_to_candidate', 'similarity' => 0.95, 'pair_summary' => 'p'],
            confidence: 0.95,
        );
    }

    public function test_a_re_ingest_duplicate_can_be_approved_without_typing(): void
    {
        $video = $this->source('template001');
        $old = $this->knowhow($video, '実質コストを評価する', now()->subHour());
        $new = $this->knowhow($video, '実質コストを評価する（新）', now());
        $ai = $this->duplicate($new, $old);

        Livewire::actingAs($this->user)->test('pages::review')
            ->assertSet("reasons.{$ai->id}", '再取り込み（P-008）で、同じ動画から同じ内容が再抽出されたため、「実質コストを評価する」に統合する。')
            ->assertSee('定型の理由を入れてあります')
            ->call('rule', $ai->id, 'approve')
            ->assertHasNoErrors();

        $ruling = DecisionTrace::where('parent_trace_id', $ai->id)->where('actor_type', 'human')->sole();
        $this->assertStringStartsWith('再取り込み（P-008）', $ruling->rationale);
        $this->assertSame(['merged', $old->id], [$new->fresh()->status, $new->fresh()->merged_into_id]);
    }

    public function test_no_template_for_the_same_extraction_or_another_video(): void
    {
        $video = $this->source('template002');
        $sameRun = $this->duplicate($this->knowhow($video, 'A', now()), $this->knowhow($video, 'A2', now()));
        $otherVideo = $this->duplicate($this->knowhow($video, 'B', now()), $this->knowhow($this->source('template003'), 'B2', now()->subDay()));

        Livewire::actingAs($this->user)->test('pages::review')
            ->assertSet("reasons.{$sameRun->id}", null)
            ->assertSet("reasons.{$otherVideo->id}", null)
            ->assertDontSee('定型の理由を入れてあります')
            ->call('rule', $sameRun->id, 'approve')
            ->assertHasErrors("reasons.{$sameRun->id}"); // still required
    }
}
