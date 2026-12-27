<?php

use App\Models\Assessment;
use App\Models\AssessmentOutcome;
use App\Services\Okf\DecisionLearningService;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

new #[Title('学習・実績')] class extends Component
{
    #[Url]
    public string $aspect = 'all';

    #[Url]
    public ?int $assessment = null;

    public string $verdict = 'as_expected';

    public string $observedAt = '';

    public string $predictedValue = '';

    public string $actualValue = '';

    public string $unit = '';

    public string $actualSummary = '';

    public string $lessons = '';

    public ?string $notice = null;

    public function mount(): void
    {
        $this->observedAt = now((string) config('ctg.display_timezone', 'Asia/Tokyo'))->format('Y-m-d');
    }

    public function setAspect(string $aspect): void
    {
        $this->aspect = in_array($aspect, DecisionLearningService::ASPECT_FILTERS, true) ? $aspect : 'all';
        unset($this->summary, $this->outcomes);
    }

    public function selectAssessment(int $assessmentId): void
    {
        $this->assessment = $assessmentId;
        $this->resetErrorBag('outcome');
        $this->notice = null;
        unset($this->selectedAssessment);
    }

    public function clearSelection(): void
    {
        $this->assessment = null;
        $this->reset('verdict', 'predictedValue', 'actualValue', 'unit', 'actualSummary', 'lessons');
        $this->verdict = 'as_expected';
        $this->observedAt = now((string) config('ctg.display_timezone', 'Asia/Tokyo'))->format('Y-m-d');
        $this->resetErrorBag('outcome');
        unset($this->selectedAssessment);
    }

    public function saveOutcome(): void
    {
        $this->resetErrorBag('outcome');

        $target = $this->selectedAssessment;
        if (! $target) {
            $this->addError('outcome', '実績を記録する予想を選択してください。');

            return;
        }

        try {
            $outcome = app(DecisionLearningService::class)->recordOutcome($target, auth()->user(), [
                'verdict' => $this->verdict,
                'observed_at' => $this->observedAt,
                'predicted_value' => $this->predictedValue,
                'actual_value' => $this->actualValue,
                'unit' => $this->unit,
                'actual_summary' => $this->actualSummary,
                'lessons' => $this->lessons,
            ]);
        } catch (DomainException $e) {
            $this->addError('outcome', $e->getMessage());

            return;
        }

        $this->notice = sprintf(
            '予想 #%d（%s）に対する実績 #%d を記録しました（判断 #%d。次回からの同観点の予想に自動で反映されます）。',
            $target->id,
            $target->label(),
            $outcome->id,
            $outcome->decision_trace_id,
        );

        $this->reset('predictedValue', 'actualValue', 'unit', 'actualSummary', 'lessons');
        $this->verdict = 'as_expected';
        unset($this->summary, $this->pending, $this->outcomes, $this->selectedAssessment);
    }

    #[Computed]
    public function summary(): array
    {
        return app(DecisionLearningService::class)->calibrationSummary($this->aspect);
    }

    #[Computed]
    public function pending()
    {
        return app(DecisionLearningService::class)->pendingAssessments(30);
    }

    #[Computed]
    public function outcomes()
    {
        return app(DecisionLearningService::class)->recentOutcomes($this->aspect, 50);
    }

    #[Computed]
    public function selectedAssessment(): ?Assessment
    {
        if (! $this->assessment) {
            return null;
        }

        return Assessment::query()
            ->with(['source', 'reviewTrace.subject', 'outcomes'])
            ->where('status', 'done')
            ->find($this->assessment);
    }
};
?>

