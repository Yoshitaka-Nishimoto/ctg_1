<?php

namespace App\Services\Okf;

use App\Models\Concept;
use App\Models\GraphEdge;
use App\Models\Knowhow;
use App\Models\RelationType;
use App\Services\ContextGraph\ConceptResolver;

/**
 * Computes a structured diff between the current PostgreSQL state and an OkfDocument (D-0039).
 *
 * Used by both `--dry-run` / Web UI preview and `OkfImporter` so preview and
 * actual execution follow the exact same rules.
 */
class OkfDiff
{
    /**
     * @param  'create'|'update'|'unchanged'  $action
     * @param  array<string, array{before: mixed, after: mixed}>  $fieldChanges
     * @param  list<array{name: string, kind: string, relation: string}>  $conceptsToAdd
     * @param  list<array{
     *     relation: string,
     *     direction: string,
     *     target_id: int,
     *     target_title: string,
     *     weight: float,
     *     rationale: string,
     *     disposition: 'apply'|'needs_review'|'propose_relation'|'already_exists'
     * }>  $relationsToSync
     */
    public function __construct(
        public readonly string $action,
        public readonly ?int $knowhowId,
        public readonly ?int $sourceId,
        public readonly array $fieldChanges,
        public readonly bool $needsReembed,
        public readonly array $conceptsToAdd,
        public readonly array $relationsToSync,
    ) {}

    public function hasChanges(): bool
    {
        if ($this->action === 'create' || $this->fieldChanges !== [] || $this->conceptsToAdd !== []) {
            return true;
        }

        foreach ($this->relationsToSync as $rel) {
            if ($rel['disposition'] !== 'already_exists') {
                return true;
            }
        }

        return false;
    }

    /**
     * Compute a diff for a validated `type: knowhow` document.
     */
    public static function forKnowhow(OkfDocument $doc, string $actorType = 'human'): self
    {
        $knowhowId = $doc->knowhowId();
        $existing = $knowhowId !== null ? Knowhow::find($knowhowId) : null;

        $newTitle = $doc->resolvedTitle();
        $newBody = $doc->resolvedBody();
        $newCategory = $doc->resolvedCategory();
        $newTags = $doc->resolvedTags();
        $newConfidence = $doc->resolvedConfidence();
        $newStatus = $doc->resolvedStatus();
        $newStaleAfter = $doc->resolvedStaleAfter();

        if ($existing === null) {
            $fieldChanges = [
                'title' => ['before' => null, 'after' => $newTitle],
                'body' => ['before' => null, 'after' => $newBody],
                'category' => ['before' => null, 'after' => $newCategory],
                'tags' => ['before' => [], 'after' => $newTags],
                'confidence' => ['before' => null, 'after' => $newConfidence ?? 0.7],
                'status' => ['before' => null, 'after' => $newStatus ?? 'active'],
            ];

            if ($newStaleAfter !== null) {
                $fieldChanges['stale_after'] = ['before' => null, 'after' => $newStaleAfter];
            }

            $conceptsToAdd = self::computeConceptsToAdd($doc, null);
            $relationsToSync = self::computeRelationsToSync($doc, null, $actorType);

            return new self(
                action: 'create',
                knowhowId: null,
                sourceId: $doc->sourceId(),
                fieldChanges: $fieldChanges,
                needsReembed: true,
                conceptsToAdd: $conceptsToAdd,
                relationsToSync: $relationsToSync,
            );
        }

        $fieldChanges = [];

        if ($existing->title !== $newTitle) {
            $fieldChanges['title'] = ['before' => $existing->title, 'after' => $newTitle];
        }

        if (trim((string) $existing->body) !== $newBody) {
            $fieldChanges['body'] = ['before' => $existing->body, 'after' => $newBody];
        }

        if ($existing->category !== $newCategory) {
            $fieldChanges['category'] = ['before' => $existing->category, 'after' => $newCategory];
        }

        $existingTags = array_values(array_map('strval', $existing->tags ?? []));
        if (array_key_exists('tags', $doc->frontmatter) && $existingTags !== $newTags) {
            $fieldChanges['tags'] = ['before' => $existingTags, 'after' => $newTags];
        }

        if ($newConfidence !== null && round((float) $existing->confidence, 2) !== $newConfidence) {
            $fieldChanges['confidence'] = ['before' => round((float) $existing->confidence, 2), 'after' => $newConfidence];
        }

        if ($newStatus !== null && $existing->status !== $newStatus) {
            $fieldChanges['status'] = ['before' => $existing->status, 'after' => $newStatus];
        }

        if ($newStaleAfter !== null) {
            $currentEffective = app(KnowledgeQualityService::class)->effectiveStaleAfter($existing)->format('Y-m-d');
            if ($currentEffective !== $newStaleAfter) {
                $fieldChanges['stale_after'] = ['before' => $currentEffective, 'after' => $newStaleAfter];
            }
        }

        $needsReembed = isset($fieldChanges['title']) || isset($fieldChanges['body']);
        $conceptsToAdd = self::computeConceptsToAdd($doc, $existing);
        $relationsToSync = self::computeRelationsToSync($doc, $existing, $actorType);

        $hasAnyRelationWork = collect($relationsToSync)->contains(
            static fn (array $r): bool => $r['disposition'] !== 'already_exists'
        );

        $action = ($fieldChanges !== [] || $conceptsToAdd !== [] || $hasAnyRelationWork)
            ? 'update'
            : 'unchanged';

        return new self(
            action: $action,
            knowhowId: $existing->id,
            sourceId: (int) $existing->source_id,
            fieldChanges: $fieldChanges,
            needsReembed: $needsReembed,
            conceptsToAdd: $conceptsToAdd,
            relationsToSync: $relationsToSync,
        );
    }

