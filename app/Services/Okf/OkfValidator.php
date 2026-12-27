<?php

namespace App\Services\Okf;

use App\Models\Concept;
use App\Models\Knowhow;
use App\Models\RelationType;
use App\Models\Source;
use App\Services\ContextGraph\PolicyGate;
use Illuminate\Support\Carbon;

/**
 * Validates an OkfDocument against OKF v0.3 schema, DB referential integrity,
 * ctg_1 policies (P-002, P-003, P-007, D-0020), and optimistic concurrency (D-0039).
 */
class OkfValidator
{
    /** @var list<string> */
    public const ALLOWED_CONCEPT_RELATIONS = ['mentions', 'example_of', 'prerequisite_of'];

    /** @var list<string> */
    public const ALLOWED_DIRECTIONS = ['outgoing', 'incoming', 'undirected'];

    public function validate(OkfDocument $doc, bool $allowCreate = false, bool $force = false): OkfValidationResult
    {
        $errors = [];
        $warnings = [];
        $hasConflict = false;

        $expectedVersion = (string) config('ctg.okf.format_version', '0.3');
        if ($doc->okfVersion() !== $expectedVersion) {
            $errors[] = "okf バージョンは \"{$expectedVersion}\" である必要があります（現在: \"{$doc->okfVersion()}\"）。";
        }

        $type = $doc->type();
        if (! in_array($type, ['knowhow', 'source'], true)) {
            $errors[] = 'type は "knowhow" または "source" である必要があります。';

            return new OkfValidationResult($errors, $warnings, $hasConflict);
        }

        $this->validateStaleAfter($doc, $errors);

        if ($type === 'source') {
            $this->validateSourceDocument($doc, $errors, $warnings);

            return new OkfValidationResult($errors, $warnings, $hasConflict);
        }

        $this->validateKnowhowDocument($doc, $allowCreate, $force, $errors, $warnings, $hasConflict);

        return new OkfValidationResult($errors, $warnings, $hasConflict);
    }

    /**
     * @param  list<string>  $errors
     * @param  list<string>  $warnings
     */
    private function validateSourceDocument(OkfDocument $doc, array &$errors, array &$warnings): void
    {
        $idFromUri = OkfDocument::parseTypedId($doc->frontmatter['id'] ?? null, 'source');
        $xId = $doc->frontmatter['x-ctg-id'] ?? null;

        if ($idFromUri === null && ! is_int($xId)) {
            $errors[] = 'source 文書には id（ctg:source:{id}）または整数の x-ctg-id が必要です。';

            return;
        }

        if ($idFromUri !== null && is_int($xId) && $idFromUri !== $xId) {
            $errors[] = "id（{$idFromUri}）と x-ctg-id（{$xId}）が一致しません。";

            return;
        }

        $sourceId = $idFromUri ?? (int) $xId;
        if (! Source::whereKey($sourceId)->exists()) {
            $errors[] = "出典 #{$sourceId} が DB に存在しません。";
        }

        $knowhows = $doc->frontmatter['x-ctg-knowhows'] ?? [];
        if (is_array($knowhows)) {
            foreach ($knowhows as $idx => $item) {
                if (! is_array($item)) {
                    $errors[] = "x-ctg-knowhows[{$idx}] はマップである必要があります。";

                    continue;
                }

                $kid = OkfDocument::parseTypedId($item['id'] ?? null, 'knowhow');
                if ($kid === null) {
                    $errors[] = "x-ctg-knowhows[{$idx}].id の形式が不正です（ctg:knowhow:{id}）。";
                } elseif (! Knowhow::whereKey($kid)->exists()) {
                    $errors[] = "x-ctg-knowhows[{$idx}] が参照するノウハウ #{$kid} が DB に存在しません。";
                }
            }
        }

        $warnings[] = 'type: source は検証のみ対象です（DB への書き戻しは行いません）。';
    }

