<?php

use App\Models\Assessment;
use App\Models\DecisionTrace;
use App\Models\Knowhow;
use App\Models\RelationType;
use App\Models\TranscriptSegment;
use App\Services\ContextGraph\ImpactAssessmentService;
use App\Services\ContextGraph\PrecedentFinder;
use App\Services\ContextGraph\ReingestPair;
use App\Services\ContextGraph\ReviewService;
use App\Support\Display;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

new #[Title('レビュー')] class extends Component
{
    public const FILTERS = ['all' => '全部', 'pending' => '未レビュー', 'ruled' => '裁定済', 'rejected' => '却下'];

    /** Which items to list: all, pending (not ruled yet), ruled (approved / edited), rejected. */
    #[Url]
    public string $filter = 'all';

    public function mount(): void
    {
        $this->updatedFilter();
    }

    public function updatedFilter(): void
    {
        if (! array_key_exists($this->filter, self::FILTERS)) {
            $this->filter = 'all';
        }

        $this->cancelEdit();
    }

    /** Item count per filter, shown next to each radio button. */
    #[Computed]
    public function counts(): array
    {
        $service = app(ReviewService::class);
        $pending = $service->pending()->reorder()->count();
        $rejected = $service->effectiveRulings()->where('outcome', 'rejected')->count();
        $ruled = $service->effectiveRulings()->where('outcome', '!=', 'rejected')->count();

        return ['all' => $pending + $ruled + $rejected, 'pending' => $pending, 'ruled' => $ruled, 'rejected' => $rejected];
    }

    private function shows(string $part): bool
    {
        return $this->filter === 'all' || $this->filter === $part;
    }
    /** @var array<int, string> reason per AI trace id */
    public array $reasons = [];

    /** @var array<int, string> replacement relation per AI trace id ("edit") */
    public array $relations = [];

    public ?string $notice = null;

    public function rule(int $traceId, string $verdict): void
    {
        $trace = DecisionTrace::findOrFail($traceId);

        try {
            $ruling = app(ReviewService::class)->rule(
                $trace,
                auth()->user(),
                $verdict,
                (string) ($this->reasons[$traceId] ?? ''),
                $verdict === 'edit' ? ($this->relations[$traceId] ?? null) : null,
            );
        } catch (DomainException $e) {
            $this->addError("reasons.{$traceId}", $e->getMessage());

            return;
        }

        unset($this->reasons[$traceId], $this->relations[$traceId], $this->pending, $this->ruled, $this->counts);
        $this->notice = "判断 #{$traceId} を「".Display::outcome($ruling->outcome)."」として記録しました（前例 #{$ruling->id}）。";
    }

    #[Computed]
    public function pending()
    {
        if (! $this->shows('pending')) {
            return collect();
        }

        $traces = app(ReviewService::class)->pending()->with('subject')->limit(30)->get();

        $candidateIds = $traces->pluck('inputs.candidate_id')->filter()->unique();
        $candidates = Knowhow::with('source:id,title')->whereKey($candidateIds)->get()->keyBy('id');

        $precedentIds = $traces->flatMap(fn ($t) => $t->inputs['used_precedent_ids'] ?? [])->unique();
        $precedents = DecisionTrace::with('parent')->whereKey($precedentIds)->get()->keyBy('id');

        // Know-hows the AI mentions by id in its rationale ("ID 8"), for hover cards.
        $mentionedIds = $traces->flatMap(fn ($t) => Display::knowhowIdsIn($t->rationale))->unique();
        $mentioned = Knowhow::with('source:id,title')->whereKey($mentionedIds)->get()->keyBy('id');

        $items = $traces->map(fn ($t) => [
            'mentioned' => $mentioned,
            'trace' => $t,
            'subject' => $t->subject?->loadMissing('source:id,title'),
            'candidate' => $candidates->get($t->inputs['candidate_id'] ?? 0),
            'precedents' => collect($t->inputs['used_precedent_ids'] ?? [])->map(fn ($id) => $precedents->get($id))->filter(),
        ])->map(fn ($item) => $item + ['template' => self::reasonTemplate($item)]);

        // Pre-fill the reason where it is all but certain (D-0030); the reviewer may still edit or clear it.
        foreach ($items as $item) {
            if ($item['template'] !== null) {
                $this->reasons[$item['trace']->id] ??= $item['template'];
            }
        }

        return $items;
    }

    /**
     * A ready-made reason for a "duplicate" between the old and new version of the same
     * video's know-how, i.e. after a re-ingest (P-008). Null for anything else (D-0030).
     */
    public static function reasonTemplate(array $item): ?string
    {
        [$t, $subject, $candidate] = [$item['trace'], $item['subject'], $item['candidate']];

        if (($t->inputs['relation'] ?? null) !== 'duplicate_of' || ! $subject instanceof Knowhow || ! $candidate) {
            return null;
        }
        if (! ReingestPair::isReingest($subject, $candidate)) {
            return null; // other videos, or the same extraction (an extraction mistake): the reviewer writes the reason
        }

        return "再取り込み（P-008）で、同じ出典から同じ内容が再抽出されたため、「{$candidate->title}」に統合する。";
    }

    /** @var array<int, string> reviewer's instruction for estimates, per AI trace id */
    public array $instructions = [];

    /** Ask Gemini for a cost / risk / benefit estimate of a review item (D-0024). */
    public function assess(int $traceId, string $aspect): void
    {
        try {
            app(ImpactAssessmentService::class)->request(
                DecisionTrace::findOrFail($traceId),
                $aspect,
                auth()->user(),
                (string) ($this->instructions[$traceId] ?? ''),
            );
        } catch (DomainException $e) {
            $this->addError("assess.{$traceId}", $e->getMessage());

            return;
        }

        $this->resetErrorBag("assess.{$traceId}");
        unset($this->assessments);
    }

    /**
     * Latest estimate per AI decision and aspect (pending items and the AI decisions behind
     * rulings, so estimates stay visible when correcting a ruling), with the segments they cite.
     */
    #[Computed]
    public function assessments()
    {
        $traceIds = $this->pending->pluck('trace.id')
            ->merge($this->ruled->pluck('ruling.parent_trace_id'))
            ->filter()->unique()->values();
        $latest = app(ImpactAssessmentService::class)->latestFor($traceIds);

        $segmentIds = $latest->flatten()->flatMap(fn (Assessment $a) => collect($a->items)->pluck('segment_id'))->filter()->unique();

        return [
            'latest' => $latest,
            'segments' => TranscriptSegment::with('source:id,kind,url,video_id')->whereKey($segmentIds)->get()->keyBy('id'),
            'running' => $latest->flatten()->contains(fn (Assessment $a) => $a->status === 'running'),
        ];
    }

    #[Computed]
    public function relationOptions()
    {
        return RelationType::query()->whereIn('status', ['core', 'accepted'])
            ->whereNotIn('key', \App\Services\ContextGraph\PolicyGate::NOT_FOR_KNOWHOW_PAIRS)
            ->orderBy('key')->pluck('label_ja', 'key');
    }

    /** Ruling being corrected, its new reason and relation (D-0022). */
    public ?int $editingId = null;

    public string $editReason = '';

    public string $editRelation = '';

    public function startEdit(int $rulingId): void
    {
        $ruling = DecisionTrace::findOrFail($rulingId);

        $this->editingId = $ruling->id;
        $this->editReason = (string) $ruling->rationale;
        $this->editRelation = $ruling->action === 'review.edit' ? (string) ($ruling->inputs['relation'] ?? '') : '';
        $this->resetErrorBag('editReason');
    }

    public function cancelEdit(): void
    {
        $this->reset('editingId', 'editReason', 'editRelation');
        $this->resetErrorBag('editReason');
    }

    public function correct(string $verdict): void
    {
        $ruling = DecisionTrace::findOrFail($this->editingId);

        try {
            $correction = app(ReviewService::class)->correct(
                $ruling,
                auth()->user(),
                $verdict,
                $this->editReason,
                $verdict === 'edit' ? $this->editRelation : null,
            );
        } catch (DomainException $e) {
            $this->addError('editReason', $e->getMessage());

            return;
        }

        $this->cancelEdit();
        unset($this->ruled, $this->counts);
        $this->notice = "裁定 #{$ruling->id} を修正し、「".Display::outcome($correction->outcome)."」として記録しました（新しい前例 #{$correction->id}。#{$ruling->id} は前例として使われなくなります）。";
    }

    /** Rulings in effect (the latest per AI decision), newest first. */
    #[Computed]
    public function ruled()
    {
        if (! $this->shows('ruled') && ! $this->shows('rejected')) {
            return collect();
        }

        $rulings = app(ReviewService::class)->effectiveRulings()
            ->when($this->filter === 'ruled', fn ($q) => $q->where('outcome', '!=', 'rejected'))
            ->when($this->filter === 'rejected', fn ($q) => $q->where('outcome', 'rejected'))
            ->with(['parent.subject', 'parent.children' => fn ($q) => $q->where('actor_type', 'human')->orderBy('id')])
            ->latest('id')->limit(30)->get();

        $candidates = Knowhow::whereKey($rulings->pluck('inputs.candidate_id')->filter()->unique())->get()->keyBy('id');

        return $rulings->map(fn ($r) => [
            'ruling' => $r,
            'subject' => $r->parent?->subject,
            'candidate' => $candidates->get($r->inputs['candidate_id'] ?? 0),
            'history' => $r->parent?->children->where('id', '<', $r->id)->values() ?? collect(),
        ]);
    }

    public function format(DecisionTrace $precedent): string
    {
        return app(PrecedentFinder::class)->format($precedent);
    }
};
?>