    /**
     * @return list<array{name: string, kind: string, relation: string}>
     */
    private static function computeConceptsToAdd(OkfDocument $doc, ?Knowhow $existing): array
    {
        $rawConcepts = $doc->frontmatter['x-ctg-concepts'] ?? [];
        if (! is_array($rawConcepts) || $rawConcepts === []) {
            return [];
        }

        $existingPairs = [];
        if ($existing !== null) {
            $edges = GraphEdge::query()
                ->active()
                ->where(fn ($q) => $q
                    ->where(fn ($q) => $q->where('from_type', 'knowhow')->where('from_id', $existing->id)->where('to_type', 'concept'))
                    ->orWhere(fn ($q) => $q->where('from_type', 'concept')->where('to_type', 'knowhow')->where('to_id', $existing->id)))
                ->with(['from', 'to'])
                ->get();

            foreach ($edges as $edge) {
                $concept = $edge->from instanceof Concept ? $edge->from : ($edge->to instanceof Concept ? $edge->to : null);
                if ($concept !== null) {
                    $existingPairs[$edge->relation.':'.$concept->normalized_name] = true;
                }
            }
        }

        $toAdd = [];
        $seen = [];

        foreach ($rawConcepts as $item) {
            if (! is_array($item)) {
                continue;
            }

            $name = is_string($item['name'] ?? null) ? trim($item['name']) : '';
            if ($name === '') {
                continue;
            }

            $kind = is_string($item['kind'] ?? null) && in_array($item['kind'], Concept::KINDS, true)
                ? $item['kind']
                : 'concept';
            $relation = is_string($item['relation'] ?? null) && in_array($item['relation'], OkfValidator::ALLOWED_CONCEPT_RELATIONS, true)
                ? $item['relation']
                : 'mentions';

            $normalized = ConceptResolver::normalize($name);
            $key = $relation.':'.$normalized;

            if (isset($existingPairs[$key]) || isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $toAdd[] = ['name' => $name, 'kind' => $kind, 'relation' => $relation];
        }

        return $toAdd;
    }

    /**
     * @return list<array{
     *     relation: string,
     *     direction: string,
     *     target_id: int,
     *     target_title: string,
     *     weight: float,
     *     rationale: string,
     *     disposition: 'apply'|'needs_review'|'propose_relation'|'already_exists'
     * }>
     */
    private static function computeRelationsToSync(OkfDocument $doc, ?Knowhow $existing, string $actorType): array
    {
        $rawRelations = $doc->frontmatter['x-ctg-relations'] ?? [];
        if (! is_array($rawRelations) || $rawRelations === []) {
            return [];
        }

        $types = RelationType::query()->get()->keyBy('key');
        $autoConfidence = (float) config('ctg.auto_link_confidence', 0.80);
        $results = [];
        $seen = [];

        foreach ($rawRelations as $item) {
            if (! is_array($item)) {
                continue;
            }

            $relationKey = is_string($item['relation'] ?? null) ? trim($item['relation']) : '';
            $targetId = OkfDocument::parseTypedId($item['target'] ?? null, 'knowhow');
            if ($targetId === null && isset($item['target_id']) && is_int($item['target_id'])) {
                $targetId = $item['target_id'];
            }

            if ($relationKey === '' || $targetId === null) {
                continue;
            }

            $target = Knowhow::find($targetId);
            if ($target === null) {
                continue;
            }

            $type = $types->get($relationKey);
            $direction = is_string($item['direction'] ?? null) ? trim($item['direction']) : ($type && ! $type->directed ? 'undirected' : 'outgoing');
            if ($type !== null && ! $type->directed) {
                $direction = 'undirected';
            }

            $dedupeKey = "{$relationKey}:{$direction}:{$targetId}";
            if (isset($seen[$dedupeKey])) {
                continue;
            }
            $seen[$dedupeKey] = true;

            $weight = isset($item['weight']) && (is_int($item['weight']) || is_float($item['weight']))
                ? round((float) $item['weight'], 2)
                : ($actorType === 'human' ? 1.0 : 0.75);
            $rationale = is_string($item['rationale'] ?? null) ? trim($item['rationale']) : '';

            $alreadyExists = $existing !== null && self::activeEdgeExists($existing->id, $targetId, $relationKey, $direction, $type);

            if ($alreadyExists) {
                $disposition = 'already_exists';
            } elseif ($type === null) {
                $disposition = 'propose_relation';
            } elseif (! $type->isUsable() || in_array($relationKey, ['duplicate_of', 'contradicts'], true)) {
                $disposition = 'needs_review';
            } elseif ($actorType === 'agent' && $weight < $autoConfidence) {
                $disposition = 'needs_review';
            } else {
                $disposition = 'apply';
            }

            $results[] = [
                'relation' => $relationKey,
                'direction' => $direction,
                'target_id' => $targetId,
                'target_title' => (string) $target->title,
                'weight' => $weight,
                'rationale' => $rationale,
                'disposition' => $disposition,
            ];
        }

        return $results;
    }

    public static function activeEdgeExists(int $selfId, int $targetId, string $relationKey, string $direction, ?RelationType $type): bool
    {
        if ($type === null) {
            return false;
        }

        if (! $type->directed || $direction === 'undirected') {
            [$fromId, $toId] = $selfId <= $targetId ? [$selfId, $targetId] : [$targetId, $selfId];
        } elseif ($direction === 'incoming') {
            [$fromId, $toId] = [$targetId, $selfId];
        } else {
            [$fromId, $toId] = [$selfId, $targetId];
        }

        return GraphEdge::query()
            ->active()
            ->where('from_type', 'knowhow')
            ->where('from_id', $fromId)
            ->where('to_type', 'knowhow')
            ->where('to_id', $toId)
            ->where('relation', $relationKey)
            ->exists();
    }
}
