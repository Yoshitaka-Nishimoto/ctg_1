<?php

namespace App\Services\ContextGraph;

use App\Models\Concept;
use App\Models\DecisionTrace;
use Normalizer;

/**
 * Maps concept names from the summarizer to concept rows (contextGraph.md §3.1).
 *
 * The rule is deterministic (NFKC, lower case, collapsed spaces): when a new
 * spelling lands on an existing concept, the unification is recorded as
 * concept.resolve (actor: job) and the spelling is kept in aliases.
 */
class ConceptResolver
{
    public function __construct(private readonly DecisionRecorder $recorder) {}

    public static function normalize(string $name): string
    {
        $name = Normalizer::normalize($name, Normalizer::FORM_KC) ?: $name;
        $name = mb_strtolower($name);
        $name = preg_replace('/[\s　]+/u', ' ', $name);

        // trim() strips bytes, not characters: a multibyte charlist would cut
        // other Japanese characters in half (e.g. "サ" shares bytes with "。").
        return preg_replace('/^[\s\x{0000}・.、。]+|[\s\x{0000}・.、。]+$/u', '', $name);
    }

    /**
     * @param  array{name: string, kind?: string, description?: string|null}  $data
     */
    public function resolve(array $data, ?DecisionTrace $cause = null): Concept
    {
        $name = trim($data['name']);
        $normalized = self::normalize($name);
        $kind = in_array($data['kind'] ?? null, Concept::KINDS, true) ? $data['kind'] : 'concept';

        $concept = Concept::firstOrCreate(
            ['normalized_name' => $normalized],
            ['name' => $name, 'kind' => $kind, 'description' => $data['description'] ?? null, 'aliases' => []],
        );

        if (! $concept->wasRecentlyCreated && $concept->name !== $name && ! in_array($name, $concept->aliases ?? [], true)) {
            $concept->update(['aliases' => [...($concept->aliases ?? []), $name]]);

            $this->recorder->record(
                action: 'concept.resolve',
                actorType: 'job',
                actorId: self::class,
                subject: $concept,
                rationale: "表記「{$name}」を正規化すると「{$normalized}」となり、既存の概念「{$concept->name}」と一致したため同一とみなし、別名に追加した。",
                outcome: 'applied',
                inputs: ['name' => $name, 'normalized_name' => $normalized, 'concept_id' => $concept->id, 'cause_trace_id' => $cause?->id],
            );
        }

        if ($concept->description === null && ! empty($data['description'])) {
            $concept->update(['description' => $data['description']]);
        }

        return $concept;
    }
}
