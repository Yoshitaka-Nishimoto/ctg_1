<?php

namespace App\Services\Okf;

use App\Models\Assessment;
use App\Models\AssessmentOutcome;
use App\Models\Concept;
use App\Models\DecisionTrace;
use App\Models\GraphEdge;
use App\Models\Knowhow;
use App\Models\Source;
use App\Support\Display;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * Exports ctg_1 context graph data into OKF (Open Knowledge Format v0.3) files (D-0038).
 *
 * PostgreSQL remains the single source of truth; this service is a read-only
 * projection that writes Markdown + YAML frontmatter files for humans and
 * external AI agents (Claude Code, Codex, etc.).
 */
class OkfExporter
{
    public function __construct(
        private readonly YamlFrontmatter $yaml,
        private readonly KnowledgeQualityService $quality,
    ) {}

    public function baseDirectory(?string $baseDir = null): string
    {
        $path = $baseDir !== null && trim($baseDir) !== ''
            ? $baseDir
            : (string) config('ctg.okf.export_path', storage_path('app/private/okf'));

        return rtrim($path, '/\\');
    }

    public function relativePathForSource(Source $source): string
    {
        return sprintf('sources/source-%d.okf.md', $source->id);
    }

    public function relativePathForKnowhow(Knowhow $knowhow): string
    {
        return sprintf('knowhows/knowhow-%d.okf.md', $knowhow->id);
    }

    public function filenameForSource(Source $source): string
    {
        return sprintf('source-%d.okf.md', $source->id);
    }

    public function filenameForKnowhow(Knowhow $knowhow): string
    {
        return sprintf('knowhow-%d.okf.md', $knowhow->id);
    }

    /**
     * Format a single Knowhow as an OKF v0.3 Markdown document with YAML frontmatter.
     */
    public function formatKnowhow(Knowhow $knowhow): string
    {
        $knowhow->loadMissing('source', 'mergedInto');
        $source = $knowhow->source;

        $edges = $this->activeEdgesForKnowhow($knowhow);
        $traces = $this->tracesForKnowhow($knowhow);
        $assessments = $this->assessmentsForKnowhow($traces);

        $hasContradiction = $edges->contains(static fn (GraphEdge $e): bool => $e->relation === 'contradicts');
        $quality = $this->quality->assess($knowhow, $hasContradiction);
        $updatedAt = $knowhow->updated_at ?? $knowhow->created_at ?? now();

        $relations = $this->buildKnowhowRelations($knowhow, $edges);
        $concepts = $this->buildKnowhowConcepts($knowhow, $edges);
        $evidenceEntries = $this->buildEvidenceEntries($knowhow);

        $frontmatter = [
            'okf' => (string) config('ctg.okf.format_version', '0.3'),
            'id' => "ctg:knowhow:{$knowhow->id}",
            'type' => 'knowhow',
            'title' => (string) $knowhow->title,
            'category' => (string) $knowhow->category,
            'tags' => array_values(array_map('strval', $knowhow->tags ?? [])),
            'sources' => $source ? [$this->buildKnowhowSourceRef($source, $evidenceEntries)] : [],
            'verified' => $quality['verified'],
        ];

        if ($quality['verified_at'] !== null) {
            $frontmatter['verified_at'] = $quality['verified_at']->copy()->utc()->toIso8601String();
        }

        $frontmatter['stale_after'] = $quality['effective_stale_after'];
        $frontmatter['updated_at'] = $updatedAt->copy()->utc()->toIso8601String();
        $frontmatter['x-ctg-id'] = $knowhow->id;
        $frontmatter['x-ctg-source-id'] = $knowhow->source_id;
        $frontmatter['x-ctg-status'] = (string) $knowhow->status;

        if ($knowhow->merged_into_id !== null) {
            $frontmatter['x-ctg-merged-into'] = "ctg:knowhow:{$knowhow->merged_into_id}";
        }

        $frontmatter['x-ctg-confidence'] = round((float) $knowhow->confidence, 2);
        $frontmatter['x-ctg-quality'] = [
            'freshness' => $quality['freshness'],
            'issues' => $quality['issues'],
        ];

        if ($concepts !== []) {
            $frontmatter['x-ctg-concepts'] = $concepts;
        }

        if ($relations !== []) {
            $frontmatter['x-ctg-relations'] = $relations;
        }

        $decisionEntries = $this->formatDecisionEntries($traces);
        if ($decisionEntries !== []) {
            $frontmatter['x-ctg-decisions'] = $decisionEntries;
        }

        $assessmentEntries = $this->formatAssessmentEntries($assessments);
        if ($assessmentEntries !== []) {
            $frontmatter['x-ctg-assessments'] = $assessmentEntries;
        }

        $body = $this->buildKnowhowBody($knowhow, $evidenceEntries, $relations, $concepts, $traces);

        return $this->yaml->render($frontmatter, $body);
    }

