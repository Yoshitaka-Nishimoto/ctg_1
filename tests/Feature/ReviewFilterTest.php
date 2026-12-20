<?php

namespace Tests\Feature;

use App\Models\DecisionTrace;
use App\Models\Knowhow;
use App\Models\Source;
use App\Models\User;
use App\Services\ContextGraph\DecisionRecorder;
use App\Services\ContextGraph\ReviewService;
use Database\Seeders\RelationTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\Embeddings;
use Livewire\Livewire;
use Tests\TestCase;

/** The review screen lists all / pending / ruled / rejected items by a radio button. */
class ReviewFilterTest extends TestCase
{
    use RefreshDatabase;

    private const REASON = 'テスト用の裁定理由です。二十字以上になるように書いています。';

    private User $user;

    private Source $source;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RelationTypeSeeder::class);
        Embeddings::fake();
        $this->user = User::factory()->create();
        $this->source = Source::create(['url' => 'https://www.youtube.com/watch?v=filter0001', 'video_id' => 'filter0001', 'title' => 'v', 'status' => 'done']);
    }

    /** A pending AI decision between two new know-hows titled "<name>-1" and "<name>-2". */
    private function pendingPair(string $name): DecisionTrace
    {
        [$a, $b] = collect([1, 2])->map(fn ($i) => Knowhow::create([
            'source_id' => $this->source->id, 'title' => "{$name}-{$i}", 'body' => '本文', 'category' => 'test', 'status' => 'active',
        ]))->all();

        return app(DecisionRecorder::class)->record(
            action: 'knowhow.link', actorType: 'agent', actorId: 'test', subject: $a, rationale: 'AI の理由', outcome: 'needs_review',
            inputs: ['candidate_type' => 'knowhow', 'candidate_id' => $b->id, 'relation' => 'supports', 'direction' => 'new_to_candidate', 'pair_summary' => $name],
            confidence: 0.6,
        );
    }

    public function test_each_filter_lists_only_its_items_with_counts(): void
    {
        $this->pendingPair('未裁定');
        app(ReviewService::class)->rule($this->pendingPair('承認済'), $this->user, 'approve', self::REASON);
        app(ReviewService::class)->rule($this->pendingPair('却下済'), $this->user, 'reject', self::REASON);

        $page = Livewire::actingAs($this->user)->test('pages::review');

        $page->assertSet('filter', 'all')
            ->assertSee(['全部', '（3）', '未裁定-1', '承認済-1', '却下済-1']);

        $page->set('filter', 'pending')->assertSee('未裁定-1')->assertDontSee(['承認済-1', '却下済-1']);
        $page->set('filter', 'ruled')->assertSee('承認済-1')->assertDontSee(['未裁定-1', '却下済-1']);
        $page->set('filter', 'rejected')->assertSee('却下済-1')->assertDontSee(['未裁定-1', '承認済-1']);

        $this->assertSame(['all' => 3, 'pending' => 1, 'ruled' => 1, 'rejected' => 1], $page->instance()->counts);
    }

    public function test_an_unknown_filter_falls_back_to_all(): void
    {
        Livewire::actingAs($this->user)->withQueryParams(['filter' => 'nope'])->test('pages::review')->assertSet('filter', 'all');
    }

    public function test_empty_filters_say_so(): void
    {
        Livewire::actingAs($this->user)->test('pages::review')
            ->set('filter', 'rejected')->assertSee('却下した判断はありません。')
            ->set('filter', 'ruled')->assertSee('裁定済みの判断はありません。')
            ->set('filter', 'pending')->assertSee('レビュー待ちの判断はありません。');
    }
}
