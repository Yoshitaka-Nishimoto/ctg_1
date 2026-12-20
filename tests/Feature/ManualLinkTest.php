<?php

namespace Tests\Feature;

use App\Ai\Agents\KnowhowLinker;
use App\Jobs\Ingest\LinkKnowhowsJob;
use App\Models\DecisionTrace;
use App\Models\GraphEdge;
use App\Models\Knowhow;
use App\Models\Source;
use App\Models\User;
use App\Services\ContextGraph\DecisionRecorder;
use App\Services\ContextGraph\PolicyGate;
use App\Services\ContextGraph\PrecedentFinder;
use App\Services\ContextGraph\ReviewService;
use Database\Seeders\RelationTypeSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Ai\Embeddings;
use Livewire\Livewire;
use Tests\TestCase;

/** A human links know-hows from the know-how page (D-0028). */
class ManualLinkTest extends TestCase
{
    use RefreshDatabase;

    private const REASON = '動画の中で、こちらの手順を踏まないと相手の運用が成り立たないと説明されている。';

    private User $user;

    private Source $source;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RelationTypeSeeder::class);
        Embeddings::fake();
        KnowhowLinker::fake()->preventStrayPrompts();
        $this->user = User::factory()->create();
        $this->source = Source::create(['url' => 'https://www.youtube.com/watch?v=manual0001', 'video_id' => 'manual0001', 'title' => 'v', 'status' => 'done']);
    }

    private function axis(int $axis): array
    {
        $v = array_fill(0, (int) config('ctg.embedding.dimensions'), 0.0);
        $v[$axis] = 1.0;

        return $v;
    }

    private function knowhow(string $title, int $axis = 0, ?Source $source = null): Knowhow
    {
        return Knowhow::create([
            'source_id' => ($source ?? $this->source)->id, 'title' => $title, 'body' => "{$title} の本文",
            'category' => 'test', 'status' => 'active', 'embedding' => $this->axis($axis),
        ]);
    }

    /** An AI decision that let the pair go ("none"). */
    private function aiNone(Knowhow $subject, Knowhow $candidate): DecisionTrace
    {
        return app(DecisionRecorder::class)->record(
            action: 'knowhow.link', actorType: 'agent', actorId: KnowhowLinker::class, subject: $subject,
            rationale: '関係なし', outcome: 'skipped',
            inputs: ['candidate_type' => 'knowhow', 'candidate_id' => $candidate->id, 'relation' => 'none', 'direction' => 'new_to_candidate', 'similarity' => 0.7, 'pair_summary' => 'p'],
            confidence: 0.9,
        );
    }

    private function service(): ReviewService
    {
        return app(ReviewService::class);
    }

    public function test_linking_a_pair_the_ai_let_go_is_a_correctable_ruling_on_that_decision(): void
    {
        $a = $this->knowhow('A');
        $b = $this->knowhow('B');
        $ai = $this->aiNone($a, $b);

        // From B's page: "this (B) → A" — the reverse of the AI decision's subject → candidate.
        $ruling = $this->service()->addLink($b, $a, 'prerequisite_of', true, self::REASON, $this->user);

        $this->assertSame('review.edit', $ruling->action);
        $this->assertSame($ai->id, $ruling->parent_trace_id);
        $this->assertTrue($ruling->is_precedent);
        $this->assertSame(['none', 'prerequisite_of', 'candidate_to_new', true], [
            $ruling->inputs['original_relation'], $ruling->inputs['relation'], $ruling->inputs['direction'], $ruling->inputs['manual'],
        ]);
        $this->assertDatabaseHas('graph_edges', ['from_id' => $b->id, 'to_id' => $a->id, 'relation' => 'prerequisite_of', 'status' => 'active', 'decision_trace_id' => $ruling->id]);
        $this->assertTrue($this->service()->effectiveRulings()->whereKey($ruling->id)->exists());

        // Correcting it on /review keeps the human's direction.
        $fix = $this->service()->correct($ruling, $this->user, 'edit', self::REASON.'（修正）', 'extends');
        $this->assertSame('candidate_to_new', $fix->inputs['direction']);
        $this->assertDatabaseHas('graph_edges', ['from_id' => $b->id, 'to_id' => $a->id, 'relation' => 'extends', 'status' => 'active']);
        $this->assertDatabaseHas('graph_edges', ['relation' => 'prerequisite_of', 'status' => 'retracted']);
    }

    public function test_linking_a_pair_the_ai_never_judged_records_add_link_which_can_be_taken_back(): void
    {
        $a = $this->knowhow('A');
        $other = Source::create(['url' => 'https://www.youtube.com/watch?v=manual0002', 'video_id' => 'manual0002', 'title' => 'w', 'status' => 'done']);
        $b = $this->knowhow('B', 1, $other);

        $trace = $this->service()->addLink($a, $b, 'supports', false, self::REASON, $this->user);

        $this->assertSame('review.add_link', $trace->action);
        $this->assertNull($trace->parent_trace_id);
        $this->assertTrue($trace->is_precedent);
        $this->assertFalse($trace->inputs['same_source']);
        $edge = GraphEdge::where('decision_trace_id', $trace->id)->sole();
        $this->assertSame([$b->id, $a->id], [$edge->from_id, $edge->to_id]);

        // Precedent while it stands, not after it is taken back.
        DB::table('decision_traces')->where('id', $trace->id)->update(['embedding' => '['.implode(',', $this->axis(3)).']']);
        $finder = app(PrecedentFinder::class);
        $this->assertTrue($finder->find($this->axis(3))->contains('id', $trace->id));
        $this->assertStringContainsString('人間が supports で結んだ', $finder->format($trace));

        $this->service()->retractManualLink($edge, $this->user, self::REASON);

        $this->assertSame('retracted', $edge->fresh()->status);
        $this->assertFalse($finder->find($this->axis(3))->contains('id', $trace->id));
    }

    public function test_the_ai_does_not_judge_a_pair_a_human_linked(): void
    {
        $a = $this->knowhow('A');
        $b = $this->knowhow('B', 1);
        $this->service()->addLink($a, $b, 'extends', true, self::REASON, $this->user);

        LinkKnowhowsJob::dispatchSync($this->source); // preventStrayPrompts: any prompt would throw

        KnowhowLinker::assertNeverPrompted();
    }

    public function test_invalid_requests_are_refused(): void
    {
        $a = $this->knowhow('A');
        $b = $this->knowhow('B');
        $c = $this->knowhow('C');
        $d = $this->knowhow('D');

        $refused = function (callable $call, string $message) {
            try {
                $call();
                $this->fail("Expected refusal: {$message}");
            } catch (DomainException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        };

        $refused(fn () => $this->service()->addLink($a, $b, 'supports', true, '短い理由', $this->user), '字以上');
        $refused(fn () => $this->service()->addLink($a, $b, 'duplicate_of', true, self::REASON, $this->user), '重複');
        $refused(fn () => $this->service()->addLink($a, $b, 'related_to', true, self::REASON, $this->user), 'ノウハウどうしの関係ではありません');
        $refused(fn () => $this->service()->addLink($a, $a, 'supports', true, self::REASON, $this->user), '同じノウハウ');

        $this->service()->addLink($a, $b, 'supports', true, self::REASON, $this->user);
        $refused(fn () => $this->service()->addLink($b, $a, 'supports', true, self::REASON, $this->user), 'すでに同じ関係');

        app(DecisionRecorder::class)->record(
            action: 'knowhow.link', actorType: 'agent', actorId: 'x', subject: $c, rationale: 'r', outcome: 'needs_review',
            inputs: ['candidate_type' => 'knowhow', 'candidate_id' => $d->id, 'relation' => 'supports'],
        );
        $refused(fn () => $this->service()->addLink($d, $c, 'extends', true, self::REASON, $this->user), 'レビュー待ち');
    }

    public function test_p005_sends_none_to_review_when_a_human_precedent_disagrees(): void
    {
        $gate = new PolicyGate(dupReviewThreshold: 0.88, autoLinkConfidence: 0.8);

        $this->assertSame(PolicyGate::SKIPPED, $gate->decideLink('none', 0.95, 0.7)['outcome']);
        $this->assertSame(PolicyGate::NEEDS_REVIEW, $gate->decideLink('none', 0.95, 0.7, conflictsWithPrecedent: true)['outcome']);

        // The deterministic half of P-005: a manual link over an AI "none" contradicts a new "none".
        $a = $this->knowhow('A');
        $b = $this->knowhow('B');
        $this->aiNone($a, $b);
        $ruling = $this->service()->addLink($a, $b, 'supports', true, self::REASON, $this->user);
        $this->assertTrue(app(PrecedentFinder::class)->contradicts(collect([$ruling->load('parent')]), 'none'));
    }

    public function test_the_know_how_page_adds_a_link(): void
    {
        $a = $this->knowhow('A');
        $b = $this->knowhow('B');

        Livewire::actingAs($this->user)
            ->test('pages::knowhows.show', ['knowhow' => $a])
            ->assertSee('関係を追加')
            ->assertSee('B') // same-video know-how offered by default
            ->set('linkTargetId', $b->id)
            ->set('linkRelation', 'extends')
            ->set('linkReason', self::REASON)
            ->call('addLink')
            ->assertHasNoErrors()
            ->assertSee('人間が追加');

        $this->assertDatabaseHas('graph_edges', ['from_id' => $a->id, 'to_id' => $b->id, 'relation' => 'extends', 'status' => 'active']);
    }
}
