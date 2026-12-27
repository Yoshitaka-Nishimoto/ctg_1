<?php

namespace App\Services\Okf;

use App\Models\Knowhow;
use App\Models\RelationType;
use App\Models\Source;
use App\Services\ContextGraph\ConceptResolver;
use App\Services\ContextGraph\DecisionRecorder;
use App\Services\ContextGraph\EdgeWriter;
use App\Services\ContextGraph\Embedder;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * Validates, diffs, and imports OKF v0.3 documents into PostgreSQL (contextGraph.md §4.9, D-0039).
 *
 * PostgreSQL remains the single source of truth:
 * - Only `type: knowhow` is written (`type: source` is validation-only).
 * - Read-only attributes (`verified`, `x-ctg-decisions`, `x-ctg-assessments`) are never overwritten.
 * - Dangerous relations (`duplicate_of`, `contradicts`) and low-confidence agent relations go to `/review`.
 * - Embeddings are regenerated only when `title` or `body` changes (or on creation).
 * - Every write is recorded in `decision_traces` via `DecisionRecorder`.
 */
class OkfImporter
{
    public const MIN_REASON_CHARS = 10;

    /** @var list<string> */
    public const ALLOWED_ACTORS = ['human', 'agent'];

    public function __construct(
        private readonly OkfParser $parser,
        private readonly OkfValidator $validator,
        private readonly DecisionRecorder $recorder,
        private readonly EdgeWriter $edges,
        private readonly ConceptResolver $concepts,
        private readonly Embedder $embedder,
    ) {}

    /**
     * Discover `.okf.md` files from a single file path or recursively under a directory.
     *
     * @return list<string>
     */
    public function discoverFiles(string $path): array
    {
        if (File::isFile($path)) {
            return [$path];
        }

        if (! File::isDirectory($path)) {
            throw new DomainException("パスが見つかりません: {$path}");
        }

        $files = [];
        foreach (File::allFiles($path) as $file) {
            if (str_ends_with($file->getFilename(), '.okf.md')) {
                $files[] = $file->getPathname();
            }
        }

        sort($files);

        return $files;
    }

    /**
     * Parse, validate, and compute a diff without modifying the database.
     */
    public function inspectFile(
        string $path,
        string $actorType = 'human',
        bool $allowCreate = false,
        bool $force = false,
    ): OkfImportResult {
        try {
            $doc = $this->parser->parseFile($path);
        } catch (InvalidArgumentException $e) {
            return $this->invalidParseResult($path, $e->getMessage());
        }

        return $this->inspectDocument($doc, $actorType, $allowCreate, $force);
    }

    /**
     * Parse, validate, and compute a diff from raw Markdown without modifying the database.
     */
    public function inspectString(
        string $markdown,
        string $actorType = 'human',
        bool $allowCreate = false,
        bool $force = false,
        ?string $sourcePath = null,
    ): OkfImportResult {
        $this->assertValidActorType($actorType);

        try {
            $doc = $this->parser->parseString($markdown, $sourcePath);
        } catch (InvalidArgumentException $e) {
            return $this->invalidParseResult($sourcePath, $e->getMessage());
        }

        return $this->inspectDocument($doc, $actorType, $allowCreate, $force);
    }

    /**
     * Validate and apply an OKF file to PostgreSQL.
     */
    public function importFile(
        string $path,
        string $reason,
        string $actorType = 'human',
        ?string $actorId = null,
        bool $allowCreate = false,
        bool $force = false,
    ): OkfImportResult {
        $this->assertValidActorType($actorType);
        $reason = $this->assertValidReason($reason);

        try {
            $doc = $this->parser->parseFile($path);
        } catch (InvalidArgumentException $e) {
            return $this->invalidParseResult($path, $e->getMessage());
        }

        return $this->importDocument($doc, $reason, $actorType, $actorId, $allowCreate, $force);
    }

