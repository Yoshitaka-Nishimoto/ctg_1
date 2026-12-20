<?php

namespace App\Services\ContextGraph;

use Laravel\Ai\Embeddings;

/**
 * Single place that turns text into vectors, always with the provider, model
 * and dimensions from config/ctg.php so every vector column stays consistent (§8).
 */
class Embedder
{
    public function dimensions(): int
    {
        return (int) config('ctg.embedding.dimensions');
    }

    /**
     * @param  list<string>  $texts
     * @return list<list<float>> one vector per input, in order
     */
    public function embedMany(array $texts): array
    {
        if ($texts === []) {
            return [];
        }

        return Embeddings::for(array_values($texts))
            ->dimensions($this->dimensions())
            ->cache()
            ->timeout(120)
            ->generate(config('ctg.embedding.provider'), config('ctg.embedding.model'))
            ->embeddings;
    }

    /** @return list<float> */
    public function embed(string $text): array
    {
        return $this->embedMany([$text])[0];
    }
}
