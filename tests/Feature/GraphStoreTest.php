<?php

namespace Tests\Feature;

use App\Exceptions\ImmutableDecisionTraceException;
use App\Models\Concept;
use App\Models\DecisionTrace;
use App\Models\GraphEdge;
use App\Models\Knowhow;
use App\Models\Source;
use App\Services\ContextGraph\DecisionRecorder;
use App\Services\ContextGraph\EdgeWriter;
use Database\Seeders\RelationTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

/** EdgeWriter (§3.2) and the append-only decision_traces (§3.3, D-0002). */
class GraphStoreTest extends TestCase
{
    use RefreshDatabase;

    private DecisionTrace $trace;

    private Knowhow $a;

    private Knowhow $b;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RelationTypeSeeder::class);
        $source = Source::create(['url' => 'https://www.youtube.com/watch?v=graph00001', 'video_id' => 'graph00001', 'status' => 'done']);
        $this->a = Knowhow::create(['source_id' => $source->id, 'title' => 'A', 'body' => 'b', 'category' => 'c', 'status' => 'active']);
        $this->b = Knowhow::create(['source_id' => $source->id, 'title' => 'B', 'body' => 'b', 'category' => 'c', 'status' => 'active']);
        $this->trace = app(DecisionRecorder::class)->record(action: 'knowhow.link', actorType: 'agent', actorId: 'x', subject: $this->a, rationale: 'r', outcome: 'applied');
    }

    public function test_undirected_edges_are_stored_once_in_canonical_order(): void
    {
        $edges = app(EdgeWriter::class);

        $first = $edges->write($this->b, $this->a, 'contradicts', $this->trace);
        $second = $edges->write($this->a, $this->b, 'contradicts', $this->trace);

        $this->assertSame($first->id, $second->id);
        $this->assertSame([$this->a->id, $this->b->id], [$first->from_id, $first->to_id]); // from_id < to_id
        $this->assertSame(1, GraphEdge::count());
    }

    public function test_directed_edges_keep_their_direction_and_both_directions_may_exist(): void
    {
        $edges = app(EdgeWriter::class);

        $ab = $edges->write($this->a, $this->b, 'supports', $this->trace);
        $again = $edges->write($this->a, $this->b, 'supports', $this->trace);
        $ba = $edges->write($this->b, $this->a, 'supports', $this->trace);

        $this->assertSame($ab->id, $again->id);
        $this->assertNotSame($ab->id, $ba->id);
        $this->assertSame([$this->b->id, $this->a->id], [$ba->from_id, $ba->to_id]);
        $this->assertSame(2, GraphEdge::count());
        $this->assertSame($this->trace->id, $ab->decision_trace_id);
    }

    public function test_a_retracted_edge_is_reactivated_under_the_new_decision(): void
    {
        $edges = app(EdgeWriter::class);
        $edge = $edges->write($this->a, $this->b, 'extends', $this->trace);
        $retraction = app(DecisionRecorder::class)->record(action: 'review.reject', actorType: 'human', actorId: '1', subject: $this->a, rationale: 'r', outcome: 'rejected', isPrecedent: false);
        $edges->retract($edge, $retraction);
        $this->assertSame('retracted', $edge->fresh()->status);

        $again = app(DecisionRecorder::class)->record(action: 'knowhow.link', actorType: 'agent', actorId: 'x', subject: $this->a, rationale: 'r2', outcome: 'applied');
        $revived = $edges->write($this->a, $this->b, 'extends', $again);

        $this->assertSame($edge->id, $revived->id);
        $this->assertSame(['active', $again->id], [$revived->status, $revived->decision_trace_id]);
    }

    public function test_self_loops_unknown_and_unadopted_relations_are_refused(): void
    {
        $edges = app(EdgeWriter::class);

        foreach ([
            fn () => $edges->write($this->a, $this->a, 'supports', $this->trace),
            fn () => $edges->write($this->a, $this->b, 'no_such_relation', $this->trace),
            function () use ($edges) {
                \App\Models\RelationType::create(['key' => 'alternative_to', 'label_ja' => '代替', 'directed' => false, 'status' => 'proposed']);
                $edges->write($this->a, $this->b, 'alternative_to', $this->trace);
            },
        ] as $i => $call) {
            try {
                $call();
                $this->fail("Case {$i} should have been refused.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(0, GraphEdge::count());
    }

    public function test_edges_connect_different_node_types(): void
    {
        $concept = Concept::create(['name' => 'Gemini', 'normalized_name' => 'gemini', 'kind' => 'tool', 'aliases' => []]);

        $edge = app(EdgeWriter::class)->write($this->a, $concept, 'mentions', $this->trace);

        $this->assertSame(['knowhow', 'concept'], [$edge->from_type, $edge->to_type]);
        $this->assertTrue($edge->to->is($concept));
    }

    public function test_decision_traces_cannot_be_updated_or_deleted(): void
    {
        try {
            $this->trace->update(['rationale' => '書き換え']);
            $this->fail('update should throw');
        } catch (ImmutableDecisionTraceException) {
        }

        try {
            $this->trace->delete();
            $this->fail('delete should throw');
        } catch (ImmutableDecisionTraceException) {
        }

        $this->assertSame('r', $this->trace->fresh()->rationale);
        $this->assertSame(1, DecisionTrace::count());
    }
}
