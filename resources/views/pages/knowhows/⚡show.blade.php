<?php

use App\Models\DecisionTrace;
use App\Models\Knowhow;
use App\Services\ContextGraph\GraphQuery;
use App\Support\Display;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('ノウハウの詳細')] class extends Component
{
    public Knowhow $knowhow;

    public function mount(Knowhow $knowhow): void
    {
        $this->knowhow = $knowhow->load('source', 'mergedInto');
    }

    /** 1–2 hop neighborhood (contextGraph.md §7). */
    #[Computed]
    public function neighborhood(): array
    {
        $graph = app(GraphQuery::class);
        $rows = $graph->neighbors('knowhow', $this->knowhow->id, 2);
        $models = $graph->hydrate($rows);

        $self = ['knowhow', $this->knowhow->id];
        $nodes = $rows->map(fn ($r) => [$r->node_type, $r->node_id])->push($self)->values()->all();
        $edges = $graph->edgesAmong($nodes)->load('relationType', 'decisionTrace.parent');

        $direct = $edges->filter(fn ($e) => ($e->from_type === 'knowhow' && $e->from_id === $this->knowhow->id) || ($e->to_type === 'knowhow' && $e->to_id === $this->knowhow->id));

        return [
            'direct' => $direct->map(function ($e) use ($models) {
                $outgoing = $e->from_type === 'knowhow' && $e->from_id === $this->knowhow->id;
                $key = $outgoing ? "{$e->to_type}:{$e->to_id}" : "{$e->from_type}:{$e->from_id}";

                return ['edge' => $e, 'node' => $models->get($key), 'type' => $outgoing ? $e->to_type : $e->from_type, 'arrow' => $e->relationType?->directed ? ($outgoing ? '→' : '←') : '↔'];
            })->sortBy(fn ($row) => ['knowhow' => 0, 'concept' => 1, 'source' => 2][$row['type']] ?? 3)->values(),
            'second' => $rows->where('depth', 2)->where('node_type', 'knowhow')
                ->map(fn ($r) => $models->get("knowhow:{$r->node_id}"))->filter()->values(),
        ];
    }

    /** Decisions about this know-how: as subject, or as the candidate of someone else's link decision. */
    #[Computed]
    public function traces()
    {
        return DecisionTrace::query()
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('subject_type', 'knowhow')->where('subject_id', $this->knowhow->id))
                ->orWhereRaw("(inputs->>'candidate_id')::bigint = ?", [$this->knowhow->id]))
            ->with('parent', 'children')
            ->latest('id')
            ->limit(40)
            ->get();
    }
};
?>

