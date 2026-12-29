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

<div class="space-y-8">
    <header>
        <a href="{{ route('home') }}" wire:navigate class="text-sm text-zinc-500 hover:underline">← 取り込み一覧</a>
        <h1 class="mt-2 break-words text-2xl font-semibold">{{ $source->label() }}</h1>
        <p class="mt-1 text-sm text-zinc-500">
            {{ $source->kindLabel() }}
            @if ($source->channel) · {{ $source->channel }} @endif
            @if ($source->published_at) · {{ $source->published_at->format('Y-m-d') }} @endif
            @if ($source->duration_sec) · {{ Display::mmss($source->duration_sec) }} @endif
            @if ($source->isYoutube() && $source->transcript_kind !== 'pasted')
                · 字幕: {{ $source->language ?: 'なし' }}（{{ $source->transcript_kind ?: '未取得' }}）
            @elseif ($source->transcript_kind)
                · 本文: {{ $source->transcript_kind === 'pasted' ? '貼り付け' : 'ページから取得' }}
            @endif
            · <a href="{{ $source->url }}" target="_blank" rel="noopener" class="text-sky-700 hover:underline dark:text-sky-400">{{ $source->isYoutube() ? 'YouTube で見る' : '元のページを開く' }}</a>
        </p>
        <div class="mt-3 flex flex-wrap items-center gap-2">
            <label class="flex items-center gap-1.5 text-xs text-zinc-500">
                <span>ジャンル</span>
                <select wire:change="setGenre($event.target.value)" aria-label="ジャンル"
                        class="rounded-lg border border-zinc-300 bg-white px-2.5 py-1.5 text-xs text-zinc-800 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-200">
                    <option value="" @selected($source->genre === null)>選択無し</option>
                    @foreach (Source::GENRES as $key => $label)
                        <option value="{{ $key }}" @selected($source->genre === $key)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <button type="button" wire:click="exportOkf" wire:loading.attr="disabled" wire:target="exportOkf"
                    class="rounded-lg border border-zinc-300 bg-white px-3 py-1.5 text-xs font-medium text-zinc-700 hover:bg-zinc-50 disabled:opacity-50 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-200 dark:hover:bg-zinc-800">
                OKF 出力
            </button>
            <a href="{{ route('sources.okf', $source) }}"
               class="rounded-lg border border-zinc-300 bg-white px-3 py-1.5 text-xs font-medium text-zinc-700 hover:bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-200 dark:hover:bg-zinc-800">
                OKF ダウンロード
            </a>
        </div>
        @error('genre') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
        @if ($okfNotice)
            <p class="mt-2 rounded-lg bg-emerald-50 px-3 py-2 text-sm text-emerald-800 dark:bg-emerald-950 dark:text-emerald-300">{{ $okfNotice }}</p>
        @endif
        @if ($this->pendingCount > 0)
            <a href="{{ route('review') }}" wire:navigate class="mt-3 inline-block rounded-lg bg-amber-50 px-3 py-1.5 text-sm text-amber-800 hover:underline dark:bg-amber-950 dark:text-amber-300">
                このノウハウに、レビュー待ちの判断が {{ $this->pendingCount }} 件あります →
            </a>
        @endif
    </header>

    {{-- Poll only while a job is running for this source. --}}
    <section @if ($source->isRunning()) wire:poll.3s @endif class="rounded-xl border border-zinc-200 bg-white p-6 dark:border-zinc-800 dark:bg-zinc-900">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-start">
            {{-- Same thumbnail as the ingest list, linked to the original. --}}
            <a href="{{ $source->url }}" target="_blank" rel="noopener"
               class="block w-40 shrink-0 overflow-hidden rounded-md bg-zinc-100 dark:bg-zinc-800">
                <x-source-thumbnail :source="$source" />
            </a>
            <div class="min-w-0 flex-1">
                <div class="flex items-center justify-between gap-4">
                    <h2 class="text-lg font-semibold">分析 <span class="text-xs font-normal text-zinc-500">{{ Display::status($source->status) }}</span></h2>
                    <button type="button" wire:click="analyze" wire:loading.attr="disabled" wire:target="analyze" @disabled($source->isRunning() || $source->status === 'needs_text')
                            class="shrink-0 rounded-lg bg-zinc-900 px-3 py-1.5 text-sm font-medium text-white hover:bg-zinc-700 disabled:opacity-50 dark:bg-white dark:text-zinc-900">
                        {{ $source->currentSummary ? '再分析する' : '分析する' }}
                    </button>
                </div>
                <p class="mt-1 text-sm text-zinc-600 dark:text-zinc-400">
                    @if ($source->currentSummary)
                        再分析すると、要約は新しい版になり、ノウハウも抽出し直します。
                    @elseif ($source->status === 'needs_text')
                        下の欄に本文を貼り付けて取り込むと、分析できるようになります。
                    @else
                        まだ分析していません。「分析する」を押すと、要約・ノウハウの抽出・関係付けを行います。
                    @endif
                </p>
                @if ($source->error) <p class="mt-1 text-sm text-red-600">{{ $source->error }}</p> @endif
                @error('analyze') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
            </div>
        </div>
    </section>

    @if ($source->canAcceptPastedText())
        <details @if ($source->status === 'needs_text' || ($source->isYoutube() && $source->transcript_kind === 'none')) open @endif class="rounded-xl border border-zinc-200 bg-white p-6 dark:border-zinc-800 dark:bg-zinc-900">
            <summary class="cursor-pointer text-lg font-semibold">{{ $source->isYoutube() ? '文字起こし・本文を貼り付ける' : '本文を貼り付ける' }}</summary>
            <p class="mt-2 text-sm text-zinc-600 dark:text-zinc-400">
                @if ($source->isYoutube())
                    この動画は字幕を自動取得できませんでした。文字起こしテキストや要約したい本文をここに貼り付けて取り込むと、分析・要約できるようになります。
                @else
                    チャットや、ログインが必要なページは、サーバーから読めません。元のページで全体を選択（Ctrl+A）してコピーし、ここに貼り付けてください。
                @endif
                貼り付けた本文は保存され、検索用データの作成と分析のために Gemini に送られます。パスワードや個人情報は、貼り付ける前に消してください。
            </p>
            <form wire:submit="paste" class="mt-3 space-y-2">
                <input type="text" wire:model="pastedTitle" maxlength="250" placeholder="タイトル（任意。空欄なら今のまま）"
                       class="w-full rounded-lg border border-zinc-300 px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-950">
                <textarea wire:model="pastedText" rows="10" maxlength="{{ WebPageClient::MAX_TEXT_CHARS }}" placeholder="{{ $source->isYoutube() ? '文字起こし・本文' : '本文' }}"
                          class="w-full rounded-lg border border-zinc-300 px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-950"></textarea>
                @error('pastedText') <p class="text-sm text-red-600">{{ $message }}</p> @enderror
                <button type="submit" wire:loading.attr="disabled" wire:target="paste" @disabled($source->isRunning())
                        class="rounded-lg bg-zinc-900 px-3 py-1.5 text-sm font-medium text-white hover:bg-zinc-700 disabled:opacity-50 dark:bg-white dark:text-zinc-900">
                    {{ $source->pasted_text === null ? 'この本文を取り込む' : 'この本文で取り込み直す' }}
                </button>
            </form>
        </details>
    @endif

    @if ($summary = $source->currentSummary)
        <section class="rounded-xl border border-zinc-200 bg-white p-6 dark:border-zinc-800 dark:bg-zinc-900">
            <h2 class="mb-2 text-lg font-semibold">要約 <span class="text-xs font-normal text-zinc-500">v{{ $summary->version }} · {{ $summary->model }}</span></h2>
            <p class="mb-4 rounded-lg bg-zinc-50 p-3 font-medium dark:bg-zinc-950">{{ $summary->tldr }}</p>
            <div class="md-body text-sm">{!! Display::markdown($summary->body_md) !!}</div>

            @if (! empty($summary->key_points))
                <h3 class="mb-2 mt-6 font-semibold">重要な論点</h3>
                <ul class="space-y-1 text-sm">
                    @foreach ($summary->key_points as $point)
                        <li class="flex gap-3">
                            <a href="{{ $source->linkAt($point['start_sec']) }}" target="_blank" rel="noopener"
                               class="w-20 shrink-0 font-mono text-rose-700 hover:underline dark:text-rose-400">{{ $source->positionLabel($point['start_sec']) }}</a>
                            <span>{{ $point['text'] }}</span>
                        </li>
                    @endforeach
                </ul>
            @endif

            <h3 class="mb-2 mt-6 font-semibold">費用・リスク・利益の予想</h3>
            <p class="mb-2 text-xs text-zinc-500">このノウハウを実践する場合の見積もりです。ボタンを押したときだけ Gemini を呼びます。</p>
            {{-- Poll only while an estimate is running. --}}
            <div @if ($this->assessments['running']) wire:poll.4s @endif class="space-y-2">
                @include('partials.assessment-panel', ['traceId' => $source->id, 'assessments' => $this->assessments])
            </div>
        </section>
    @endif

    <section>
        <h2 class="mb-3 text-lg font-semibold">ノウハウ（{{ $this->knowhows->count() }} 件）</h2>
        <div class="space-y-4">
            @foreach ($this->knowhows as $knowhow)
                <article wire:key="k-{{ $knowhow->id }}" class="rounded-xl border border-zinc-200 bg-white p-5 dark:border-zinc-800 dark:bg-zinc-900">
                    <div class="flex items-start justify-between gap-4">
                        <a href="{{ route('knowhows.show', $knowhow) }}" wire:navigate class="font-semibold hover:underline">{{ $knowhow->title }}</a>
                        <span class="shrink-0 text-xs text-zinc-500">{{ $knowhow->category }} · 確信度 {{ number_format($knowhow->confidence, 2) }}</span>
                    </div>
                    @if ($knowhow->status !== 'active')
                        <p class="mt-1 text-xs text-amber-700">状態: {{ $knowhow->status }}@if ($knowhow->merged_into_id)（<a href="{{ route('knowhows.show', $knowhow->merged_into_id) }}" class="underline">#{{ $knowhow->merged_into_id }}</a> に統合）@endif</p>
                    @endif
                    <p class="mt-2 text-sm text-zinc-700 dark:text-zinc-300">{{ $knowhow->body }}</p>

                    @if (! empty($knowhow->evidence))
                        <div class="mt-2 flex flex-wrap gap-2 text-xs">
                            @foreach ($knowhow->evidence as $ev)
                                <a href="{{ $source->linkAt($ev['start_sec'], $ev['quote_short'] ?? null) }}" target="_blank" rel="noopener"
                                   class="rounded bg-rose-50 px-2 py-0.5 text-rose-800 hover:underline dark:bg-rose-950 dark:text-rose-300"
                                   title="{{ $ev['quote_short'] ?? '' }}">{{ $source->positionLabel($ev['start_sec']) }}@if (! empty($ev['quote_short'])) 「{{ $ev['quote_short'] }}」@endif</a>
                            @endforeach
                        </div>
                    @endif

                    @php $rows = $this->edgesFor($knowhow); @endphp
                    @if ($rows)
                        <ul class="mt-3 space-y-1 border-t border-zinc-100 pt-3 text-sm dark:border-zinc-800">
                            @foreach ($rows as [$edge, $other, $arrow])
                                <li x-data="{ open: false }" wire:key="e-{{ $edge->id }}-{{ $knowhow->id }}">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <span class="rounded bg-zinc-100 px-1.5 text-xs dark:bg-zinc-800">{{ $arrow }} {{ $edge->relationType?->label_ja ?? $edge->relation }}</span>
                                        @if ($other instanceof Knowhow)
                                            <a href="{{ route('knowhows.show', $other) }}" wire:navigate class="hover:underline">{{ $other->title }}</a>
                                        @else
                                            <span class="text-zinc-600 dark:text-zinc-400">{{ $other?->name ?? $other?->title ?? '?' }}</span>
                                        @endif
                                        <button type="button" @click="open = !open" class="text-xs text-sky-700 hover:underline dark:text-sky-400">なぜ？</button>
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
    </section>
</div>