    /**
     * Validate and apply raw OKF Markdown to PostgreSQL.
     */
    public function importString(
        string $markdown,
        string $reason,
        string $actorType = 'human',
        ?string $actorId = null,
        bool $allowCreate = false,
        bool $force = false,
        ?string $sourcePath = null,
    ): OkfImportResult {
        $this->assertValidActorType($actorType);
        $reason = $this->assertValidReason($reason);

        try {
            $doc = $this->parser->parseString($markdown, $sourcePath);
        } catch (InvalidArgumentException $e) {
            return $this->invalidParseResult($sourcePath, $e->getMessage());
        }

        return $this->importDocument($doc, $reason, $actorType, $actorId, $allowCreate, $force);
    }

    private function inspectDocument(
        OkfDocument $doc,
        string $actorType,
        bool $allowCreate,
        bool $force,
    ): OkfImportResult {
        $validation = $this->validator->validate($doc, $allowCreate, $force);

        if (! $validation->isValid()) {
            return new OkfImportResult(
                status: 'invalid',
                path: $doc->sourcePath,
                document: $doc,
                validation: $validation,
            );
        }

        if ($doc->type() === 'source') {
            return new OkfImportResult(
                status: 'readonly',
                path: $doc->sourcePath,
                document: $doc,
                validation: $validation,
            );
        }

        $diff = OkfDiff::forKnowhow($doc, $actorType);

        return new OkfImportResult(
            status: $diff->hasChanges() ? 'preview' : 'unchanged',
            path: $doc->sourcePath,
            document: $doc,
            validation: $validation,
            diff: $diff,
            knowhow: $diff->knowhowId !== null ? Knowhow::find($diff->knowhowId) : null,
        );
    }

