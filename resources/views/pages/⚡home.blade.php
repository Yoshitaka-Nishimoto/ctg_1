<?php

use App\Actions\AnalyzeSource;
use App\Actions\IngestUrl;
use App\Models\Source;
use App\Support\Display;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('取り込み')] class extends Component
{
    use WithPagination;

    private const GENRE_NONE = 'none';

    public string $url = '';

    public string $ingestGenre = '';

    public bool $reingest = false;

    /** 一覧のジャンル絞り込み（'' = すべて、'none' = 選択無し、または Source::GENRES のキー）。 */
    #[Url]
    public string $genre = '';

    public ?string $notice = null;

    public function mount(): void
    {
        $this->updatedGenre();
    }

    public function updatedGenre(): void
    {
        if ($this->genre !== '' && $this->genre !== self::GENRE_NONE && ! array_key_exists($this->genre, Source::GENRES)) {
            $this->genre = '';
        }

        $this->resetPage();
    }

    public function ingest(): void
    {
        $this->validate([
            'url' => ['required', 'string', 'max:500'],
            'ingestGenre' => ['nullable', 'string', Rule::in(array_keys(Source::GENRES))],
        ], [], ['url' => 'URL', 'ingestGenre' => 'ジャンル']);

        try {
            ['source' => $source, 'queued' => $queued] = app(IngestUrl::class)(
                $this->url,
                auth()->user(),
                $this->reingest,
                $this->ingestGenre !== '' ? $this->ingestGenre : null,
            );
        } catch (InvalidArgumentException $e) {
            $this->addError('url', $e->getMessage());

            return;
        }

        // The server cannot read it (LLM chat, login): go straight to where the text is pasted.
        if ($source->status === 'needs_text') {
            $this->redirectRoute('sources.show', $source, navigate: true);

            return;
        }

        $this->notice = $queued
            ? "取り込みを開始しました（#{$source->id}）。状態は下の一覧で自動更新されます。"
            : "この URL はすでに取り込まれています（#{$source->id}）。もう一度取り込む場合は「再取り込み」にチェックを入れてください。";

        $this->reset('url', 'ingestGenre', 'reingest');
        $this->resetPage();
        unset($this->sources);
    }

    /** カードで選んだジャンルをすぐ保存する。空を選ぶと「選択無し」に戻す（D-0043）。 */
    public function setGenre(int $sourceId, string $genre): void
    {
        $this->resetErrorBag("genre.{$sourceId}");

        if ($genre !== '' && ! array_key_exists($genre, Source::GENRES)) {
            $this->addError("genre.{$sourceId}", '選べないジャンルです。');

            return;
        }

        Source::findOrFail($sourceId)->update(['genre' => $genre !== '' ? $genre : null]);
        unset($this->sources);
    }

    /** Start the summary, know-how extraction and linking of one ingested video (D-0036). */
    public function analyze(int $sourceId): void
    {
        $this->resetErrorBag("analyze.{$sourceId}");

        try {
            app(AnalyzeSource::class)(Source::findOrFail($sourceId), auth()->user());
        } catch (DomainException $e) {
            $this->addError("analyze.{$sourceId}", $e->getMessage());
        }

        unset($this->sources);
    }

    /**
     * @return LengthAwarePaginator<int, Source>
     */
    #[Computed]
    public function sources(): LengthAwarePaginator
    {
        return Source::query()
            ->withCount(['knowhows' => fn ($q) => $q->where('status', 'active')])
            ->with('currentSummary:id,source_id,tldr')
            ->when($this->genre === self::GENRE_NONE, fn ($q) => $q->whereNull('genre'))
            ->when(array_key_exists($this->genre, Source::GENRES), fn ($q) => $q->where('genre', $this->genre))
            ->latest('id')
            ->paginate(12);
    }

    #[Computed]
    public function busy(): bool
    {
        return $this->sources->getCollection()->contains(fn (Source $s) => $s->isRunning());
    }
};
?>

