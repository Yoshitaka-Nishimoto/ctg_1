<?php

use App\Models\DecisionTrace;
use App\Models\GraphEdge;
use App\Models\Knowhow;
use App\Models\RelationType;
use App\Services\Ai\KnowhowVisualService;
use App\Services\ContextGraph\GraphQuery;
use App\Services\ContextGraph\PolicyGate;
use App\Services\ContextGraph\ReviewService;
use App\Services\Okf\KnowledgeQualityService;
use App\Services\Okf\OkfExporter;
use App\Support\Display;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

new #[Title('ノウハウの詳細')] class extends Component
{
    public Knowhow $knowhow;

    /** When visited from /ask, links back to that specific answer trace. */
    #[Url(as: 'from_ask')]
    public ?int $fromAsk = null;

    // "Add a relation" form (D-0028)
    public string $linkQuery = '';

    public ?int $linkTargetId = null;

    public string $linkRelation = '';

    /** out: this know-how → target, in: target → this know-how */
    public string $linkDirection = 'out';

    public string $linkReason = '';

    /** @var array<int, string> reason per edge id, for taking back a link a human added */
    public array $retractReasons = [];

    public ?string $notice = null;

    public ?string $okfNotice = null;

    public ?string $visualNotice = null;

    public ?string $visualError = null;

    public string $qualityReason = '';

    public string $qualityStaleAfter = '';

    public ?string $qualityNotice = null;

    public function mount(Knowhow $knowhow): void
    {
        $this->knowhow = $knowhow->load('source', 'mergedInto', 'verifier');
    }

    #[Computed]
    public function quality(): array
    {
        return app(KnowledgeQualityService::class)->assess($this->knowhow);
    }

    public function updateQuality(string $mode): void
    {
        $this->resetErrorBag('quality');
        $service = app(KnowledgeQualityService::class);
        $staleAfter = trim($this->qualityStaleAfter) !== '' ? trim($this->qualityStaleAfter) : null;

        try {
            $trace = match ($mode) {
                'verify' => $service->verify($this->knowhow, auth()->user(), $this->qualityReason, $staleAfter),
                'refresh' => $service->refresh($this->knowhow, auth()->user(), $this->qualityReason, $staleAfter),
                default => $service->flagStale($this->knowhow, auth()->user(), $this->qualityReason),
            };
        } catch (DomainException $e) {
            $this->addError('quality', $e->getMessage());

            return;
        }

        $this->knowhow = $this->knowhow->fresh(['source', 'mergedInto', 'verifier']);
        $this->reset('qualityReason', 'qualityStaleAfter');
        unset($this->quality, $this->traces);

        $this->qualityNotice = match ($mode) {
            'verify' => "このノウハウを検証済みにしました（判断 #{$trace->id}）。",
            'refresh' => "鮮度期限を延長しました（判断 #{$trace->id}）。",
            default => "鮮度切れとしてマークしました（判断 #{$trace->id}）。",
        };
    }

    /** Export this know-how as an OKF v0.3 file (D-0038). */
    public function exportOkf(): void
    {
        $exporter = app(OkfExporter::class);
        $exporter->exportKnowhow($this->knowhow);

        $this->okfNotice = sprintf(
            'OKF を出力しました（%s）。',
            $exporter->relativePathForKnowhow($this->knowhow),
        );
    }

    /** Generate an on-demand AI visual diagram image for this know-how (D-0045). */
    public function generateVisual(): void
    {
        $this->visualNotice = null;
        $this->visualError = null;

        try {
            $this->knowhow = app(KnowhowVisualService::class)
                ->generateForKnowhow($this->knowhow, auth()->user())
                ->load('source', 'mergedInto', 'verifier');
            unset($this->traces);
            $this->visualNotice = '図解画像を生成しました。';
        } catch (Throwable $e) {
            report($e);
            $this->visualError = '図解画像の生成に失敗しました: '.$e->getMessage();
        }
    }

    public function removeVisual(): void
    {
        app(KnowhowVisualService::class)->removeForKnowhow($this->knowhow);
        $this->knowhow = $this->knowhow->fresh(['source', 'mergedInto', 'verifier']);
        $this->visualNotice = '図解画像を削除しました。';
        $this->visualError = null;
    }

    /** Relations a human may add between two know-hows (duplicate_of goes through /review). */
    #[Computed]
    public function relationOptions()
    {
        return RelationType::query()->whereIn('status', ['core', 'accepted'])
            ->whereNotIn('key', [...PolicyGate::NOT_FOR_KNOWHOW_PAIRS, 'duplicate_of'])
            ->orderBy('key')->get(['key', 'label_ja', 'directed'])->keyBy('key');
    }

    /**
     * Know-hows to link to: the same video's by default, or a title / body search.
     * Each carries the AI's earlier decision on the pair, if any.
     */
    #[Computed]
    public function linkCandidates()
    {
        $q = trim($this->linkQuery);

        $candidates = Knowhow::query()
            ->with('source:id,title')
            ->whereKeyNot($this->knowhow->id)
            ->where('status', 'active')
            ->when($q === '', fn ($query) => $query->where('source_id', $this->knowhow->source_id))
            ->when($q !== '', function ($query) use ($q) {
                $like = '%'.addcslashes($q, '%_\\').'%';
                $query->where(fn ($w) => $w->where('title', 'ilike', $like)->orWhere('body', 'ilike', $like));
            })
            ->orderBy('source_id')->orderBy('id')
            ->limit(30)
            ->get();

        $ids = $candidates->pluck('id')->map(fn ($id) => (string) $id)->all();
        $self = $this->knowhow->id;

        // AI link decisions on (this, candidate) pairs in either direction, latest per partner.
        $traces = DecisionTrace::query()
            ->where('subject_type', 'knowhow')
            ->where('actor_type', '!=', 'human')
            ->whereIn('action', \App\Jobs\Ingest\LinkKnowhowsJob::LINK_ACTIONS)
            ->where(fn ($w) => $w
                ->where(fn ($w) => $w->where('subject_id', $self)->whereIn('inputs->candidate_id', $ids))
                ->orWhere(fn ($w) => $w->whereIn('subject_id', $candidates->pluck('id'))->where('inputs->candidate_id', (string) $self)))
            ->with(['children' => fn ($c) => $c->where('actor_type', 'human')])
            ->orderBy('id')
            ->get()
            ->keyBy(fn ($t) => (int) $t->subject_id === $self ? (int) ($t->inputs['candidate_id'] ?? 0) : (int) $t->subject_id);

        return $candidates->map(fn ($k) => ['knowhow' => $k, 'ai' => $traces->get($k->id)]);
    }

    #[Computed]
    public function selectedCandidate(): ?array
    {
        return $this->linkTargetId ? $this->linkCandidates->first(fn ($c) => $c['knowhow']->id === $this->linkTargetId) : null;
    }

    public function updatedLinkQuery(): void
    {
        $this->linkTargetId = null;
    }

    public function addLink(): void
    {
        $target = Knowhow::find($this->linkTargetId);

        if (! $target) {
            $this->addError('link', '結ぶ相手のノウハウを選んでください。');

            return;
        }
        if ($this->linkRelation === '') {
            $this->addError('link', '関係を選んでください。');

            return;
        }

        try {
            $trace = app(ReviewService::class)->addLink($this->knowhow, $target, $this->linkRelation, $this->linkDirection !== 'in', $this->linkReason, auth()->user());
        } catch (DomainException $e) {
            $this->addError('link', $e->getMessage());

            return;
        }

        $label = $this->relationOptions->get($trace->inputs['relation'])?->label_ja ?? $trace->inputs['relation'];
        $this->notice = "「{$target->title}」との関係「{$label}」を追加しました（判断 #{$trace->id}。前例として次回からの AI の判断に使われます）。";
        $this->reset('linkTargetId', 'linkRelation', 'linkDirection', 'linkReason');
        $this->resetErrorBag('link');
        unset($this->neighborhood, $this->traces, $this->linkCandidates, $this->selectedCandidate);
    }

    public function retractLink(int $edgeId): void
    {
        try {
            app(ReviewService::class)->retractManualLink(GraphEdge::findOrFail($edgeId), auth()->user(), (string) ($this->retractReasons[$edgeId] ?? ''));
        } catch (DomainException $e) {
            $this->addError("retract.{$edgeId}", $e->getMessage());

            return;
        }

        unset($this->retractReasons[$edgeId], $this->neighborhood, $this->traces, $this->linkCandidates);
        $this->notice = '追加した関係を取り消しました。';
    }

    /** 1–2 hop neighborhood (contextGraph.md §7). */
    #[Computed]
    public function neighborhood(): array
    {
        $graph = app(GraphQuery::class);
        $rows = $graph->neighbors('knowhow', $this->knowhow->id, 2);
        $models = $graph->hydrate($rows);

        $self = ['knowhow', $this->knowhow->id];
        $nodes = $rows->map(fn ($r) => [$r->node_type, $r->node_id])->push($self)->values()->all();
        $edges = $graph->edgesAmong($nodes)->load('relationType', 'decisionTrace.parent', 'from', 'to');

        $direct = $edges->filter(fn ($e) => ($e->from_type === 'knowhow' && $e->from_id === $this->knowhow->id) || ($e->to_type === 'knowhow' && $e->to_id === $this->knowhow->id));

        return [
            'direct' => $direct->map(function ($e) use ($models) {
                $outgoing = $e->from_type === 'knowhow' && $e->from_id === $this->knowhow->id;
                $key = $outgoing ? "{$e->to_type}:{$e->to_id}" : "{$e->from_type}:{$e->from_id}";

                return ['edge' => $e, 'node' => $models->get($key), 'type' => $outgoing ? $e->to_type : $e->from_type, 'arrow' => $e->relationType?->directed ? ($outgoing ? '→' : '←') : '↔'];
            })->sortBy(fn ($row) => ['knowhow' => 0, 'concept' => 1, 'source' => 2][$row['type']] ?? 3)->values(),
            'second' => $rows->where('depth', 2)->where('node_type', 'knowhow')
                ->map(fn ($r) => $models->get("knowhow:{$r->node_id}"))->filter()->values(),
        ];
    }

    /** Decisions about this know-how: as subject, or as the candidate of someone else's link decision. */
    #[Computed]
    public function traces()
    {
        return DecisionTrace::query()
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('subject_type', 'knowhow')->where('subject_id', $this->knowhow->id))
                ->orWhereRaw("(inputs->>'candidate_id')::bigint = ?", [$this->knowhow->id]))
            ->with('parent', 'children')
            ->latest('id')
            ->limit(40)
            ->get();
    }
};
?>

