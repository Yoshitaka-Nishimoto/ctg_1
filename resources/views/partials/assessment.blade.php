{{-- One cost / risk / benefit estimate on a review card (D-0024). Expects $a (Assessment), $segments (id => TranscriptSegment). --}}
@php

    $tone = match ($a->aspect) {
        'cost' => 'border-amber-200 bg-amber-50/60 dark:border-amber-900 dark:bg-amber-950/40',
        'risk' => 'border-red-200 bg-red-50/60 dark:border-red-900 dark:bg-red-950/40',
        default => 'border-emerald-200 bg-emerald-50/60 dark:border-emerald-900 dark:bg-emerald-950/40',
    };
    $badge = [
        'video' => 'bg-violet-100 text-violet-800 dark:bg-violet-950 dark:text-violet-300',
        'web' => 'bg-sky-100 text-sky-800 dark:bg-sky-950 dark:text-sky-300',
        'inference' => 'bg-zinc-200 text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300',
    ];
@endphp
<div wire:key="assessment-{{ $a->id }}" class="rounded-lg border p-3 text-sm {{ $tone }}">
    <div class="flex flex-wrap items-center gap-2">
        <span class="font-semibold">{{ $a->label() }}の予想</span>
        @if ($a->status === 'running')
            <span class="text-zinc-500">出典と Web を調べています…</span>
        @elseif ($a->status === 'failed')
            <span class="text-red-700 dark:text-red-400">失敗しました。もう一度ボタンを押してください。</span>
        @else
            <span class="font-mono text-xs text-zinc-400">#{{ $a->decision_trace_id }} · {{ \App\Support\Display::datetime($a->updated_at) }}</span>
        @endif
    </div>

    @if ($a->instruction)
        <p class="mt-1 text-xs text-zinc-600 dark:text-zinc-400">指示: {{ $a->instruction }}</p>
    @endif

    @if ($a->status === 'failed' && $a->error)
        <p class="mt-1 text-xs text-zinc-500">{{ \Illuminate\Support\Str::limit($a->error, 200) }}</p>
    @endif

    @if ($a->status === 'done')
        @if ($a->summary) <p class="mt-1">{{ $a->summary }}</p> @endif

        <ul class="mt-2 space-y-1.5">
            @foreach ($a->items as $item)
                <li class="flex gap-2">
                    <span class="mt-0.5 shrink-0 rounded px-1.5 text-xs {{ $badge[$item['basis']] ?? $badge['inference'] }}">{{ \App\Models\Assessment::BASES[$item['basis']] ?? $item['basis'] }}</span>
                    <span>
                        @if ($item['estimate'] !== '') <strong>{{ $item['estimate'] }}</strong> — @endif{{ $item['text'] }}
                        @if ($item['basis'] === 'video' && ($seg = $segments->get($item['segment_id'])))
                            <a href="{{ $seg->source->linkAt($seg->start_sec) }}" target="_blank" rel="noopener" class="whitespace-nowrap text-violet-700 hover:underline dark:text-violet-300">{{ $seg->source->positionLabel($seg->start_sec) }}</a>
                        @elseif ($item['basis'] === 'web' && $item['source_url'])
                            <a href="{{ $item['source_url'] }}" target="_blank" rel="noopener noreferrer" class="whitespace-nowrap text-sky-700 hover:underline dark:text-sky-300">出典: {{ parse_url($item['source_url'], PHP_URL_HOST) ?: 'link' }}</a>
                        @endif
                    </span>
                </li>
            @endforeach
        </ul>

        @if (collect($a->items)->contains('basis', 'web'))
            <p class="mt-2 text-xs text-zinc-500">Web の数値は一般的な目安で、この出典の内容ではありません。ノウハウや関係には保存されません。</p>
        @endif

        <div class="mt-2 flex flex-wrap items-center justify-between gap-2 border-t border-black/10 pt-2 text-xs dark:border-white/10">
            @if ($a->relationLoaded('outcomes') && $a->outcomes->isNotEmpty())
                @php $latestOutcome = $a->outcomes->first(); @endphp
                <span class="text-zinc-700 dark:text-zinc-300">
                    最新実績（{{ $latestOutcome->observed_at?->format('Y-m-d') }}）:
                    <strong>{{ $latestOutcome->verdictLabel() }}</strong>
                    @if ($cmp = $latestOutcome->numericComparison()) · {{ $cmp }} @endif
                </span>
            @else
                <span class="text-zinc-500">実行結果（実績）はまだ記録されていません。</span>
            @endif
            <a href="{{ route('learning', ['assessment' => $a->id]) }}" wire:navigate class="font-medium text-sky-700 hover:underline dark:text-sky-400">
                実績を記録・比較 →
            </a>
        </div>
    @endif
</div>
