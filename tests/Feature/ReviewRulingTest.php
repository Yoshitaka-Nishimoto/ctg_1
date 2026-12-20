<?php

namespace Tests\Feature;

use App\Models\Concept;
use App\Models\DecisionTrace;
use App\Models\GraphEdge;
use App\Models\Knowhow;
use App\Models\Source;
use App\Models\User;
use App\Services\ContextGraph\DecisionRecorder;
use App\Services\ContextGraph\EdgeWriter;
use App\Services\ContextGraph\ReviewService;
use Database\Seeders\RelationTypeSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\Embeddings;
use Tests\TestCase;

/** Human rulings on /review (§4.6): edges, merges, precedents. */
class ReviewRulingTest extends TestCase
{
    use RefreshDatabase;

    private const REASON = '両者は同じ手順を別の言葉で説明しており、実質的に同じ知見だと判断した。';

    private User $user;

    private Source $source;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RelationTypeSeeder::class);
        Embeddings::fake();
        $this->user = User::factory()->create();
        $this->source = Source::create(['url' => 'https://www.youtube.com/watch?v=ruling0001', 'video_id' => 'ruling0001', 'status' => 'done']);
    }

    private function knowhow(string $title): Knowhow
    {
        return Knowhow::create(['source_id' => $this->source->id, 'title' => $title, 'body' => 'b', 'category' => 'c', 'status' => 'active']);
    }

    private function pending(Knowhow $subject, Knowhow $candidate, string $relation, string $direction = 'new_to_candidate'): DecisionTrace
    {
        return app(DecisionRecorder::class)->record(
            action: $relation === 'duplicate_of' ? 'knowhow.merge_proposal' : 'knowhow.link',
            actorType: 'agent', actorId: 'x', subject: $subject, rationale: 'AI の理由', outcome: 'needs_review',
            inputs: ['candidate_type' => 'knowhow', 'candidate_id' => $candidate->id, 'relation' => $relation, 'direction' => $direction, 'similarity' => 0.9, 'pair_summary' => 'p'],
            confidence: 0.7,
        );
    }

    public function test_approving_creates_the_edge_in_the_ai_direction_and_records_a_precedent(): void
    {
        $a = $this->knowhow('A');
        $b = $this->knowhow('B');
        $ai = $this->pending($a, $b, 'extends', 'candidate_to_new');

        $ruling = app(ReviewService::class)->rule($ai, $this->user, 'approve', self::REASON);

        $this->assertSame(['review.approve', 'approved', 'human', true, $ai->id], [$ruling->action, $ruling->outcome, $ruling->actor_type, $ruling->is_precedent, $ruling->parent_trace_id]);
        $this->assertDatabaseHas('graph_edges', ['from_id' => $b->id, 'to_id' => $a->id, 'relation' => 'extends', 'status' => 'active', 'decision_trace_id' => $ruling->id]);
        $this->assertFalse(app(ReviewService::class)->pending()->whereKey($ai->id)->exists());
    }

    public function test_rejecting_creates_no_edge_and_editing_uses_the_chosen_relation(): void
    {
        $a = $this->knowhow('A');
        $b = $this->knowhow('B');
        $c = $this->knowhow('C');

        app(ReviewService::class)->rule($this->pending($a, $b, 'contradicts'), $this->user, 'reject', self::REASON);
        $this->assertSame(0, GraphEdge::count());

        $edit = app(ReviewService::class)->rule($this->pending($a, $c, 'contradicts'), $this->user, 'edit', self::REASON, 'supports');
        $this->assertSame(['overridden', 'supports', 'contradicts'], [$edit->outcome, $edit->inputs['relation'], $edit->inputs['original_relation']]);
        $this->assertDatabaseHas('graph_edges', ['from_id' => $a->id, 'to_id' => $c->id, 'relation' => 'supports']);
    }

    public function test_a_ruling_needs_a_reason_and_happens_once(): void
    {
        $ai = $this->pending($this->knowhow('A'), $this->knowhow('B'), 'supports');
        $service = app(ReviewService::class);

        try {
            $service->rule($ai, $this->user, 'approve', '短い');
            $this->fail('short reason should be refused');
        } catch (DomainException) {
        }

        $service->rule($ai, $this->user, 'approve', self::REASON);

        $this->expectException(DomainException::class);
        $service->rule($ai->fresh(), $this->user, 'reject', self::REASON);
    }

    public function test_approving_a_duplicate_merges_and_moves_the_edges_to_the_target(): void
    {
        $duplicate = $this->knowhow('重複側');
        $target = $this->knowhow('統合先');
        $other = $this->knowhow('他のノウハウ');
        $concept = Concept::create(['name' => 'Gemini', 'normalized_name' => 'gemini', 'kind' => 'tool', 'aliases' => []]);

        $edges = app(EdgeWriter::class);
        $extract = app(DecisionRecorder::class)->record(action: 'knowhow.extract', actorType: 'agent', actorId: 'x', subject: $this->source, rationale: 'r', outcome: 'applied');
        $mentions = $edges->write($duplicate, $concept, 'mentions', $extract);
        $supports = $edges->write($other, $duplicate, 'supports', $extract);

        $ruling = app(ReviewService::class)->rule($this->pending($duplicate, $target, 'duplicate_of'), $this->user, 'approve', self::REASON);

        $duplicate->refresh();
        $this->assertSame(['merged', $target->id], [$duplicate->status, $duplicate->merged_into_id]);
        $this->assertDatabaseHas('graph_edges', ['from_id' => $duplicate->id, 'to_id' => $target->id, 'relation' => 'duplicate_of', 'status' => 'active']);

        // The duplicate's own edges are retracted and re-created on the target.
        $this->assertSame('retracted', $mentions->fresh()->status);
        $this->assertSame('retracted', $supports->fresh()->status);
        $this->assertDatabaseHas('graph_edges', ['from_type' => 'knowhow', 'from_id' => $target->id, 'to_type' => 'concept', 'to_id' => $concept->id, 'relation' => 'mentions', 'status' => 'active']);
        $this->assertDatabaseHas('graph_edges', ['from_id' => $other->id, 'to_id' => $target->id, 'relation' => 'supports', 'status' => 'active']);

        // The move is its own trace under the ruling.
        $merge = DecisionTrace::where('action', 'knowhow.merge')->sole();
        $this->assertSame([$ruling->id, [$mentions->id, $supports->id]], [$merge->parent_trace_id, $merge->inputs['edge_ids']]);
    }

    public function test_correcting_a_ruling_retracts_its_edge_and_applies_the_new_verdict(): void
    {
        $a = $this->knowhow('A');
        $b = $this->knowhow('B');
        $service = app(ReviewService::class);
        $ruling = $service->rule($this->pending($a, $b, 'supports'), $this->user, 'approve', self::REASON);

        $fix = $service->correct($ruling, $this->user, 'reject', '見直した結果、補強とまでは言えないので却下に変更する。');

        $this->assertSame([$ruling->id, 'rejected'], [$fix->inputs['corrects_trace_id'], $fix->outcome]);
        $this->assertSame(0, GraphEdge::active()->count());
        $this->assertTrue($service->effectiveRulings()->whereKey($fix->id)->exists());
        $this->assertFalse($service->effectiveRulings()->whereKey($ruling->id)->exists());
    }
}