<div class="space-y-8">
    <header>
        <a href="{{ route('knowhows.index') }}" wire:navigate class="text-sm text-zinc-500 hover:underline">← ノウハウ一覧</a>
        <h1 class="mt-2 text-2xl font-semibold">{{ $knowhow->title }}</h1>
        <p class="mt-1 text-sm text-zinc-500">
            {{ $knowhow->category }} · 確信度 {{ number_format($knowhow->confidence, 2) }} ·
            出典 <a href="{{ route('sources.show', $knowhow->source) }}" wire:navigate class="hover:underline">{{ $knowhow->source->title }}</a>
        </p>
        @if ($knowhow->status === 'merged' && $knowhow->mergedInto)
            <p class="mt-2 rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-800 dark:bg-amber-950 dark:text-amber-300">
                このノウハウは <a href="{{ route('knowhows.show', $knowhow->mergedInto) }}" wire:navigate class="underline">「{{ $knowhow->mergedInto->title }}」</a> に統合されました。
            </p>
        @endif
    </header>

    <section class="rounded-xl border border-zinc-200 bg-white p-6 dark:border-zinc-800 dark:bg-zinc-900">
        <p class="text-zinc-800 dark:text-zinc-200">{{ $knowhow->body }}</p>
        <div class="mt-3 flex flex-wrap gap-2 text-xs">
            @foreach ($knowhow->tags ?? [] as $t)
                <a href="{{ route('knowhows.index', ['tag' => $t]) }}" wire:navigate class="rounded bg-zinc-100 px-1.5 hover:bg-sky-100 dark:bg-zinc-800">#{{ $t }}</a>
            @endforeach
        </div>

        <h2 class="mb-2 mt-6 font-semibold">根拠</h2>
        <ul class="space-y-1 text-sm">
            @forelse ($knowhow->evidence ?? [] as $ev)
                <li class="flex gap-3">
                    <a href="{{ Display::youtube($knowhow->source->video_id, $ev['start_sec']) }}" target="_blank" rel="noopener"
                       class="w-24 shrink-0 font-mono text-rose-700 hover:underline dark:text-rose-400">▶ {{ Display::mmss($ev['start_sec']) }}–{{ Display::mmss($ev['end_sec']) }}</a>
                    <span class="text-zinc-600 dark:text-zinc-400">{{ $ev['quote_short'] ? '「'.$ev['quote_short'].'」' : '（引用なし）' }}</span>
                </li>
            @empty
                <li class="text-zinc-500">根拠が記録されていません。</li>
            @endforelse
        </ul>
    </section>

    <section>
        <h2 class="mb-3 text-lg font-semibold">つながり</h2>
        <ul class="divide-y divide-zinc-100 rounded-xl border border-zinc-200 bg-white text-sm dark:divide-zinc-800 dark:border-zinc-800 dark:bg-zinc-900">
            @forelse ($this->neighborhood['direct'] as $row)
                <li x-data="{ open: false }" wire:key="d-{{ $row['edge']->id }}" class="p-3">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="rounded bg-zinc-100 px-1.5 text-xs dark:bg-zinc-800">{{ $row['arrow'] }} {{ $row['edge']->relationType?->label_ja ?? $row['edge']->relation }}</span>
                        @if ($row['type'] === 'knowhow' && $row['node'])
                            <a href="{{ route('knowhows.show', $row['node']) }}" wire:navigate class="hover:underline">{{ $row['node']->title }}</a>
                        @elseif ($row['type'] === 'source' && $row['node'])
                            <a href="{{ route('sources.show', $row['node']) }}" wire:navigate class="text-zinc-600 hover:underline dark:text-zinc-400">動画: {{ $row['node']->title }}</a>
                        @else
                            <span class="text-zinc-600 dark:text-zinc-400">{{ $row['node']?->name ?? $row['node']?->tldr ?? '?' }}</span>
                        @endif
                        <span class="text-xs text-zinc-400">{{ number_format($row['edge']->weight, 2) }}</span>
                        <button type="button" @click="open = !open" class="text-xs text-sky-700 hover:underline dark:text-sky-400">なぜ？</button>
                    </div>
                    <div x-show="open" x-cloak class="mt-2"><x-trace-detail :trace="$row['edge']->decisionTrace" /></div>
                </li>
            @empty
                <li class="p-3 text-zinc-500">つながりはまだありません。</li>
            @endforelse
        </ul>

        @if ($this->neighborhood['second']->isNotEmpty())
            <h3 class="mb-2 mt-4 text-sm font-semibold text-zinc-600 dark:text-zinc-400">2 ホップ先のノウハウ</h3>
            <ul class="space-y-1 text-sm">
                @foreach ($this->neighborhood['second'] as $node)
                    <li><a href="{{ route('knowhows.show', $node) }}" wire:navigate class="hover:underline">{{ $node->title }}</a></li>
                @endforeach
            </ul>
        @endif
    </section>

    <section>
        <h2 class="mb-3 text-lg font-semibold">判断の履歴</h2>
        <div class="space-y-2">
            @forelse ($this->traces as $trace)
                <div wire:key="t-{{ $trace->id }}">
                    <x-trace-detail :trace="$trace" />
                    @php $humanRulings = $trace->children->where('actor_type', 'human')->sortBy('id'); @endphp
                    @foreach ($humanRulings as $ruling)
                        <div @class(['ml-6 mt-1 border-l-2 border-violet-300 pl-3', 'opacity-60' => $ruling->id !== $humanRulings->last()->id])>
                            <p class="text-xs text-violet-700 dark:text-violet-300">
                                人間の裁定@if ($ruling->id !== $humanRulings->last()->id)（後の裁定で修正済み・前例として使われません）@endif
                            </p>
                            <x-trace-detail :trace="$ruling->setRelation('parent', null)" />
                        </div>
                    @endforeach
                </div>
            @empty
                <p class="text-sm text-zinc-500">判断の記録はありません。</p>
            @endforelse
        </div>
    </section>
</div>
