<?php

use App\Actions\AnalyzeSource;
use App\Actions\PasteSourceText;
use App\Models\Assessment;
use App\Models\GraphEdge;
use App\Models\Knowhow;
use App\Models\Source;
use App\Models\TranscriptSegment;
use App\Services\ContextGraph\ImpactAssessmentService;
use App\Services\ContextGraph\ReviewService;
use App\Services\Okf\OkfExporter;
use App\Services\Web\WebPageClient;
use App\Support\Display;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('取り込み詳細')] class extends Component
{
    public Source $source;

    /** @var array<int, string> instruction for estimates, keyed by source id (shared partial, D-0029) */
    public array $instructions = [];

    public string $pastedTitle = '';

    public string $pastedText = '';

    public ?string $okfNotice = null;

    public function mount(Source $source): void
    {
        $this->source = $source->load('currentSummary');
    }

    /** Take the text of a page the server cannot read, and ingest it (D-0037). */
    public function paste(): void
    {
        $this->resetErrorBag('pastedText');

        try {
            app(PasteSourceText::class)($this->source, $this->pastedText, $this->pastedTitle, auth()->user());
            $this->reset('pastedTitle', 'pastedText');
        } catch (DomainException $e) {
            $this->addError('pastedText', $e->getMessage());
        }

        $this->source->refresh();
    }

    /** Export this source and its active know-hows as OKF v0.3 files (D-0038). */
    public function exportOkf(): void
    {
        $exporter = app(OkfExporter::class);
        $result = $exporter->exportSource($this->source, includeKnowhows: true);

        $this->okfNotice = sprintf(
            'OKF を出力しました（出典 1 件・ノウハウ %d 件: %s）。',
            count($result['knowhows']),
            $exporter->relativePathForSource($this->source),
        );
    }

    /** Update the source genre immediately (D-0043). */
    public function setGenre(string $genre): void
    {
        $this->resetErrorBag('genre');

        if ($genre !== '' && ! array_key_exists($genre, Source::GENRES)) {
            $this->addError('genre', '選べないジャンルです。');

            return;
        }

        $this->source->update(['genre' => $genre !== '' ? $genre : null]);
        $this->source->refresh();
    }

    /** Start the summary, know-how extraction and linking; again = a new version (D-0036, P-008). */
    public function analyze(): void
    {
        $this->resetErrorBag('analyze');

        try {
            app(AnalyzeSource::class)($this->source, auth()->user());
        } catch (DomainException $e) {
            $this->addError('analyze', $e->getMessage());
        }

        $this->source->refresh();
    }

    /** Ask Gemini for a cost / risk / benefit estimate of this video (D-0029). */
    public function assess(int $sourceId, string $aspect): void
    {
        try {
            app(ImpactAssessmentService::class)->requestForSource(
                $this->source,
                $aspect,
                auth()->user(),
                (string) ($this->instructions[$this->source->id] ?? ''),
            );
        } catch (DomainException $e) {
            $this->addError("assess.{$this->source->id}", $e->getMessage());

            return;
        }

        $this->resetErrorBag("assess.{$this->source->id}");
        unset($this->assessments);
    }

    /** Latest estimate per aspect for this video, with the segments they cite. */
    #[Computed]
    public function assessments(): array
    {
        $latest = app(ImpactAssessmentService::class)->latestForSources(collect([$this->source->id]));
        $segmentIds = $latest->flatten()->flatMap(fn (Assessment $a) => collect($a->items)->pluck('segment_id'))->filter()->unique();

        return [
            'latest' => $latest,
            'segments' => TranscriptSegment::with('source:id,kind,url,video_id')->whereKey($segmentIds)->get()->keyBy('id'),
            'running' => $latest->flatten()->contains(fn (Assessment $a) => $a->status === 'running'),
        ];
    }

    #[Computed]
    public function knowhows()
    {
        return Knowhow::query()
            ->where('source_id', $this->source->id)
            ->orderByRaw("case status when 'active' then 0 when 'needs_review' then 1 else 2 end")
            ->orderByDesc('confidence')
            ->get();
    }

    /** Edges touching this video's know-how, except the extracted_from edges back to the video. */
    #[Computed]
    public function edges()
    {
        $ids = $this->knowhows->pluck('id')->all();

        return GraphEdge::query()->active()
            ->where('relation', '!=', 'extracted_from')
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('from_type', 'knowhow')->whereIn('from_id', $ids))
                ->orWhere(fn ($q) => $q->where('to_type', 'knowhow')->whereIn('to_id', $ids)))
            ->with(['from', 'to', 'relationType', 'decisionTrace.parent'])
            ->get();
    }

    #[Computed]
    public function pendingCount(): int
    {
        return app(ReviewService::class)->pending()
            ->where('subject_type', 'knowhow')
            ->whereIn('subject_id', $this->knowhows->pluck('id'))
            ->count();
    }

    /** Edges of one know-how, as [edge, other node, arrow]. */
    public function edgesFor(Knowhow $knowhow): array
    {
        return $this->edges
            ->filter(fn ($e) => ($e->from_type === 'knowhow' && $e->from_id === $knowhow->id) || ($e->to_type === 'knowhow' && $e->to_id === $knowhow->id))
            ->map(function ($e) use ($knowhow) {
                $outgoing = $e->from_type === 'knowhow' && $e->from_id === $knowhow->id;

                return [$e, $outgoing ? $e->to : $e->from, $e->relationType?->directed ? ($outgoing ? '→' : '←') : '↔'];
            })
            ->sortBy(fn ($row) => $row[1] instanceof Knowhow ? 0 : 1)
            ->values()
            ->all();
    }
};
?>

