<?php

namespace App\Services\Ai;

use App\Ai\Agents\ImpactAssessor;
use App\Ai\Agents\KnowhowLinker;
use App\Ai\Agents\KnowledgeAnswerer;
use App\Ai\Agents\VideoSummarizer;
use App\Models\AiUsageLog;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Ai\Events\AgentFailed;
use Laravel\Ai\Events\AgentPrompted;
use Laravel\Ai\Events\EmbeddingsFailed;
use Laravel\Ai\Events\EmbeddingsGenerated;
use Laravel\Ai\Events\ImageFailed;
use Laravel\Ai\Events\ImageGenerated;
use Throwable;

/**
 * Records Laravel AI SDK events into ai_usage_logs (D-0044).
 *
 * Failures in logging never interrupt the underlying AI call.
 */
class AiUsageRecorder
{
    public function recordPrompted(AgentPrompted $event): void
    {
        $this->store(
            provider: $event->response->meta->provider ?: $event->prompt->provider->name(),
            model: $event->response->meta->model ?: $event->prompt->model,
            feature: $this->featureForAgent($event->prompt->agent),
            inputTokens: (int) ($event->response->usage->inputTokens ?? 0),
            outputTokens: (int) ($event->response->usage->outputTokens ?? 0),
            succeeded: true,
        );
    }

    public function recordFailed(AgentFailed $event): void
    {
        $this->store(
            provider: $event->prompt->provider->name(),
            model: $event->prompt->model,
            feature: $this->featureForAgent($event->prompt->agent),
            inputTokens: 0,
            outputTokens: 0,
            succeeded: false,
            errorMessage: $event->exception->getMessage(),
        );
    }

    public function recordEmbeddingsGenerated(EmbeddingsGenerated $event): void
    {
        $this->store(
            provider: $event->response->meta->provider ?: $event->provider->name(),
            model: $event->response->meta->model ?: $event->model,
            feature: 'embedding',
            inputTokens: (int) ($event->response->usage->inputTokens ?? 0),
            outputTokens: (int) ($event->response->usage->outputTokens ?? 0),
            succeeded: true,
        );
    }

    public function recordEmbeddingsFailed(EmbeddingsFailed $event): void
    {
        $this->store(
            provider: $event->provider->name(),
            model: $event->model,
            feature: 'embedding',
            inputTokens: 0,
            outputTokens: 0,
            succeeded: false,
            errorMessage: $event->exception->getMessage(),
        );
    }

    public function recordImageGenerated(ImageGenerated $event): void
    {
        $this->store(
            provider: $event->response->meta->provider ?: $event->provider->name(),
            model: $event->response->meta->model ?: $event->model,
            feature: 'visual',
            inputTokens: (int) ($event->response->usage->inputTokens ?? 0),
            outputTokens: (int) ($event->response->usage->outputTokens ?? 0),
            succeeded: true,
        );
    }

    public function recordImageFailed(ImageFailed $event): void
    {
        $this->store(
            provider: $event->provider->name(),
            model: $event->model,
            feature: 'visual',
            inputTokens: 0,
            outputTokens: 0,
            succeeded: false,
            errorMessage: $event->exception->getMessage(),
        );
    }

    public static function estimateCost(string $model, int $inputTokens, int $outputTokens): ?string
    {
        $price = config("ai_usage.prices.{$model}");

        if (! is_array($price) || ! isset($price['input'], $price['output'])) {
            return null;
        }

        $cost = ($inputTokens / 1_000_000) * (float) $price['input']
            + ($outputTokens / 1_000_000) * (float) $price['output'];

        return number_format($cost, 6, '.', '');
    }

    private function featureForAgent(object $agent): string
    {
        return match (true) {
            $agent instanceof VideoSummarizer => 'summarize',
            $agent instanceof KnowhowLinker => 'link',
            $agent instanceof KnowledgeAnswerer => 'ask',
            $agent instanceof ImpactAssessor => 'assessment',
            default => 'other',
        };
    }

    private function store(
        string $provider,
        string $model,
        string $feature,
        int $inputTokens,
        int $outputTokens,
        bool $succeeded,
        ?string $errorMessage = null,
    ): void {
        try {
            AiUsageLog::query()->create([
                'provider' => Str::limit($provider, 48, ''),
                'model' => Str::limit($model, 120, ''),
                'feature' => Str::limit($feature, 64, ''),
                'input_tokens' => max(0, $inputTokens),
                'output_tokens' => max(0, $outputTokens),
                'estimated_cost' => $succeeded ? self::estimateCost($model, $inputTokens, $outputTokens) : null,
                'succeeded' => $succeeded,
                'error_message' => $errorMessage !== null ? Str::limit($errorMessage, 1000) : null,
            ]);
        } catch (Throwable $e) {
            Log::warning('AI usage log failed; ignoring.', ['error' => $e->getMessage()]);
        }
    }
}
