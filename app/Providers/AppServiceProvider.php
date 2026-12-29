<?php

namespace App\Providers;

use App\Models\Concept;
use App\Models\Knowhow;
use App\Models\Source;
use App\Models\Summary;
use App\Models\User;
use App\Services\Ai\AiUsageRecorder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Laravel\Ai\Events\AgentFailed;
use Laravel\Ai\Events\AgentPrompted;
use Laravel\Ai\Events\EmbeddingsFailed;
use Laravel\Ai\Events\EmbeddingsGenerated;
use Laravel\Ai\Events\ImageFailed;
use Laravel\Ai\Events\ImageGenerated;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Short, stable type names for graph_edges.{from,to}_type and decision_traces.subject_type
        // (contextGraph.md §3.2). 'user' is also needed by laravel/ai's Conversation::participant().
        Relation::enforceMorphMap([
            'source' => Source::class,
            'summary' => Summary::class,
            'knowhow' => Knowhow::class,
            'concept' => Concept::class,
            'user' => User::class,
        ]);

        Event::listen(AgentPrompted::class, [AiUsageRecorder::class, 'recordPrompted']);
        Event::listen(AgentFailed::class, [AiUsageRecorder::class, 'recordFailed']);
        Event::listen(EmbeddingsGenerated::class, [AiUsageRecorder::class, 'recordEmbeddingsGenerated']);
        Event::listen(EmbeddingsFailed::class, [AiUsageRecorder::class, 'recordEmbeddingsFailed']);
        Event::listen(ImageGenerated::class, [AiUsageRecorder::class, 'recordImageGenerated']);
        Event::listen(ImageFailed::class, [AiUsageRecorder::class, 'recordImageFailed']);
    }
}