<div class="space-y-8">
    <header>
        <h1 class="text-2xl font-semibold">意思決定の学習（予測と実績の比較）</h1>
        <p class="mt-1 text-sm text-zinc-600 dark:text-zinc-400">
            費用・リスク・利益の予想（<code>assessments</code>）と実際の実行結果（<code>assessment_outcomes</code>）の乖離を記録・蓄積します。記録した教訓は <code>outcome.record</code> として前例化され、次回からの同観点の予想プロンプトに自動で反映されます。
        </p>
    </header>

    @if ($notice)
        <p class="rounded-lg bg-emerald-50 px-3 py-2 text-sm text-emerald-800 dark:bg-emerald-950 dark:text-emerald-300">{{ $notice }}</p>
    @endif

    @php $sum = $this->summary; @endphp
    <section class="space-y-3">
        <div class="flex flex-wrap items-center gap-2 text-sm">
            <span class="text-zinc-500">観点:</span>
            @foreach (['all' => 'すべて', ...Assessment::ASPECTS] as $k => $label)
                <button type="button" wire:click="setAspect('{{ $k }}')"
                        @class(['rounded-full px-3 py-0.5', 'bg-zinc-900 text-white dark:bg-white dark:text-zinc-900' => $aspect === $k, 'bg-zinc-100 dark:bg-zinc-800' => $aspect !== $k])>
                    {{ $label }}
                </button>
            @endforeach
        </div>

        <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
            @foreach (Assessment::ASPECTS as $aKey => $aLabel)
                @php $g = $sum['by_aspect'][$aKey]; @endphp
                <div class="rounded-xl border border-zinc-200 bg-white p-4 text-sm dark:border-zinc-800 dark:bg-zinc-900">
                    <div class="flex items-center justify-between">
                        <span class="font-semibold">{{ $aLabel }}</span>
                        <span class="text-xs text-zinc-500">{{ $g['total'] }} 件</span>
                    </div>
                    <p class="mt-2 text-xs text-zinc-600 dark:text-zinc-400">
                        良好 {{ $g['verdicts']['better'] }} · 予測どおり {{ $g['verdicts']['as_expected'] }} · 悪化 {{ $g['verdicts']['worse'] }} · 判定不能 {{ $g['verdicts']['inconclusive'] }}
                    </p>
                    <p class="mt-1 text-xs text-zinc-500">
                        数値平均乖離:
                        <strong class="text-zinc-800 dark:text-zinc-200">
                            {{ $g['avg_variance_pct'] !== null ? sprintf('%+.1f%%', $g['avg_variance_pct']) : '—' }}
                        </strong>
                        @if ($g['numeric_count'] > 0)（{{ $g['numeric_count'] }} 件）@endif
                    </p>
                </div>
            @endforeach
        </div>
    </section>

    @if ($sel = $this->selectedAssessment)
        <section class="space-y-4 rounded-xl border border-sky-200 bg-white p-6 text-sm dark:border-sky-900 dark:bg-zinc-900">
            <div class="flex items-start justify-between gap-4">
                <div>
                    <h2 class="text-lg font-semibold">実績を記録: 予想 #{{ $sel->id }}（{{ $sel->label() }}）</h2>
                    <p class="mt-1 text-xs text-zinc-500">
                        @if ($sel->source)
                            出典: <a href="{{ route('sources.show', $sel->source) }}" wire:navigate class="underline">{{ $sel->source->label() }}</a>
                        @elseif ($sel->reviewTrace)
                            レビュー判断 #{{ $sel->review_trace_id }}
                        @endif
                    </p>
                </div>
                <button type="button" wire:click="clearSelection" class="text-xs text-zinc-500 hover:underline">閉じる</button>
            </div>

            <div class="rounded-lg bg-zinc-50 p-3 text-xs dark:bg-zinc-950">
                <p class="font-medium">AI の予想サマリ</p>
                <p class="mt-1 text-zinc-700 dark:text-zinc-300">{{ $sel->summary }}</p>
            </div>

            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <label class="block text-xs">
                    <span class="font-medium">予測との比較（必須）</span>
                    <select wire:model="verdict" class="mt-1 w-full rounded-lg border border-zinc-300 px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-950">
                        @foreach (AssessmentOutcome::VERDICTS as $vKey => $vLabel)
                            <option value="{{ $vKey }}">{{ $vLabel }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="block text-xs">
                    <span class="font-medium">確認日</span>
                    <input type="date" wire:model="observedAt" class="mt-1 w-full rounded-lg border border-zinc-300 px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-950">
                </label>
            </div>

            <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                <label class="block text-xs">
                    <span class="font-medium">予測値（任意・数値）</span>
                    <input type="text" wire:model="predictedValue" placeholder="例: 3000"
                           class="mt-1 w-full rounded-lg border border-zinc-300 px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-950">
                </label>
                <label class="block text-xs">
                    <span class="font-medium">実績値（任意・数値）</span>
                    <input type="text" wire:model="actualValue" placeholder="例: 5200"
                           class="mt-1 w-full rounded-lg border border-zinc-300 px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-950">
                </label>
                <label class="block text-xs">
                    <span class="font-medium">単位（任意）</span>
                    <input type="text" wire:model="unit" maxlength="32" placeholder="例: 円/月, 時間, %"
                           class="mt-1 w-full rounded-lg border border-zinc-300 px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-950">
                </label>
            </div>

            <label class="block text-xs">
                <span class="font-medium">実際の実行結果（必須）</span>
                <textarea wire:model="actualSummary" rows="2" placeholder="実際にやってみてどうだったか"
                          class="mt-1 w-full rounded-lg border border-zinc-300 px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-950"></textarea>
            </label>

            <label class="block text-xs">
                <span class="font-medium">次回の評価ルール・知識更新への教訓（{{ DecisionLearningService::MIN_LESSONS_CHARS }} 字以上・必須）</span>
                <textarea wire:model="lessons" rows="3" placeholder="例: API トークン単価だけでなくリトライや評価呼び出しで 1.5〜2 倍かかるため安全係数を掛けること"
                          class="mt-1 w-full rounded-lg border border-zinc-300 px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-950"></textarea>
            </label>

            @error('outcome') <p class="text-sm text-red-600">{{ $message }}</p> @enderror

            <button type="button" wire:click="saveOutcome" wire:loading.attr="disabled" wire:target="saveOutcome"
                    class="rounded-lg bg-sky-600 px-4 py-2 text-sm font-medium text-white hover:bg-sky-500 disabled:opacity-50">
                実績と教訓を記録する
            </button>
        </section>
    @endif

    <section class="space-y-3">
        <h2 class="text-lg font-semibold">実績未記録の完了済み予想（{{ $sum['pending_assessments_count'] }} 件）</h2>
        @forelse ($this->pending as $p)
            <article wire:key="pa-{{ $p->id }}" class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-zinc-200 bg-white p-4 text-sm dark:border-zinc-800 dark:bg-zinc-900">
                <div class="min-w-0 flex-1">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="rounded bg-zinc-100 px-2 py-0.5 text-xs font-medium dark:bg-zinc-800">{{ $p->label() }}</span>
                        <span class="font-medium">
                            {{ $p->source ? $p->source->label() : 'レビュー判断 #'.$p->review_trace_id }}
                        </span>
                    </div>
                    <p class="mt-1 line-clamp-2 text-xs text-zinc-600 dark:text-zinc-400">{{ $p->summary }}</p>
                </div>
                <button type="button" wire:click="selectAssessment({{ $p->id }})"
                        class="shrink-0 rounded-lg border border-sky-300 bg-sky-50 px-3 py-1.5 text-xs font-medium text-sky-900 hover:bg-sky-100 dark:border-sky-800 dark:bg-sky-950 dark:text-sky-200">
                    実績を記録
                </button>
            </article>
        @empty
            <p class="text-sm text-zinc-500">実績未記録の予想はありません（出典やレビュー画面で「費用・リスク・利益の予想」を実行するとここに表示されます）。</p>
        @endforelse
    </section>

    <section class="space-y-3">
        <h2 class="text-lg font-semibold">記録済みの実績・教訓（{{ $this->outcomes->count() }} 件）</h2>
        @forelse ($this->outcomes as $o)
            @php
                $badgeStyle = match ($o->verdict) {
                    'better' => 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950 dark:text-emerald-300',
                    'worse' => 'bg-rose-100 text-rose-800 dark:bg-rose-950 dark:text-rose-300',
                    'as_expected' => 'bg-sky-100 text-sky-800 dark:bg-sky-950 dark:text-sky-300',
                    default => 'bg-zinc-100 text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300',
                };
            @endphp
            <article wire:key="o-{{ $o->id }}" class="rounded-xl border border-zinc-200 bg-white p-4 text-sm dark:border-zinc-800 dark:bg-zinc-900">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="rounded px-2 py-0.5 text-xs font-medium {{ $badgeStyle }}">{{ $o->verdictLabel() }}</span>
                        <span class="rounded bg-zinc-100 px-2 py-0.5 text-xs dark:bg-zinc-800">{{ $o->assessment?->label() }}</span>
                        @if ($cmp = $o->numericComparison())
                            <span class="font-mono text-xs font-semibold">{{ $cmp }}</span>
                        @endif
                        <span class="text-xs text-zinc-500">{{ $o->observed_at?->format('Y-m-d') }}</span>
                    </div>
                    <button type="button" wire:click="selectAssessment({{ $o->assessment_id }})" class="text-xs text-sky-700 hover:underline dark:text-sky-400">
                        経過を追記
                    </button>
                </div>
                <p class="mt-2 text-xs text-zinc-500">
                    対象:
                    @if ($o->assessment?->source)
                        <a href="{{ route('sources.show', $o->assessment->source) }}" wire:navigate class="hover:underline">{{ $o->assessment->source->label() }}</a>
                    @else
                        レビュー判断 #{{ $o->assessment?->review_trace_id }}
                    @endif
                </p>
                <p class="mt-2 text-zinc-700 dark:text-zinc-300"><strong>実績:</strong> {{ $o->actual_summary }}</p>
                <p class="mt-1 rounded-lg bg-zinc-50 p-2.5 text-xs text-zinc-800 dark:bg-zinc-950 dark:text-zinc-200">
                    <strong>教訓:</strong> {{ $o->lessons }}
                </p>
            </article>
        @empty
            <p class="text-sm text-zinc-500">記録済みの実績はまだありません。</p>
        @endforelse
    </section>
</div>