<div class="space-y-6">
    <div>
        <h1 class="text-2xl font-semibold">レビュー</h1>
        <p class="mt-1 text-sm text-zinc-600 dark:text-zinc-400">
            AI が自動では適用しなかった判断です。裁定と理由は「前例」として保存され、次回から AI の判断に使われます（理由は {{ ReviewService::MIN_REASON_CHARS }} 字以上）。
        </p>
    </div>

    <fieldset class="flex flex-wrap gap-x-5 gap-y-2 rounded-xl border border-zinc-200 bg-white px-4 py-3 text-sm dark:border-zinc-800 dark:bg-zinc-900">
        <legend class="sr-only">表示する判断</legend>
        @foreach ($this::FILTERS as $value => $filterLabel)
            <label class="inline-flex cursor-pointer items-center gap-1.5">
                <input type="radio" wire:model.live="filter" value="{{ $value }}" class="text-violet-600">
                <span @class(['font-semibold' => $filter === $value])>{{ $filterLabel }}</span>
                <span class="text-zinc-400">（{{ $this->counts[$value] }}）</span>
            </label>
        @endforeach
    </fieldset>

    @if ($notice)
        <p class="rounded-lg bg-emerald-50 px-3 py-2 text-sm text-emerald-800 dark:bg-emerald-950 dark:text-emerald-300">{{ $notice }}</p>
    @endif

    {{-- Poll only while an estimate is running (D-0024). --}}
    <div @if ($this->assessments['running']) wire:poll.4s @endif></div>

    @if (in_array($filter, ['all', 'pending'], true))
    @if ($filter === 'all')
        <h2 class="text-lg font-semibold">未レビュー</h2>
    @endif
    @forelse ($this->pending as $item)
        @php
            $t = $item['trace'];
            $relation = $t->inputs['relation'] ?? '?';
            $label = $this->relationOptions[$relation] ?? $relation;
        @endphp
        <article wire:key="p-{{ $t->id }}" class="rounded-xl border border-amber-200 bg-white p-5 dark:border-amber-900 dark:bg-zinc-900">
            <div class="mb-3 flex flex-wrap items-center gap-2 text-sm">
                <span class="font-mono text-xs text-zinc-500">#{{ $t->id }} {{ $t->action }}</span>
                <span class="rounded bg-amber-100 px-2 py-0.5 font-medium text-amber-900 dark:bg-amber-950 dark:text-amber-300">AI の判定: {{ $label }}</span>
                <span class="text-zinc-500">確信度 {{ number_format($t->confidence, 2) }} · 類似度 {{ number_format((float) ($t->inputs['similarity'] ?? 0), 2) }}</span>
                @if (! empty($t->policy_ids)) <span class="text-zinc-500">· {{ implode(', ', $t->policy_ids) }}</span> @endif
            </div>

            @php
                $newToCandidate = ($t->inputs['direction'] ?? 'new_to_candidate') !== 'candidate_to_new';
                $left = $newToCandidate ? $item['subject'] : $item['candidate'];
                $right = $newToCandidate ? $item['candidate'] : $item['subject'];
                $confidencePct = (int) round(((float) $t->confidence) * 100);
                $similarityPct = (int) round(((float) ($t->inputs['similarity'] ?? 0)) * 100);
                $relationKey = (string) ($t->inputs['relation'] ?? '');
                $relationBadgeClass = match ($relationKey) {
                    'contradicts' => 'border-rose-300 bg-rose-50 text-rose-800 dark:border-rose-800 dark:bg-rose-950 dark:text-rose-200',
                    'duplicate_of' => 'border-amber-300 bg-amber-50 text-amber-800 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-200',
                    default => 'border-sky-300 bg-sky-50 text-sky-800 dark:border-sky-800 dark:bg-sky-950 dark:text-sky-200',
                };
            @endphp

            <div class="mb-3 flex flex-wrap items-center gap-4 text-xs text-zinc-500">
                <div class="flex items-center gap-2">
                    <span>確信度</span>
                    <div class="h-1.5 w-20 overflow-hidden rounded-full bg-zinc-200 dark:bg-zinc-800">
                        <div class="h-full rounded-full bg-sky-500" style="width: {{ max(0, min(100, $confidencePct)) }}%"></div>
                    </div>
                    <span class="tabular-nums">{{ $confidencePct }}%</span>
                </div>
                <div class="flex items-center gap-2">
                    <span>類似度</span>
                    <div class="h-1.5 w-20 overflow-hidden rounded-full bg-zinc-200 dark:bg-zinc-800">
                        <div class="h-full rounded-full bg-emerald-500" style="width: {{ max(0, min(100, $similarityPct)) }}%"></div>
                    </div>
                    <span class="tabular-nums">{{ $similarityPct }}%</span>
                </div>
            </div>

            <div class="grid gap-3 md:grid-cols-[1fr_auto_1fr]">
                @foreach ([$left, null, $right] as $i => $k)
                    @if ($i === 1)
                        <div class="flex flex-col items-center justify-center self-center px-1 text-center">
                            <span class="rounded-full border px-2.5 py-0.5 text-xs font-semibold {{ $relationBadgeClass }}">{{ $label }}</span>
                            <span class="mt-1 text-base text-zinc-400">→</span>
                        </div>
                    @elseif ($k)
                        <div class="rounded-lg border border-zinc-200 bg-zinc-50 p-3 text-sm dark:border-zinc-800 dark:bg-zinc-950">
                            <a href="{{ route('knowhows.show', $k) }}" wire:navigate class="font-semibold hover:underline">{{ $k->title }}</a>
                            <div class="md-body mt-1.5 text-xs">{!! Display::markdown($k->body) !!}</div>
                            @if ($k->hasVisual())
                                <a href="{{ $k->visualUrl() }}" target="_blank" rel="noopener" class="mt-2 block overflow-hidden rounded-md border border-zinc-200 bg-white dark:border-zinc-800 dark:bg-zinc-900">
                                    <img src="{{ $k->visualUrl() }}" alt="「{{ $k->title }}」の図解画像" class="max-h-40 w-full object-contain" loading="lazy">
                                </a>
                            @endif
                            @if ($k->hasDiagram())
                                <details class="mt-2">
                                    <summary class="cursor-pointer text-xs font-medium text-sky-700 hover:underline dark:text-sky-400">図解（Mermaid）を表示</summary>
                                    <x-mermaid-diagram :code="$k->diagram_mermaid" class="mt-1.5" />
                                </details>
                            @endif
                            <p class="mt-2 text-xs text-zinc-500">出典: {{ $k->source?->title }}</p>
                        </div>
                    @else
                        <div class="rounded-lg bg-zinc-50 p-3 text-sm text-zinc-500 dark:bg-zinc-950">（対象が見つかりません）</div>
                    @endif
                @endforeach
            </div>

            <div class="mt-3 text-sm">
                <p class="mb-1 font-medium">AI の理由</p>
                <p class="whitespace-pre-line text-zinc-700 dark:text-zinc-300">{!! Display::withKnowhowTooltips($t->rationale, $item['mentioned']) !!}</p>
            </div>

            @if ($item['precedents']->isNotEmpty())
                <div class="mt-3 text-sm">
                    <p class="mb-1 font-medium">AI が参照した前例</p>
                    @foreach ($item['precedents'] as $p)
                        <pre class="whitespace-pre-wrap rounded bg-violet-50 p-2 font-sans text-xs text-violet-900 dark:bg-violet-950 dark:text-violet-200">{{ $this->format($p) }}</pre>
                    @endforeach
                </div>
            @endif

            <div class="mt-4 space-y-2 border-t border-zinc-100 pt-4 dark:border-zinc-800">
                @include('partials.assessment-panel', ['traceId' => $t->id, 'assessments' => $this->assessments])

                <textarea wire:model="reasons.{{ $t->id }}" rows="2" placeholder="裁定の理由（{{ ReviewService::MIN_REASON_CHARS }} 字以上。次回の AI 判断に前例として使われます）"
                          class="w-full rounded-lg border border-zinc-300 px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-950"></textarea>
                @if ($item['template'] !== null && ($this->reasons[$t->id] ?? null) === $item['template'])
                    <p class="text-xs text-zinc-500">再取り込み前後の同じ出典のノウハウなので、定型の理由を入れてあります。そのまま「承認」で統合できます。違う点があれば書き換えてください。</p>
                @endif
                @error("reasons.{$t->id}") <p class="text-sm text-red-600">{{ $message }}</p> @enderror

                <div class="flex flex-wrap items-center gap-2">
                    <button type="button" wire:click="rule({{ $t->id }}, 'approve')" class="rounded-lg bg-emerald-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-emerald-500">承認</button>
                    <button type="button" wire:click="rule({{ $t->id }}, 'reject')" class="rounded-lg bg-red-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-red-500">却下</button>
                    <span class="ml-2 text-sm text-zinc-500">または</span>
                    <select wire:model="relations.{{ $t->id }}" class="rounded-lg border border-zinc-300 px-2 py-1.5 text-sm dark:border-zinc-700 dark:bg-zinc-950">
                        <option value="">関係を選ぶ…</option>
                        @foreach ($this->relationOptions as $key => $optionLabel)
                            <option value="{{ $key }}">{{ $optionLabel }}（{{ $key }}）</option>
                        @endforeach
                    </select>
                    <button type="button" wire:click="rule({{ $t->id }}, 'edit')" class="rounded-lg border border-zinc-300 px-3 py-1.5 text-sm hover:bg-zinc-50 dark:border-zinc-700 dark:hover:bg-zinc-800">関係を変更して承認</button>
                </div>
            </div>
        </article>
    @empty
        <p class="rounded-xl border border-zinc-200 bg-white p-6 text-sm text-zinc-500 dark:border-zinc-800 dark:bg-zinc-900">レビュー待ちの判断はありません。</p>
    @endforelse
    @endif

    @if (in_array($filter, ['ruled', 'rejected'], true) && $this->ruled->isEmpty())
        <p class="rounded-xl border border-zinc-200 bg-white p-6 text-sm text-zinc-500 dark:border-zinc-800 dark:bg-zinc-900">
            {{ $filter === 'rejected' ? '却下した判断はありません。' : '裁定済みの判断はありません。' }}
        </p>
    @endif

    @if ($this->ruled->isNotEmpty())
        <section>
            <h2 class="mb-1 text-lg font-semibold">
                {{ ['ruled' => '裁定済み', 'rejected' => '却下'][$filter] ?? '裁定済み・却下' }}（修正できます）
            </h2>
            <p class="mb-3 text-sm text-zinc-600 dark:text-zinc-400">
                修正は新しい裁定として記録され、以後はその裁定が前例として使われます。元の裁定は履歴として残ります。
            </p>
            <div class="space-y-3">
                @foreach ($this->ruled as $item)
                    @php
                        $r = $item['ruling'];
                        $verdictClass = match ($r->outcome) {
                            'approved' => 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950 dark:text-emerald-300',
                            'rejected' => 'bg-red-100 text-red-800 dark:bg-red-950 dark:text-red-300',
                            default => 'bg-sky-100 text-sky-800 dark:bg-sky-950 dark:text-sky-300',
                        };
                        $relationKey = $r->inputs['relation'] ?? '';
                        $relationLabel = $this->relationOptions[$relationKey] ?? $relationKey;
                    @endphp
                    <article wire:key="ruled-{{ $r->id }}" class="rounded-xl border border-zinc-200 bg-white p-4 text-sm dark:border-zinc-800 dark:bg-zinc-900">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="rounded px-2 py-0.5 text-xs font-medium {{ $verdictClass }}">{{ Display::outcome($r->outcome) }}</span>
                            <span class="text-zinc-500">AI の判定: {{ ($r->inputs['original_relation'] ?? '') === 'none' ? '関係なし' : ($this->relationOptions[$r->inputs['original_relation'] ?? ''] ?? ($r->inputs['original_relation'] ?? '?')) }}
                                @if ($r->outcome === 'overridden') → {{ $relationLabel }} @endif</span>
                            @if ($r->inputs['manual'] ?? false)
                                <span class="rounded bg-violet-100 px-1.5 text-xs text-violet-800 dark:bg-violet-950 dark:text-violet-300">ノウハウ画面で追加</span>
                            @endif
                            <span class="font-mono text-xs text-zinc-400">#{{ $r->id }} · {{ Display::datetime($r->created_at) }}</span>
                            @if ($item['history']->isNotEmpty())
                                <span class="rounded bg-zinc-100 px-1.5 text-xs text-zinc-600 dark:bg-zinc-800 dark:text-zinc-400">修正 {{ $item['history']->count() }} 回</span>
                            @endif
                            @if ($editingId !== $r->id)
                                <button type="button" wire:click="startEdit({{ $r->id }})" class="ml-auto rounded-lg border border-zinc-300 px-3 py-1 text-xs hover:bg-zinc-50 dark:border-zinc-700 dark:hover:bg-zinc-800">修正</button>
                            @endif
                        </div>

                        <p class="mt-2">
                            @if ($item['subject'])<a href="{{ route('knowhows.show', $item['subject']) }}" wire:navigate class="hover:underline">{{ $item['subject']->title }}</a>@endif
                            <span class="text-zinc-400">／</span>
                            @if ($item['candidate'])<a href="{{ route('knowhows.show', $item['candidate']) }}" wire:navigate class="hover:underline">{{ $item['candidate']->title }}</a>@endif
                        </p>
                        <p class="mt-1 whitespace-pre-line text-zinc-600 dark:text-zinc-400">理由: {{ $r->rationale }}</p>

                        @if ($r->parent_trace_id && $item['subject'] && $item['candidate'])
                            <div class="mt-3 space-y-2">
                                @include('partials.assessment-panel', ['traceId' => $r->parent_trace_id, 'assessments' => $this->assessments])
                            </div>
                        @endif

                        @if ($item['history']->isNotEmpty())
                            <details class="mt-2 text-xs text-zinc-500">
                                <summary class="cursor-pointer">修正前の裁定</summary>
                                <ul class="mt-1 space-y-1">
                                    @foreach ($item['history'] as $old)
                                        <li class="line-through decoration-zinc-400">#{{ $old->id }} {{ Display::datetime($old->created_at) }} {{ Display::outcome($old->outcome) }}: {{ $old->rationale }}</li>
                                    @endforeach
                                </ul>
                            </details>
                        @endif

                        @if ($editingId === $r->id)
                            <div class="mt-3 space-y-2 rounded-lg bg-zinc-50 p-3 dark:bg-zinc-950">
                                <textarea wire:model="editReason" rows="3" class="w-full rounded-lg border border-zinc-300 px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-900"></textarea>
                                @error('editReason') <p class="text-sm text-red-600">{{ $message }}</p> @enderror
                                <div class="flex flex-wrap items-center gap-2">
                                    <button type="button" wire:click="correct('approve')" class="rounded-lg bg-emerald-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-emerald-500">承認に修正</button>
                                    <button type="button" wire:click="correct('reject')" class="rounded-lg bg-red-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-red-500">却下に修正</button>
                                    <select wire:model="editRelation" class="rounded-lg border border-zinc-300 px-2 py-1.5 text-sm dark:border-zinc-700 dark:bg-zinc-900">
                                        <option value="">関係を選ぶ…</option>
                                        @foreach ($this->relationOptions as $key => $optionLabel)
                                            <option value="{{ $key }}">{{ $optionLabel }}（{{ $key }}）</option>
                                        @endforeach
                                    </select>
                                    <button type="button" wire:click="correct('edit')" class="rounded-lg border border-zinc-300 px-3 py-1.5 text-sm hover:bg-white dark:border-zinc-700 dark:hover:bg-zinc-800">関係を変更して承認</button>
                                    <button type="button" wire:click="cancelEdit" class="ml-auto text-sm text-zinc-500 hover:underline">キャンセル</button>
                                </div>
                                <p class="text-xs text-zinc-500">理由を書き直して、裁定を選んでください（{{ ReviewService::MIN_REASON_CHARS }} 字以上）。理由だけを直す場合も、同じ裁定のボタンを押します。</p>
                            </div>
                        @endif
                    </article>
                @endforeach
            </div>
        </section>
    @endif
</div>
