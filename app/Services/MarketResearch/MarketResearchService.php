<?php

namespace App\Services\MarketResearch;

use App\Ai\Agents\MarketBriefGenerator;
use App\Ai\PromptLibrary;
use App\Models\Concept;
use App\Models\DecisionTrace;
use App\Models\GraphEdge;
use App\Models\Knowhow;
use App\Models\ResearchTheme;
use App\Models\Source;
use App\Models\User;
use App\Services\Ai\AiModelSettings;
use App\Services\ContextGraph\DecisionRecorder;
use App\Services\Okf\KnowledgeQualityService;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Solopreneur MarketResearch module (D-0050):
 * - Compares 10+ market candidates side by side with objective evidence scores
 * - Ranks customer pains by supporting edges and independent source count
 * - Builds a competitor/alternative weakness matrix from graph concepts & edges
 * - Generates evidence-backed market research briefs recorded as decision_traces
 */
class MarketResearchService
{
    public const SUPPORTING_RELATIONS = ['supports', 'evidences_demand', 'solves_pain'];

    public const COMPETITOR_CONCEPT_KINDS = ['tool', 'organization', 'method'];

    public function __construct(
        private readonly KnowledgeQualityService $quality,
        private readonly DecisionRecorder $recorder,
    ) {}

    public function createTheme(string $name, ?string $targetSegment, ?string $notes, ?User $user = null): ResearchTheme
    {
        $name = trim($name);
        if ($name === '') {
            throw new DomainException('市場テーマ名を入力してください。');
        }

        return ResearchTheme::create([
            'name' => mb_substr($name, 0, 120),
            'target_segment' => $targetSegment !== null && trim($targetSegment) !== '' ? mb_substr(trim($targetSegment), 0, 120) : null,
            'status' => 'exploring',
            'notes' => $notes !== null && trim($notes) !== '' ? trim($notes) : null,
            'created_by' => $user?->id,
        ]);
    }

    public function updateStatus(ResearchTheme $theme, string $status): ResearchTheme
    {
        if (! array_key_exists($status, ResearchTheme::STATUSES)) {
            throw new DomainException("不明なステータスです: {$status}");
        }

        $theme->update(['status' => $status]);

        return $theme;
    }

    public function attachSource(ResearchTheme $theme, Source $source): Source
    {
        $updates = ['research_theme_id' => $theme->id];
        if ($source->genre === null) {
            $updates['genre'] = 'market_research';
        }
        $source->update($updates);

        return $source;
    }

    public function detachSource(Source $source): Source
    {
        $source->update(['research_theme_id' => null]);

        return $source;
    }

