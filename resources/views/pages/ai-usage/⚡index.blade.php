<?php

use App\Models\AiUsageLog;
use App\Services\Ai\AiModelSettings;
use App\Support\Display;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

new #[Title('AI使用量')] class extends Component
{
    /** 集計期間（日数）。0 は全期間。 */
    #[Url]
    public int $days = 30;

    public string $summaryModel = '';

    public string $fastModel = '';

    public ?string $settingsNotice = null;

    public function mount(): void
    {
        $settings = app(AiModelSettings::class);
        $this->summaryModel = $settings->summaryModel();
        $this->fastModel = $settings->fastModel();
    }

    public function saveModels(): void
    {
        $available = array_keys(app(AiModelSettings::class)->availableTextModels());

        $this->validate([
            'summaryModel' => ['required', 'string', Rule::in($available)],
            'fastModel' => ['required', 'string', Rule::in($available)],
        ], [], [
            'summaryModel' => 'メインモデル',
            'fastModel' => '軽量モデル',
        ]);

        app(AiModelSettings::class)->save($this->summaryModel, $this->fastModel, auth()->user());
        $this->settingsNotice = "モデル設定を保存しました（メイン: {$this->summaryModel} / 軽量: {$this->fastModel}）。以降の呼び出しから反映されます。";
    }

    public function resetModels(): void
    {
        $settings = app(AiModelSettings::class);
        $settings->resetToDefaults(auth()->user());
        $this->summaryModel = $settings->summaryModel();
        $this->fastModel = $settings->fastModel();
        $this->settingsNotice = 'モデル設定を既定値（.env / config/ctg.php）に戻しました。';
    }

    #[Computed]
    public function availableModels(): array
    {
        return app(AiModelSettings::class)->availableTextModels();
    }

    #[Computed]
    public function totals(): object
    {
        return $this->logs()
            ->selectRaw('count(*) as calls, coalesce(sum(input_tokens), 0) as input_tokens, coalesce(sum(output_tokens), 0) as output_tokens, sum(estimated_cost) as cost, count(*) filter (where not succeeded) as failures')
            ->toBase()
            ->first();
    }

    /** @return Collection<int, object> */
    #[Computed]
    public function byModel(): Collection
    {
        return $this->grouped(['provider', 'model']);
    }

    /** @return Collection<int, object> */
    #[Computed]
    public function byFeature(): Collection
    {
        return $this->grouped(['feature']);
    }

    /** @return Collection<int, AiUsageLog> */
    #[Computed]
    public function recent(): Collection
    {
        return $this->logs()->latest('id')->limit(30)->get();
    }

    /**
     * @param  list<string>  $columns
     * @return Collection<int, object>
     */
    private function grouped(array $columns): Collection
    {
        return $this->logs()
            ->select($columns)
            ->selectRaw('count(*) as calls, coalesce(sum(input_tokens), 0) as input_tokens, coalesce(sum(output_tokens), 0) as output_tokens, sum(estimated_cost) as cost, count(*) filter (where not succeeded) as failures')
            ->groupBy($columns)
            ->orderByDesc('calls')
            ->toBase()
            ->get();
    }

    /** @return Builder<AiUsageLog> */
    private function logs(): Builder
    {
        return AiUsageLog::query()->when($this->days > 0, fn (Builder $q) => $q->where('created_at', '>=', now()->subDays($this->days)));
    }
};
?>

@php
    $cost = fn ($value) => $value === null ? '—' : '$'.number_format((float) $value, 4);
@endphp

