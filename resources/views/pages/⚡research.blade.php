<?php

use App\Models\DecisionTrace;
use App\Models\ResearchTheme;
use App\Models\Source;
use App\Services\MarketResearch\MarketResearchService;
use App\Support\Display;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

new #[Title('市場調査')] class extends Component
{
    #[Url]
    public string $status = 'all';

    #[Url]
    public string $sort = 'score';

    #[Url(as: 'theme', history: true)]
    public ?int $selectedThemeId = null;

    public ?int $selectedBriefId = null;

    // New theme form
    public string $newName = '';

    public string $newTargetSegment = '';

    public string $newNotes = '';

    // Brief generation
    public string $focusInstruction = '';

    public ?string $notice = null;

    public function createTheme(): void
    {
        $this->resetErrorBag('create');

        try {
            $theme = app(MarketResearchService::class)->createTheme(
                $this->newName,
                $this->newTargetSegment,
                $this->newNotes,
                auth()->user(),
            );
        } catch (DomainException $e) {
            $this->addError('create', $e->getMessage());

            return;
        }

        $this->reset('newName', 'newTargetSegment', 'newNotes');
        $this->selectedThemeId = $theme->id;
        $this->selectedBriefId = null;
        $this->notice = "市場テーマ「{$theme->name}」を追加しました。";
        unset($this->comparison, $this->detail, $this->activeBrief);
    }

    public function selectTheme(int $themeId): void
    {
        $this->selectedThemeId = $themeId;
        $this->selectedBriefId = null;
        $this->resetErrorBag('brief');
        unset($this->detail, $this->activeBrief);
    }

    public function updateThemeStatus(int $themeId, string $newStatus): void
    {
        $theme = ResearchTheme::findOrFail($themeId);

        try {
            app(MarketResearchService::class)->updateStatus($theme, $newStatus);
        } catch (DomainException $e) {
            $this->addError('status', $e->getMessage());

            return;
        }

        $this->notice = "「{$theme->name}」のステータスを「{$theme->statusLabel()}」に更新しました。";
        unset($this->comparison, $this->detail);
    }

    public function attachSource(int $sourceId): void
    {
        if (! $this->selectedThemeId) {
            return;
        }

        $theme = ResearchTheme::findOrFail($this->selectedThemeId);
        $source = Source::findOrFail($sourceId);

        app(MarketResearchService::class)->attachSource($theme, $source);
        $this->notice = "ソース「{$source->label()}」を「{$theme->name}」に紐付けました。";
        unset($this->comparison, $this->detail);
    }

    public function detachSource(int $sourceId): void
    {
        $source = Source::findOrFail($sourceId);
        app(MarketResearchService::class)->detachSource($source);
        $this->notice = "ソース「{$source->label()}」のテーマ紐付けを解除しました。";
        unset($this->comparison, $this->detail);
    }

    public function generateBrief(): void
    {
        $this->resetErrorBag('brief');

        if (! $this->selectedThemeId) {
            return;
        }

        $theme = ResearchTheme::findOrFail($this->selectedThemeId);

        try {
            $result = app(MarketResearchService::class)->generateBrief($theme, $this->focusInstruction);
        } catch (DomainException $e) {
            $this->addError('brief', $e->getMessage());

            return;
        }

        $this->selectedBriefId = $result['trace']->id;
        $this->focusInstruction = '';
        $this->notice = "市場調査ブリーフを生成しました（判断 #{$result['trace']->id}）。";
        unset($this->comparison, $this->detail, $this->activeBrief);
    }

    public function selectBrief(int $traceId): void
    {
        $this->selectedBriefId = $traceId;
        unset($this->activeBrief);
    }

    #[Computed]
    public function comparison()
    {
        return app(MarketResearchService::class)->compareThemes($this->status, $this->sort);
    }

    #[Computed]
    public function detail(): ?array
    {
        if (! $this->selectedThemeId) {
            return null;
        }

        $theme = ResearchTheme::find($this->selectedThemeId);
        if (! $theme) {
            return null;
        }

        return app(MarketResearchService::class)->themeDetail($theme);
    }

    #[Computed]
    public function activeBrief(): ?DecisionTrace
    {
        $detail = $this->detail;
        if (! $detail) {
            return null;
        }

        $history = $detail['brief_history'];
        if ($history->isEmpty()) {
            return null;
        }

        if ($this->selectedBriefId !== null) {
            return $history->firstWhere('id', $this->selectedBriefId) ?? $history->first();
        }

        return $history->first();
    }
};
?>