    /**
     * Side-by-side comparison metrics for all (or filtered) market candidates.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function compareThemes(?string $statusFilter = null, string $sortBy = 'score'): Collection
    {
        $themes = ResearchTheme::query()
            ->when(
                $statusFilter !== null && $statusFilter !== '' && $statusFilter !== 'all' && array_key_exists($statusFilter, ResearchTheme::STATUSES),
                fn ($q) => $q->where('status', $statusFilter),
            )
            ->orderByDesc('id')
            ->get();

        if ($themes->isEmpty()) {
            return collect();
        }

        $themeIds = $themes->pluck('id')->all();

        $sourcesByTheme = Source::query()
            ->whereIn('research_theme_id', $themeIds)
            ->get(['id', 'research_theme_id', 'kind', 'status'])
            ->groupBy('research_theme_id');

        $allSourceIds = $sourcesByTheme->flatten(1)->pluck('id')->all();

        $knowhowsBySource = $allSourceIds === []
            ? collect()
            : Knowhow::query()
                ->with('source:id,kind,title,research_theme_id')
                ->whereIn('source_id', $allSourceIds)
                ->where('status', 'active')
                ->get()
                ->groupBy('source_id');

        $allKnowhowIds = $knowhowsBySource->flatten(1)->pluck('id')->map(fn ($id) => (int) $id)->all();

        $edges = $allKnowhowIds === []
            ? collect()
            : GraphEdge::query()
                ->active()
                ->where('from_type', 'knowhow')
                ->where('to_type', 'knowhow')
                ->where(fn ($q) => $q->whereIn('from_id', $allKnowhowIds)->orWhereIn('to_id', $allKnowhowIds))
                ->get(['from_id', 'to_id', 'relation']);

        $latestBriefs = DecisionTrace::query()
            ->where('action', 'research.brief')
            ->where('subject_type', 'research_theme')
            ->whereIn('subject_id', $themeIds)
            ->orderByDesc('id')
            ->get()
            ->unique('subject_id')
            ->keyBy('subject_id');

        $today = now((string) config('ctg.display_timezone', 'Asia/Tokyo'))->startOfDay();

        $rows = $themes->map(function (ResearchTheme $theme) use ($sourcesByTheme, $knowhowsBySource, $edges, $latestBriefs, $today): array {
            $sources = $sourcesByTheme->get($theme->id, collect());
            $knowhows = $sources->flatMap(fn (Source $s) => $knowhowsBySource->get($s->id, collect()))->values();
            $khIdSet = array_flip($knowhows->pluck('id')->map(fn ($id) => (int) $id)->all());

            $themeEdges = $edges->filter(fn (GraphEdge $e) => isset($khIdSet[(int) $e->from_id]) || isset($khIdSet[(int) $e->to_id]));

            $painCount = $knowhows->where('category', '顧客ペイン')->count();
            $competitorCount = $knowhows->where('category', '競合・代替手段')->count();
            $pricingCount = $knowhows->where('category', '価格・支払意欲')->count();
            $demandEdgesCount = $themeEdges->whereIn('relation', self::SUPPORTING_RELATIONS)->count();
            $contradictionCount = $themeEdges->where('relation', 'contradicts')->count();

            $verifiedCount = $knowhows->filter(fn (Knowhow $k) => $k->isVerified())->count();
            $chatUnverifiedCount = $knowhows->filter(fn (Knowhow $k) => $k->source?->kind === 'chat' && ! $k->isVerified())->count();
            $staleCount = $knowhows->filter(fn (Knowhow $k) => $this->quality->freshness($k, $today) === 'stale')->count();

            $totalKh = $knowhows->count();
            $verifiedRatio = $totalKh > 0 ? (int) round(($verifiedCount / $totalKh) * 100) : 0;

            $evidenceScore = $this->calculateEvidenceScore(
                sourcesCount: $sources->count(),
                painCount: $painCount,
                pricingCount: $pricingCount,
                competitorCount: $competitorCount,
                demandEdgesCount: $demandEdgesCount,
                verifiedRatio: $verifiedRatio,
                chatUnverifiedCount: $chatUnverifiedCount,
                staleCount: $staleCount,
                totalKnowhows: $totalKh,
            );

            /** @var DecisionTrace|null $brief */
            $brief = $latestBriefs->get($theme->id);

