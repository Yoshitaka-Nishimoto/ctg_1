<?php

namespace Tests\Feature;

use App\Ai\Agents\ImpactAssessor;
use App\Models\Assessment;
use App\Models\AssessmentOutcome;
use App\Models\DecisionTrace;
use App\Models\Knowhow;
use App\Models\Source;
use App\Models\Summary;
use App\Models\TranscriptSegment;
use App\Models\User;
use App\Services\ContextGraph\ImpactAssessmentService;
use App\Services\Okf\DecisionLearningService;
use App\Services\Okf\OkfExporter;
use App\Services\Okf\OkfImporter;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\Embeddings;
use Livewire\Livewire;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * OKF Stage 4: decision learning from predicted assessments vs execution outcomes (D-0041).
 */
class DecisionLearningTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Source $source;

    private Assessment $costAssessment;

    protected function setUp(): void
    {
        parent::setUp();

        config(['ctg.assessment.web_search' => false]);
        Embeddings::fake();

        $this->user = User::factory()->create();

        $this->source = Source::create([
            'kind' => 'youtube',
            'url' => 'https://www.youtube.com/watch?v=learn000001',
            'video_id' => 'learn000001',
            'title' => 'AI 運用の費用最適化',
            'language' => 'ja',
            'transcript_kind' => 'manual',
            'status' => 'done',
        ]);

        Summary::create([
            'source_id' => $this->source->id,
            'version' => 1,
            'is_current' => true,
            'tldr' => 'API コストを見積もって運用する。',
            'body_md' => '月 3,000 円程度の想定。',
            'key_points' => [['text' => 'トークン単価に注意', 'start_sec' => 10]],
            'model' => 'test',
            'prompt_version' => 'v11',
        ]);

        $segment = TranscriptSegment::create([
            'source_id' => $this->source->id,
            'seq' => 0,
            'start_sec' => 10,
            'end_sec' => 30,
            'text' => '月 3,000 円ほどで回ります',
        ]);

        Knowhow::create([
            'source_id' => $this->source->id,
            'title' => 'リトライ費用も含めて API 予算を組む',
            'body' => '本体呼び出し以外の補助呼び出しも計上する。',
            'category' => '運用',
            'confidence' => 0.85,
            'status' => 'active',
            'evidence' => [['segment_id' => $segment->id, 'start_sec' => 10, 'end_sec' => 30, 'quote_short' => '月 3,000 円']],
        ]);

        $genTrace = DecisionTrace::create([
            'action' => 'assessment.generate',
            'actor_type' => 'agent',
            'actor_id' => ImpactAssessor::class,
            'subject_type' => 'source',
            'subject_id' => $this->source->id,
            'rationale' => '費用を見積もった。',
            'outcome' => 'applied',
            'is_precedent' => false,
        ]);

        $this->costAssessment = Assessment::create([
            'source_id' => $this->source->id,
            'aspect' => 'cost',
            'status' => 'done',
            'summary' => '月額 3,000 円程度を想定。',
            'items' => [[
                'text' => 'API 利用料',
                'estimate' => '3,000 円/月',
                'basis' => 'web',
                'segment_id' => null,
                'source_url' => 'https://example.com/pricing',
            ]],
            'web_sources' => [],
            'decision_trace_id' => $genTrace->id,
        ]);
    }

    public function test_record_outcome_persists_variance_trace_and_supports_multiple_observations(): void
    {
        $service = app(DecisionLearningService::class);

        $first = $service->recordOutcome($this->costAssessment, $this->user, [
            'verdict' => 'worse',
            'observed_at' => '2026-12-27',
            'predicted_value' => 3000,
            'actual_value' => 5200,
            'unit' => '円/月',
            'actual_summary' => '初月の API 請求が 5,200 円になった。',
            'lessons' => 'リトライと評価呼び出しで 1.7 倍かかるため安全係数を掛けること。',
        ]);

        $this->assertSame('worse', $first->verdict);
        $this->assertSame(73.3, $first->variance_pct);
        $this->assertSame('3,000 → 5,200 円/月（+73.3%）', $first->numericComparison());

        $trace = DecisionTrace::findOrFail($first->decision_trace_id);
        $this->assertSame('outcome.record', $trace->action);
        $this->assertSame('human', $trace->actor_type);
        $this->assertTrue($trace->is_precedent);
        $this->assertSame($this->costAssessment->decision_trace_id, $trace->parent_trace_id);

        // Append a second observation (e.g. after optimization, without numeric pair).
        $second = $service->recordOutcome($this->costAssessment, $this->user, [
            'verdict' => 'as_expected',
            'observed_at' => '2027-01-27',
            'actual_summary' => 'キャッシュ有効化後は予算内に収まった。',
            'lessons' => '埋め込みキャッシュを有効にすると想定どおりの費用に落ち着く。',
        ]);

        $this->assertNull($second->variance_pct);
        $this->assertSame(2, $this->costAssessment->outcomes()->count());

        $summary = $service->calibrationSummary();
        $this->assertSame(2, $summary['overall']['total']);
        $this->assertSame(1, $summary['by_aspect']['cost']['verdicts']['worse']);
        $this->assertSame(1, $summary['by_aspect']['cost']['verdicts']['as_expected']);
        $this->assertSame(73.3, $summary['by_aspect']['cost']['avg_variance_pct']);
        $this->assertSame(0, $summary['pending_assessments_count']);
    }

    public function test_record_outcome_validates_status_lessons_and_numeric_pairs(): void
    {
        $service = app(DecisionLearningService::class);
        $running = Assessment::create([
            'source_id' => $this->source->id,
            'aspect' => 'risk',
            'status' => 'running',
        ]);

        try {
            $service->recordOutcome($running, $this->user, [
                'verdict' => 'as_expected',
                'actual_summary' => '結果',
                'lessons' => '十分な長さの教訓テキスト。',
            ]);
            $this->fail('Expected DomainException for running assessment.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('完了した予想', $e->getMessage());
        }

        try {
            $service->recordOutcome($this->costAssessment, $this->user, [
                'verdict' => 'worse',
                'actual_summary' => '結果',
                'lessons' => '短い',
            ]);
            $this->fail('Expected DomainException for short lessons.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('10 字以上', $e->getMessage());
        }

        try {
            $service->recordOutcome($this->costAssessment, $this->user, [
                'verdict' => 'worse',
                'predicted_value' => 3000,
                'actual_value' => '',
                'actual_summary' => '結果',
                'lessons' => '片方だけの数値指定は拒否されるべき。',
            ]);
            $this->fail('Expected DomainException for incomplete numeric pair.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('両方セット', $e->getMessage());
        }
    }

    public function test_impact_assessment_service_injects_past_lessons_and_records_used_outcome_ids(): void
    {
        $outcome = app(DecisionLearningService::class)->recordOutcome($this->costAssessment, $this->user, [
            'verdict' => 'worse',
            'predicted_value' => 3000,
            'actual_value' => 5200,
            'unit' => '円/月',
            'actual_summary' => 'リトライ費用が想定外に増えた。',
            'lessons' => 'API 見積もりには必ず 1.5 倍の安全係数を掛けること。',
        ]);

        $capturedPrompt = '';
        ImpactAssessor::fake(function (string $prompt) use (&$capturedPrompt): array {
            $capturedPrompt = $prompt;

            return [
                'summary' => '過去実績を踏まえ安全係数を掛けて 4,500〜6,000 円と見積もった。',
                'items' => [
                    ['text' => 'API 費用（安全係数込み）', 'estimate' => '4,500〜6,000 円/月', 'basis' => 'inference', 'segment_id' => 0, 'source_url' => ''],
                ],
            ];
        });

        $next = app(ImpactAssessmentService::class)->requestForSource($this->source, 'cost', $this->user);
        $next->refresh();

        $this->assertSame('done', $next->status);
        $this->assertStringContainsString('過去の実績と予測との乖離（評価ルールへの反映）', $capturedPrompt);
        $this->assertStringContainsString('API 見積もりには必ず 1.5 倍の安全係数を掛けること。', $capturedPrompt);

        $trace = DecisionTrace::findOrFail($next->decision_trace_id);
        $this->assertSame([$outcome->id], $trace->inputs['used_outcome_ids']);
    }

    public function test_okf_export_includes_outcomes_and_validates_cleanly(): void
    {
        app(DecisionLearningService::class)->recordOutcome($this->costAssessment, $this->user, [
            'verdict' => 'worse',
            'predicted_value' => 3000,
            'actual_value' => 5200,
            'unit' => '円/月',
            'actual_summary' => '初月 5,200 円だった。',
            'lessons' => '安全係数 1.5 倍を評価ルールに加える。',
        ]);

        $exported = app(OkfExporter::class)->formatSource($this->source);
        [, $yaml, $body] = explode("---\n", $exported, 3);
        $meta = Yaml::parse($yaml);

        $this->assertSame('worse', $meta['x-ctg-assessments'][0]['outcomes'][0]['verdict']);
        $this->assertSame(73.3, $meta['x-ctg-assessments'][0]['outcomes'][0]['variance_pct']);
        $this->assertStringContainsString('#### 実行結果・教訓', $body);
        $this->assertStringContainsString('安全係数 1.5 倍を評価ルールに加える。', $body);

        $validation = app(OkfImporter::class)->inspectString($exported);
        $this->assertTrue($validation->isValid(), implode('; ', $validation->allErrors()));
    }

    public function test_learning_report_command_and_web_ui_work_end_to_end(): void
    {
        $this->get(route('learning'))->assertRedirect(route('login'));

        Livewire::actingAs($this->user)
            ->test('pages::learning', ['assessment' => $this->costAssessment->id])
            ->assertSee(['意思決定の学習', '実績を記録: 予想 #'.$this->costAssessment->id])
            ->set('verdict', 'better')
            ->set('predictedValue', '3000')
            ->set('actualValue', '2100')
            ->set('unit', '円/月')
            ->set('actualSummary', 'バッチ処理で 2,100 円に抑えられた。')
            ->set('lessons', 'バッチ化で 30% 削減できるため今後の見積もりに反映する。')
            ->call('saveOutcome')
            ->assertHasNoErrors()
            ->assertSee(['記録しました', '予測より良好', '-30.0%']);

        $this->assertSame(1, AssessmentOutcome::count());

        // Assessment card on source page shows latest recorded outcome.
        Livewire::actingAs($this->user)
            ->test('pages::sources.show', ['source' => $this->source])
            ->assertSee(['最新実績', '予測より良好', '実績を記録・比較 →']);

        // CLI report command.
        $this->artisan('ctg:learning-report', ['--aspect' => 'cost'])
            ->assertSuccessful()
            ->expectsOutputToContain('-30.0%');

        $this->artisan('ctg:learning-report', ['--json' => true])
            ->assertSuccessful()
            ->expectsOutputToContain('"verdict": "better"');

        $this->artisan('ctg:learning-report', ['--aspect' => 'invalid'])
            ->assertFailed();
    }
}