    /**
     * Format a single Source as an OKF v0.3 Markdown document with YAML frontmatter.
     */
    public function formatSource(Source $source, bool $includeNonActiveKnowhows = false): string
    {
        $source->loadMissing('currentSummary');

        $knowhows = $this->knowhowsForSource($source, $includeNonActiveKnowhows);
        $assessments = $this->latestDoneSourceAssessments($source);
        $traces = $this->tracesForSource($source);

        [$verified, $verifiedAt] = $this->verificationForSource($knowhows);
        $updatedAt = $source->updated_at ?? $source->created_at ?? now();

        $sourceRef = array_filter([
            'url' => (string) $source->url,
            'kind' => (string) $source->kind,
            'channel' => $source->channel ?: null,
            'video_id' => $source->video_id ?: null,
            'published_at' => $source->published_at?->copy()->utc()->toIso8601String(),
        ], static fn (mixed $v): bool => $v !== null && $v !== '');

        $frontmatter = [
            'okf' => (string) config('ctg.okf.format_version', '0.3'),
            'id' => "ctg:source:{$source->id}",
            'type' => 'source',
            'title' => $source->label(),
            'sources' => [$sourceRef],
            'verified' => $verified,
        ];

        if ($verifiedAt !== null) {
            $frontmatter['verified_at'] = $verifiedAt->copy()->utc()->toIso8601String();
        }

        $frontmatter['stale_after'] = $this->staleAfterForSource($knowhows, $updatedAt);
        $frontmatter['updated_at'] = $updatedAt->copy()->utc()->toIso8601String();
        $frontmatter['x-ctg-id'] = $source->id;
        $frontmatter['x-ctg-kind'] = (string) $source->kind;
        $frontmatter['x-ctg-status'] = (string) $source->status;

        if (filled($source->language)) {
            $frontmatter['x-ctg-language'] = (string) $source->language;
        }

        if (filled($source->transcript_kind)) {
            $frontmatter['x-ctg-transcript-kind'] = (string) $source->transcript_kind;
        }

        if ($summary = $source->currentSummary) {
            $frontmatter['x-ctg-summary'] = [
                'version' => (int) $summary->version,
                'model' => (string) $summary->model,
                'prompt_version' => (string) $summary->prompt_version,
                'tldr' => (string) $summary->tldr,
            ];
        }

        $frontmatter['x-ctg-knowhows'] = $knowhows->map(fn (Knowhow $k): array => [
            'id' => "ctg:knowhow:{$k->id}",
            'file' => '../'.$this->relativePathForKnowhow($k),
            'title' => (string) $k->title,
            'category' => (string) $k->category,
            'status' => (string) $k->status,
            'confidence' => round((float) $k->confidence, 2),
        ])->values()->all();

        $assessmentEntries = $this->formatAssessmentEntries($assessments);
        if ($assessmentEntries !== []) {
            $frontmatter['x-ctg-assessments'] = $assessmentEntries;
        }

        $decisionEntries = $this->formatDecisionEntries($traces);
        if ($decisionEntries !== []) {
            $frontmatter['x-ctg-decisions'] = $decisionEntries;
        }

        $body = $this->buildSourceBody($source, $knowhows, $assessments);

        return $this->yaml->render($frontmatter, $body);
    }

    /**
     * Write a single Knowhow OKF file to disk and return its absolute path.
     */
    public function exportKnowhow(Knowhow $knowhow, ?string $baseDir = null): string
    {
        $path = $this->baseDirectory($baseDir).DIRECTORY_SEPARATOR.$this->relativePathForKnowhow($knowhow);
        $this->writeFile($path, $this->formatKnowhow($knowhow));

        return $path;
    }