    /**
     * @param  list<string>  $errors
     * @param  list<string>  $warnings
     */
    private function validateKnowhowDocument(
        OkfDocument $doc,
        bool $allowCreate,
        bool $force,
        array &$errors,
        array &$warnings,
        bool &$hasConflict,
    ): void {
        $rawId = $doc->frontmatter['id'] ?? null;
        $idFromUri = $rawId !== null ? OkfDocument::parseTypedId($rawId, 'knowhow') : null;
        $rawXId = $doc->frontmatter['x-ctg-id'] ?? null;

        if ($rawId !== null && $idFromUri === null) {
            $errors[] = 'id は "ctg:knowhow:{整数}" の形式で指定してください。';
        }

        if ($rawXId !== null && (! is_int($rawXId) || $rawXId < 1)) {
            $errors[] = 'x-ctg-id は正の整数で指定してください。';
        }

        if ($idFromUri !== null && is_int($rawXId) && $idFromUri !== $rawXId) {
            $errors[] = "id（ctg:knowhow:{$idFromUri}）と x-ctg-id（{$rawXId}）が一致しません。";
        }

        $knowhowId = $doc->knowhowId();
        $existing = null;

        if ($knowhowId !== null) {
            $existing = Knowhow::find($knowhowId);
            if ($existing === null) {
                $errors[] = "ノウハウ #{$knowhowId} が DB に存在しません（新規作成する場合は id と x-ctg-id を外して --allow-create を指定してください）。";
            } elseif ($existing->status === 'merged') {
                $errors[] = "ノウハウ #{$knowhowId} はすでに統合済み（merged）のため更新できません。";
            }
        } elseif (! $allowCreate) {
            $errors[] = 'id / x-ctg-id が未指定のため新規作成となります。新規ノウハウを作成するには --allow-create を指定してください。';
        }

        $title = $doc->resolvedTitle();
        if ($title === '') {
            $errors[] = 'title（または Markdown の # 見出し）が空です。';
        } elseif (mb_strlen($title) > 200) {
            $errors[] = 'title は 200 字以内にしてください。';
        }

        if ($doc->resolvedBody() === '') {
            $errors[] = 'Markdown 本文（ノウハウの内容）が空です。';
        }

        $category = $doc->resolvedCategory();
        if ($category === '') {
            $errors[] = 'category は必須です。';
        } elseif (mb_strlen($category) > 64) {
            $errors[] = 'category は 64 字以内にしてください。';
        }

        if (array_key_exists('tags', $doc->frontmatter) && ! is_array($doc->frontmatter['tags'])) {
            $errors[] = 'tags は文字列の配列である必要があります。';
        }

        if (array_key_exists('x-ctg-confidence', $doc->frontmatter)) {
            $conf = $doc->frontmatter['x-ctg-confidence'];
            if ((! is_int($conf) && ! is_float($conf)) || $conf < 0.0 || $conf > 1.0) {
                $errors[] = 'x-ctg-confidence は 0.0〜1.0 の数値で指定してください。';
            }
        }

        if (array_key_exists('x-ctg-status', $doc->frontmatter)) {
            $status = $doc->frontmatter['x-ctg-status'];
            if (! is_string($status) || ! in_array($status, Knowhow::STATUSES, true)) {
                $errors[] = 'x-ctg-status は '.implode(', ', Knowhow::STATUSES).' のいずれかにしてください。';
            } elseif ($status === 'merged' && ($existing === null || $existing->status !== 'merged')) {
                $errors[] = 'x-ctg-status を OKF から直接 "merged" に変更することはできません（統合は /review から行います）。';
            }
        }

        $this->validateSources($doc, $existing, $errors);
        $this->validateConcurrency($doc, $existing, $force, $errors, $hasConflict);
        $this->validateReadOnlyAttributes($doc, $existing, $warnings);
        $this->validateConcepts($doc, $errors);
        $this->validateRelations($doc, $existing?->id, $errors, $warnings);
    }

    /**
     * @param  list<string>  $errors
     */
    private function validateStaleAfter(OkfDocument $doc, array &$errors): void
    {
        if (! array_key_exists('stale_after', $doc->frontmatter) || $doc->frontmatter['stale_after'] === null) {
            return;
        }

        $raw = $doc->frontmatter['stale_after'];
        if (is_int($raw)) {
            return;
        }

        if (! is_string($raw) || preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($raw)) !== 1) {
            $errors[] = 'stale_after は YYYY-MM-DD 形式で指定してください。';

            return;
        }