<div class="space-y-8">
    <section class="rounded-xl border border-zinc-200 bg-white p-6 dark:border-zinc-800 dark:bg-zinc-900">
        <h1 class="mb-1 text-xl font-semibold">動画・Web ページ・チャットを取り込む</h1>
        <p class="mb-4 text-sm text-zinc-600 dark:text-zinc-400">YouTube 動画の字幕、Web ページの本文、ChatGPT・Claude などのチャットを取り込みます。チャットやログインが必要なページは、次の画面で本文を貼り付けます。要約・ノウハウの抽出・関係付けは、取り込みのあとに一覧の「分析する」を押すと始まります。</p>

        <form wire:submit="ingest" class="space-y-3">
            <div class="flex flex-col gap-2 sm:flex-row">
                <input type="text" wire:model="url" placeholder="https://...（YouTube・Web サイト・ChatGPT や Claude のチャット）"
                       class="w-full rounded-lg border border-zinc-300 px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-950">
                <select wire:model="ingestGenre" aria-label="取り込むサイトのジャンル"
                        class="shrink-0 rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-950">
                    <option value="">選択無し</option>
                    @foreach (Source::GENRES as $key => $label)
                        <option value="{{ $key }}">{{ $label }}</option>
                    @endforeach
                </select>
                <button type="submit" wire:loading.attr="disabled"
                        class="shrink-0 rounded-lg bg-zinc-900 px-4 py-2 text-sm font-medium text-white hover:bg-zinc-700 disabled:opacity-50 dark:bg-white dark:text-zinc-900">
                    取り込む
                </button>
            </div>
            @error('url') <p class="text-sm text-red-600">{{ $message }}</p> @enderror
            @error('ingestGenre') <p class="text-sm text-red-600">{{ $message }}</p> @enderror
            <label class="flex items-center gap-2 text-sm text-zinc-600 dark:text-zinc-400">
                <input type="checkbox" wire:model="reingest"> 取り込み済みでも再取り込みする（字幕・本文を取り直します。要約は、もう一度分析すると新しい版になります）
            </label>
        </form>

        @if ($notice)
            <p class="mt-4 rounded-lg bg-sky-50 px-3 py-2 text-sm text-sky-800 dark:bg-sky-950 dark:text-sky-200">{{ $notice }}</p>
        @endif
    </section>

    <section @if ($this->busy) wire:poll.3s @endif>
        <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
            <h2 class="text-lg font-semibold">取り込み一覧</h2>
            <select wire:model.live="genre" aria-label="ジャンルで絞り込む"
                    class="rounded-lg border border-zinc-300 bg-white px-3 py-1.5 text-sm dark:border-zinc-700 dark:bg-zinc-900">
                <option value="">すべてのジャンル</option>
                <option value="none">選択無し</option>
                @foreach (Source::GENRES as $key => $label)
                    <option value="{{ $key }}">{{ $label }}</option>
                @endforeach
            </select>
        </div>

        @if ($this->sources->isEmpty() && $genre !== '')
            <p class="rounded-xl border border-zinc-200 bg-white p-6 text-sm text-zinc-500 dark:border-zinc-800 dark:bg-zinc-900">このジャンルの取り込みはありません。</p>
        @elseif ($this->sources->isEmpty())
            <p class="rounded-xl border border-zinc-200 bg-white p-6 text-sm text-zinc-500 dark:border-zinc-800 dark:bg-zinc-900">まだ何も取り込んでいません。上のフォームから URL を入力してください。</p>
        @else
            <ul class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                @foreach ($this->sources as $source)
                    <li wire:key="source-{{ $source->id }}" class="flex flex-col overflow-hidden rounded-xl border border-zinc-200 bg-white transition hover:border-zinc-300 dark:border-zinc-800 dark:bg-zinc-900 dark:hover:border-zinc-700">
                        {{-- YouTube thumbnail as in video_manager (16:9 crop of hqdefault), or the page's og:image. --}}
                        <a href="{{ $source->hasDetailPage() ? route('sources.show', $source) : $source->url }}"
                           @if ($source->hasDetailPage()) wire:navigate @else target="_blank" rel="noopener" @endif
                           class="block flex-1">
                            <div class="w-full overflow-hidden bg-zinc-100 dark:bg-zinc-800">
                                <x-source-thumbnail :source="$source" loading="lazy" />
                            </div>
                            <div class="space-y-1.5 p-3">
                                <div class="flex items-start justify-between gap-2">
                                    <p class="line-clamp-2 text-sm font-medium">{{ $source->label() }}</p>
                                    <span @class([
                                        'shrink-0 rounded-full px-2 py-0.5 text-[11px] font-medium',
                                        'bg-emerald-100 text-emerald-800 dark:bg-emerald-950 dark:text-emerald-300' => $source->status === 'done',
                                        'bg-zinc-100 text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300' => $source->status === 'ready',
                                        'bg-red-100 text-red-800 dark:bg-red-950 dark:text-red-300' => $source->status === 'failed',
                                        'bg-amber-100 text-amber-800 dark:bg-amber-950 dark:text-amber-300' => ! in_array($source->status, ['ready', 'done', 'failed']),
                                    ])>{{ Display::status($source->status) }}</span>
                                </div>
                                <div class="text-xs text-zinc-500">
                                    <span class="mr-1 rounded-full border border-zinc-300 px-1.5 dark:border-zinc-700">{{ $source->kindLabel() }}</span>
                                    @if ($source->channel) {{ $source->channel }} @endif
                                    @if ($source->duration_sec) · {{ Display::mmss($source->duration_sec) }} @endif
                                </div>
                                <div class="text-xs text-zinc-500">
                                    <span title="取り込み日時">{{ Display::datetime($source->created_at) }}</span>
                                    · ノウハウ {{ $source->knowhows_count }} 件
                                </div>
                                @if ($source->currentSummary)
                                    <p class="line-clamp-2 text-xs text-zinc-600 dark:text-zinc-400">{{ $source->currentSummary->tldr }}</p>
                                @endif
                                @if ($source->error)
                                    <p class="line-clamp-2 text-xs text-red-600">{{ $source->error }}</p>
                                @endif
                            </div>
                        </a>

                        {{-- リンクの中に置くと選ぶときに画面が移るため、リンクの外に置く。 --}}
                        <div class="space-y-2 border-t border-zinc-100 px-3 py-2.5 dark:border-zinc-800">
                            <select
                                wire:change="setGenre({{ $source->id }}, $event.target.value)"
                                aria-label="「{{ $source->label() }}」のジャンル"
                                class="w-full rounded-md border border-zinc-300 bg-white px-2 py-1 text-xs dark:border-zinc-700 dark:bg-zinc-950"
                            >
                                <option value="" @selected($source->genre === null)>選択無し</option>
                                @foreach (Source::GENRES as $key => $label)
                                    <option wire:key="source-{{ $source->id }}-genre-{{ $key }}" value="{{ $key }}" @selected($source->genre === $key)>{{ $label }}</option>
                                @endforeach
                            </select>
                            @error("genre.{$source->id}") <p class="text-xs text-red-600">{{ $message }}</p> @enderror

                            <div class="flex items-center justify-between gap-2 text-xs">
                                <a href="{{ $source->url }}" target="_blank" rel="noopener" class="text-zinc-500 hover:underline">{{ $source->isYoutube() ? 'YouTube' : '元のページ' }} ↗</a>
                                @if (in_array($source->status, ['ready', 'failed']) && $source->hasUsableTranscript())
                                    <button type="button" wire:click="analyze({{ $source->id }})" wire:loading.attr="disabled" wire:target="analyze({{ $source->id }})"
                                            class="shrink-0 rounded-md bg-zinc-900 px-2.5 py-1 text-xs font-medium text-white hover:bg-zinc-700 disabled:opacity-50 dark:bg-white dark:text-zinc-900">
                                        {{ $source->currentSummary ? '再分析する' : '分析する' }}
                                    </button>
                                @endif
                            </div>
                            @error("analyze.{$source->id}") <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                    </li>
                @endforeach
            </ul>

            <div class="mt-6">
                {{ $this->sources->links() }}
            </div>
        @endif
    </section>
</div>