    /**
     * Write a Source OKF file (and optionally its Knowhow OKF files) to disk.
     *
     * @return array{source: string, knowhows: list<string>, files: list<string>}
     */
    public function exportSource(
        Source $source,
        bool $includeKnowhows = true,
        ?string $baseDir = null,
        bool $includeNonActiveKnowhows = false,
    ): array {
        $dir = $this->baseDirectory($baseDir);
        $sourcePath = $dir.DIRECTORY_SEPARATOR.$this->relativePathForSource($source);
        $this->writeFile($sourcePath, $this->formatSource($source, $includeNonActiveKnowhows));

        $knowhowPaths = [];
        if ($includeKnowhows) {
            foreach ($this->knowhowsForSource($source, $includeNonActiveKnowhows) as $knowhow) {
                $knowhowPaths[] = $this->exportKnowhow($knowhow, $dir);
            }
        }

        return [
            'source' => $sourcePath,
            'knowhows' => $knowhowPaths,
            'files' => [$sourcePath, ...$knowhowPaths],
        ];
    }

    /**
     * Export all sources, their know-hows, and a top-level INDEX.md.
     *
     * @return array{directory: string, sources: int, knowhows: int, index: string, files: list<string>}
     */
    public function exportAll(?string $baseDir = null, bool $includeNonActiveKnowhows = false): array
    {
        $dir = $this->baseDirectory($baseDir);
        $sources = Source::query()->with('currentSummary')->orderBy('id')->get();
        $knowhows = Knowhow::query()
            ->with('source', 'mergedInto')
            ->when(! $includeNonActiveKnowhows, fn ($q) => $q->where('status', 'active'))
            ->orderBy('id')
            ->get();

        $files = [];
        foreach ($sources as $source) {
            $path = $dir.DIRECTORY_SEPARATOR.$this->relativePathForSource($source);
            $this->writeFile($path, $this->formatSource($source, $includeNonActiveKnowhows));
            $files[] = $path;
        }

        foreach ($knowhows as $knowhow) {
            $path = $dir.DIRECTORY_SEPARATOR.$this->relativePathForKnowhow($knowhow);
            $this->writeFile($path, $this->formatKnowhow($knowhow));
            $files[] = $path;
        }

        $indexPath = $dir.DIRECTORY_SEPARATOR.'INDEX.md';
        $this->writeFile($indexPath, $this->buildIndex($sources, $knowhows));

        return [
            'directory' => $dir,
            'sources' => $sources->count(),
            'knowhows' => $knowhows->count(),
            'index' => $indexPath,
            'files' => $files,
        ];
    }

    private function writeFile(string $path, string $content): void
    {
        File::ensureDirectoryExists(dirname($path));
        File::put($path, $content);
    }

    /**
     * @return Collection<int, Knowhow>
     */
    private function knowhowsForSource(Source $source, bool $includeNonActive): Collection
    {
        return Knowhow::query()
            ->where('source_id', $source->id)
            ->when(! $includeNonActive, fn ($q) => $q->where('status', 'active'))
            ->orderByDesc('confidence')
            ->orderBy('id')
            ->get();
    }

