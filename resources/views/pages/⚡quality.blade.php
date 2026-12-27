<?php

use App\Models\Knowhow;
use App\Services\Okf\KnowledgeQualityService;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

new #[Title('品質・鮮度')] class extends Component
{
    #[Url]
    public string $filter = 'all';

    /** @var array<int, string> */
    public array $reasons = [];

    /** @var array<int, string> */
    public array $staleAfterDates = [];

    public ?string $notice = null;

    #[Computed]
    public function report(): array
    {
        return app(KnowledgeQualityService::class)->audit($this->filter);
    }

    public function setFilter(string $filter): void
    {
        $this->filter = in_array($filter, KnowledgeQualityService::FILTERS, true) ? $filter : 'all';
        unset($this->report);
    }

    public function verifyKnowhow(int $knowhowId): void
    {
        $this->runQualityAction($knowhowId, 'verify');
    }

    public function refreshKnowhow(int $knowhowId): void
    {
        $this->runQualityAction($knowhowId, 'refresh');
    }

    public function flagStaleKnowhow(int $knowhowId): void
    {
        $this->runQualityAction($knowhowId, 'flag_stale');
    }

    private function runQualityAction(int $knowhowId, string $mode): void
    {
        $this->resetErrorBag("item.{$knowhowId}");

        $knowhow = Knowhow::findOrFail($knowhowId);
        $reason = (string) ($this->reasons[$knowhowId] ?? '');
        $staleAfter = trim((string) ($this->staleAfterDates[$knowhowId] ?? ''));
        $service = app(KnowledgeQualityService::class);

        try {
            $trace = match ($mode) {
                'verify' => $service->verify($knowhow, auth()->user(), $reason, $staleAfter !== '' ? $staleAfter : null),
                'refresh' => $service->refresh($knowhow, auth()->user(), $reason, $staleAfter !== '' ? $staleAfter : null),
                default => $service->flagStale($knowhow, auth()->user(), $reason),
            };
        } catch (DomainException $e) {
            $this->addError("item.{$knowhowId}", $e->getMessage());

            return;
        }

        $actionLabel = match ($mode) {
            'verify' => '検証済みにしました',
            'refresh' => '鮮度期限を延長しました',
            default => '鮮度切れとしてマークしました',
        };

        $this->notice = "「{$knowhow->title}」を{$actionLabel}（判断 #{$trace->id}）。";
        unset($this->reasons[$knowhowId], $this->staleAfterDates[$knowhowId], $this->report);
    }
};
?>

