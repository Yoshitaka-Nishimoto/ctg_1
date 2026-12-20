<?php

namespace App\Providers;

use App\Models\Concept;
use App\Models\Knowhow;
use App\Models\Source;
use App\Models\Summary;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;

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
    }
}