            return [
                'theme' => $theme,
                'sources_count' => $sources->count(),
                'youtube_count' => $sources->where('kind', 'youtube')->count(),
                'chat_count' => $sources->where('kind', 'chat')->count(),
                'web_count' => $sources->where('kind', 'web')->count(),
                'knowhows_count' => $totalKh,
                'pain_count' => $painCount,
                'competitor_count' => $competitorCount,
                'pricing_count' => $pricingCount,
                'demand_edges_count' => $demandEdgesCount,
                'contradiction_count' => $contradictionCount,
                'verified_ratio' => $verifiedRatio,
                'chat_unverified_count' => $chatUnverifiedCount,
                'stale_count' => $staleCount,
                'evidence_score' => $evidenceScore,
                'latest_brief' => $brief,
                'go_signal' => $brief?->inputs['go_signal'] ?? null,
            ];
        });

        return match ($sortBy) {
            'pains' => $rows->sortByDesc('pain_count')->values(),
            'sources' => $rows->sortByDesc('sources_count')->values(),
            'newest' => $rows->sortByDesc(fn (array $r) => $r['theme']->id)->values(),
            default => $rows->sortByDesc('evidence_score')->values(),
        };
    }

    /**
     * Detailed pain ranking, competitor weakness matrix, quality alerts, and brief history for one theme.
     *
     * @return array<string, mixed>
     */
    public function themeDetail(ResearchTheme $theme): array
    {
        $sources = $theme->sources()->latest('id')->get();
        $sourceIds = $sources->pluck('id')->all();

        $knowhows = $sourceIds === []
            ? collect()
            : Knowhow::query()
                ->with('source:id,kind,title,url,video_id,channel')
                ->whereIn('source_id', $sourceIds)
                ->where('status', 'active')
                ->orderByDesc('id')
                ->get();

        $khIds = $knowhows->pluck('id')->map(fn ($id) => (int) $id)->all();

        $khEdges = $khIds === []
            ? collect()
            : GraphEdge::query()
                ->active()
                ->where('from_type', 'knowhow')
                ->where('to_type', 'knowhow')
                ->where(fn ($q) => $q->whereIn('from_id', $khIds)->orWhereIn('to_id', $khIds))
                ->with(['from:id,source_id,title', 'to:id,source_id,title'])
                ->get();

        $conceptEdges = $khIds === []
            ? collect()
            : GraphEdge::query()
                ->active()
                ->where(fn ($q) => $q
                    ->where(fn ($q) => $q->where('from_type', 'knowhow')->whereIn('from_id', $khIds)->where('to_type', 'concept'))
                    ->orWhere(fn ($q) => $q->where('from_type', 'concept')->where('to_type', 'knowhow')->whereIn('to_id', $khIds)))
                ->with(['from', 'to'])
                ->get();

        $today = now((string) config('ctg.display_timezone', 'Asia/Tokyo'))->startOfDay();
        $contradictedLookup = $this->quality->contradictedKnowhowIds($khIds);

        // 1. Pain strength ranking
        $painRanking = $knowhows
            ->where('category', '顧客ペイン')
            ->map(function (Knowhow $pain) use ($khEdges, $contradictedLookup, $today): array {
                $relatedEdges = $khEdges->filter(fn (GraphEdge $e) => (int) $e->from_id === $pain->id || (int) $e->to_id === $pain->id);
                $supportingEdges = $relatedEdges->whereIn('relation', self::SUPPORTING_RELATIONS);
                $contradictEdges = $relatedEdges->where('relation', 'contradicts');

                $independentSources = collect([$pain->source_id]);
                foreach ($supportingEdges as $edge) {
                    $other = (int) $edge->from_id === $pain->id ? $edge->to : $edge->from;
                    if ($other instanceof Knowhow && $other->source_id !== null) {
                        $independentSources->push($other->source_id);
                    }
                }
                $uniqueSourceCount = $independentSources->filter()->unique()->count();

                $strength = ($uniqueSourceCount * 20)
                    + ($supportingEdges->count() * 15)
                    + ($pain->isVerified() ? 15 : 0)
                    + (int) round(((float) ($pain->confidence ?? 0.5)) * 10);

                return [
                    'knowhow' => $pain,
                    'strength' => $strength,
                    'supporting_edges_count' => $supportingEdges->count(),
                    'contradict_edges_count' => $contradictEdges->count(),
                    'independent_sources_count' => $uniqueSourceCount,
                    'freshness' => $this->quality->freshness($pain, $today),
                    'contradicted' => isset($contradictedLookup[$pain->id]),
                    'chat_unverified' => $pain->source?->kind === 'chat' && ! $pain->isVerified(),
                ];
            })
            ->sortByDesc('strength')
            ->values();

        // 2. Competitor & alternative matrix (grouped by Concept nodes of kind tool/organization/method)
        $knowhowsById = $knowhows->keyBy('id');
        $competitorGroups = [];

        foreach ($conceptEdges as $edge) {
            $concept = $edge->from instanceof Concept ? $edge->from : ($edge->to instanceof Concept ? $edge->to : null);
            $khId = $edge->from_type === 'knowhow' ? (int) $edge->from_id : (int) $edge->to_id;
            $knowhow = $knowhowsById->get($khId);

            if (! $concept || ! $knowhow || ! in_array($concept->kind, self::COMPETITOR_CONCEPT_KINDS, true)) {
                continue;
            }

            $cid = $concept->id;
            if (! isset($competitorGroups[$cid])) {
                $competitorGroups[$cid] = [
                    'concept' => $concept,
                    'knowhows' => collect(),
                ];
            }
            $competitorGroups[$cid]['knowhows']->push($knowhow);
        }

        $competitorMatrix = collect($competitorGroups)
            ->map(function (array $entry) use ($contradictedLookup): array {
                /** @var Collection<int, Knowhow> $khs */
                $khs = $entry['knowhows']->unique('id')->values();
                $contradictCount = $khs->filter(fn (Knowhow $k) => isset($contradictedLookup[$k->id]))->count();

                return [
                    'concept' => $entry['concept'],
                    'mentions_count' => $khs->count(),
                    'competitor_notes_count' => $khs->where('category', '競合・代替手段')->count(),
                    'pricing_notes_count' => $khs->where('category', '価格・支払意欲')->count(),
                    'contradict_count' => $contradictCount,
                    'knowhows' => $khs->take(5),
                ];
            })
            ->sortByDesc('mentions_count')
            ->values();

        // 3. Quality alerts
        $chatUnverified = $knowhows->filter(fn (Knowhow $k) => $k->source?->kind === 'chat' && ! $k->isVerified())->values();
        $staleKnowhows = $knowhows->filter(fn (Knowhow $k) => $this->quality->freshness($k, $today) === 'stale')->values();
        $contradictedKnowhows = $knowhows->filter(fn (Knowhow $k) => isset($contradictedLookup[$k->id]))->values();

        // 4. Unassigned market_research sources for one-click assignment
        $unassignedMarketSources = Source::query()
            ->whereNull('research_theme_id')
            ->where('genre', 'market_research')
            ->latest('id')
            ->limit(30)
            ->get();

        // 5. Brief history
        $briefHistory = DecisionTrace::query()
            ->where('action', 'research.brief')
            ->where('subject_type', 'research_theme')
            ->where('subject_id', $theme->id)
            ->latest('id')
            ->limit(10)
            ->get();

        return [
            'theme' => $theme,
            'sources' => $sources,
            'knowhows' => $knowhows,
            'pain_ranking' => $painRanking,
            'competitor_matrix' => $competitorMatrix,
            'alerts' => [
                'chat_unverified' => $chatUnverified,
                'stale' => $staleKnowhows,
                'contradicted' => $contradictedKnowhows,
            ],
            'unassigned_sources' => $unassignedMarketSources,
            'brief_history' => $briefHistory,
        ];
    }

    /**
     * Generate an evidence-backed market research brief and record it in decision_traces.
     *
     * @return array{trace: DecisionTrace, brief: array<string, mixed>, knowhows: Collection<int, Knowhow>}
     */
    public function generateBrief(ResearchTheme $theme, ?string $focusInstruction = null): array
    {
        $detail = $this->themeDetail($theme);
        /** @var Collection<int, Knowhow> $knowhows */
        $knowhows = $detail['knowhows'];

        if ($knowhows->isEmpty()) {
            throw new DomainException('このテーマに紐づく分析済みノウハウがまだありません。先にソースを紐付けて分析してください。');
        }

        $khIds = $knowhows->pluck('id')->map(fn ($id) => (int) $id)->all();
        $edges = GraphEdge::query()
            ->active()
            ->where('from_type', 'knowhow')
            ->where('to_type', 'knowhow')
            ->where(fn ($q) => $q->whereIn('from_id', $khIds)->orWhereIn('to_id', $khIds))
            ->get();

        $prompt = $this->buildBriefPrompt($theme, $knowhows, $edges, $focusInstruction);
        $model = app(AiModelSettings::class)->summaryModel();

        $response = (new MarketBriefGenerator)->prompt(
            $prompt,
            provider: config('ctg.text_provider'),
            model: $model,
        );

        $data = $response->toArray();
        $usedModel = $response->meta->model ?? $model;
        $goSignal = (string) ($data['go_signal'] ?? 'cautious');
        $summaryMd = (string) ($data['summary_md'] ?? '');
        $keyRisks = array_values(array_filter(array_map('strval', $data['key_risks'] ?? [])));
        $nextExperiments = array_values(array_filter(array_map('strval', $data['next_experiments'] ?? [])));
        $usedKnowhowIds = array_values(array_unique(array_map('intval', $data['used_knowhow_ids'] ?? [])));

        $trace = $this->recorder->record(
            action: 'research.brief',
            actorType: 'agent',
            actorId: MarketBriefGenerator::class,
            subject: $theme,
            rationale: sprintf(
                '市場テーマ「%s」のノウハウ %d 件・エッジ %d 本から市場調査ブリーフを生成（シグナル: %s）。',
                $theme->name,
                $knowhows->count(),
                $edges->count(),
                ResearchTheme::GO_SIGNAL_LABELS[$goSignal] ?? $goSignal,
            ),
            outcome: 'applied',
            inputs: [
                'theme_id' => $theme->id,
                'focus_instruction' => $focusInstruction ? trim($focusInstruction) : null,
                'go_signal' => $goSignal,
                'summary_md' => $summaryMd,
                'key_risks' => $keyRisks,
                'next_experiments' => $nextExperiments,
                'used_knowhow_ids' => $usedKnowhowIds,
                'knowhow_count' => $knowhows->count(),
            ],
            policyIds: ['P-006', 'P-007'],
            model: $usedModel,
            promptVersion: PromptLibrary::version(),
            isPrecedent: false,
        );

        return [
            'trace' => $trace,
            'brief' => [
                'go_signal' => $goSignal,
                'summary_md' => $summaryMd,
                'key_risks' => $keyRisks,
                'next_experiments' => $nextExperiments,
                'used_knowhow_ids' => $usedKnowhowIds,
            ],
            'knowhows' => $knowhows->keyBy('id'),
        ];
    }

    /**
     * Objective 0–100 score for comparing 10+ market candidates at a glance.
     */
    public function calculateEvidenceScore(
        int $sourcesCount,
        int $painCount,
        int $pricingCount,
        int $competitorCount,
        int $demandEdgesCount,
        int $verifiedRatio,
        int $chatUnverifiedCount,
        int $staleCount,
        int $totalKnowhows,
    ): int {
        if ($totalKnowhows === 0) {
            return 0;
        }

        $score = 0;
        $score += min(25, $sourcesCount * 5);           // Up to 25 pts for source breadth (5+ sources)
        $score += min(25, $painCount * 6);              // Up to 25 pts for customer pain evidence
        $score += min(15, $pricingCount * 8);           // Up to 15 pts for willingness-to-pay evidence
        $score += min(10, $competitorCount * 5);        // Up to 10 pts for competitor understanding
        $score += min(15, $demandEdgesCount * 5);       // Up to 15 pts for graph-corroborated demand
        $score += (int) round($verifiedRatio * 0.10);   // Up to 10 pts for human verification

        // Penalties for unverified AI-chat bias and stale data
        if ($chatUnverifiedCount === $totalKnowhows) {
            $score -= 15;
        }
        $score -= min(15, $staleCount * 5);

        return max(0, min(100, $score));
    }

    private function buildBriefPrompt(ResearchTheme $theme, Collection $knowhows, Collection $edges, ?string $focusInstruction): string
    {
        $parts = [
            "## 調査テーマ\n- テーマ名: {$theme->name}",
            '- ターゲット層: '.($theme->target_segment ?: '（未設定）'),
            '- ステータス: '.$theme->statusLabel(),
        ];

        if ($theme->notes) {
            $parts[] = '- メモ: '.$theme->notes;
        }
        if ($focusInstruction !== null && trim($focusInstruction) !== '') {
            $parts[] = "\n## 今回の追加観点\n".trim($focusInstruction);
        }

        $contradictedIds = $edges
            ->where('relation', 'contradicts')
            ->flatMap(static fn (GraphEdge $e): array => [(int) $e->from_id, (int) $e->to_id])
            ->flip()
            ->all();

        $parts[] = "\n## ノウハウ一覧（根拠）";
        foreach ($knowhows->take(40) as $k) {
            $badge = $this->quality->promptBadge($k, isset($contradictedIds[$k->id]));
            $tags = implode(', ', $k->tags ?? []);
            $parts[] = sprintf(
                "[K%d] [%s] %s（%s）\nタグ: %s\n%s\n出典（%s）: %s",
                $k->id,
                $k->category,
                $k->title,
                $badge,
                $tags !== '' ? $tags : 'なし',
                Str::limit($k->body, 500),
                $k->source?->kindLabel() ?? '不明',
                $k->source?->title ?? '',
            );
        }

        $parts[] = "\n## ノウハウ間の関係エッジ";
        foreach ($edges->take(60) as $e) {
            $parts[] = "K{$e->from_id} --{$e->relation}--> K{$e->to_id}";
        }
        if ($edges->isEmpty()) {
            $parts[] = '（まだ関係エッジなし）';
        }

        return implode("\n", $parts);
    }
}
