<?php

use App\Models\DecisionTrace;
use App\Models\Knowhow;
use App\Models\RelationType;
use App\Services\ContextGraph\PrecedentFinder;
use App\Services\ContextGraph\ReviewService;
use App\Support\Display;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('レビュー')] class extends Component
{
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

        unset($this->reasons[$traceId], $this->relations[$traceId], $this->pending);
        $this->notice = "判断 #{$traceId} を「".Display::outcome($ruling->outcome)."」として記録しました（前例 #{$ruling->id}）。";
    }

    #[Computed]
    public function pending()
    {
        $traces = app(ReviewService::class)->pending()->with('subject')->limit(30)->get();

        $candidateIds = $traces->pluck('inputs.candidate_id')->filter()->unique();
        $candidates = Knowhow::with('source:id,title')->whereKey($candidateIds)->get()->keyBy('id');

        $precedentIds = $traces->flatMap(fn ($t) => $t->inputs['used_precedent_ids'] ?? [])->unique();
        $precedents = DecisionTrace::with('parent')->whereKey($precedentIds)->get()->keyBy('id');

        // Know-hows the AI mentions by id in its rationale ("ID 8"), for hover cards.
        $mentionedIds = $traces->flatMap(fn ($t) => Display::knowhowIdsIn($t->rationale))->unique();
        $mentioned = Knowhow::with('source:id,title')->whereKey($mentionedIds)->get()->keyBy('id');

        return $traces->map(fn ($t) => [
            'mentioned' => $mentioned,
            'trace' => $t,
            'subject' => $t->subject?->loadMissing('source:id,title'),
            'candidate' => $candidates->get($t->inputs['candidate_id'] ?? 0),
            'precedents' => collect($t->inputs['used_precedent_ids'] ?? [])->map(fn ($id) => $precedents->get($id))->filter(),
        ]);
    }

    #[Computed]
    public function relationOptions()
    {
        return RelationType::query()->whereIn('status', ['core', 'accepted'])
            ->whereNotIn('key', \App\Services\ContextGraph\PolicyGate::NOT_FOR_KNOWHOW_PAIRS)
            ->orderBy('key')->pluck('label_ja', 'key');
    }

    #[Computed]
    public function recentRulings()
    {
        return DecisionTrace::query()->where('actor_type', 'human')->where('action', 'like', 'review.%')
            ->with('parent')->latest('id')->limit(5)->get();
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

    @if ($notice)
        <p class="rounded-lg bg-emerald-50 px-3 py-2 text-sm text-emerald-800 dark:bg-emerald-950 dark:text-emerald-300">{{ $notice }}</p>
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
            @endphp
            <div class="grid gap-3 md:grid-cols-[1fr_auto_1fr]">
                @foreach ([$left, null, $right] as $i => $k)
                    @if ($i === 1)
                        <div class="self-center text-center text-sm font-medium text-zinc-500">{{ $label }}<br>→</div>
                    @elseif ($k)
                        <div class="rounded-lg bg-zinc-50 p-3 text-sm dark:bg-zinc-950">
                            <a href="{{ route('knowhows.show', $k) }}" wire:navigate class="font-semibold hover:underline">{{ $k->title }}</a>
                            <p class="mt-1 text-zinc-600 dark:text-zinc-400">{{ $k->body }}</p>
                            <p class="mt-1 text-xs text-zinc-500">出典: {{ $k->source?->title }}</p>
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
                <textarea wire:model="reasons.{{ $t->id }}" rows="2" placeholder="裁定の理由（{{ ReviewService::MIN_REASON_CHARS }} 字以上。次回の AI 判断に前例として使われます）"
                          class="w-full rounded-lg border border-zinc-300 px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-950"></textarea>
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

    @if ($this->recentRulings->isNotEmpty())
        <section>
            <h2 class="mb-2 text-lg font-semibold">最近の裁定（前例）</h2>
            <div class="space-y-2">
                @foreach ($this->recentRulings as $ruling)
                    <x-trace-detail :trace="$ruling" wire:key="rr-{{ $ruling->id }}" />
                @endforeach
            </div>
        </section>
    @endif
</div>
