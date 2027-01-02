<?php

use App\Models\Knowhow;
use App\Services\ContextGraph\Embedder;
use App\Services\Okf\KnowledgeQualityService;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

new #[Title('ノウハウ')] class extends Component
{
    /** Text typed into the box; the search runs on submit (each search is one embedding call). */
    public string $input = '';

    #[Url(as: 'q')]
    public string $query = '';

    #[Url]
    public string $category = '';

    #[Url]
    public string $tag = '';

    #[Url]
    public string $quality = '';

    public ?string $searchError = null;

    public function mount(): void
    {
        $this->input = $this->query;
    }

    public function search(): void
    {
        $this->query = trim($this->input);
    }

    public function clear(): void
    {
        $this->reset('input', 'query', 'category', 'tag', 'quality');
    }

    public function filterTag(string $tag): void
    {
        $this->tag = $this->tag === $tag ? '' : $tag;
    }

    #[Computed]
    public function results()
    {
        $q = Knowhow::query()->with('source:id,title,video_id')->where('status', 'active');

        if ($this->category !== '') {
            $q->where('category', $this->category);
        }
        if ($this->tag !== '') {
            $q->whereJsonContains('tags', $this->tag);
        }
        if ($this->quality === 'verified') {
            $q->whereNotNull('verified_at');
        } elseif ($this->quality === 'unverified') {
            $q->whereNull('verified_at');
        }

        $qualityService = app(KnowledgeQualityService::class);

        if ($this->query === '') {
            $items = $q->latest('id')->limit(100)->get();
        } else {
            try {
                $vector = app(Embedder::class)->embed($this->query);
            } catch (Throwable $e) {
                $this->searchError = '検索語の埋め込みに失敗しました: '.$e->getMessage();

                return collect();
            }

            $items = $q->whereNotNull('embedding')
                ->select('*')
                ->selectVectorDistance('embedding', $vector, 'distance')
                ->whereVectorSimilarTo('embedding', $vector, 0.5)
                ->limit(30)
                ->get()
                ->each(fn ($k) => $k->similarity = 1 - (float) $k->distance);
        }

        if ($this->quality === 'stale') {
            $items = $items->filter(fn (Knowhow $k): bool => $qualityService->freshness($k) === 'stale')->values();
        }

        return $items->take(50);
    }

    #[Computed]
    public function categories()
    {
        return Knowhow::where('status', 'active')->select('category', DB::raw('count(*) as n'))->groupBy('category')->orderByDesc('n')->pluck('n', 'category');
    }
};
?>