<div class="space-y-6">
    <header>
        <h1 class="text-2xl font-semibold">品質・鮮度管理</h1>
        <p class="mt-1 text-sm text-zinc-600 dark:text-zinc-400">
            OKF の <code>sources</code> / <code>verified</code> / <code>stale_after</code> に基づき、未検証の知見や鮮度切れのノウハウを点検・再検証します。操作はすべて判断の記録（<code>decision_traces</code>）に残ります。
        </p>
    </header>

    @if ($notice)
        <p class="rounded-lg bg-emerald-50 px-3 py-2 text-sm text-emerald-800 dark:bg-emerald-950 dark:text-emerald-300">{{ $notice }}</p>
    @endif

    @php $c = $this->report['counts']; @endphp
    <section class="grid grid-cols-2 gap-3 sm:grid-cols-4">
        @php
            $cards = [
                ['key' => 'stale', 'label' => '鮮度切れ', 'count' => $c['stale'], 'accent' => 'text-rose-700 dark:text-rose-400'],
                ['key' => 'expiring', 'label' => '期限間近（30日以内）', 'count' => $c['expiring'], 'accent' => 'text-amber-700 dark:text-amber-400'],
                ['key' => 'unverified', 'label' => '未検証', 'count' => $c['unverified'], 'accent' => 'text-zinc-900 dark:text-zinc-100'],
                ['key' => 'verified', 'label' => '検証済み', 'count' => $c['verified'], 'accent' => 'text-emerald-700 dark:text-emerald-400'],
                ['key' => 'chat_unverified', 'label' => 'チャット由来・未検証', 'count' => $c['chat_unverified'], 'accent' => 'text-amber-700 dark:text-amber-400'],
                ['key' => 'missing_evidence', 'label' => '根拠リンクなし', 'count' => $c['missing_evidence'], 'accent' => 'text-zinc-700 dark:text-zinc-300'],
                ['key' => 'contradicted', 'label' => '矛盾あり', 'count' => $c['contradicted'], 'accent' => 'text-rose-700 dark:text-rose-400'],
                ['key' => 'all', 'label' => 'すべて（active）', 'count' => $c['total'], 'accent' => 'text-zinc-900 dark:text-zinc-100'],
            ];
        @endphp
        @foreach ($cards as $card)
            <button type="button" wire:click="setFilter('{{ $card['key'] }}')"
                    @class([
                        'rounded-xl border p-4 text-left transition',
                        'border-zinc-900 bg-zinc-50 dark:border-white dark:bg-zinc-800' => $filter === $card['key'],
                        'border-zinc-200 bg-white hover:bg-zinc-50 dark:border-zinc-800 dark:bg-zinc-900 dark:hover:bg-zinc-800' => $filter !== $card['key'],
                    ])>
                <span class="block text-xs text-zinc-500">{{ $card['label'] }}</span>
                <span class="mt-1 block text-2xl font-semibold {{ $card['accent'] }}">{{ $card['count'] }}</span>
            </button>
        @endforeach
    </section>

    <section class="space-y-3">
        <p class="text-sm text-zinc-500">表示中: {{ $this->report['items']->count() }} 件（フィルタ: <code>{{ $filter }}</code>）</p>

        @forelse ($this->report['items'] as $row)
            @php
                $k = $row['knowhow'];
                $a = $row['assessment'];
                $freshnessStyle = match ($a['freshness']) {
                    'stale' => 'bg-rose-100 text-rose-800 dark:bg-rose-950 dark:text-rose-300',
                    'expiring' => 'bg-amber-100 text-amber-800 dark:bg-amber-950 dark:text-amber-300',
                    default => 'bg-zinc-100 text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300',
                };
            @endphp
            <article wire:key="q-{{ $k->id }}" x-data="{ open: {{ $errors->has('item.'.$k->id) ? 'true' : 'false' }} }"
                     class="rounded-xl border border-zinc-200 bg-white p-4 text-sm dark:border-zinc-800 dark:bg-zinc-900">
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <div class="min-w-0 flex-1">
                        <a href="{{ route('knowhows.show', $k) }}" wire:navigate class="font-semibold hover:underline">{{ $k->title }}</a>
                        <p class="mt-1 text-xs text-zinc-500">
                            {{ $k->category }} · 確信度 {{ number_format((float) $k->confidence, 2) }} ·
                            出典: {{ $k->source?->kindLabel() }}「{{ $k->source?->label() }}」
                        </p>
                    </div>
                    <div class="flex flex-wrap items-center gap-1.5 text-xs">
                        @if ($a['verified'])
                            <span class="rounded bg-emerald-100 px-2 py-0.5 font-medium text-emerald-800 dark:bg-emerald-950 dark:text-emerald-300">検証済み</span>
                        @else
                            <span class="rounded bg-zinc-200 px-2 py-0.5 font-medium text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300">未検証</span>
                        @endif
                        <span class="rounded px-2 py-0.5 font-medium {{ $freshnessStyle }}">
                            {{ KnowledgeQualityService::FRESHNESS_LABELS[$a['freshness']] }}（{{ $a['effective_stale_after'] }}）
                        </span>
                        <button type="button" @click="open = !open"
                                class="rounded border border-zinc-300 px-2 py-0.5 text-zinc-700 hover:bg-zinc-50 dark:border-zinc-700 dark:text-zinc-200 dark:hover:bg-zinc-800">
                            更新
                        </button>
                    </div>
                </div>

                @if (! empty($a['issues']))
                    <div class="mt-2 flex flex-wrap gap-1.5 text-xs">
                        @foreach ($a['issues'] as $issue)
                            <span class="rounded bg-amber-50 px-2 py-0.5 text-amber-800 dark:bg-amber-950 dark:text-amber-300">
                                {{ KnowledgeQualityService::ISSUE_LABELS[$issue] ?? $issue }}
                            </span>
                        @endforeach
                    </div>
                @endif

                <div x-show="open" x-cloak class="mt-3 space-y-2 border-t border-zinc-100 pt-3 dark:border-zinc-800">
                    <div class="flex flex-wrap items-center gap-3">
                        <label class="text-xs text-zinc-500">
                            新しい鮮度期限（任意・空欄ならカテゴリ既定日数）:
                            <input type="date" wire:model="staleAfterDates.{{ $k->id }}"
                                   class="ml-1 rounded border border-zinc-300 px-2 py-1 text-xs dark:border-zinc-700 dark:bg-zinc-950">
                        </label>
                    </div>
                    <textarea wire:model="reasons.{{ $k->id }}" rows="2" placeholder="確認・更新の理由（{{ KnowledgeQualityService::MIN_REASON_CHARS }} 字以上）"
                              class="w-full rounded-lg border border-zinc-300 px-3 py-2 text-xs dark:border-zinc-700 dark:bg-zinc-950"></textarea>
                    @error('item.'.$k->id) <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                    <div class="flex flex-wrap gap-2">
                        @if (! $a['verified'])
                            <button type="button" wire:click="verifyKnowhow({{ $k->id }})"
                                    class="rounded-lg bg-emerald-600 px-3 py-1.5 text-xs font-medium text-white hover:bg-emerald-500">
                                検証済みにする
                            </button>
                        @else
                            <button type="button" wire:click="refreshKnowhow({{ $k->id }})"
                                    class="rounded-lg bg-sky-600 px-3 py-1.5 text-xs font-medium text-white hover:bg-sky-500">
                                再確認して鮮度を延長
                            </button>
                        @endif
                        <button type="button" wire:click="flagStaleKnowhow({{ $k->id }})"
                                class="rounded-lg border border-rose-300 px-3 py-1.5 text-xs font-medium text-rose-700 hover:bg-rose-50 dark:border-rose-900 dark:text-rose-300 dark:hover:bg-rose-950">
                            鮮度切れにする
                        </button>
                    </div>
                </div>
            </article>
        @empty
            <p class="text-sm text-zinc-500">該当するノウハウはありません。</p>
        @endforelse
    </section>
</div>