<div class="space-y-6">
    {{-- ヘッダ（パンくず・タイトル・メタ情報・通知） --}}
    <header class="space-y-2.5 border-b border-zinc-200 pb-5 dark:border-zinc-800">
        <div class="flex flex-wrap items-center justify-between gap-2 text-xs text-zinc-500">
            <div class="flex items-center gap-2">
                <a href="{{ route('home') }}" wire:navigate class="hover:text-zinc-900 hover:underline dark:hover:text-zinc-200">← 取り込み一覧</a>
                <span class="text-zinc-300 dark:text-zinc-700">/</span>
                <span class="rounded bg-zinc-100 px-2 py-0.5 font-medium text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300">{{ $source->kindLabel() }}</span>
                @if ($source->genre)
                    <span class="rounded border border-zinc-200 px-2 py-0.5 text-zinc-600 dark:border-zinc-700 dark:text-zinc-400">{{ $source->genreLabel() }}</span>
                @endif
            </div>
            <a href="{{ $source->url }}" target="_blank" rel="noopener" class="font-medium text-sky-700 hover:underline dark:text-sky-400">
                {{ $source->isYoutube() ? 'YouTube で見る ↗' : '元のページを開く ↗' }}
            </a>
        </div>

        <h1 class="break-words text-xl font-semibold leading-snug tracking-tight text-zinc-900 sm:text-2xl dark:text-zinc-100">
            {{ $source->label() }}
        </h1>

        <p class="flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-zinc-500 dark:text-zinc-400">
            @if ($source->channel) <span>{{ $source->channel }}</span> @endif
            @if ($source->published_at) <span>· {{ $source->published_at->format('Y-m-d') }}</span> @endif
            @if ($source->duration_sec) <span class="font-mono">· {{ Display::mmss($source->duration_sec) }}</span> @endif
            @if ($source->isYoutube() && $source->transcript_kind !== 'pasted')
                <span>· 字幕: {{ $source->language ?: 'なし' }}（{{ $source->transcript_kind ?: '未取得' }}）</span>
            @elseif ($source->transcript_kind)
                <span>· 本文: {{ $source->transcript_kind === 'pasted' ? '貼り付け' : 'ページから取得' }}</span>
            @endif
        </p>

        @if ($okfNotice)
            <p class="rounded-lg border-l-2 border-emerald-600 bg-emerald-50/80 px-3 py-2 text-xs text-emerald-800 dark:border-emerald-500 dark:bg-emerald-950/60 dark:text-emerald-300">{{ $okfNotice }}</p>
        @endif

        @if ($this->pendingCount > 0)
            <a href="{{ route('review') }}" wire:navigate
               class="inline-flex items-center gap-2 rounded-lg border border-amber-200 bg-amber-50/80 px-3 py-1.5 text-xs font-medium text-amber-900 transition hover:bg-amber-100/70 dark:border-amber-900/70 dark:bg-amber-950/50 dark:text-amber-300">
                <span class="h-1.5 w-1.5 rounded-full bg-amber-500"></span>
                <span>このノウハウに、レビュー待ちの判断が {{ $this->pendingCount }} 件あります →</span>
            </a>
        @endif
    </header>

    {{-- 2 カラム本体（左メイン 68% / 右スティッキーサイド 32%） --}}
    <div class="grid gap-6 lg:grid-cols-12 lg:items-start">
        {{-- 左メインカラム: 本文貼り付け・要約・論点・ノウハウ --}}
        <div class="min-w-0 space-y-6 lg:col-span-8">
            @if ($source->canAcceptPastedText())
                <details @if ($source->status === 'needs_text' || ($source->isYoutube() && $source->transcript_kind === 'none')) open @endif
                         class="rounded-xl border border-zinc-200 bg-white p-5 dark:border-zinc-800 dark:bg-zinc-900">
                    <summary class="cursor-pointer text-base font-semibold text-zinc-900 dark:text-zinc-100">
                        {{ $source->isYoutube() ? '文字起こし・本文を貼り付ける' : '本文を貼り付ける' }}
                    </summary>
                    <p class="mt-2 text-xs leading-relaxed text-zinc-600 dark:text-zinc-400">
                        @if ($source->isYoutube())
                            この動画は字幕を自動取得できませんでした。文字起こしテキストや要約したい本文をここに貼り付けて取り込むと、分析・要約できるようになります。
                        @else
                            チャットや、ログインが必要なページは、サーバーから読めません。元のページで全体を選択（Ctrl+A）してコピーし、ここに貼り付けてください。
                        @endif
                        貼り付けた本文は保存され、検索用データの作成と分析のために Gemini に送られます。パスワードや個人情報は、貼り付ける前に消してください。
                    </p>
                    <form wire:submit="paste" class="mt-3 space-y-2.5">
                        <input type="text" wire:model="pastedTitle" maxlength="250" placeholder="タイトル（任意。空欄なら今のまま）"
                               class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-950">
                        <textarea wire:model="pastedText" rows="10" maxlength="{{ WebPageClient::MAX_TEXT_CHARS }}" placeholder="{{ $source->isYoutube() ? '文字起こし・本文' : '本文' }}"
                                  class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-950"></textarea>
                        @error('pastedText') <p class="text-xs text-rose-600 dark:text-rose-400">{{ $message }}</p> @enderror
                        <button type="submit" wire:loading.attr="disabled" wire:target="paste" @disabled($source->isRunning())
                                class="rounded-lg bg-zinc-900 px-4 py-2 text-xs font-medium text-white hover:bg-zinc-700 disabled:opacity-50 dark:bg-white dark:text-zinc-900">
                            {{ $source->pasted_text === null ? 'この本文を取り込む' : 'この本文で取り込み直す' }}
                        </button>
                    </form>
                </details>
            @endif

            @if ($summary = $source->currentSummary)
                <section class="rounded-xl border border-zinc-200 bg-white p-6 dark:border-zinc-800 dark:bg-zinc-900">
                    <div class="mb-4 flex items-center justify-between gap-2">
                        <h2 class="text-base font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">要約</h2>
                        <span class="rounded bg-zinc-100 px-2 py-0.5 font-mono text-[11px] text-zinc-500 dark:bg-zinc-800 dark:text-zinc-400">v{{ $summary->version }} · {{ $summary->model }}</span>
                    </div>

                    {{-- TL;DR 強調コールアウト --}}
                    <div class="mb-5 rounded-lg border-l-2 border-zinc-900 bg-zinc-50 px-4 py-3 text-[15px] font-medium leading-relaxed text-zinc-900 dark:border-zinc-200 dark:bg-zinc-950/70 dark:text-zinc-100">
                        {{ $summary->tldr }}
                    </div>

                    <div class="md-body text-sm">{!! Display::markdown($summary->body_md) !!}</div>

                    @if (! empty($summary->key_points))
                        <div class="mt-6 border-t border-zinc-100 pt-5 dark:border-zinc-800">
                            <h3 class="mb-3 text-sm font-semibold text-zinc-900 dark:text-zinc-100">重要な論点</h3>
                            <ul class="divide-y divide-zinc-100 text-sm dark:divide-zinc-800/80">
                                @foreach ($summary->key_points as $point)
                                    <li class="flex items-start gap-3 py-2 first:pt-0 last:pb-0">
                                        <a href="{{ $source->linkAt($point['start_sec']) }}" target="_blank" rel="noopener"
                                           class="mt-0.5 w-20 shrink-0 rounded bg-zinc-100 px-2 py-0.5 text-center font-mono text-xs text-zinc-700 transition hover:bg-zinc-200 hover:text-zinc-900 dark:bg-zinc-800 dark:text-zinc-300 dark:hover:bg-zinc-700">
                                            {{ $source->positionLabel($point['start_sec']) }}
                                        </a>
                                        <span class="leading-relaxed text-zinc-700 dark:text-zinc-300">{{ $point['text'] }}</span>
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    @endif
                </section>
            @endif

            {{-- 抽出ノウハウ一覧 --}}
            <section class="space-y-3">
                <div class="flex items-center justify-between">
                    <h2 class="text-base font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">ノウハウ（{{ $this->knowhows->count() }} 件）</h2>
                </div>

                @if ($this->knowhows->isEmpty())
                    <p class="rounded-xl border border-dashed border-zinc-300 p-6 text-center text-sm text-zinc-500 dark:border-zinc-700">
                        まだノウハウは抽出されていません。右側の「分析する」から抽出を実行してください。
                    </p>
                @else
                    <div class="space-y-3">
                        @foreach ($this->knowhows as $knowhow)
                            <article wire:key="k-{{ $knowhow->id }}"
                                     class="rounded-xl border border-zinc-200 bg-white p-5 transition hover:border-zinc-300 dark:border-zinc-800 dark:bg-zinc-900 dark:hover:border-zinc-700">
                                <div class="flex flex-wrap items-start justify-between gap-2">
                                    <a href="{{ route('knowhows.show', $knowhow) }}" wire:navigate
                                       class="text-[15px] font-semibold leading-snug text-zinc-900 hover:text-sky-700 hover:underline dark:text-zinc-100 dark:hover:text-sky-400">
                                        {{ $knowhow->title }}
                                    </a>
                                    <div class="flex shrink-0 items-center gap-1.5 text-[11px]">
                                        <span class="rounded bg-zinc-100 px-2 py-0.5 font-medium text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300">{{ $knowhow->category }}</span>
                                        <span class="font-mono text-zinc-500">確信度 {{ number_format($knowhow->confidence, 2) }}</span>
                                        @if ($knowhow->isVerified())
                                            <span class="inline-flex items-center gap-1 rounded bg-emerald-50 px-1.5 py-0.5 font-medium text-emerald-700 dark:bg-emerald-950/60 dark:text-emerald-300">
                                                <span class="h-1.5 w-1.5 rounded-full bg-emerald-500"></span>検証済
                                            </span>
                                        @endif
                                    </div>
                                </div>

                                @if ($knowhow->status !== 'active')
                                    <p class="mt-1.5 text-xs text-amber-700 dark:text-amber-400">
                                        状態: {{ $knowhow->status }}@if ($knowhow->merged_into_id)（<a href="{{ route('knowhows.show', $knowhow->merged_into_id) }}" wire:navigate class="underline">#{{ $knowhow->merged_into_id }}</a> に統合）@endif
                                    </p>
                                @endif

                                <div class="md-body mt-2.5 text-sm">{!! Display::markdown($knowhow->body) !!}</div>

                                @if (! empty($knowhow->evidence))
                                    <div class="mt-3 flex flex-wrap gap-1.5 text-xs">
                                        @foreach ($knowhow->evidence as $ev)
                                            <a href="{{ $source->linkAt($ev['start_sec'], $ev['quote_short'] ?? null) }}" target="_blank" rel="noopener"
                                               class="inline-flex items-baseline gap-1 rounded-md border border-zinc-200 bg-zinc-50 px-2 py-0.5 text-zinc-700 transition hover:border-zinc-300 hover:bg-zinc-100 dark:border-zinc-800 dark:bg-zinc-950 dark:text-zinc-300 dark:hover:border-zinc-700"
                                               title="{{ $ev['quote_short'] ?? '' }}">
                                                <span class="font-mono text-[11px] text-zinc-500">{{ $source->positionLabel($ev['start_sec']) }}</span>
                                                @if (! empty($ev['quote_short']))
                                                    <span class="max-w-md truncate">「{{ $ev['quote_short'] }}」</span>
                                                @endif
                                            </a>
                                        @endforeach
                                    </div>
                                @endif

                                @php $rows = $this->edgesFor($knowhow); @endphp
                                @if ($rows)
                                    <ul class="mt-3.5 space-y-1.5 border-t border-zinc-100 pt-3 text-xs dark:border-zinc-800">
                                        @foreach ($rows as [$edge, $other, $arrow])
                                            <li x-data="{ open: false }" wire:key="e-{{ $edge->id }}-{{ $knowhow->id }}">
                                                <div class="flex flex-wrap items-center gap-2">
                                                    <span class="rounded bg-zinc-100 px-1.5 py-0.5 font-medium text-zinc-600 dark:bg-zinc-800 dark:text-zinc-300">{{ $arrow }} {{ $edge->relationType?->label_ja ?? $edge->relation }}</span>
                                                    @if ($other instanceof Knowhow)
                                                        <a href="{{ route('knowhows.show', $other) }}" wire:navigate class="text-zinc-800 hover:text-sky-700 hover:underline dark:text-zinc-200 dark:hover:text-sky-400">{{ $other->title }}</a>
                                                    @else
                                                        <span class="text-zinc-600 dark:text-zinc-400">{{ $other?->name ?? $other?->title ?? '?' }}</span>
                                                    @endif
                                                    <button type="button" @click="open = !open" class="text-[11px] text-sky-700 hover:underline dark:text-sky-400">なぜ？</button>
                                                </div>
                                                <div x-show="open" x-cloak class="mt-2">
                                                    <x-edge-reason :edge="$edge" />
                                                </div>
                                            </li>
                                        @endforeach
                                    </ul>
                                @endif
                            </article>
                        @endforeach
                    </div>
                @endif
            </section>
        </div>

        {{-- 右スティッキーサイドバー: サムネイル・分析・ジャンル/OKF・費用/リスク/利益予想 --}}
        <aside class="space-y-4 lg:sticky lg:top-6 lg:col-span-4">
            {{-- 分析ステータス＆サムネイル --}}
            <section @if ($source->isRunning()) wire:poll.3s @endif class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-800 dark:bg-zinc-900">
                <a href="{{ $source->url }}" target="_blank" rel="noopener"
                   class="block overflow-hidden rounded-lg bg-zinc-100 dark:bg-zinc-800">
                    <x-source-thumbnail :source="$source" />
                </a>

                <div class="mt-4 flex items-center justify-between gap-2">
                    <h2 class="text-sm font-semibold text-zinc-900 dark:text-zinc-100">分析</h2>
                    <span @class([
                        'inline-flex items-center gap-1.5 rounded-full px-2 py-0.5 text-[11px] font-medium',
                        'bg-emerald-50 text-emerald-700 dark:bg-emerald-950/60 dark:text-emerald-300' => $source->status === 'done',
                        'bg-amber-50 text-amber-800 dark:bg-amber-950/60 dark:text-amber-300' => $source->isRunning() || $source->status === 'needs_text',
                        'bg-rose-50 text-rose-700 dark:bg-rose-950/60 dark:text-rose-300' => $source->status === 'failed',
                        'bg-zinc-100 text-zinc-600 dark:bg-zinc-800 dark:text-zinc-300' => ! in_array($source->status, ['done', 'failed', 'needs_text'], true) && ! $source->isRunning(),
                    ])>
                        {{ Display::status($source->status) }}
                    </span>
                </div>

                <p class="mt-1.5 text-xs leading-relaxed text-zinc-500 dark:text-zinc-400">
                    @if ($source->currentSummary)
                        再分析すると、要約は新しい版になり、ノウハウも抽出し直します。
                    @elseif ($source->status === 'needs_text')
                        左の欄に本文を貼り付けて取り込むと、分析できるようになります。
                    @else
                        まだ分析していません。「分析する」を押すと、要約・ノウハウの抽出・関係付けを行います。
                    @endif
                </p>

                @if ($source->error) <p class="mt-2 text-xs text-rose-600 dark:text-rose-400">{{ $source->error }}</p> @endif
                @error('analyze') <p class="mt-2 text-xs text-rose-600 dark:text-rose-400">{{ $message }}</p> @enderror

                <button type="button" wire:click="analyze" wire:loading.attr="disabled" wire:target="analyze" @disabled($source->isRunning() || $source->status === 'needs_text')
                        class="mt-3 w-full rounded-lg bg-zinc-900 px-3 py-2 text-xs font-medium text-white transition hover:bg-zinc-700 disabled:opacity-50 dark:bg-white dark:text-zinc-900 dark:hover:bg-zinc-200">
                    {{ $source->currentSummary ? '再分析する' : '分析する' }}
                </button>
            </section>

            {{-- ジャンル・OKF 操作 --}}
            <section class="space-y-3 rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-800 dark:bg-zinc-900">
                <div>
                    <label class="block text-xs font-medium text-zinc-500">ジャンル</label>
                    <select wire:change="setGenre($event.target.value)" aria-label="ジャンル"
                            class="mt-1 w-full rounded-lg border border-zinc-300 bg-white px-2.5 py-1.5 text-xs text-zinc-800 dark:border-zinc-700 dark:bg-zinc-950 dark:text-zinc-200">
                        <option value="" @selected($source->genre === null)>選択無し</option>
                        @foreach (Source::GENRES as $key => $label)
                            <option value="{{ $key }}" @selected($source->genre === $key)>{{ $label }}</option>
                        @endforeach
                    </select>
                    @error('genre') <p class="mt-1 text-xs text-rose-600 dark:text-rose-400">{{ $message }}</p> @enderror
                </div>

                <div class="grid grid-cols-2 gap-2 border-t border-zinc-100 pt-3 dark:border-zinc-800">
                    <button type="button" wire:click="exportOkf" wire:loading.attr="disabled" wire:target="exportOkf"
                            class="rounded-lg border border-zinc-300 bg-white px-2.5 py-1.5 text-center text-xs font-medium text-zinc-700 transition hover:bg-zinc-50 disabled:opacity-50 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-200 dark:hover:bg-zinc-800">
                        OKF 出力
                    </button>
                    <a href="{{ route('sources.okf', $source) }}"
                       class="rounded-lg border border-zinc-300 bg-white px-2.5 py-1.5 text-center text-xs font-medium text-zinc-700 transition hover:bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-200 dark:hover:bg-zinc-800">
                        OKF ダウンロード
                    </a>
                </div>
            </section>

            {{-- 費用・リスク・利益の予想 --}}
            @if ($source->currentSummary)
                <section class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-800 dark:bg-zinc-900">
                    <h2 class="text-sm font-semibold text-zinc-900 dark:text-zinc-100">費用・リスク・利益の予想</h2>
                    <p class="mt-1 text-xs leading-relaxed text-zinc-500 dark:text-zinc-400">
                        このノウハウを実践する場合の見積もりです。ボタンを押したときだけ Gemini を呼びます。
                    </p>
                    <div @if ($this->assessments['running']) wire:poll.4s @endif class="mt-3 space-y-2">
                        @include('partials.assessment-panel', ['traceId' => $source->id, 'assessments' => $this->assessments])
                    </div>
                </section>
            @endif
        </aside>
    </div>
</div>