    /**
     * @return Collection<int, GraphEdge>
     */
    private function activeEdgesForKnowhow(Knowhow $knowhow): Collection
    {
        return GraphEdge::query()
            ->active()
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('from_type', 'knowhow')->where('from_id', $knowhow->id))
                ->orWhere(fn ($q) => $q->where('to_type', 'knowhow')->where('to_id', $knowhow->id)))
            ->with(['from', 'to', 'relationType', 'decisionTrace'])
            ->orderBy('id')
            ->get();
    }

    /**
     * @return Collection<int, DecisionTrace>
     */
    private function tracesForKnowhow(Knowhow $knowhow): Collection
    {
        return DecisionTrace::query()
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('subject_type', 'knowhow')->where('subject_id', $knowhow->id))
                ->orWhereRaw("(inputs->>'candidate_id')::bigint = ?", [$knowhow->id]))
            ->with(['children' => fn ($q) => $q->orderBy('id')])
            ->orderByDesc('id')
            ->limit(20)
            ->get();
    }

    /**
     * @return Collection<int, DecisionTrace>
     */
    private function tracesForSource(Source $source): Collection
    {
        return DecisionTrace::query()
            ->where('subject_type', 'source')
            ->where('subject_id', $source->id)
            ->orderByDesc('id')
            ->limit(20)
            ->get();
    }

    /**
     * @param  Collection<int, DecisionTrace>  $traces
     * @return Collection<int, Assessment>
     */
    private function assessmentsForKnowhow(Collection $traces): Collection
    {
        if ($traces->isEmpty()) {
            return collect();
        }

        return Assessment::query()
            ->with('outcomes')
            ->whereIn('review_trace_id', $traces->pluck('id'))
            ->where('status', 'done')
            ->orderBy('id')
            ->get()
            ->keyBy(fn (Assessment $a): string => "{$a->review_trace_id}:{$a->aspect}")
            ->values();
    }

    /**
     * @return Collection<int, Assessment>
     */
    private function latestDoneSourceAssessments(Source $source): Collection
    {
        return Assessment::query()
            ->with('outcomes')
            ->where('source_id', $source->id)
            ->where('status', 'done')
            ->orderBy('id')
            ->get()
            ->keyBy('aspect')
            ->values();
    }

    /**
     * A source is verified when it has at least one active know-how and all of them are verified (D-0040).
     *
     * @param  Collection<int, Knowhow>  $knowhows
     * @return array{0: bool, 1: ?Carbon}
     */
    private function verificationForSource(Collection $knowhows): array
    {
        $active = $knowhows->where('status', 'active');
        if ($active->isEmpty() || ! $active->every(static fn (Knowhow $k): bool => $k->isVerified())) {
            return [false, null];
        }

        /** @var ?Carbon $latest */
        $latest = $active->map(static fn (Knowhow $k): ?Carbon => $k->verified_at)->filter()->sortDesc()->first();

        return [true, $latest];
    }

    /**
     * Earliest effective stale_after among active know-hows of a source, or fallback from updatedAt.
     *
     * @param  Collection<int, Knowhow>  $knowhows
     */
    private function staleAfterForSource(Collection $knowhows, Carbon $updatedAt): string
    {
        $dates = $knowhows
            ->where('status', 'active')
            ->map(fn (Knowhow $k): string => $this->quality->effectiveStaleAfter($k)->format('Y-m-d'))
            ->sort()
            ->values();

        return $dates->first() ?? $this->staleAfterDate($updatedAt);
    }

    /**
     * @return list<array{position: string, link: string, quote: string}>
     */
    private function buildEvidenceEntries(Knowhow $knowhow): array
    {
        $source = $knowhow->source;
        $maxChars = (int) config('ctg.quote_max_chars', 100);
        $entries = [];

        foreach ($knowhow->evidence ?? [] as $ev) {
            $position = $ev['start_sec'] ?? null;
            $quote = Str::limit(trim((string) ($ev['quote_short'] ?? '')), $maxChars, '');

            $entry = [
                'position' => $source ? $source->positionLabel($position) : (string) $position,
                'link' => $source ? $source->linkAt($position, $quote !== '' ? $quote : null) : '',
                'quote' => $quote,
            ];

            $entries[] = $entry;
        }

        return $entries;
    }

    /**
     * @param  list<array{position: string, link: string, quote: string}>  $evidenceEntries
     * @return array<string, mixed>
     */
    private function buildKnowhowSourceRef(Source $source, array $evidenceEntries): array
    {
        $ref = [
            'id' => "ctg:source:{$source->id}",
            'file' => '../'.$this->relativePathForSource($source),
            'kind' => (string) $source->kind,
            'title' => $source->label(),
            'url' => (string) $source->url,
        ];

        if ($evidenceEntries !== []) {
            $ref['evidence'] = $evidenceEntries;
        }

        return $ref;
    }

    /**
     * @param  Collection<int, GraphEdge>  $edges
     * @return list<array<string, mixed>>
     */
    private function buildKnowhowRelations(Knowhow $knowhow, Collection $edges): array
    {
        $relations = [];

        foreach ($edges as $edge) {
            $outgoing = $edge->from_type === 'knowhow' && $edge->from_id === $knowhow->id;
            $other = $outgoing ? $edge->to : $edge->from;

            if (! $other instanceof Knowhow) {
                continue;
            }

            $directed = (bool) ($edge->relationType?->directed ?? true);
            $direction = ! $directed ? 'undirected' : ($outgoing ? 'outgoing' : 'incoming');
            $trace = $edge->decisionTrace;

            $item = [
                'relation' => (string) $edge->relation,
                'label_ja' => (string) ($edge->relationType?->label_ja ?? $edge->relation),
                'direction' => $direction,
                'target' => "ctg:knowhow:{$other->id}",
                'target_file' => $this->filenameForKnowhow($other),
                'target_title' => (string) $other->title,
                'weight' => round((float) $edge->weight, 2),
            ];

            if ($trace !== null) {
                $item['decision_trace_id'] = $trace->id;
                $item['actor_type'] = (string) $trace->actor_type;
                $item['rationale'] = (string) $trace->rationale;
            }

            $relations[] = $item;
        }

        return $relations;
    }

    /**
     * @param  Collection<int, GraphEdge>  $edges
     * @return list<array{id: string, name: string, kind: string, relation: string}>
     */
    private function buildKnowhowConcepts(Knowhow $knowhow, Collection $edges): array
    {
        $concepts = [];

        foreach ($edges as $edge) {
            $outgoing = $edge->from_type === 'knowhow' && $edge->from_id === $knowhow->id;
            $other = $outgoing ? $edge->to : $edge->from;

            if (! $other instanceof Concept) {
                continue;
            }

            $concepts[] = [
                'id' => "ctg:concept:{$other->id}",
                'name' => (string) $other->name,
                'kind' => (string) $other->kind,
                'relation' => (string) $edge->relation,
            ];
        }

        return $concepts;
    }

    /**
     * @param  Collection<int, DecisionTrace>  $traces
     * @return list<array<string, mixed>>
     */
    private function formatDecisionEntries(Collection $traces): array
    {
        return $traces->map(function (DecisionTrace $trace): array {
            $entry = [
                'id' => $trace->id,
                'action' => (string) $trace->action,
                'actor_type' => (string) $trace->actor_type,
                'outcome' => (string) $trace->outcome,
                'is_precedent' => (bool) $trace->is_precedent,
            ];

            if ($trace->confidence !== null) {
                $entry['confidence'] = round((float) $trace->confidence, 2);
            }

            if (! empty($trace->policy_ids)) {
                $entry['policy_ids'] = array_values(array_map('strval', $trace->policy_ids));
            }

            if ($trace->parent_trace_id !== null) {
                $entry['parent_trace_id'] = $trace->parent_trace_id;
            }

            $entry['rationale'] = (string) $trace->rationale;

            if ($trace->created_at !== null) {
                $entry['created_at'] = $trace->created_at->copy()->utc()->toIso8601String();
            }

            return $entry;
        })->values()->all();
    }

    /**
     * @param  Collection<int, Assessment>  $assessments
     * @return list<array<string, mixed>>
     */
    private function formatAssessmentEntries(Collection $assessments): array
    {
        return $assessments->map(function (Assessment $assessment): array {
            $entry = [
                'aspect' => (string) $assessment->aspect,
                'label_ja' => $assessment->label(),
            ];

            if (filled($assessment->instruction)) {
                $entry['instruction'] = (string) $assessment->instruction;
            }

            $entry['summary'] = (string) $assessment->summary;
            $entry['items'] = collect($assessment->items ?? [])->map(function (array $item): array {
                $row = [
                    'text' => (string) ($item['text'] ?? ''),
                    'estimate' => (string) ($item['estimate'] ?? ''),
                    'basis' => (string) ($item['basis'] ?? 'inference'),
                ];

                if (! empty($item['source_url'])) {
                    $row['source_url'] = (string) $item['source_url'];
                }

                return $row;
            })->values()->all();

            if (! empty($assessment->web_sources)) {
                $entry['web_sources'] = array_values(array_filter(array_map(
                    static fn (array $s): string => (string) ($s['url'] ?? ''),
                    $assessment->web_sources,
                )));
            }

            if ($assessment->relationLoaded('outcomes') && $assessment->outcomes->isNotEmpty()) {
                $entry['outcomes'] = $assessment->outcomes->map(static function (AssessmentOutcome $o): array {
                    $row = [
                        'id' => $o->id,
                        'observed_at' => $o->observed_at?->format('Y-m-d') ?? '',
                        'verdict' => (string) $o->verdict,
                        'verdict_ja' => $o->verdictLabel(),
                    ];

                    if ($o->predicted_value !== null && $o->actual_value !== null) {
                        $row['predicted_value'] = $o->predicted_value;
                        $row['actual_value'] = $o->actual_value;
                        if (filled($o->unit)) {
                            $row['unit'] = (string) $o->unit;
                        }
                        if ($o->variance_pct !== null) {
                            $row['variance_pct'] = $o->variance_pct;
                        }
                    }

                    $row['actual_summary'] = (string) $o->actual_summary;
                    $row['lessons'] = (string) $o->lessons;

                    return $row;
                })->values()->all();
            }

            return $entry;
        })->values()->all();
    }

    private function staleAfterDate(Carbon $base): string
    {
        $days = max(1, (int) config('ctg.okf.default_stale_days', 180));

        return $base->copy()->utc()->addDays($days)->format('Y-m-d');
    }

    /**
     * @param  list<array{position: string, link: string, quote: string}>  $evidenceEntries
     * @param  list<array<string, mixed>>  $relations
     * @param  list<array{id: string, name: string, kind: string, relation: string}>  $concepts
     * @param  Collection<int, DecisionTrace>  $traces
     */
    private function buildKnowhowBody(
        Knowhow $knowhow,
        array $evidenceEntries,
        array $relations,
        array $concepts,
        Collection $traces,
    ): string {
        $lines = [
            "# {$knowhow->title}",
            '',
            trim((string) $knowhow->body),
        ];

        if ($knowhow->source) {
            $lines[] = '';
            $lines[] = '## 出典';
            $lines[] = sprintf(
                '- [%s](../%s)（%s / %s）',
                $knowhow->source->label(),
                $this->relativePathForSource($knowhow->source),
                $knowhow->source->kindLabel(),
                $knowhow->source->url,
            );
        }

        if ($evidenceEntries !== []) {
            $lines[] = '';
            $lines[] = '## 根拠';
            foreach ($evidenceEntries as $ev) {
                $pos = $ev['link'] !== '' ? "[{$ev['position']}]({$ev['link']})" : $ev['position'];
                $quote = $ev['quote'] !== '' ? " 「{$ev['quote']}」" : '';
                $lines[] = "- {$pos}{$quote}";
            }
        }

        if ($relations !== []) {
            $lines[] = '';
            $lines[] = '## 関連ノウハウ';
            foreach ($relations as $rel) {
                $arrow = match ($rel['direction']) {
                    'outgoing' => '→',
                    'incoming' => '←',
                    default => '↔',
                };
                $line = sprintf('- %s %s: [%s](%s)', $arrow, $rel['label_ja'], $rel['target_title'], $rel['target_file']);
                if (! empty($rel['rationale'])) {
                    $line .= ' — '.Str::limit((string) $rel['rationale'], 160);
                }
                $lines[] = $line;
            }
        }

        if ($concepts !== []) {
            $lines[] = '';
            $lines[] = '## 関連概念';
            foreach ($concepts as $c) {
                $lines[] = sprintf('- %s（%s / `%s`）', $c['name'], $c['kind'], $c['relation']);
            }
        }

        if ($traces->isNotEmpty()) {
            $lines[] = '';
            $lines[] = '## 判断の記録';
            foreach ($traces->take(5) as $trace) {
                $prefix = $trace->is_precedent ? '[前例] ' : '';
                $lines[] = sprintf(
                    '- %s#%d `%s`（%s / %s）: %s',
                    $prefix,
                    $trace->id,
                    $trace->action,
                    Display::actor((string) $trace->actor_type),
                    Display::outcome((string) $trace->outcome),
                    Str::limit((string) $trace->rationale, 200),
                );
            }
        }

        return implode("\n", $lines);
    }

    /**
     * @param  Collection<int, Knowhow>  $knowhows
     * @param  Collection<int, Assessment>  $assessments
     */
    private function buildSourceBody(Source $source, Collection $knowhows, Collection $assessments): string
    {
        $meta = array_filter([
            $source->kindLabel(),
            $source->channel ?: null,
            $source->published_at?->format('Y-m-d'),
            $source->url,
        ]);

        $lines = [
            "# {$source->label()}",
            '',
            implode(' · ', $meta),
        ];

        if ($summary = $source->currentSummary) {
            $lines[] = '';
            $lines[] = "## 要約（v{$summary->version}）";
            if (filled($summary->tldr)) {
                $lines[] = '';
                $lines[] = '> '.str_replace("\n", ' ', (string) $summary->tldr);
            }
            if (filled($summary->body_md)) {
                $lines[] = '';
                $lines[] = trim((string) $summary->body_md);
            }
            if (! empty($summary->key_points)) {
                $lines[] = '';
                $lines[] = '### 重要な論点';
                foreach ($summary->key_points as $point) {
                    $pos = $source->positionLabel($point['start_sec'] ?? null);
                    $link = $source->linkAt($point['start_sec'] ?? null);
                    $text = (string) ($point['text'] ?? '');
                    $lines[] = "- [{$pos}]({$link}) {$text}";
                }
            }
        }

        $lines[] = '';
        $lines[] = "## 抽出されたノウハウ（{$knowhows->count()} 件）";
        if ($knowhows->isEmpty()) {
            $lines[] = '- （なし）';
        } else {
            foreach ($knowhows as $k) {
                $lines[] = sprintf(
                    '- [%s](../%s)（%s · 確信度 %.2f · %s）',
                    $k->title,
                    $this->relativePathForKnowhow($k),
                    $k->category,
                    (float) $k->confidence,
                    $k->status,
                );
            }
        }

        if ($assessments->isNotEmpty()) {
            $lines[] = '';
            $lines[] = '## 費用・リスク・利益の予想';
            foreach ($assessments as $assessment) {
                $lines[] = '';
                $lines[] = "### {$assessment->label()}";
                if (filled($assessment->instruction)) {
                    $lines[] = "- 指示: {$assessment->instruction}";
                }
                $lines[] = (string) $assessment->summary;
                foreach ($assessment->items ?? [] as $item) {
                    $basis = Assessment::BASES[$item['basis'] ?? ''] ?? ($item['basis'] ?? '');
                    $estimate = ! empty($item['estimate']) ? "（{$item['estimate']}）" : '';
                    $lines[] = "- {$item['text']}{$estimate} [{$basis}]";
                }
                if ($assessment->relationLoaded('outcomes') && $assessment->outcomes->isNotEmpty()) {
                    $lines[] = '';
                    $lines[] = '#### 実行結果・教訓';
                    foreach ($assessment->outcomes as $outcome) {
                        $cmp = $outcome->numericComparison();
                        $lines[] = sprintf(
                            '- %s [%s]%s %s — 教訓: %s',
                            $outcome->observed_at?->format('Y-m-d') ?? '',
                            $outcome->verdictLabel(),
                            $cmp !== null ? " ({$cmp})" : '',
                            $outcome->actual_summary,
                            $outcome->lessons,
                        );
                    }
                }
            }
        }

        return implode("\n", $lines);
    }

    /**
     * @param  Collection<int, Source>  $sources
     * @param  Collection<int, Knowhow>  $knowhows
     */
    private function buildIndex(Collection $sources, Collection $knowhows): string
    {
        $version = (string) config('ctg.okf.format_version', '0.3');
        $now = now()->utc()->toIso8601String();

        $lines = [
            '# ctg_1 OKF Export Index',
            '',
            "- OKF Format: `{$version}`",
            "- Exported at (UTC): `{$now}`",
            "- Sources: {$sources->count()} 件 / Know-hows: {$knowhows->count()} 件",
            '- 正本: PostgreSQL（このディレクトリのファイルは DB から再生成されます）',
            '',
            '## 出典一覧',
            '',
            '| ID | 種別 | タイトル | 状態 |',
            '|---|---|---|---|',
        ];

        foreach ($sources as $source) {
            $title = str_replace('|', '\|', $source->label());
            $lines[] = sprintf(
                '| %d | %s | [%s](%s) | %s |',
                $source->id,
                $source->kindLabel(),
                $title,
                $this->relativePathForSource($source),
                Display::status((string) $source->status),
            );
        }

        $lines[] = '';
        $lines[] = '## ノウハウ一覧';
        $lines[] = '';
        $lines[] = '| ID | カテゴリ | タイトル | 確信度 | 状態 |';
        $lines[] = '|---|---|---|---|---|';

        foreach ($knowhows as $knowhow) {
            $title = str_replace('|', '\|', (string) $knowhow->title);
            $lines[] = sprintf(
                '| %d | %s | [%s](%s) | %.2f | %s |',
                $knowhow->id,
                $knowhow->category,
                $title,
                $this->relativePathForKnowhow($knowhow),
                (float) $knowhow->confidence,
                $knowhow->status,
            );
        }

        return implode("\n", $lines)."\n";
    }
}
