{{-- The "why" of one edge. Bulk-made edges (extraction, summary) get a sentence about the edge
     itself first; the shared trace follows as background. Others show their own decision. --}}
@props(['edge'])
@php $explanation = \App\Support\EdgeExplanation::for($edge); @endphp

@if ($explanation)
    <div class="space-y-2">
        <p class="whitespace-pre-line rounded-lg border border-sky-200 bg-sky-50 p-3 text-sm text-zinc-800 dark:border-sky-900 dark:bg-sky-950/40 dark:text-zinc-200">{{ $explanation }}</p>
        <details class="text-xs">
            <summary class="cursor-pointer text-zinc-500">補足: このつながりを作った判断（抽出全体の記録） #{{ $edge->decisionTrace->id }}</summary>
            <x-trace-detail :trace="$edge->decisionTrace" class="mt-1" />
        </details>
    </div>
@else
    <x-trace-detail :trace="$edge->decisionTrace" />
@endif
