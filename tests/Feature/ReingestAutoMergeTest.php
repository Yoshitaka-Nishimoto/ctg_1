<?php

namespace Tests\Feature;

use App\Ai\Agents\KnowhowLinker;
use App\Jobs\Ingest\LinkKnowhowsJob;
use App\Models\DecisionTrace;
use App\Models\GraphEdge;
use App\Models\Knowhow;
use App\Models\Source;
use App\Services\ContextGraph\DecisionRecorder;
use App\Services\ContextGraph\EdgeWriter;
use Database\Seeders\RelationTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\Embeddings;
use Tests\TestCase;

/** P-010 / D-0031: a re-ingest duplicate merges old → new without review; other duplicates still go to review. */
class ReingestAutoMergeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RelationTypeSeeder::class);
        Embeddings::fake();

        // Every same-video candidate is a confident duplicate; other videos are unrelated.
        KnowhowLinker::fake(function (string $prompt) {
            preg_match_all('/^- ID (\d+)（(同じ動画|別の動画)/mu', $prompt, $m, PREG_SET_ORDER);

            return ['judgements' => array_map(fn ($row) => [
                'candidate_id' => (int) $row[1],
                'relation' => $row[2] === '同じ動画' ? 'duplicate_of' : 'none',
                'direction' => 'new_to_candidate',
                'confidence' => 0.95,
                'rationale' => 'テスト用の判定',
                'used_precedent_ids' => [],
                'conflicts_with_precedent' => false,
            ], $m)];
        });
    }

    private function source(string $videoId): Source
    {
        return Source::create(['url' => "https://www.youtube.com/watch?v={$videoId}", 'video_id' => $videoId, 'title' => $videoId, 'status' => 'done']);
    }

    private function knowhow(Source $source, string $title, $createdAt = null, int $axis = 0): Knowhow
    {
        $v = array_fill(0, (int) config('ctg.embedding.dimensions'), 0.0);
        $v[$axis] = 1.0;

        return Knowhow::create([
            'source_id' => $source->id, 'title' => $title, 'body' => "{$title} の本文", 'category' => 'test',
            'embedding' => $v, 'created_at' => $createdAt ?? now(),
        ]);
    }

    public function test_the_old_version_is_merged_into_the_new_one_and_its_edges_move(): void
    {
        $video = $this->source('reingest001');
        $old = $this->knowhow($video, '実質コストを評価する', now()->subHour());
        $new = $this->knowhow($video, '実質コストを評価する（新）');

        // An edge the AI made earlier from the old version to another video's know-how.
        $elsewhere = $this->knowhow($this->source('reingest002'), '別の動画の知見', axis: 7);
        $aiTrace = app(DecisionRecorder::class)->record(action: 'knowhow.link', actorType: 'agent', actorId: 'x', subject: $old, rationale: 'r', outcome: 'applied',
            inputs: ['candidate_type' => 'knowhow', 'candidate_id' => $elsewhere->id, 'relation' => 'supports']);
        app(EdgeWriter::class)->write($old, $elsewhere, 'supports', $aiTrace, 0.9);

        LinkKnowhowsJob::dispatchSync($video);

        $trace = DecisionTrace::where('action', 'knowhow.merge_proposal')->sole();
        $this->assertSame('applied', $trace->outcome);
        $this->assertSame(['P-002', 'P-010'], $trace->policy_ids);
        $this->assertTrue($trace->inputs['reingest']);
        $this->assertFalse($trace->is_precedent);

        $this->assertSame('merged', $old->fresh()->status);
        $this->assertSame($new->id, $old->fresh()->merged_into_id);
        $this->assertSame('active', $new->fresh()->status);
        $this->assertDatabaseHas('graph_edges', ['from_id' => $old->id, 'to_id' => $new->id, 'relation' => 'duplicate_of', 'decision_trace_id' => $trace->id]);

        // The old version's edge now starts from the new version.
        $merge = DecisionTrace::where('action', 'knowhow.merge')->sole();
        $this->assertSame($trace->id, $merge->parent_trace_id);
        $this->assertStringContainsString('P-010', $merge->rationale);
        $this->assertTrue(GraphEdge::active()->where('relation', 'supports')->where('from_id', $new->id)->where('to_id', $elsewhere->id)->exists());
        $this->assertFalse(GraphEdge::active()->where('relation', 'supports')->where('from_id', $old->id)->exists());

        // Nothing waits for a human.
        $this->assertSame(0, DecisionTrace::where('outcome', 'needs_review')->count());
    }

    public function test_an_old_version_a_human_has_touched_goes_to_review(): void
    {
        $video = $this->source('reingest003');
        $old = $this->knowhow($video, '古い版', now()->subHour());
        $new = $this->knowhow($video, '新しい版');
        $other = $this->knowhow($this->source('reingest004'), '別の動画', axis: 7);

        app(DecisionRecorder::class)->record(action: 'review.add_link', actorType: 'human', actorId: '1', subject: $other, rationale: '人間が関係を追加した理由をここに書いておく。', outcome: 'applied',
            inputs: ['candidate_type' => 'knowhow', 'candidate_id' => $old->id, 'relation' => 'supports']);

        LinkKnowhowsJob::dispatchSync($video);

        $trace = DecisionTrace::where('action', 'knowhow.merge_proposal')->sole();
        $this->assertSame('needs_review', $trace->outcome);
        $this->assertTrue($trace->inputs['old_has_human_touch']);
        $this->assertSame('active', $old->fresh()->status);
        $this->assertSame('active', $new->fresh()->status);
    }

    public function test_a_duplicate_within_one_extraction_goes_to_review(): void
    {
        $video = $this->source('reingest005');
        $a = $this->knowhow($video, 'A');
        $b = $this->knowhow($video, 'A とほぼ同じ');

        LinkKnowhowsJob::dispatchSync($video);

        $trace = DecisionTrace::where('action', 'knowhow.merge_proposal')->sole();
        $this->assertSame('needs_review', $trace->outcome);
        $this->assertArrayNotHasKey('reingest', $trace->inputs);
        $this->assertSame(0, Knowhow::where('status', 'merged')->count());
    }
}