        $trimmed = trim($raw);
        $parsed = Carbon::createFromFormat('!Y-m-d', $trimmed);
        if ($parsed === false || $parsed->format('Y-m-d') !== $trimmed) {
            $errors[] = 'stale_after に存在しない日付が指定されています。';
        }
    }

    /**
     * @param  list<string>  $errors
     */
    private function validateSources(OkfDocument $doc, ?Knowhow $existing, array &$errors): void
    {
        $sourceId = $doc->sourceId();

        if ($existing === null) {
            if ($sourceId === null) {
                $errors[] = '新規作成時は既存の出典（x-ctg-source-id または sources[0].id = ctg:source:{id}）を指定してください。';
            } elseif (! Source::whereKey($sourceId)->exists()) {
                $errors[] = "参照先の出典 #{$sourceId} が DB に存在しません。";
            }
        } elseif ($sourceId !== null) {
            if (! Source::whereKey($sourceId)->exists()) {
                $errors[] = "参照先の出典 #{$sourceId} が DB に存在しません。";
            } elseif ($sourceId !== (int) $existing->source_id) {
                $errors[] = "既存ノウハウの出典は変更できません（DB: #{$existing->source_id}, OKF: #{$sourceId}）。";
            }
        }

        $sources = $doc->frontmatter['sources'] ?? null;
        if ($sources !== null && ! is_array($sources)) {
            $errors[] = 'sources は配列である必要があります。';

            return;
        }

        $maxQuote = (int) config('ctg.quote_max_chars', 100);
        foreach ($sources ?? [] as $sIdx => $src) {
            if (! is_array($src)) {
                $errors[] = "sources[{$sIdx}] はマップである必要があります。";

                continue;
            }

            foreach ($src['evidence'] ?? [] as $eIdx => $ev) {
                if (! is_array($ev)) {
                    $errors[] = "sources[{$sIdx}].evidence[{$eIdx}] はマップである必要があります。";

                    continue;
                }

                $quote = (string) ($ev['quote'] ?? '');
                if (mb_strlen($quote) > $maxQuote) {
                    $errors[] = "sources[{$sIdx}].evidence[{$eIdx}].quote は {$maxQuote} 字以内にしてください（P-007）。";
                }
            }
        }
    }

    /**
     * @param  list<string>  $errors
     */
    private function validateConcurrency(
        OkfDocument $doc,
        ?Knowhow $existing,
        bool $force,
        array &$errors,
        bool &$hasConflict,
    ): void {
        if ($existing === null || $existing->updated_at === null) {
            return;
        }

        if (! array_key_exists('updated_at', $doc->frontmatter) || $doc->frontmatter['updated_at'] === null) {
            return;
        }

        $fileUpdatedAt = $doc->parsedUpdatedAt();
        if ($fileUpdatedAt === null) {
            $errors[] = 'updated_at の日時形式が不正です。';

            return;
        }

        $dbUpdatedAt = $existing->updated_at->copy()->utc()->startOfSecond();
        if ($fileUpdatedAt->lt($dbUpdatedAt)) {
            $hasConflict = true;
            if (! $force) {
                $errors[] = sprintf(
                    '競合を検知しました: OKF の updated_at（%s）が DB の updated_at（%s）より古いです。再 Export してマージするか --force を指定してください。',
                    $fileUpdatedAt->toIso8601String(),
                    $dbUpdatedAt->toIso8601String(),
                );
            }
        }
    }

    /**
     * Warn only when read-only attributes appear to be intentionally altered.
     *
     * @param  list<string>  $warnings
     */
    private function validateReadOnlyAttributes(OkfDocument $doc, ?Knowhow $existing, array &$warnings): void
    {
        if (array_key_exists('verified', $doc->frontmatter) && $doc->frontmatter['verified'] === true) {
            $dbVerified = $existing !== null && $this->isKnowhowVerifiedInDb($existing);
            if (! $dbVerified) {
                $warnings[] = 'verified は DB の人間裁定から自動算出される読み取り専用属性のため、OKF からの true 指定は無視されます。';
            }
        }
    }

    private function isKnowhowVerifiedInDb(Knowhow $knowhow): bool
    {
        return $knowhow->isVerified();
    }

    /**
     * @param  list<string>  $errors
     */
    private function validateConcepts(OkfDocument $doc, array &$errors): void
    {
        $concepts = $doc->frontmatter['x-ctg-concepts'] ?? null;
        if ($concepts === null) {
            return;
        }

        if (! is_array($concepts)) {
            $errors[] = 'x-ctg-concepts は配列である必要があります。';

            return;
        }

        foreach ($concepts as $idx => $concept) {
            if (! is_array($concept)) {
                $errors[] = "x-ctg-concepts[{$idx}] はマップである必要があります。";

                continue;
            }

            $name = is_string($concept['name'] ?? null) ? trim($concept['name']) : '';
            if ($name === '') {
                $errors[] = "x-ctg-concepts[{$idx}].name は必須です。";
            }

            if (isset($concept['kind']) && (! is_string($concept['kind']) || ! in_array($concept['kind'], Concept::KINDS, true))) {
                $errors[] = "x-ctg-concepts[{$idx}].kind は ".implode(', ', Concept::KINDS).' のいずれかにしてください。';
            }

            if (isset($concept['relation']) && (! is_string($concept['relation']) || ! in_array($concept['relation'], self::ALLOWED_CONCEPT_RELATIONS, true))) {
                $errors[] = "x-ctg-concepts[{$idx}].relation は ".implode(', ', self::ALLOWED_CONCEPT_RELATIONS).' のいずれかにしてください。';
            }
        }
    }

    /**
     * @param  list<string>  $errors
     * @param  list<string>  $warnings
     */
    private function validateRelations(OkfDocument $doc, ?int $selfId, array &$errors, array &$warnings): void
    {
        $relations = $doc->frontmatter['x-ctg-relations'] ?? null;
        if ($relations === null) {
            return;
        }

        if (! is_array($relations)) {
            $errors[] = 'x-ctg-relations は配列である必要があります。';

            return;
        }

        $knownTypes = RelationType::query()->get()->keyBy('key');

        foreach ($relations as $idx => $rel) {
            if (! is_array($rel)) {
                $errors[] = "x-ctg-relations[{$idx}] はマップである必要があります。";

                continue;
            }

            $relationKey = is_string($rel['relation'] ?? null) ? trim($rel['relation']) : '';
            if ($relationKey === '') {
                $errors[] = "x-ctg-relations[{$idx}].relation は必須です。";

                continue;
            }

            if (in_array($relationKey, PolicyGate::NOT_FOR_KNOWHOW_PAIRS, true)) {
                $errors[] = "x-ctg-relations[{$idx}].relation「{$relationKey}」はノウハウ間の関係には使えません（D-0020）。";

                continue;
            }

            $targetId = OkfDocument::parseTypedId($rel['target'] ?? null, 'knowhow');
            if ($targetId === null && isset($rel['target_id']) && is_int($rel['target_id'])) {
                $targetId = $rel['target_id'];
            }

            if (isset($rel['direction']) && (! is_string($rel['direction']) || ! in_array($rel['direction'], self::ALLOWED_DIRECTIONS, true))) {
                $errors[] = "x-ctg-relations[{$idx}].direction は outgoing / incoming / undirected のいずれかにしてください。";
            }

            if (isset($rel['weight'])) {
                $w = $rel['weight'];
                if ((! is_int($w) && ! is_float($w)) || $w < 0.0 || $w > 1.0) {
                    $errors[] = "x-ctg-relations[{$idx}].weight は 0.0〜1.0 の数値で指定してください。";
                }
            }

            $type = $knownTypes->get($relationKey);
            $direction = is_string($rel['direction'] ?? null)
                ? trim($rel['direction'])
                : ($type !== null && ! $type->directed ? 'undirected' : 'outgoing');

            $alreadyExists = $selfId !== null
                && $targetId !== null
                && OkfDiff::activeEdgeExists($selfId, $targetId, $relationKey, $direction, $type);

            if ($targetId === null) {
                $errors[] = "x-ctg-relations[{$idx}].target は \"ctg:knowhow:{整数}\" 形式で指定してください。";
            } elseif ($selfId !== null && $targetId === $selfId) {
                $errors[] = "x-ctg-relations[{$idx}].target に自分自身（#{$selfId}）は指定できません。";
            } else {
                $target = Knowhow::find($targetId);
                if ($target === null) {
                    $errors[] = "x-ctg-relations[{$idx}].target が参照するノウハウ #{$targetId} が DB に存在しません。";
                } elseif (! $alreadyExists && $target->status !== 'active') {
                    $errors[] = "x-ctg-relations[{$idx}].target のノウハウ #{$targetId} は active ではありません（現在: {$target->status}）。";
                }
            }

            if ($alreadyExists) {
                continue;
            }

            if ($type === null) {
                $warnings[] = "未知の関係語彙「{$relationKey}」は proposed として登録され、エッジは作成されません。";
            } elseif (! $type->isUsable()) {
                $warnings[] = "関係語彙「{$relationKey}」は {$type->status} のため、エッジは作成されずレビュー待ちになります。";
            } elseif (in_array($relationKey, ['duplicate_of', 'contradicts'], true)) {
                $warnings[] = "関係「{$relationKey}」はポリシー（P-002/P-003）により自動適用されず、レビュー待ちになります。";
            }
        }
    }
}
