{{-- Shows one decision trace: the "why" behind an edge or decision. --}}
@props(['trace'])
@php use App\Support\Display; @endphp

@if ($trace)
    <div {{ $attributes->merge(['class' => 'rounded-lg border border-zinc-200 bg-zinc-50 p-3 text-sm dark:border-zinc-700 dark:bg-zinc-950']) }}>
        <div class="mb-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-zinc-500">
            <span class="font-mono">#{{ $trace->id }} {{ $trace->action }}</span>
            <span>{{ Display::actor($trace->actor_type) }}@if ($trace->actor_type === 'human') （ユーザー #{{ $trace->actor_id }}）@else （{{ class_basename($trace->actor_id) }}）@endif</span>
            <span>結果: {{ Display::outcome($trace->outcome) }}</span>
            @if ($trace->confidence !== null) <span>確信度 {{ number_format($trace->confidence, 2) }}</span> @endif
            @if (! empty($trace->policy_ids)) <span>ポリシー {{ implode(', ', $trace->policy_ids) }}</span> @endif
            @if ($trace->model) <span>{{ $trace->model }} / {{ $trace->prompt_version }}</span> @endif
            <span>{{ $trace->created_at?->format('Y-m-d H:i') }}</span>
            @if ($trace->is_precedent) <span class="rounded bg-violet-100 px-1.5 text-violet-800 dark:bg-violet-950 dark:text-violet-300">前例</span> @endif
        </div>
        <p class="whitespace-pre-line text-zinc-700 dark:text-zinc-300">{{ $trace->rationale }}</p>
        @if ($trace->parent)
            <div class="mt-2 border-l-2 border-zinc-300 pl-3 dark:border-zinc-600">
                <p class="mb-1 text-xs text-zinc-500">元の判断</p>
                <x-trace-detail :trace="$trace->parent" class="!bg-white dark:!bg-zinc-900" />
            </div>
        @endif
    </div>
@endif