    private function importDocument(
        OkfDocument $doc,
        string $reason,
        string $actorType,
        ?string $actorId,
        bool $allowCreate,
        bool $force,
    ): OkfImportResult {
        $inspection = $this->inspectDocument($doc, $actorType, $allowCreate, $force);

        if (! $inspection->isValid() || $inspection->status === 'readonly' || $inspection->status === 'unchanged') {
            return $inspection;
        }

        /** @var OkfDiff $diff */
        $diff = $inspection->diff;
        $resolvedActorId = $actorId !== null && trim($actorId) !== ''
            ? trim($actorId)
            : ($actorType === 'agent' ? 'okf-agent' : 'cli');

        [$knowhow, $traces, $verificationReset] = DB::transaction(function () use ($doc, $diff, $reason, $actorType, $resolvedActorId, $force): array {
            $traces = [];
            $verificationReset = false;
            $previousVerifiedAt = null;

            if ($diff->action === 'create') {
                $knowhow = Knowhow::create([
                    'source_id' => $diff->sourceId,
                    'title' => $doc->resolvedTitle(),
                    'body' => $doc->resolvedBody(),
                    'category' => $doc->resolvedCategory(),
                    'tags' => $doc->resolvedTags(),
                    'evidence' => [],
                    'confidence' => $doc->resolvedConfidence() ?? 0.7,
                    'status' => $doc->resolvedStatus() ?? 'active',
                    'stale_after' => $doc->resolvedStaleAfter(),
                ]);
            } else {
                $knowhow = Knowhow::query()->whereKey($diff->knowhowId)->lockForUpdate()->firstOrFail();

                $updates = [];
                foreach ($diff->fieldChanges as $field => $change) {
                    $updates[$field] = $change['after'];
                }

                // D-0040: Agent edits to title or body clear human verification so a human re-verifies.
                if ($actorType === 'agent' && (isset($diff->fieldChanges['title']) || isset($diff->fieldChanges['body'])) && $knowhow->isVerified()) {
                    $previousVerifiedAt = $knowhow->verified_at?->copy()->utc()->toIso8601String();
                    $updates['verified_at'] = null;
                    $updates['verified_by'] = null;
                    $verificationReset = true;
                }

                if ($updates !== []) {
                    $knowhow->update($updates);
                }
            }

            $before = [];
            $after = [];
            foreach ($diff->fieldChanges as $field => $change) {
                $before[$field] = $change['before'];
                $after[$field] = $change['after'];
            }

            $importTrace = $this->recorder->record(
                action: 'okf.import',
                actorType: $actorType,
                actorId: $resolvedActorId,
                subject: $knowhow,
                rationale: $reason,
                outcome: 'applied',
                inputs: [
                    'file' => $doc->sourcePath,
                    'content_hash' => $doc->contentHash,
                    'mode' => $diff->action,
                    'changed_fields' => array_keys($diff->fieldChanges),
                    'before' => $before,
                    'after' => $after,
                    'force' => $force,
                    'verification_reset' => $verificationReset,
                    'previous_verified_at' => $previousVerifiedAt,
                ],
                isPrecedent: false,
            );
            $traces[] = $importTrace;

            if ($diff->action === 'create' && $diff->sourceId !== null) {
                $source = Source::findOrFail($diff->sourceId);
                $this->edges->write($knowhow, $source, 'extracted_from', $importTrace, 1.0);
            }

            foreach ($diff->conceptsToAdd as $conceptData) {
                $concept = $this->concepts->resolve([
                    'name' => $conceptData['name'],
                    'kind' => $conceptData['kind'],
                ], $importTrace);

                if ($conceptData['relation'] === 'prerequisite_of') {
                    $this->edges->write($concept, $knowhow, 'prerequisite_of', $importTrace, 1.0);
                } else {
                    $this->edges->write($knowhow, $concept, $conceptData['relation'], $importTrace, 1.0);
                }
            }

            foreach ($diff->relationsToSync as $rel) {
                if ($rel['disposition'] === 'already_exists') {
                    continue;
                }

                $target = Knowhow::findOrFail($rel['target_id']);
                $relRationale = $rel['rationale'] !== '' ? $rel['rationale'] : $reason;

                if ($rel['disposition'] === 'propose_relation') {
                    $proposeTrace = $this->recorder->record(
                        action: 'relation.propose',
                        actorType: $actorType === 'human' ? 'system' : 'agent',
                        actorId: $resolvedActorId,
                        subject: $knowhow,
                        rationale: "OKF Import で未知の関係語彙「{$rel['relation']}」が指定されたため提案として登録した。理由: {$relRationale}",
                        outcome: 'needs_review',
                        inputs: [
                            'file' => $doc->sourcePath,
                            'content_hash' => $doc->contentHash,
                            'candidate_id' => $target->id,
                            'relation' => $rel['relation'],
                            'direction' => $rel['direction'],
                            'weight' => $rel['weight'],
                            'requested_by_actor' => $actorType,
                            'requested_by_id' => $resolvedActorId,
                        ],
                        confidence: $rel['weight'],
                        isPrecedent: false,
                    );
                    $traces[] = $proposeTrace;

                    RelationType::firstOrCreate(
                        ['key' => $rel['relation']],
                        [
                            'label_ja' => $rel['relation'],
                            'directed' => $rel['direction'] !== 'undirected',
                            'status' => 'proposed',
                            'proposed_by_trace_id' => $proposeTrace->id,
                            'usage_count' => 0,
                        ],
                    );

                    continue;
                }

                if ($rel['disposition'] === 'needs_review') {
                    $policyIds = match ($rel['relation']) {
                        'duplicate_of' => ['P-002'],
                        'contradicts' => ['P-003'],
                        default => ['P-004'],
                    };

                    // Use non-human actor_type on pending review traces so ReviewService::pending() picks them up.
                    $reviewTrace = $this->recorder->record(
                        action: 'okf.import_relation',
                        actorType: $actorType === 'human' ? 'system' : 'agent',
                        actorId: $resolvedActorId,
                        subject: $knowhow,
                        rationale: "OKF Import で関係「{$rel['relation']}」が指定されたが、ポリシーに従いレビュー待ちにした。理由: {$relRationale}",
                        outcome: 'needs_review',
                        inputs: [
                            'file' => $doc->sourcePath,
                            'content_hash' => $doc->contentHash,
                            'candidate_id' => $target->id,
                            'relation' => $rel['relation'],
                            'direction' => $rel['direction'],
                            'weight' => $rel['weight'],
                            'requested_by_actor' => $actorType,
                            'requested_by_id' => $resolvedActorId,
                        ],
                        policyIds: $policyIds,
                        confidence: $rel['weight'],
                        isPrecedent: false,
                    );
                    $traces[] = $reviewTrace;

                    continue;
                }

                $relTrace = $this->recorder->record(
                    action: 'okf.import_relation',
                    actorType: $actorType,
                    actorId: $resolvedActorId,
                    subject: $knowhow,
                    rationale: $relRationale,
                    outcome: 'applied',
                    inputs: [
                        'file' => $doc->sourcePath,
                        'content_hash' => $doc->contentHash,
                        'candidate_id' => $target->id,
                        'relation' => $rel['relation'],
                        'direction' => $rel['direction'],
                        'weight' => $rel['weight'],
                    ],
                    policyIds: $actorType === 'agent' ? ['P-004'] : [],
                    confidence: $rel['weight'],
                    isPrecedent: $actorType === 'human',
                    embeddingText: $knowhow->title.' / '.$target->title,
                );
                $traces[] = $relTrace;

                [$from, $to] = $rel['direction'] === 'incoming' ? [$target, $knowhow] : [$knowhow, $target];
                $this->edges->write($from, $to, $rel['relation'], $relTrace, $rel['weight']);
            }

            return [$knowhow->fresh(), $traces, $verificationReset];
        });

        $reembedded = false;
        $extraWarnings = [];

        if ($verificationReset) {
            $extraWarnings[] = 'AI Agent がタイトルまたは本文を更新したため、verified_at を未検証にリセットしました（人間の再検証が必要です）。';
        }

        if ($diff->needsReembed) {
            try {
                $vector = $this->embedder->embed($knowhow->embeddingText());
                $knowhow->timestamps = false;
                $knowhow->forceFill(['embedding' => $vector])->saveQuietly();
                $reembedded = true;
            } catch (Throwable $e) {
                Log::warning('OKF import re-embedding failed; stored without embedding.', [
                    'knowhow_id' => $knowhow->id,
                    'error' => $e->getMessage(),
                ]);
                $knowhow->timestamps = false;
                $knowhow->forceFill(['embedding' => null])->saveQuietly();
                $extraWarnings[] = 'Embedding の再生成に失敗したため、embedding=null で保存しました（`ctg:reembed --table=knowhows --missing` で補完できます）。';
            }
        }

        return new OkfImportResult(
            status: 'applied',
            path: $doc->sourcePath,
            document: $doc,
            validation: $inspection->validation,
            diff: $diff,
            knowhow: $knowhow->fresh(),
            traces: $traces,
            reembedded: $reembedded,
            warnings: $extraWarnings,
        );
    }

    private function assertValidActorType(string $actorType): void
    {
        if (! in_array($actorType, self::ALLOWED_ACTORS, true)) {
            throw new DomainException('actor は human または agent を指定してください。');
        }
    }

    private function assertValidReason(string $reason): string
    {
        $trimmed = trim($reason);
        if (mb_strlen($trimmed) < self::MIN_REASON_CHARS) {
            throw new DomainException('変更理由は '.self::MIN_REASON_CHARS.' 字以上で入力してください。');
        }

        return $trimmed;
    }

    private function invalidParseResult(?string $path, string $message): OkfImportResult
    {
        return new OkfImportResult(
            status: 'invalid',
            path: $path,
            document: null,
            validation: new OkfValidationResult(errors: [$message]),
        );
    }
}
