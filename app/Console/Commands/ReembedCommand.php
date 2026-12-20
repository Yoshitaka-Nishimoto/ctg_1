<?php

namespace App\Console\Commands;

use App\Models\Concept;
use App\Models\DecisionTrace;
use App\Models\Knowhow;
use App\Models\TranscriptSegment;
use App\Services\ContextGraph\Embedder;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Recompute embeddings (contextGraph.md §8). When the vector column's dimensions
 * differ from config('ctg.embedding.dimensions') the column and its HNSW index
 * are recreated first, then every row is re-embedded.
 *
 * Rows are written with the query builder, not Eloquent: the embedding is derived
 * data, and DecisionTrace's append-only guard must not block it (D-0017).
 */
#[Signature('ctg:reembed
    {--table= : Only this table (transcript_segments, knowhows, concepts, decision_traces)}
    {--missing : Only rows whose embedding is NULL}
    {--batch=50 : Texts per embeddings request}
    {--force : Recreate mismatched vector columns without asking}')]
#[Description('Recompute embeddings, recreating vector columns when the dimensions changed')]
class ReembedCommand extends Command
{
    /** @var array<string, class-string<Model>> */
    private const TABLES = [
        'transcript_segments' => TranscriptSegment::class,
        'knowhows' => Knowhow::class,
        'concepts' => Concept::class,
        'decision_traces' => DecisionTrace::class,
    ];

    public function handle(Embedder $embedder): int
    {
        $tables = self::TABLES;

        if ($only = $this->option('table')) {
            if (! isset($tables[$only])) {
                $this->error("Unknown table [{$only}]. Use one of: ".implode(', ', array_keys($tables)));

                return self::FAILURE;
            }
            $tables = [$only => $tables[$only]];
        }

        $dimensions = $embedder->dimensions();
        $batch = max(1, (int) $this->option('batch'));

        foreach ($tables as $table => $modelClass) {
            $current = $this->currentDimensions($table);

            if ($current !== $dimensions) {
                $this->warn("{$table}.embedding is vector({$current}), config is {$dimensions}: the column must be recreated (existing vectors are discarded).");

                if (! $this->option('force') && ! $this->confirm("Recreate {$table}.embedding as vector({$dimensions})?")) {
                    $this->line("Skipped {$table}.");

                    continue;
                }

                $this->recreateColumn($table, $dimensions);
            } elseif ($this->option('missing') === false) {
                $this->line("{$table}.embedding is vector({$dimensions}); re-embedding all rows.");
            }

            $this->reembed($table, $modelClass, $embedder, $batch, onlyMissing: (bool) $this->option('missing') && $current === $dimensions);
        }

        return self::SUCCESS;
    }

    private function currentDimensions(string $table): ?int
    {
        $type = DB::scalar(
            "select format_type(atttypid, atttypmod) from pg_attribute
             where attrelid = ?::regclass and attname = 'embedding' and not attisdropped",
            [$table]
        );

        return $type && preg_match('/^vector\((\d+)\)$/', $type, $m) ? (int) $m[1] : null;
    }

    private function recreateColumn(string $table, int $dimensions): void
    {
        Schema::table($table, fn (Blueprint $t) => $t->dropColumn('embedding')); // drops its index too
        Schema::table($table, fn (Blueprint $t) => $t->vector('embedding', dimensions: $dimensions)->nullable()->index());
    }

    /** @param  class-string<Model>  $modelClass */
    private function reembed(string $table, string $modelClass, Embedder $embedder, int $batch, bool $onlyMissing): void
    {
        $query = $modelClass::query()->when($onlyMissing, fn ($q) => $q->whereNull('embedding'));
        $total = (clone $query)->count();
        $done = 0;

        $this->info("{$table}: {$total} rows");

        $query->chunkById($batch, function ($models) use ($table, $embedder, &$done) {
            $rows = $models
                ->map(fn ($model) => ['id' => $model->getKey(), 'text' => trim($model->embeddingText())])
                ->filter(fn ($row) => $row['text'] !== '')
                ->values();

            if ($rows->isEmpty()) {
                return;
            }

            $vectors = $embedder->embedMany($rows->pluck('text')->all());

            DB::transaction(function () use ($table, $rows, $vectors) {
                foreach ($rows as $i => $row) {
                    DB::table($table)->where('id', $row['id'])
                        ->update(['embedding' => json_encode($vectors[$i], JSON_THROW_ON_ERROR)]);
                }
            });

            $done += $rows->count();
            $this->line("  {$done} embedded");
        });
    }
}
