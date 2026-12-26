<?php

use App\Actions\AnalyzeSource;
use App\Actions\IngestYoutubeUrl;
use App\Models\Source;
use App\Support\Display;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('取り込み')] class extends Component
{
    public string $url = '';

    public bool $reingest = false;

    public ?string $notice = null;

    public function ingest(): void
    {
        $this->validate(['url' => ['required', 'string', 'max:500']], [], ['url' => 'URL']);

        try {
            ['source' => $source, 'queued' => $queued] = app(IngestYoutubeUrl::class)($this->url, auth()->user(), $this->reingest);
        } catch (InvalidArgumentException $e) {
            $this->addError('url', $e->getMessage());

            return;
        }

        $this->notice = $queued
            ? "取り込みを開始しました（#{$source->id}）。状態は下の一覧で自動更新されます。"
            : "この動画はすでに取り込まれています（#{$source->id}）。もう一度取り込む場合は「再取り込み」にチェックを入れてください。";

        $this->reset('url', 'reingest');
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

    #[Computed]
    public function sources()
    {
        return Source::query()
            ->withCount(['knowhows' => fn ($q) => $q->where('status', 'active')])
            ->with('currentSummary:id,source_id,tldr')
            ->latest('id')
            ->limit(50)
            ->get();
    }

    #[Computed]
    public function busy(): bool
    {
        return $this->sources->contains(fn (Source $s) => $s->isRunning());
    }
};
?>

<div class="space-y-8">
    <section class="rounded-xl border border-zinc-200 bg-white p-6 dark:border-zinc-800 dark:bg-zinc-900">
        <h1 class="mb-1 text-xl font-semibold">YouTube 動画を取り込む</h1>
        <p class="mb-4 text-sm text-zinc-600 dark:text-zinc-400">動画の情報と字幕を取り込みます。要約・ノウハウの抽出・関係付けは、取り込みのあとに一覧の「分析する」を押すと始まります。</p>

        <form wire:submit="ingest" class="space-y-3">
            <div class="flex gap-2">
                <input type="text" wire:model="url" placeholder="https://www.youtube.com/watch?v=..."
                       class="w-full rounded-lg border border-zinc-300 px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-950">
                <button type="submit" wire:loading.attr="disabled"
                        class="shrink-0 rounded-lg bg-zinc-900 px-4 py-2 text-sm font-medium text-white hover:bg-zinc-700 disabled:opacity-50 dark:bg-white dark:text-zinc-900">
                    取り込む
                </button>
            </div>
            @error('url') <p class="text-sm text-red-600">{{ $message }}</p> @enderror
            <label class="flex items-center gap-2 text-sm text-zinc-600 dark:text-zinc-400">
                <input type="checkbox" wire:model="reingest"> 取り込み済みでも再取り込みする（字幕を取り直します。要約は、もう一度分析すると新しい版になります）
            </label>
        </form>

        @if ($notice)
            <p class="mt-4 rounded-lg bg-sky-50 px-3 py-2 text-sm text-sky-800 dark:bg-sky-950 dark:text-sky-200">{{ $notice }}</p>
        @endif
    </section>

    <section @if ($this->busy) wire:poll.3s @endif>
        <h2 class="mb-3 text-lg font-semibold">取り込み一覧</h2>

        <div class="divide-y divide-zinc-200 overflow-hidden rounded-xl border border-zinc-200 bg-white dark:divide-zinc-800 dark:border-zinc-800 dark:bg-zinc-900">
            @forelse ($this->sources as $source)
                <div wire:key="source-{{ $source->id }}" class="flex items-start gap-4 p-4">
                    {{-- Same YouTube thumbnail as video_manager (16:9 crop of hqdefault). --}}
                    <a href="{{ in_array($source->status, ['ready', 'done']) ? route('sources.show', $source) : $source->url }}"
                       @if (in_array($source->status, ['ready', 'done'])) wire:navigate @else target="_blank" rel="noopener" @endif
                       class="block w-40 shrink-0 overflow-hidden rounded-md bg-zinc-100 dark:bg-zinc-800">
                        <img src="{{ $source->thumbnailUrl() }}" alt="「{{ $source->title ?? $source->video_id }}」のサムネイル"
                             width="160" height="90" class="aspect-video w-full object-cover" loading="lazy">
                    </a>

                    <span @class([
                        'mt-0.5 shrink-0 rounded-full px-2 py-0.5 text-xs font-medium',
                        'bg-emerald-100 text-emerald-800 dark:bg-emerald-950 dark:text-emerald-300' => $source->status === 'done',
                        'bg-zinc-100 text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300' => $source->status === 'ready',
                        'bg-red-100 text-red-800 dark:bg-red-950 dark:text-red-300' => $source->status === 'failed',
                        'bg-amber-100 text-amber-800 dark:bg-amber-950 dark:text-amber-300' => ! in_array($source->status, ['ready', 'done', 'failed']),
                    ])>{{ Display::status($source->status) }}</span>

                    <div class="min-w-0 flex-1">
                        @if (in_array($source->status, ['ready', 'done']))
                            <a href="{{ route('sources.show', $source) }}" wire:navigate class="font-medium hover:underline">{{ $source->title ?? $source->video_id }}</a>
                        @else
                            <span class="font-medium">{{ $source->title ?? $source->video_id }}</span>
                        @endif
                        <div class="mt-0.5 text-xs text-zinc-500">
                            <span title="取り込み日時">取り込み {{ Display::datetime($source->created_at) }}</span>
                            · {{ $source->channel }}
                            @if ($source->duration_sec) · {{ Display::mmss($source->duration_sec) }} @endif
                            · ノウハウ {{ $source->knowhows_count }} 件
                            · <a href="{{ $source->url }}" target="_blank" rel="noopener" class="hover:underline">YouTube</a>
                        </div>
                        @if ($source->currentSummary)
                            <p class="mt-1 line-clamp-2 text-sm text-zinc-600 dark:text-zinc-400">{{ $source->currentSummary->tldr }}</p>
                        @endif
                        @if ($source->error)
                            <p class="mt-1 text-sm text-red-600">{{ $source->error }}</p>
                        @endif
                        @error("analyze.{$source->id}") <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                    </div>

                    {{-- Analyzed videos are analyzed again from their detail page. --}}
                    @if (in_array($source->status, ['ready', 'failed']) && $source->hasUsableTranscript())
                        <button type="button" wire:click="analyze({{ $source->id }})" wire:loading.attr="disabled" wire:target="analyze({{ $source->id }})"
                                class="shrink-0 rounded-lg bg-zinc-900 px-3 py-1.5 text-sm font-medium text-white hover:bg-zinc-700 disabled:opacity-50 dark:bg-white dark:text-zinc-900">
                            {{ $source->currentSummary ? '再分析する' : '分析する' }}
                        </button>
                    @endif
                </div>
            @empty
                <p class="p-6 text-sm text-zinc-500">まだ動画がありません。上のフォームから URL を入力してください。</p>
            @endforelse
        </div>
    </section>
</div>