<div class="space-y-6">
    <header class="border-b border-zinc-200 pb-4 dark:border-zinc-800">
        <h1 class="text-xl font-semibold tracking-tight sm:text-2xl">ノウハウ</h1>
        <p class="mt-1 text-sm text-zinc-600 dark:text-zinc-400">
            蓄積された知見をセマンティック検索・品質/鮮度・カテゴリ・タグで絞り込めます。
        </p>
    </header>

    {{-- 検索・絞り込みパネル --}}
    <section class="space-y-3 rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-800 dark:bg-zinc-900">
        <form wire:submit="search" class="flex gap-2">
            <input type="text" wire:model="input" placeholder="意味で検索（例: 判断の理由を残す方法）"
                   class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-950">
            <button type="submit" class="shrink-0 rounded-lg bg-zinc-900 px-4 py-2 text-xs font-medium text-white transition hover:bg-zinc-700 dark:bg-white dark:text-zinc-900 dark:hover:bg-zinc-200">検索</button>
            @if ($query !== '' || $category !== '' || $tag !== '' || $quality !== '')
                <button type="button" wire:click="clear" class="shrink-0 rounded-lg border border-zinc-300 bg-white px-3 py-2 text-xs font-medium text-zinc-700 transition hover:bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-300 dark:hover:bg-zinc-800">クリア</button>
            @endif
        </form>

        <div class="flex flex-wrap items-center gap-1.5 text-xs">
            <span class="mr-1 text-zinc-500">品質・鮮度:</span>
            @foreach (['' => 'すべて', 'verified' => '検証済み', 'unverified' => '未検証', 'stale' => '鮮度切れ'] as $qKey => $qLabel)
                <button type="button" wire:click="$set('quality', '{{ $qKey }}')"
                        @class([
                            'rounded-md border px-2.5 py-1 font-medium transition',
                            'border-zinc-900 bg-zinc-900 text-white dark:border-white dark:bg-white dark:text-zinc-900' => $quality === $qKey,
                            'border-zinc-200 bg-zinc-50 text-zinc-700 hover:bg-zinc-100 dark:border-zinc-800 dark:bg-zinc-950 dark:text-zinc-300 dark:hover:bg-zinc-800' => $quality !== $qKey,
                        ])>{{ $qLabel }}</button>
            @endforeach
        </div>

        <div class="flex flex-wrap items-center gap-1.5 text-xs">
            <span class="mr-1 text-zinc-500">カテゴリ:</span>
            <button type="button" wire:click="$set('category', '')"
                    @class([
                        'rounded-md border px-2.5 py-1 font-medium transition',
                        'border-zinc-900 bg-zinc-900 text-white dark:border-white dark:bg-white dark:text-zinc-900' => $category === '',
                        'border-zinc-200 bg-zinc-50 text-zinc-700 hover:bg-zinc-100 dark:border-zinc-800 dark:bg-zinc-950 dark:text-zinc-300 dark:hover:bg-zinc-800' => $category !== '',
                    ])>すべて</button>
            @foreach ($this->categories as $name => $count)
                <button type="button" wire:click="$set('category', @js($name))"
                        @class([
                            'rounded-md border px-2.5 py-1 font-medium transition',
                            'border-zinc-900 bg-zinc-900 text-white dark:border-white dark:bg-white dark:text-zinc-900' => $category === $name,
                            'border-zinc-200 bg-zinc-50 text-zinc-700 hover:bg-zinc-100 dark:border-zinc-800 dark:bg-zinc-950 dark:text-zinc-300 dark:hover:bg-zinc-800' => $category !== $name,
                        ])>{{ $name }} ({{ $count }})</button>
            @endforeach
            @if ($tag !== '')
                <span class="ml-1 inline-flex items-center gap-1 rounded-md border border-sky-200 bg-sky-50 px-2.5 py-1 font-medium text-sky-800 dark:border-sky-900 dark:bg-sky-950/60 dark:text-sky-300">
                    #{{ $tag }}
                    <button type="button" wire:click="filterTag(@js($tag))" class="hover:text-sky-950">×</button>
                </span>
            @endif
        </div>
    </section>

    @if ($searchError)
        <p class="rounded-lg border-l-2 border-rose-600 bg-rose-50 px-3 py-2 text-xs text-rose-700 dark:bg-rose-950/60 dark:text-rose-300">{{ $searchError }}</p>
    @endif

    <div wire:loading.class="opacity-50" class="space-y-3">
        <p class="text-xs text-zinc-500">
            @if ($query !== '') 「{{ $query }}」に意味が近い順 · @endif {{ $this->results->count() }} 件
        </p>
        @php $qualityService = app(KnowledgeQualityService::class); @endphp
        @forelse ($this->results as $knowhow)
            @php $freshness = $qualityService->freshness($knowhow); @endphp
            <article wire:key="r-{{ $knowhow->id }}"
                     class="rounded-xl border border-zinc-200 bg-white p-4 transition hover:border-zinc-300 dark:border-zinc-800 dark:bg-zinc-900 dark:hover:border-zinc-700">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div class="flex flex-wrap items-center gap-2">
                        <a href="{{ route('knowhows.show', $knowhow) }}" wire:navigate
                           class="text-[15px] font-semibold leading-snug text-zinc-900 hover:text-sky-700 hover:underline dark:text-zinc-100 dark:hover:text-sky-400">
                            {{ $knowhow->title }}
                        </a>
                        @if ($knowhow->isVerified())
                            <span class="inline-flex items-center gap-1 rounded bg-emerald-50 px-1.5 py-0.5 text-[11px] font-medium text-emerald-700 dark:bg-emerald-950/60 dark:text-emerald-300">
                                <span class="h-1.5 w-1.5 rounded-full bg-emerald-500"></span>検証済み
                            </span>
                        @endif
                        @if ($freshness === 'stale')
                            <span class="rounded bg-rose-50 px-1.5 py-0.5 text-[11px] font-medium text-rose-700 dark:bg-rose-950/60 dark:text-rose-300">鮮度切れ</span>
                        @elseif ($freshness === 'expiring')
                            <span class="rounded bg-amber-50 px-1.5 py-0.5 text-[11px] font-medium text-amber-800 dark:bg-amber-950/60 dark:text-amber-300">期限間近</span>
                        @endif
                    </div>
                    <div class="flex shrink-0 items-center gap-2 text-xs text-zinc-500">
                        @isset($knowhow->similarity)
                            <span class="font-mono">類似度 {{ number_format($knowhow->similarity, 2) }}</span>
                        @endisset
                        <span class="rounded bg-zinc-100 px-2 py-0.5 text-[11px] font-medium text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300">{{ $knowhow->category }}</span>
                    </div>
                </div>

                <p class="mt-1.5 line-clamp-2 text-sm leading-relaxed text-zinc-600 dark:text-zinc-400">{{ $knowhow->body }}</p>

                <div class="mt-3 flex flex-wrap items-center gap-2 border-t border-zinc-100 pt-2.5 text-xs dark:border-zinc-800">
                    <a href="{{ route('sources.show', $knowhow->source_id) }}" wire:navigate class="text-sky-700 hover:underline dark:text-sky-400">
                        {{ $knowhow->source?->title }}
                    </a>
                    @foreach ($knowhow->tags ?? [] as $t)
                        <button type="button" wire:click="filterTag(@js($t))"
                                class="rounded border border-zinc-200 bg-zinc-50 px-1.5 py-0.5 text-[11px] text-zinc-600 transition hover:border-zinc-300 hover:text-zinc-900 dark:border-zinc-800 dark:bg-zinc-950 dark:text-zinc-400 dark:hover:text-zinc-200">
                            #{{ $t }}
                        </button>
                    @endforeach
                </div>
            </article>
        @empty
            <p class="rounded-xl border border-dashed border-zinc-300 p-6 text-center text-sm text-zinc-500 dark:border-zinc-700">該当するノウハウがありません。</p>
        @endforelse
    </div>
</div>