<div class="space-y-8">
    <div class="flex flex-wrap items-center justify-between gap-4">
        <div>
            <h1 class="text-2xl font-semibold">AI使用量</h1>
            <p class="mt-1 text-sm text-zinc-600 dark:text-zinc-400">使用するテキストモデルの切り替えと、AI API 呼び出しの回数・トークン数・推定費用を確認できます。</p>
        </div>
        <select wire:model.live="days" aria-label="集計期間"
                class="rounded-lg border border-zinc-300 bg-white px-3 py-1.5 text-sm dark:border-zinc-700 dark:bg-zinc-900">
            <option value="7">直近 7 日</option>
            <option value="30">直近 30 日</option>
            <option value="0">全期間</option>
        </select>
    </div>

    <section class="rounded-xl border border-zinc-200 bg-white p-6 dark:border-zinc-800 dark:bg-zinc-900">
        <div class="flex flex-wrap items-baseline justify-between gap-2">
            <h2 class="text-lg font-semibold">モデル切り替え</h2>
            <span class="text-xs text-zinc-500">プロバイダ: <span class="font-mono">{{ config('ctg.text_provider') }}</span></span>
        </div>
        <p class="mt-1 text-xs text-zinc-500">保存すると DB に記録され、Web 画面・キューワーカー（要約・関係付け・質問・予想）の両方に即時反映されます。</p>

        <form wire:submit="saveModels" class="mt-4 space-y-4">
            <div class="grid gap-4 sm:grid-cols-2">
                <label class="block space-y-1 text-sm">
                    <span class="font-medium">メインモデル（要約・関係付け・質問・予想）</span>
                    <select wire:model="summaryModel"
                            class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-950">
                        @foreach ($this->availableModels as $id => $label)
                            <option value="{{ $id }}">{{ $label }}</option>
                        @endforeach
                    </select>
                    @error('summaryModel') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
                </label>

                <label class="block space-y-1 text-sm">
                    <span class="font-medium">軽量モデル（補助・高速処理用）</span>
                    <select wire:model="fastModel"
                            class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-950">
                        @foreach ($this->availableModels as $id => $label)
                            <option value="{{ $id }}">{{ $label }}</option>
                        @endforeach
                    </select>
                    @error('fastModel') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
                </label>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <button type="submit" wire:loading.attr="disabled" wire:target="saveModels"
                        class="rounded-lg bg-zinc-900 px-4 py-2 text-sm font-medium text-white hover:bg-zinc-700 disabled:opacity-50 dark:bg-white dark:text-zinc-900">
                    保存する
                </button>
                <button type="button" wire:click="resetModels" wire:loading.attr="disabled" wire:target="resetModels"
                        class="rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm text-zinc-700 hover:bg-zinc-50 disabled:opacity-50 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-300 dark:hover:bg-zinc-800">
                    既定値に戻す
                </button>
                <span class="ml-auto text-xs text-zinc-500">
                    埋め込みモデル（固定）: <span class="font-mono">{{ config('ctg.embedding.model') ?: 'sdk-default' }}</span>（{{ config('ctg.embedding.dimensions') }} 次元）
                </span>
            </div>
        </form>

        @if ($settingsNotice)
            <p class="mt-3 rounded-lg bg-emerald-50 px-3 py-2 text-sm text-emerald-800 dark:bg-emerald-950 dark:text-emerald-300">{{ $settingsNotice }}</p>
        @endif
    </section>

    <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
        @foreach ([
            '呼び出し回数' => number_format((int) $this->totals->calls).' 回',
            '入力 / 出力トークン' => number_format((int) $this->totals->input_tokens).' / '.number_format((int) $this->totals->output_tokens),
            '推定費用' => $cost($this->totals->cost),
            '失敗' => number_format((int) $this->totals->failures).' 件',
        ] as $label => $value)
            <div wire:key="total-{{ $loop->index }}" class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-800 dark:bg-zinc-900">
                <p class="text-xs text-zinc-500">{{ $label }}</p>
                <p class="mt-1 text-lg font-semibold tabular-nums">{{ $value }}</p>
            </div>
        @endforeach
    </div>

    <p class="text-xs text-zinc-500">推定費用は <code>config/ai_usage.php</code> の単価から計算します（単価未登録のモデルは「—」）。</p>

    @foreach (['モデル別' => $this->byModel, '機能別' => $this->byFeature] as $heading => $rows)
        <section wire:key="section-{{ $loop->index }}" class="rounded-xl border border-zinc-200 bg-white p-6 dark:border-zinc-800 dark:bg-zinc-900">
            <h2 class="mb-3 text-base font-semibold">{{ $heading }}</h2>
            @if ($rows->isEmpty())
                <p class="text-sm text-zinc-500">記録はありません。</p>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-sm tabular-nums">
                        <thead class="border-b border-zinc-200 text-xs text-zinc-500 dark:border-zinc-700">
                            <tr>
                                <th class="py-2 pr-4 font-normal">{{ $heading === 'モデル別' ? 'モデル' : '機能' }}</th>
                                <th class="py-2 pr-4 text-right font-normal">回数</th>
                                <th class="py-2 pr-4 text-right font-normal">入力</th>
                                <th class="py-2 pr-4 text-right font-normal">出力</th>
                                <th class="py-2 pr-4 text-right font-normal">推定費用</th>
                                <th class="py-2 text-right font-normal">失敗</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                            @foreach ($rows as $row)
                                <tr wire:key="row-{{ $loop->parent->index }}-{{ $loop->index }}">
                                    <td class="py-2 pr-4">
                                        @if (isset($row->model))
                                            <span class="font-mono text-xs">{{ $row->provider }} / {{ $row->model }}</span>
                                        @else
                                            {{ AiUsageLog::featureLabel($row->feature) }}
                                        @endif
                                    </td>
                                    <td class="py-2 pr-4 text-right">{{ number_format((int) $row->calls) }}</td>
                                    <td class="py-2 pr-4 text-right">{{ number_format((int) $row->input_tokens) }}</td>
                                    <td class="py-2 pr-4 text-right">{{ number_format((int) $row->output_tokens) }}</td>
                                    <td class="py-2 pr-4 text-right">{{ $cost($row->cost) }}</td>
                                    <td @class(['py-2 text-right', 'text-red-600' => $row->failures > 0])>{{ number_format((int) $row->failures) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>
    @endforeach

    <section class="rounded-xl border border-zinc-200 bg-white p-6 dark:border-zinc-800 dark:bg-zinc-900">
        <h2 class="mb-3 text-base font-semibold">最近の呼び出し（最新 30 件）</h2>
        @if ($this->recent->isEmpty())
            <p class="text-sm text-zinc-500">まだ記録はありません。要約・質問・評価・埋め込みを実行すると自動で記録されます。</p>
        @else
            <ul class="divide-y divide-zinc-100 text-sm dark:divide-zinc-800">
                @foreach ($this->recent as $log)
                    <li wire:key="log-{{ $log->id }}" class="flex flex-wrap items-center gap-x-3 gap-y-1 py-2">
                        <span class="text-xs text-zinc-500 tabular-nums">{{ Display::datetime($log->created_at) }}</span>
                        <span class="rounded bg-zinc-100 px-1.5 py-0.5 text-xs dark:bg-zinc-800">{{ AiUsageLog::featureLabel($log->feature) }}</span>
                        <span class="font-mono text-xs text-zinc-700 dark:text-zinc-300">{{ $log->model }}</span>
                        <span class="text-xs text-zinc-500 tabular-nums">{{ number_format($log->input_tokens) }} / {{ number_format($log->output_tokens) }} tokens</span>
                        @if ($log->estimated_cost !== null)
                            <span class="text-xs text-zinc-500 tabular-nums">{{ $cost($log->estimated_cost) }}</span>
                        @endif
                        @unless ($log->succeeded)
                            <span class="text-xs text-red-600">失敗: {{ $log->error_message }}</span>
                        @endunless
                    </li>
                @endforeach
            </ul>
        @endif
    </section>
</div>