@php
    $q = $this->quality;
    $freshnessStyle = match ($q['freshness']) {
        'stale' => 'bg-rose-50 text-rose-700 dark:bg-rose-950/60 dark:text-rose-300',
        'expiring' => 'bg-amber-50 text-amber-800 dark:bg-amber-950/60 dark:text-amber-300',
        default => 'bg-zinc-100 text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300',
    };
@endphp

<div class="space-y-6">
    {{-- ヘッダ --}}
    <header class="space-y-2.5 border-b border-zinc-200 pb-5 dark:border-zinc-800">
        <div class="flex flex-wrap items-center gap-3 text-xs text-zinc-500">
            @if ($fromAsk !== null && $fromAsk > 0)
                <a href="{{ route('ask', ['trace' => $fromAsk]) }}" wire:navigate class="font-medium text-sky-700 hover:underline dark:text-sky-400">← 質問の回答（#{{ $fromAsk }}）へ戻る</a>
                <span class="text-zinc-300 dark:text-zinc-700">|</span>
                <a href="{{ route('knowhows.index') }}" wire:navigate class="hover:text-zinc-900 hover:underline dark:hover:text-zinc-200">ノウハウ一覧</a>
            @else
                <a href="{{ route('knowhows.index') }}" wire:navigate class="hover:text-zinc-900 hover:underline dark:hover:text-zinc-200">← ノウハウ一覧</a>
            @endif
            <span class="text-zinc-300 dark:text-zinc-700">/</span>
            <span class="rounded bg-zinc-100 px-2 py-0.5 font-medium text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300">{{ $knowhow->category }}</span>
            <span class="font-mono">確信度 {{ number_format($knowhow->confidence, 2) }}</span>
        </div>

        <h1 class="text-xl font-semibold leading-snug tracking-tight text-zinc-900 sm:text-2xl dark:text-zinc-100">
            {{ $knowhow->title }}
        </h1>

        <div class="flex flex-wrap items-center gap-2 text-xs">
            @if ($q['verified'])
                <span class="inline-flex items-center gap-1 rounded bg-emerald-50 px-2 py-0.5 font-medium text-emerald-700 dark:bg-emerald-950/60 dark:text-emerald-300">
                    <span class="h-1.5 w-1.5 rounded-full bg-emerald-500"></span>
                    検証済み（{{ Display::datetime($q['verified_at'], 'Y-m-d') }}@if ($knowhow->verifier) · {{ $knowhow->verifier->name }}@endif）
                </span>
            @else
                <span class="rounded bg-zinc-100 px-2 py-0.5 font-medium text-zinc-600 dark:bg-zinc-800 dark:text-zinc-400">未検証</span>
            @endif
            <span class="rounded px-2 py-0.5 font-medium {{ $freshnessStyle }}">
                {{ KnowledgeQualityService::FRESHNESS_LABELS[$q['freshness']] }}（期限: {{ $q['effective_stale_after'] }}）
            </span>
            @foreach ($q['issues'] as $issue)
                <span class="rounded border border-amber-200 bg-amber-50/80 px-2 py-0.5 text-amber-800 dark:border-amber-900/70 dark:bg-amber-950/50 dark:text-amber-300">
                    {{ KnowledgeQualityService::ISSUE_LABELS[$issue] ?? $issue }}
                </span>
            @endforeach
        </div>

        @if ($visualNotice)
            <p class="rounded-lg border-l-2 border-emerald-600 bg-emerald-50/80 px-3 py-2 text-xs text-emerald-800 dark:border-emerald-500 dark:bg-emerald-950/60 dark:text-emerald-300">{{ $visualNotice }}</p>
        @endif
        @if ($visualError)
            <p class="rounded-lg border-l-2 border-rose-600 bg-rose-50/80 px-3 py-2 text-xs text-rose-700 dark:border-rose-500 dark:bg-rose-950/60 dark:text-rose-300">{{ $visualError }}</p>
        @endif
        @if ($okfNotice)
            <p class="rounded-lg border-l-2 border-emerald-600 bg-emerald-50/80 px-3 py-2 text-xs text-emerald-800 dark:border-emerald-500 dark:bg-emerald-950/60 dark:text-emerald-300">{{ $okfNotice }}</p>
        @endif
        @if ($knowhow->status === 'merged' && $knowhow->mergedInto)
            <p class="rounded-lg border-l-2 border-amber-500 bg-amber-50/80 px-3 py-2 text-xs text-amber-900 dark:bg-amber-950/60 dark:text-amber-300">
                このノウハウは <a href="{{ route('knowhows.show', $knowhow->mergedInto) }}" wire:navigate class="font-medium underline">「{{ $knowhow->mergedInto->title }}」</a> に統合されました。
            </p>
        @endif
    </header>

    {{-- 2 カラム本体（左メイン 8/12・右スティッキーサイド 4/12） --}}
    <div class="grid gap-6 lg:grid-cols-12 lg:items-start">
        {{-- 左メインカラム --}}
        <div class="min-w-0 space-y-6 lg:col-span-8">
            {{-- 本文・図解・AI画像・タグ・根拠 --}}
            <section class="rounded-xl border border-zinc-200 bg-white p-6 dark:border-zinc-800 dark:bg-zinc-900">
                <div class="md-body text-sm">{!! Display::markdown($knowhow->body) !!}</div>

                @if ($knowhow->hasDiagram())
                    <x-mermaid-diagram :code="$knowhow->diagram_mermaid" title="図解（Mermaid）" class="mt-5" />
                @endif

                @if ($knowhow->hasVisual())
                    <div class="mt-5 overflow-hidden rounded-xl border border-zinc-200 bg-zinc-50 dark:border-zinc-800 dark:bg-zinc-950">
                        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-zinc-200 px-4 py-2 text-xs text-zinc-500 dark:border-zinc-800">
                            <span>AI 図解画像（{{ Display::datetime($knowhow->visual_generated_at) }} 生成）</span>
                            <div class="flex items-center gap-3">
                                <a href="{{ $knowhow->visualUrl() }}" target="_blank" rel="noopener" class="text-sky-700 hover:underline dark:text-sky-400">別タブで拡大 ↗</a>
                                <button type="button" wire:click="removeVisual" class="text-rose-600 hover:underline dark:text-rose-400">削除</button>
                            </div>
                        </div>
                        <a href="{{ $knowhow->visualUrl() }}" target="_blank" rel="noopener" class="block">
                            <img src="{{ $knowhow->visualUrl() }}" alt="「{{ $knowhow->title }}」の図解画像" class="mx-auto max-h-[520px] w-full bg-white object-contain dark:bg-zinc-900">
                        </a>
                    </div>
                @endif

                @if (! empty($knowhow->tags))
                    <div class="mt-4 flex flex-wrap gap-1.5 text-xs">
                        @foreach ($knowhow->tags as $t)
                            <a href="{{ route('knowhows.index', ['tag' => $t]) }}" wire:navigate
                               class="rounded border border-zinc-200 bg-zinc-50 px-2 py-0.5 text-zinc-600 transition hover:border-zinc-300 hover:text-zinc-900 dark:border-zinc-800 dark:bg-zinc-950 dark:text-zinc-400 dark:hover:text-zinc-200">
                                #{{ $t }}
                            </a>
                        @endforeach
                    </div>
                @endif

                <div class="mt-6 border-t border-zinc-100 pt-5 dark:border-zinc-800">
                    <h2 class="mb-3 text-sm font-semibold text-zinc-900 dark:text-zinc-100">根拠</h2>
                    <ul class="divide-y divide-zinc-100 text-sm dark:divide-zinc-800/80">
                        @forelse ($knowhow->evidence ?? [] as $ev)
                            <li class="flex items-start gap-3 py-2 first:pt-0 last:pb-0">
                                <a href="{{ $knowhow->source->linkAt($ev['start_sec'], $ev['quote_short'] ?? null) }}" target="_blank" rel="noopener"
                                   class="mt-0.5 shrink-0 rounded bg-zinc-100 px-2 py-0.5 font-mono text-xs text-zinc-700 transition hover:bg-zinc-200 hover:text-zinc-900 dark:bg-zinc-800 dark:text-zinc-300 dark:hover:bg-zinc-700">
                                    {{ $knowhow->source->positionLabel($ev['start_sec']) }}@if ((int) $ev['end_sec'] !== (int) $ev['start_sec'])–{{ $knowhow->source->isYoutube() ? Display::mmss($ev['end_sec']) : (int) $ev['end_sec'] }}@endif
                                </a>
                                <span class="leading-relaxed text-zinc-600 dark:text-zinc-400">{{ $ev['quote_short'] ? '「'.$ev['quote_short'].'」' : '（引用なし）' }}</span>
                            </li>
                        @empty
                            <li class="text-xs text-zinc-500">根拠が記録されていません。</li>
                        @endforelse
                    </ul>
                </div>
            </section>

            {{-- つながり --}}
            <section class="space-y-3">
                <h2 class="text-base font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">つながり</h2>
                <ul class="divide-y divide-zinc-100 rounded-xl border border-zinc-200 bg-white text-sm dark:divide-zinc-800 dark:border-zinc-800 dark:bg-zinc-900">
                    @forelse ($this->neighborhood['direct'] as $row)
                        <li x-data="{ open: false }" wire:key="d-{{ $row['edge']->id }}" class="p-3.5">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="rounded bg-zinc-100 px-2 py-0.5 text-xs font-medium text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300">{{ $row['arrow'] }} {{ $row['edge']->relationType?->label_ja ?? $row['edge']->relation }}</span>
                                @if ($row['type'] === 'knowhow' && $row['node'])
                                    <a href="{{ route('knowhows.show', $row['node']) }}" wire:navigate class="font-medium text-zinc-900 hover:text-sky-700 hover:underline dark:text-zinc-100 dark:hover:text-sky-400">{{ $row['node']->title }}</a>
                                @elseif ($row['type'] === 'source' && $row['node'])
                                    <a href="{{ route('sources.show', $row['node']) }}" wire:navigate class="text-sky-700 hover:underline dark:text-sky-400">{{ $row['node']->kindLabel() }}: {{ $row['node']->label() }}</a>
                                @else
                                    <span class="text-zinc-600 dark:text-zinc-400">{{ $row['node']?->name ?? $row['node']?->tldr ?? '?' }}</span>
                                @endif
                                <span class="font-mono text-xs text-zinc-400">{{ number_format($row['edge']->weight, 2) }}</span>
                                @php $edgeTrace = $row['edge']->decisionTrace; @endphp
                                @if ($edgeTrace?->actor_type === 'human')
                                    <span class="rounded border border-zinc-300 bg-zinc-50 px-1.5 py-0.5 text-[11px] font-medium text-zinc-700 dark:border-zinc-700 dark:bg-zinc-800 dark:text-zinc-300">
                                        {{ $edgeTrace->action === 'review.add_link' || ($edgeTrace->inputs['manual'] ?? false) ? '人間が追加' : '人間が裁定' }}
                                    </span>
                                @endif
                                <button type="button" @click="open = !open" class="text-xs text-sky-700 hover:underline dark:text-sky-400">なぜ？</button>
                                @if ($edgeTrace?->action === 'review.add_link')
                                    <button type="button" @click="$refs.retract{{ $row['edge']->id }}.hidden = !$refs.retract{{ $row['edge']->id }}.hidden" class="text-xs text-rose-700 hover:underline dark:text-rose-400">取り消す</button>
                                @elseif ($edgeTrace?->action === 'review.edit' && ($edgeTrace->inputs['manual'] ?? false))
                                    <a href="{{ route('review') }}" wire:navigate class="text-xs text-zinc-500 hover:underline">レビュー画面で修正</a>
                                @endif
                            </div>
                            <div x-show="open" x-cloak class="mt-2"><x-edge-reason :edge="$row['edge']" /></div>
                            @if ($edgeTrace?->action === 'review.add_link')
                                <div x-ref="retract{{ $row['edge']->id }}" @if (! $errors->has("retract.{$row['edge']->id}")) hidden @endif class="mt-2.5 space-y-2 rounded-lg border border-zinc-200 bg-zinc-50 p-3 dark:border-zinc-800 dark:bg-zinc-950">
                                    <textarea wire:model="retractReasons.{{ $row['edge']->id }}" rows="2" placeholder="取り消す理由（{{ ReviewService::MIN_REASON_CHARS }} 字以上）"
                                              class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-xs dark:border-zinc-700 dark:bg-zinc-900"></textarea>
                                    @error("retract.{$row['edge']->id}") <p class="text-xs text-rose-600 dark:text-rose-400">{{ $message }}</p> @enderror
                                    <button type="button" wire:click="retractLink({{ $row['edge']->id }})" class="rounded-lg border border-rose-300 bg-white px-3 py-1.5 text-xs font-medium text-rose-700 hover:bg-rose-50 dark:border-rose-800 dark:bg-zinc-900 dark:text-rose-300">この関係を取り消す</button>
                                </div>
                            @endif
                        </li>
                    @empty
                        <li class="p-4 text-xs text-zinc-500">つながりはまだありません。</li>
                    @endforelse
                </ul>

                @if ($this->neighborhood['second']->isNotEmpty())
                    <div class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-800 dark:bg-zinc-900">
                        <h3 class="mb-2 text-xs font-semibold text-zinc-500">2 ホップ先のノウハウ</h3>
                        <ul class="space-y-1 text-sm">
                            @foreach ($this->neighborhood['second'] as $node)
                                <li><a href="{{ route('knowhows.show', $node) }}" wire:navigate class="text-zinc-800 hover:text-sky-700 hover:underline dark:text-zinc-200 dark:hover:text-sky-400">{{ $node->title }}</a></li>
                            @endforeach
                        </ul>
                    </div>
                @endif
            </section>

            {{-- 関係を追加 --}}
            @if ($knowhow->status === 'active')
                <section class="rounded-xl border border-zinc-200 bg-white p-5 text-sm dark:border-zinc-800 dark:bg-zinc-900">
                    <h2 class="text-base font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">関係を追加</h2>
                    <p class="mt-1 text-xs text-zinc-600 dark:text-zinc-400">
                        AI が見落とした関係を、人間が直接結びます。理由は前例として保存され、次回から AI の判断に使われます（{{ ReviewService::MIN_REASON_CHARS }} 字以上）。
                    </p>

                    @if ($notice)
                        <p class="mt-3 rounded-lg border-l-2 border-emerald-600 bg-emerald-50/80 px-3 py-2 text-xs text-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300">{{ $notice }}</p>
                    @endif

                    <input type="text" wire:model.live.debounce.400ms="linkQuery" placeholder="相手を検索（空欄なら同じ出典のノウハウを表示）"
                           class="mt-3 w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-950">

                    <ul class="mt-2 max-h-64 divide-y divide-zinc-100 overflow-y-auto rounded-lg border border-zinc-200 dark:divide-zinc-800 dark:border-zinc-800">
                        @forelse ($this->linkCandidates as $c)
                            @php
                                $k = $c['knowhow'];
                                $ai = $c['ai'];
                                $aiLabel = $ai ? (($ai->inputs['relation'] ?? '') === 'none' ? '関係なし' : ($this->relationOptions->get($ai->inputs['relation'] ?? '')?->label_ja ?? ($ai->inputs['relation'] ?? '?'))) : null;
                            @endphp
                            <li wire:key="lc-{{ $k->id }}">
                                <label class="flex cursor-pointer items-start gap-2.5 p-2.5 text-xs hover:bg-zinc-50 dark:hover:bg-zinc-800/60">
                                    <input type="radio" wire:model.live="linkTargetId" value="{{ $k->id }}" class="mt-0.5">
                                    <span class="flex-1">
                                        <span class="font-medium text-zinc-900 dark:text-zinc-100">{{ $k->title }}</span>
                                        @if ($k->source_id !== $knowhow->source_id)
                                            <span class="block text-[11px] text-zinc-500">出典: {{ $k->source?->title }}</span>
                                        @endif
                                    </span>
                                    @if ($ai)
                                        <span class="shrink-0 rounded bg-zinc-100 px-1.5 py-0.5 text-[11px] text-zinc-600 dark:bg-zinc-800 dark:text-zinc-400">
                                            AI: {{ $aiLabel }} · {{ Display::outcome($ai->outcome) }}@if ($ai->children->isNotEmpty()) · 裁定済み @endif
                                        </span>
                                    @endif
                                </label>
                            </li>
                        @empty
                            <li class="p-3 text-xs text-zinc-500">該当するノウハウはありません。</li>
                        @endforelse
                    </ul>

                    @if ($sel = $this->selectedCandidate)
                        <div class="mt-3 space-y-3 rounded-lg border border-zinc-200 bg-zinc-50 p-3.5 text-xs dark:border-zinc-800 dark:bg-zinc-950">
                            <p class="text-sm">
                                相手: <a href="{{ route('knowhows.show', $sel['knowhow']) }}" wire:navigate class="font-semibold text-sky-700 hover:underline dark:text-sky-400">{{ $sel['knowhow']->title }}</a>
                            </p>
                            <p class="leading-relaxed text-zinc-600 dark:text-zinc-400">{{ $sel['knowhow']->body }}</p>

                            @if ($sel['ai'])
                                <details @if ($sel['ai']->outcome === 'skipped') open @endif>
                                    <summary class="cursor-pointer text-zinc-500">この組に対する AI の判断 #{{ $sel['ai']->id }}</summary>
                                    <div class="mt-1"><x-trace-detail :trace="$sel['ai']" /></div>
                                </details>
                            @endif

                            <div class="flex flex-wrap items-center gap-2">
                                <select wire:model.live="linkDirection" class="rounded-lg border border-zinc-300 bg-white px-2.5 py-1.5 text-xs dark:border-zinc-700 dark:bg-zinc-900">
                                    <option value="out">このノウハウ → 相手</option>
                                    <option value="in">相手 → このノウハウ</option>
                                </select>
                                <select wire:model.live="linkRelation" class="rounded-lg border border-zinc-300 bg-white px-2.5 py-1.5 text-xs dark:border-zinc-700 dark:bg-zinc-900">
                                    <option value="">関係を選ぶ…</option>
                                    @foreach ($this->relationOptions as $key => $type)
                                        <option value="{{ $key }}">{{ $type->label_ja }}（{{ $key }}）</option>
                                    @endforeach
                                </select>
                            </div>
                            @if ($linkRelation !== '' && $this->relationOptions->get($linkRelation))
                                @php
                                    $type = $this->relationOptions->get($linkRelation);
                                    [$fromTitle, $toTitle] = $linkDirection === 'in' ? [$sel['knowhow']->title, $knowhow->title] : [$knowhow->title, $sel['knowhow']->title];
                                @endphp
                                <p class="text-zinc-700 dark:text-zinc-300">
                                    @if ($type->directed)
                                        「{{ $fromTitle }}」は「{{ $toTitle }}」を<strong>{{ $type->label_ja }}</strong>
                                    @else
                                        「{{ $knowhow->title }}」と「{{ $sel['knowhow']->title }}」は<strong>{{ $type->label_ja }}</strong>（向きなし）
                                    @endif
                                </p>
                            @endif

                            <textarea wire:model="linkReason" rows="3" placeholder="理由（{{ ReviewService::MIN_REASON_CHARS }} 字以上。なぜこの関係があると言えるか）"
                                      class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-900"></textarea>
                            @error('link') <p class="text-xs text-rose-600 dark:text-rose-400">{{ $message }}</p> @enderror

                            <button type="button" wire:click="addLink" class="rounded-lg bg-zinc-900 px-4 py-1.5 text-xs font-medium text-white transition hover:bg-zinc-700 dark:bg-white dark:text-zinc-900 dark:hover:bg-zinc-200">関係を追加</button>
                        </div>
                    @endif
                </section>
            @endif

            {{-- 判断の履歴 --}}
            <section class="space-y-3">
                <h2 class="text-base font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">判断の履歴</h2>
                <div class="space-y-2">
                    @forelse ($this->traces as $trace)
                        <div wire:key="t-{{ $trace->id }}">
                            <x-trace-detail :trace="$trace" />
                            @php $humanRulings = $trace->children->where('actor_type', 'human')->sortBy('id'); @endphp
                            @foreach ($humanRulings as $ruling)
                                <div @class(['ml-5 mt-1.5 border-l-2 border-zinc-400 pl-3 dark:border-zinc-600', 'opacity-60' => $ruling->id !== $humanRulings->last()->id])>
                                    <p class="text-xs font-medium text-zinc-600 dark:text-zinc-400">
                                        人間の裁定@if ($ruling->id !== $humanRulings->last()->id)（後の裁定で修正済み・前例として使われません）@endif
                                    </p>
                                    <x-trace-detail :trace="$ruling->setRelation('parent', null)" />
                                </div>
                            @endforeach
                        </div>
                    @empty
                        <p class="text-xs text-zinc-500">判断の記録はありません。</p>
                    @endforelse
                </div>
            </section>
        </div>

        {{-- 右スティッキーサイドバー: 出典・図解生成・OKF・品質/鮮度更新 --}}
        <aside class="space-y-4 lg:sticky lg:top-6 lg:col-span-4">
            {{-- 出典 ＆ アクション --}}
            <section class="space-y-3 rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-800 dark:bg-zinc-900">
                <div>
                    <span class="block text-[11px] font-medium text-zinc-500">出典</span>
                    <a href="{{ route('sources.show', $knowhow->source) }}" wire:navigate
                       class="mt-0.5 block text-sm font-medium leading-snug text-sky-700 hover:underline dark:text-sky-400">
                        {{ $knowhow->source->label() }}
                    </a>
                    <a href="{{ $knowhow->source->url }}" target="_blank" rel="noopener"
                       class="mt-1 inline-block text-xs text-zinc-500 hover:text-sky-700 hover:underline dark:text-zinc-400 dark:hover:text-sky-400">
                        {{ $knowhow->source->isYoutube() ? 'YouTube で見る ↗' : '元のページを開く ↗' }}
                    </a>
                </div>

                <div class="space-y-2 border-t border-zinc-100 pt-3 dark:border-zinc-800">
                    <button type="button" wire:click="generateVisual" wire:loading.attr="disabled" wire:target="generateVisual"
                            class="w-full rounded-lg bg-zinc-900 px-3 py-2 text-xs font-medium text-white transition hover:bg-zinc-700 disabled:opacity-50 dark:bg-white dark:text-zinc-900 dark:hover:bg-zinc-200">
                        <span wire:loading.remove wire:target="generateVisual">{{ $knowhow->hasVisual() ? '図解画像を再生成' : '図解画像を生成' }}</span>
                        <span wire:loading wire:target="generateVisual">図解画像を生成中…</span>
                    </button>
                    <div class="grid grid-cols-2 gap-2">
                        <button type="button" wire:click="exportOkf" wire:loading.attr="disabled" wire:target="exportOkf"
                                class="rounded-lg border border-zinc-300 bg-white px-2.5 py-1.5 text-center text-xs font-medium text-zinc-700 transition hover:bg-zinc-50 disabled:opacity-50 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-200 dark:hover:bg-zinc-800">
                            OKF 出力
                        </button>
                        <a href="{{ route('knowhows.okf', $knowhow) }}"
                           class="rounded-lg border border-zinc-300 bg-white px-2.5 py-1.5 text-center text-xs font-medium text-zinc-700 transition hover:bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-200 dark:hover:bg-zinc-800">
                            OKF ダウンロード
                        </a>
                    </div>
                </div>
            </section>

            {{-- 品質・鮮度の更新 --}}
            @if ($knowhow->status === 'active')
                <section class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-800 dark:bg-zinc-900">
                    <h2 class="text-sm font-semibold text-zinc-900 dark:text-zinc-100">品質・鮮度の更新</h2>
                    @if ($qualityNotice)
                        <p class="mt-2 rounded-lg border-l-2 border-emerald-600 bg-emerald-50/80 px-3 py-2 text-xs text-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300">{{ $qualityNotice }}</p>
                    @endif
                    <div class="mt-3 space-y-2.5">
                        <label class="block text-xs text-zinc-500">
                            鮮度期限（任意・空欄ならカテゴリ既定日数）
                            <input type="date" wire:model="qualityStaleAfter"
                                   class="mt-1 w-full rounded-lg border border-zinc-300 bg-white px-2.5 py-1.5 text-xs text-zinc-800 dark:border-zinc-700 dark:bg-zinc-950 dark:text-zinc-200">
                        </label>
                        <textarea wire:model="qualityReason" rows="2" placeholder="検証・鮮度更新の理由（{{ KnowledgeQualityService::MIN_REASON_CHARS }} 字以上）"
                                  class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-xs dark:border-zinc-700 dark:bg-zinc-950"></textarea>
                        @error('quality') <p class="text-xs text-rose-600 dark:text-rose-400">{{ $message }}</p> @enderror
                        <div class="flex flex-col gap-2">
                            @if (! $q['verified'])
                                <button type="button" wire:click="updateQuality('verify')"
                                        class="w-full rounded-lg bg-zinc-900 px-3 py-1.5 text-xs font-medium text-white transition hover:bg-zinc-700 dark:bg-white dark:text-zinc-900 dark:hover:bg-zinc-200">
                                    検証済みにする
                                </button>
                            @else
                                <button type="button" wire:click="updateQuality('refresh')"
                                        class="w-full rounded-lg bg-zinc-900 px-3 py-1.5 text-xs font-medium text-white transition hover:bg-zinc-700 dark:bg-white dark:text-zinc-900 dark:hover:bg-zinc-200">
                                    再確認して鮮度を延長
                                </button>
                            @endif
                            <button type="button" wire:click="updateQuality('flag_stale')"
                                    class="w-full rounded-lg border border-rose-300 bg-white px-3 py-1.5 text-xs font-medium text-rose-700 transition hover:bg-rose-50 dark:border-rose-900 dark:bg-zinc-900 dark:text-rose-300 dark:hover:bg-rose-950/50">
                                鮮度切れにする
                            </button>
                        </div>
                    </div>
                </section>
            @endif
        </aside>
    </div>
</div>