<div class="space-y-8">
    <header>
        <h1 class="text-2xl font-semibold">市場調査（MarketResearch）</h1>
        <p class="mt-1 text-sm text-zinc-600 dark:text-zinc-400">
            複数の市場候補（10 件以上）を並べて比較し、ペイン強度・競合の弱点・矛盾や未検証リスクを根拠付きで可視化します。
        </p>
    </header>

    @if ($notice)
        <p class="rounded-lg bg-emerald-50 px-3 py-2 text-sm text-emerald-800 dark:bg-emerald-950 dark:text-emerald-300">{{ $notice }}</p>
    @endif

    {{-- 新規市場テーマ作成 --}}
    <section class="rounded-xl border border-zinc-200 bg-white p-5 dark:border-zinc-800 dark:bg-zinc-900">
        <h2 class="text-sm font-semibold">新しい市場候補を追加</h2>
        <form wire:submit="createTheme" class="mt-3 grid gap-3 sm:grid-cols-3">
            <div>
                <label class="block text-xs text-zinc-500">市場テーマ名（必須）</label>
                <input type="text" wire:model="newName" placeholder="例: 個人開発者向けインボイス自動化"
                       class="mt-1 w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-950" />
            </div>
            <div>
                <label class="block text-xs text-zinc-500">ターゲット顧客層</label>
                <input type="text" wire:model="newTargetSegment" placeholder="例: 日本のソロ開発者・フリーランス"
                       class="mt-1 w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-950" />
            </div>
            <div>
                <label class="block text-xs text-zinc-500">仮説メモ（任意）</label>
                <div class="mt-1 flex gap-2">
                    <input type="text" wire:model="newNotes" placeholder="月額2,000円〜で需要ありそう等"
                           class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-950" />
                    <button type="submit" class="shrink-0 rounded-lg bg-zinc-900 px-4 py-2 text-sm font-medium text-white hover:bg-zinc-700 dark:bg-white dark:text-zinc-900">
                        追加
                    </button>
                </div>
            </div>
        </form>
        @error('create')
            <p class="mt-2 text-xs text-rose-600 dark:text-rose-400">{{ $message }}</p>
        @enderror
    </section>

    {{-- 複数市場候補の比較テーブル --}}
    <section class="space-y-3">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="text-lg font-semibold">市場候補の比較一覧（{{ $this->comparison->count() }} 件）</h2>
            <div class="flex flex-wrap items-center gap-2 text-xs">
                <select wire:model.live="status" class="rounded-lg border border-zinc-300 bg-white px-2.5 py-1.5 dark:border-zinc-700 dark:bg-zinc-900">
                    <option value="all">ステータス: すべて</option>
                    @foreach (ResearchTheme::STATUSES as $key => $label)
                        <option value="{{ $key }}">{{ $label }}</option>
                    @endforeach
                </select>
                <select wire:model.live="sort" class="rounded-lg border border-zinc-300 bg-white px-2.5 py-1.5 dark:border-zinc-700 dark:bg-zinc-900">
                    <option value="score">並び順: 根拠スコア順</option>
                    <option value="pains">並び順: ペイン件数順</option>
                    <option value="sources">並び順: ソース数順</option>
                    <option value="newest">並び順: 新着順</option>
                </select>
            </div>
        </div>

        @if ($this->comparison->isEmpty())
            <p class="rounded-xl border border-dashed border-zinc-300 p-6 text-center text-sm text-zinc-500 dark:border-zinc-700">
                まだ市場候補が登録されていません。上のフォームから最初の市場テーマを追加してください。
            </p>
        @else
            <div class="overflow-x-auto rounded-xl border border-zinc-200 bg-white dark:border-zinc-800 dark:bg-zinc-900">
                <table class="min-w-full divide-y divide-zinc-200 text-sm dark:divide-zinc-800">
                    <thead class="bg-zinc-50 text-left text-xs text-zinc-500 dark:bg-zinc-950">
                        <tr>
                            <th class="px-3 py-2.5">市場テーマ / ターゲット</th>
                            <th class="px-3 py-2.5">ステータス</th>
                            <th class="px-3 py-2.5 text-right">根拠スコア</th>
                            <th class="px-3 py-2.5 text-right">ソース</th>
                            <th class="px-3 py-2.5 text-right">ペイン</th>
                            <th class="px-3 py-2.5 text-right">競合/価格</th>
                            <th class="px-3 py-2.5 text-right">矛盾</th>
                            <th class="px-3 py-2.5 text-right">未検証チャット</th>
                            <th class="px-3 py-2.5">最新判定</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                        @foreach ($this->comparison as $row)
                            @php
                                $t = $row['theme'];
                                $isSelected = $selectedThemeId === $t->id;
                                $signal = $row['go_signal'];
                            @endphp
                            <tr @class([
                                'transition hover:bg-zinc-50 dark:hover:bg-zinc-800/60',
                                'bg-sky-50/70 dark:bg-sky-950/30' => $isSelected,
                            ])>
                                <td class="px-3 py-2.5">
                                    <button type="button" wire:click="selectTheme({{ $t->id }})" class="text-left">
                                        <span class="font-medium text-sky-700 hover:underline dark:text-sky-400">{{ $t->name }}</span>
                                        @if ($t->target_segment)
                                            <span class="block text-xs text-zinc-500">{{ $t->target_segment }}</span>
                                        @endif
                                    </button>
                                </td>
                                <td class="px-3 py-2.5">
                                    <select wire:change="updateThemeStatus({{ $t->id }}, $event.target.value)"
                                            class="rounded border border-zinc-300 bg-white px-2 py-1 text-xs dark:border-zinc-700 dark:bg-zinc-950">
                                        @foreach (ResearchTheme::STATUSES as $sk => $sl)
                                            <option value="{{ $sk }}" @selected($t->status === $sk)>{{ $sl }}</option>
                                        @endforeach
                                    </select>
                                </td>
                                <td class="px-3 py-2.5 text-right font-mono font-semibold">
                                    <span @class([
                                        'text-emerald-700 dark:text-emerald-400' => $row['evidence_score'] >= 70,
                                        'text-amber-700 dark:text-amber-400' => $row['evidence_score'] >= 40 && $row['evidence_score'] < 70,
                                        'text-zinc-500' => $row['evidence_score'] < 40,
                                    ])>{{ $row['evidence_score'] }}</span><span class="text-xs text-zinc-400">/100</span>
                                </td>
                                <td class="px-3 py-2.5 text-right text-xs">
                                    <span class="font-mono font-medium">{{ $row['sources_count'] }}</span>
                                    <span class="block text-[11px] text-zinc-400">YT:{{ $row['youtube_count'] }} / Chat:{{ $row['chat_count'] }}</span>
                                </td>
                                <td class="px-3 py-2.5 text-right font-mono">{{ $row['pain_count'] }}</td>
                                <td class="px-3 py-2.5 text-right font-mono text-xs">{{ $row['competitor_count'] }} / {{ $row['pricing_count'] }}</td>
                                <td class="px-3 py-2.5 text-right font-mono">
                                    @if ($row['contradiction_count'] > 0)
                                        <span class="rounded bg-rose-100 px-1.5 py-0.5 text-xs text-rose-700 dark:bg-rose-950 dark:text-rose-300">{{ $row['contradiction_count'] }}</span>
                                    @else
                                        <span class="text-zinc-400">0</span>
                                    @endif
                                </td>
                                <td class="px-3 py-2.5 text-right font-mono">
                                    @if ($row['chat_unverified_count'] > 0)
                                        <span class="rounded bg-amber-100 px-1.5 py-0.5 text-xs text-amber-800 dark:bg-amber-950 dark:text-amber-300">{{ $row['chat_unverified_count'] }}</span>
                                    @else
                                        <span class="text-zinc-400">0</span>
                                    @endif
                                </td>
                                <td class="px-3 py-2.5 text-xs">
                                    @if ($signal)
                                        <span @class([
                                            'rounded-full px-2 py-0.5 font-medium',
                                            'bg-emerald-100 text-emerald-800 dark:bg-emerald-950 dark:text-emerald-300' => $signal === 'strong_go',
                                            'bg-sky-100 text-sky-800 dark:bg-sky-950 dark:text-sky-300' => $signal === 'promising',
                                            'bg-amber-100 text-amber-800 dark:bg-amber-950 dark:text-amber-300' => $signal === 'cautious',
                                            'bg-rose-100 text-rose-800 dark:bg-rose-950 dark:text-rose-300' => $signal === 'no_go',
                                        ])>{{ ResearchTheme::GO_SIGNAL_LABELS[$signal] ?? $signal }}</span>
                                    @else
                                        <span class="text-zinc-400">未生成</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    {{-- 選択中テーマの詳細分析 --}}
    @if ($this->detail)
        @php
            $d = $this->detail;
            $theme = $d['theme'];
        @endphp
        <section class="space-y-6 rounded-xl border border-zinc-200 bg-white p-6 dark:border-zinc-800 dark:bg-zinc-900">
            <div class="flex flex-wrap items-start justify-between gap-4 border-b border-zinc-200 pb-4 dark:border-zinc-800">
                <div>
                    <span class="text-xs font-medium text-zinc-500">選択中の市場テーマ #{{ $theme->id }}</span>
                    <h2 class="text-xl font-semibold">{{ $theme->name }}</h2>
                    @if ($theme->target_segment || $theme->notes)
                        <p class="mt-1 text-sm text-zinc-600 dark:text-zinc-400">
                            @if ($theme->target_segment) ターゲット: {{ $theme->target_segment }} @endif
                            @if ($theme->target_segment && $theme->notes) · @endif
                            @if ($theme->notes) {{ $theme->notes }} @endif
                        </p>
                    @endif
                </div>
                <div class="flex items-center gap-2 text-xs">
                    <a href="{{ route('learning') }}" wire:navigate class="rounded-lg border border-zinc-300 px-3 py-1.5 hover:bg-zinc-50 dark:border-zinc-700 dark:hover:bg-zinc-800">
                        学習・実績（/learning）へ →
                    </a>
                </div>
            </div>

            {{-- 品質・裏取りアラート --}}
            @if ($d['alerts']['chat_unverified']->isNotEmpty() || $d['alerts']['stale']->isNotEmpty() || $d['alerts']['contradicted']->isNotEmpty())
                <div class="grid gap-3 sm:grid-cols-3 text-xs">
                    <div class="rounded-lg border border-amber-200 bg-amber-50/70 p-3 dark:border-amber-900 dark:bg-amber-950/30">
                        <span class="font-semibold text-amber-800 dark:text-amber-300">未検証チャット由来: {{ $d['alerts']['chat_unverified']->count() }} 件</span>
                        <p class="mt-1 text-amber-700 dark:text-amber-400">Perplexity / Deep Research 等の AI 推測のみ。一次情報で裏取りして検証済みにしてください。</p>
                    </div>
                    <div class="rounded-lg border border-rose-200 bg-rose-50/70 p-3 dark:border-rose-900 dark:bg-rose-950/30">
                        <span class="font-semibold text-rose-800 dark:text-rose-300">鮮度切れ: {{ $d['alerts']['stale']->count() }} 件</span>
                        <p class="mt-1 text-rose-700 dark:text-rose-400">競合価格・市場トレンドが期限超過です。最新情報の再調査をおすすめします。</p>
                    </div>
                    <div class="rounded-lg border border-rose-200 bg-rose-50/70 p-3 dark:border-rose-900 dark:bg-rose-950/30">
                        <span class="font-semibold text-rose-800 dark:text-rose-300">矛盾エッジあり: {{ $d['alerts']['contradicted']->count() }} 件</span>
                        <p class="mt-1 text-rose-700 dark:text-rose-400">食い違う市場意見が存在します。確証バイアスを避けるため必ず確認してください。</p>
                    </div>
                </div>
            @endif

            {{-- ソース紐付け管理 --}}
            <div class="grid gap-4 lg:grid-cols-2">
                <div class="rounded-lg border border-zinc-200 p-4 dark:border-zinc-800">
                    <h3 class="text-sm font-semibold">このテーマのソース（{{ $d['sources']->count() }} 件）</h3>
                    @if ($d['sources']->isEmpty())
                        <p class="mt-2 text-xs text-zinc-500">まだソースが紐付いていません。右側の「未割当の市場調査ソース」から紐付けてください。</p>
                    @else
                        <ul class="mt-2 divide-y divide-zinc-100 text-xs dark:divide-zinc-800">
                            @foreach ($d['sources'] as $src)
                                <li class="flex items-center justify-between gap-2 py-2">
                                    <div class="min-w-0">
                                        <a href="{{ route('sources.show', $src) }}" wire:navigate class="font-medium text-sky-700 hover:underline dark:text-sky-400">{{ $src->label() }}</a>
                                        <span class="ml-1 text-zinc-400">({{ $src->kindLabel() }} · {{ Display::status($src->status) }})</span>
                                    </div>
                                    <button type="button" wire:click="detachSource({{ $src->id }})" class="shrink-0 text-zinc-400 hover:text-rose-600">解除</button>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </div>

                <div class="rounded-lg border border-zinc-200 p-4 dark:border-zinc-800">
                    <h3 class="text-sm font-semibold">未割当の「市場調査」ソース（{{ $d['unassigned_sources']->count() }} 件）</h3>
                    @if ($d['unassigned_sources']->isEmpty())
                        <p class="mt-2 text-xs text-zinc-500">未割当の市場調査ソースはありません。<a href="{{ route('home') }}" wire:navigate class="text-sky-700 underline dark:text-sky-400">取り込み画面</a>でジャンル「市場調査」を選んで追加できます。</p>
                    @else
                        <ul class="mt-2 max-h-48 divide-y divide-zinc-100 overflow-y-auto text-xs dark:divide-zinc-800">
                            @foreach ($d['unassigned_sources'] as $src)
                                <li class="flex items-center justify-between gap-2 py-2">
                                    <span class="truncate">{{ $src->label() }} <span class="text-zinc-400">({{ $src->kindLabel() }})</span></span>
                                    <button type="button" wire:click="attachSource({{ $src->id }})"
                                            class="shrink-0 rounded bg-zinc-900 px-2.5 py-1 text-white hover:bg-zinc-700 dark:bg-white dark:text-zinc-900">
                                        紐付け
                                    </button>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            </div>

            {{-- ペイン強度ランキング & 競合・代替手段マトリクス --}}
            <div class="grid gap-6 lg:grid-cols-2">
                <div class="space-y-3">
                    <h3 class="text-base font-semibold">ペイン強度ランキング（{{ $d['pain_ranking']->count() }} 件）</h3>
                    @if ($d['pain_ranking']->isEmpty())
                        <p class="text-xs text-zinc-500">カテゴリ「顧客ペイン」のノウハウがまだ抽出されていません。</p>
                    @else
                        <ol class="space-y-2">
                            @foreach ($d['pain_ranking']->take(10) as $idx => $item)
                                @php $k = $item['knowhow']; @endphp
                                <li class="rounded-lg border border-zinc-200 p-3 text-sm dark:border-zinc-800">
                                    <div class="flex items-start justify-between gap-2">
                                        <a href="{{ route('knowhows.show', $k) }}" wire:navigate class="font-medium text-sky-700 hover:underline dark:text-sky-400">
                                            #{{ $idx + 1 }} [K{{ $k->id }}] {{ $k->title }}
                                        </a>
                                        <span class="shrink-0 rounded bg-zinc-100 px-2 py-0.5 font-mono text-xs font-semibold dark:bg-zinc-800">強度 {{ $item['strength'] }}</span>
                                    </div>
                                    <div class="mt-1.5 flex flex-wrap gap-2 text-[11px] text-zinc-500">
                                        <span>独立ソース: {{ $item['independent_sources_count'] }}</span>
                                        <span>裏付けエッジ: {{ $item['supporting_edges_count'] }}</span>
                                        @if ($k->isVerified())
                                            <span class="text-emerald-700 dark:text-emerald-400">検証済み</span>
                                        @elseif ($item['chat_unverified'])
                                            <span class="text-amber-700 dark:text-amber-400">チャット未検証</span>
                                        @endif
                                        @if ($item['contradicted'])
                                            <span class="text-rose-600 dark:text-rose-400">矛盾あり</span>
                                        @endif
                                    </div>
                                </li>
                            @endforeach
                        </ol>
                    @endif
                </div>

                <div class="space-y-3">
                    <h3 class="text-base font-semibold">競合・代替手段マトリクス（{{ $d['competitor_matrix']->count() }} 概念）</h3>
                    @if ($d['competitor_matrix']->isEmpty())
                        <p class="text-xs text-zinc-500">競合ツール・組織・手法の概念ノードがまだ紐付いていません。</p>
                    @else
                        <div class="space-y-2">
                            @foreach ($d['competitor_matrix']->take(10) as $entry)
                                @php $concept = $entry['concept']; @endphp
                                <div class="rounded-lg border border-zinc-200 p-3 text-sm dark:border-zinc-800">
                                    <div class="flex items-center justify-between gap-2">
                                        <div>
                                            <span class="font-semibold">{{ $concept->name }}</span>
                                            <span class="ml-1 rounded bg-zinc-100 px-1.5 py-0.5 text-[11px] text-zinc-500 dark:bg-zinc-800">{{ $concept->kind }}</span>
                                        </div>
                                        <div class="flex gap-2 text-[11px] text-zinc-500">
                                            <span>言及 {{ $entry['mentions_count'] }}</span>
                                            <span>競合 {{ $entry['competitor_notes_count'] }}</span>
                                            <span>価格 {{ $entry['pricing_notes_count'] }}</span>
                                            @if ($entry['contradict_count'] > 0)
                                                <span class="text-rose-600 dark:text-rose-400">矛盾 {{ $entry['contradict_count'] }}</span>
                                            @endif
                                        </div>
                                    </div>
                                    @if ($concept->description)
                                        <p class="mt-1 text-xs text-zinc-500">{{ $concept->description }}</p>
                                    @endif
                                    <ul class="mt-2 space-y-1 text-xs">
                                        @foreach ($entry['knowhows'] as $kh)
                                            <li>
                                                <a href="{{ route('knowhows.show', $kh) }}" wire:navigate class="text-sky-700 hover:underline dark:text-sky-400">[K{{ $kh->id }}] {{ $kh->title }}</a>
                                                <span class="text-zinc-400">({{ $kh->category }})</span>
                                            </li>
                                        @endforeach
                                    </ul>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </div>
            </div>

            {{-- 市場調査ブリーフ生成 & 履歴 --}}
            <div class="space-y-4 border-t border-zinc-200 pt-5 dark:border-zinc-800">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h3 class="text-base font-semibold">市場調査ブリーフ（5 項目＋反証＋1 週間検証案）</h3>
                        <p class="text-xs text-zinc-500">テーマ配下のノウハウと関係エッジから Go/No-Go 判断ブリーフを生成し、<code>decision_traces</code> に保存します。</p>
                    </div>
                </div>

                <form wire:submit="generateBrief" class="flex flex-col gap-2 sm:flex-row">
                    <input type="text" wire:model="focusInstruction"
                           placeholder="追加観点（任意）例: 初期費用ゼロで 1 週間以内に LP 検証する案を重視して"
                           class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-950" />
                    <button type="submit" wire:loading.attr="disabled"
                            class="shrink-0 rounded-lg bg-zinc-900 px-4 py-2 text-sm font-medium text-white hover:bg-zinc-700 disabled:opacity-50 dark:bg-white dark:text-zinc-900">
                        <span wire:loading.remove wire:target="generateBrief">ブリーフを生成</span>
                        <span wire:loading wire:target="generateBrief">生成中...</span>
                    </button>
                </form>
                @error('brief')
                    <p class="text-xs text-rose-600 dark:text-rose-400">{{ $message }}</p>
                @enderror

                @if ($d['brief_history']->isNotEmpty())
                    <div class="flex flex-wrap items-center gap-2 text-xs">
                        <span class="text-zinc-500">履歴:</span>
                        @foreach ($d['brief_history'] as $hist)
                            @php $sig = $hist->inputs['go_signal'] ?? null; @endphp
                            <button type="button" wire:click="selectBrief({{ $hist->id }})"
                                    @class([
                                        'rounded-full border px-2.5 py-1 transition',
                                        'border-zinc-900 bg-zinc-900 text-white dark:border-white dark:bg-white dark:text-zinc-900' => $this->activeBrief?->id === $hist->id,
                                        'border-zinc-300 hover:bg-zinc-50 dark:border-zinc-700 dark:hover:bg-zinc-800' => $this->activeBrief?->id !== $hist->id,
                                    ])>
                                #{{ $hist->id }} ({{ Display::datetime($hist->created_at, 'm/d H:i') }}{{ $sig ? ' · '.(ResearchTheme::GO_SIGNAL_LABELS[$sig] ?? $sig) : '' }})
                            </button>
                        @endforeach
                    </div>
                @endif

                @if ($this->activeBrief)
                    @php
                        $briefInputs = $this->activeBrief->inputs ?? [];
                        $briefSignal = $briefInputs['go_signal'] ?? 'cautious';
                        $briefHtml = Display::citations(Display::markdown($briefInputs['summary_md'] ?? ''), collect());
                    @endphp
                    <div class="space-y-4 rounded-xl border border-zinc-200 bg-zinc-50/70 p-5 dark:border-zinc-800 dark:bg-zinc-950/60">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <div class="flex items-center gap-2">
                                <span class="text-xs font-mono text-zinc-500">判断 #{{ $this->activeBrief->id }}</span>
                                <span @class([
                                    'rounded-full px-2.5 py-0.5 text-xs font-semibold',
                                    'bg-emerald-100 text-emerald-800 dark:bg-emerald-950 dark:text-emerald-300' => $briefSignal === 'strong_go',
                                    'bg-sky-100 text-sky-800 dark:bg-sky-950 dark:text-sky-300' => $briefSignal === 'promising',
                                    'bg-amber-100 text-amber-800 dark:bg-amber-950 dark:text-amber-300' => $briefSignal === 'cautious',
                                    'bg-rose-100 text-rose-800 dark:bg-rose-950 dark:text-rose-300' => $briefSignal === 'no_go',
                                ])>判定: {{ ResearchTheme::GO_SIGNAL_LABELS[$briefSignal] ?? $briefSignal }}</span>
                            </div>
                            <span class="text-xs text-zinc-500">{{ Display::datetime($this->activeBrief->created_at) }} · {{ $this->activeBrief->model }}</span>
                        </div>

                        <div class="md-body prose prose-sm max-w-none dark:prose-invert">
                            {!! $briefHtml !!}
                        </div>

                        @if (! empty($briefInputs['key_risks']) || ! empty($briefInputs['next_experiments']))
                            <div class="grid gap-4 border-t border-zinc-200 pt-4 sm:grid-cols-2 dark:border-zinc-800">
                                @if (! empty($briefInputs['key_risks']))
                                    <div>
                                        <h4 class="text-xs font-semibold text-rose-700 dark:text-rose-400">主要リスク・反証</h4>
                                        <ul class="mt-1.5 list-disc space-y-1 pl-4 text-xs">
                                            @foreach ($briefInputs['key_risks'] as $risk)
                                                <li>{{ $risk }}</li>
                                            @endforeach
                                        </ul>
                                    </div>
                                @endif
                                @if (! empty($briefInputs['next_experiments']))
                                    <div>
                                        <h4 class="text-xs font-semibold text-emerald-700 dark:text-emerald-400">1 週間検証アクション</h4>
                                        <ul class="mt-1.5 list-disc space-y-1 pl-4 text-xs">
                                            @foreach ($briefInputs['next_experiments'] as $exp)
                                                <li>{{ $exp }}</li>
                                            @endforeach
                                        </ul>
                                    </div>
                                @endif
                            </div>
                        @endif
                    </div>
                @endif
            </div>
        </section>
    @endif
</div>
