<?php

namespace Tests\Feature;

use App\Ai\Agents\KnowhowLinker;
use App\Jobs\Ingest\LinkKnowhowsJob;
use App\Models\DecisionTrace;
use App\Models\Knowhow;
use App\Models\Source;
use Database\Seeders\RelationTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Ai\Embeddings;
use Tests\TestCase;

/** contextGraph.md §4.5 with D-0027: know-how of the same video are linked too. */
class LinkKnowhowsJobTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> prompts the linker received */
    private array $prompts = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RelationTypeSeeder::class);
        Embeddings::fake(); // nothing should need embedding; guards against real calls
        $this->prompts = [];

        // Judge every offered candidate: "supports" with high confidence, except
        // pairs involving a title marked [low], which get low confidence.
        KnowhowLinker::fake(function (string $prompt) {
            $this->prompts[] = $prompt;
            preg_match('/^タイトル: (.*)$/mu', $prompt, $new);
            preg_match_all('/^- ID (\d+)（/mu', $prompt, $m);

            return ['judgements' => array_map(fn ($id) => [
                'candidate_id' => (int) $id,
                'relation' => 'supports',
                'direction' => 'new_to_candidate',
                'confidence' => str_contains($new[1].Knowhow::find($id)->title, '[low]') ? 0.5 : 0.9,
                'rationale' => 'テスト用の判定',
                'used_precedent_ids' => [],
                'conflicts_with_precedent' => false,
            ], $m[1])];
        });
    }

    private function source(string $videoId): Source
    {
        return Source::create(['url' => "https://www.youtube.com/watch?v={$videoId}", 'video_id' => $videoId, 'title' => $videoId, 'status' => 'done']);
    }

    /** Unit vector along $axis (orthogonal vectors have similarity 0). */
    private function axis(int $axis): array
    {
        $v = array_fill(0, (int) config('ctg.embedding.dimensions'), 0.0);
        $v[$axis] = 1.0;

        return $v;
    }

    private function knowhow(Source $source, string $title, int $axis): Knowhow
    {
        return Knowhow::create([
            'source_id' => $source->id, 'title' => $title, 'body' => "{$title} の本文",
            'category' => 'test', 'embedding' => $this->axis($axis),
        ]);
    }

    public function test_know_how_of_one_video_are_linked_to_each_other_regardless_of_similarity(): void
    {
        $source = $this->source('video00001');
        $a = $this->knowhow($source, 'A', 0);
        $b = $this->knowhow($source, 'B', 1); // orthogonal to A: below the 0.75 floor
        $c = $this->knowhow($source, 'C [low]', 2);

        LinkKnowhowsJob::dispatchSync($source);

        // A is judged with B and C, B with C only; C has no pair left: 2 prompts, 3 judgements.
        $this->assertCount(2, $this->prompts);
        $this->assertStringContainsString("ID {$b->id}（同じ出典", $this->prompts[0]);

        $traces = DecisionTrace::where('action', 'knowhow.link')->get();
        $this->assertCount(3, $traces);
        $this->assertTrue($traces->every(fn ($t) => $t->inputs['same_source'] === true));

        // High confidence is applied as an edge; pairs with C go to review (P-004).
        $this->assertSame(['applied' => 1, 'needs_review' => 2], $traces->countBy('outcome')->sortKeys()->all());
        $this->assertSame(1, DB::table('graph_edges')->where('relation', 'supports')->count());
        $this->assertDatabaseHas('graph_edges', ['from_id' => $a->id, 'to_id' => $b->id, 'relation' => 'supports']);
        $this->assertSame('done', $source->fresh()->status);
    }

    public function test_running_again_judges_no_pair_twice(): void
    {
        $source = $this->source('video00002');
        $this->knowhow($source, 'A', 0);
        $this->knowhow($source, 'B', 1);

        LinkKnowhowsJob::dispatchSync($source);
        LinkKnowhowsJob::dispatchSync($source);

        $this->assertCount(1, $this->prompts);
        $this->assertSame(1, DecisionTrace::where('action', 'knowhow.link')->count());
    }

    public function test_pairs_judged_from_the_other_video_are_not_judged_again(): void
    {
        $first = $this->source('video00003');
        $x = $this->knowhow($first, 'X', 0);
        $second = $this->source('video00004');
        $this->knowhow($second, 'Y', 0); // same direction as X: similarity 1.0

        LinkKnowhowsJob::dispatchSync($second); // judges Y–X
        LinkKnowhowsJob::dispatchSync($first);  // X–Y was judged from the other side

        $this->assertCount(1, $this->prompts);
        $this->assertStringContainsString("ID {$x->id}（別の出典", $this->prompts[0]);
    }

    public function test_dissimilar_know_how_of_other_videos_are_still_not_candidates(): void
    {
        $other = $this->source('video00005');
        $far = $this->knowhow($other, 'Far', 5);
        $source = $this->source('video00006');
        $this->knowhow($source, 'A', 0);
        $this->knowhow($source, 'B', 1);

        LinkKnowhowsJob::dispatchSync($source);

        $this->assertCount(1, $this->prompts);
        $this->assertStringNotContainsString("ID {$far->id}（", $this->prompts[0]);
    }
}
