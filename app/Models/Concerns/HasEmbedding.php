<?php

namespace App\Models\Concerns;

/**
 * Models with a pgvector `embedding` column.
 * embeddingText() is the text the embedding is computed from, used by the
 * ingest jobs and by `ctg:reembed`.
 */
trait HasEmbedding
{
    abstract public function embeddingText(): string;
}
