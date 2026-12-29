<?php

namespace Tests\Feature;

use App\Ai\Agents\KnowledgeAnswerer;
use App\Models\AiSetting;
use App\Models\AiUsageLog;
use App\Models\User;
use App\Services\Ai\AiModelSettings;
use App\Services\Ai\AiUsageRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\Embeddings;
use Livewire\Livewire;
use Tests\TestCase;

/** AI usage logging, dashboard aggregation, and runtime model switching (D-0044). */
class AiUsageTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
    }

    public function test_navigation_menu_includes_ai_usage_link(): void
    {
        $this->actingAs($this->user)
            ->get(route('ai-usage.index'))
            ->assertOk()
            ->assertSee('AI使用量')
            ->assertSee('モデル切り替え');
    }

    public function test_model_settings_can_be_switched_and_reset_on_page(): void
    {
        Livewire::actingAs($this->user)->test('pages::ai-usage.index')
            ->set('summaryModel', 'gemini-4-carbon')
            ->set('fastModel', 'gemini-3.1-flash-lite')
            ->call('saveModels')
            ->assertHasNoErrors()
            ->assertSee('モデル設定を保存しました');

        $settings = app(AiModelSettings::class);
        $this->assertSame('gemini-4-carbon', $settings->summaryModel());
        $this->assertSame('gemini-3.1-flash-lite', $settings->fastModel());
        $this->assertSame($this->user->id, AiSetting::find('summary_model')?->updated_by);

        Livewire::actingAs($this->user)->test('pages::ai-usage.index')
            ->set('summaryModel', 'unknown-model')
            ->call('saveModels')
            ->assertHasErrors(['summaryModel']);

        Livewire::actingAs($this->user)->test('pages::ai-usage.index')
            ->call('resetModels');

        $this->assertSame((string) config('ctg.summary_model'), $settings->summaryModel());
    }

    public function test_usage_logs_are_recorded_from_ai_events_and_aggregated(): void
    {
        config(['ai_usage.prices.gemini-4-hydrogen' => ['input' => 1.0, 'output' => 2.0]]);

        $this->assertSame('0.000500', AiUsageRecorder::estimateCost('gemini-4-hydrogen', 100, 200));

        KnowledgeAnswerer::fake([
            [
                'coverage' => 'none',
                'answer_md' => '回答なし',
                'used_knowhow_ids' => [],
                'used_segment_ids' => [],
                'cautions' => [],
            ],
        ]);
        Embeddings::fake();

        AiUsageLog::query()->create([
            'provider' => 'gemini',
            'model' => 'gemini-4-hydrogen',
            'feature' => 'ask',
            'input_tokens' => 1000,
            'output_tokens' => 500,
            'estimated_cost' => '0.002000',
            'succeeded' => true,
        ]);
        AiUsageLog::query()->create([
            'provider' => 'gemini',
            'model' => 'gemini-3.1-flash-lite',
            'feature' => 'summarize',
            'input_tokens' => 0,
            'output_tokens' => 0,
            'estimated_cost' => null,
            'succeeded' => false,
            'error_message' => 'API error',
        ]);

        Livewire::actingAs($this->user)->test('pages::ai-usage.index')
            ->assertSee('2 回')
            ->assertSee('1,000 / 500')
            ->assertSee('$0.0020')
            ->assertSee('1 件')
            ->assertSee('質問応答')
            ->assertSee('要約・ノウハウ抽出')
            ->assertSee('API error');
    }
}
