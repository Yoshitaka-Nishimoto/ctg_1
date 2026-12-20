{{-- Cost / risk / benefit buttons and results (D-0024, D-0029).
     Expects $traceId: the id of what is estimated (the AI decision on /review, the video on /sources/{id}),
     and $assessments: the page's computed estimates. The page provides assess($traceId, $aspect) and $instructions[$traceId]. --}}
@php $estimates = $assessments['latest']->get($traceId, collect()); @endphp
<div class="space-y-2 rounded-lg bg-sky-50/50 p-3 dark:bg-sky-950/30">
    <div class="flex flex-wrap items-center gap-2">
        <span class="text-sm font-medium">予想の指示:</span>
        <input type="text" wire:model="instructions.{{ $traceId }}" maxlength="{{ \App\Services\ContextGraph\ImpactAssessmentService::MAX_INSTRUCTION_CHARS }}"
               placeholder="予想への指示（任意）例: レシピの材料を中国地方の相場で出してください"
               class="min-w-64 flex-1 rounded-lg border border-zinc-300 px-3 py-1.5 text-sm dark:border-zinc-700 dark:bg-zinc-950">
    </div>
    <div class="flex flex-wrap items-center gap-2">
        @foreach (\App\Models\Assessment::ASPECTS as $aspect => $aspectLabel)
            @php $current = $estimates->get($aspect); @endphp
            <button type="button" wire:click="assess({{ $traceId }}, '{{ $aspect }}')"
                    @disabled($current?->status === 'running')
                    class="rounded-lg border border-sky-300 bg-sky-50 px-3 py-1.5 text-sm text-sky-900 hover:bg-sky-100 disabled:cursor-wait disabled:opacity-60 dark:border-sky-800 dark:bg-sky-950 dark:text-sky-200">
                @if ($current?->status === 'running') {{ $aspectLabel }}を予想中… @elseif ($current) {{ $aspectLabel }}を再予想 @else {{ $aspectLabel }}予想 @endif
            </button>
        @endforeach
        <span class="text-xs text-zinc-500">指示はどのボタンにも使われます。動画の根拠を優先し、ない数値は{{ config('ctg.assessment.web_search') ? ' Web 検索の一般的な目安' : '推定' }}で補います（1 回 30 秒前後）</span>
    </div>
    @error("assess.{$traceId}") <p class="text-sm text-red-600">{{ $message }}</p> @enderror
</div>

@foreach ($estimates as $a)
    @include('partials.assessment', ['a' => $a, 'segments' => $assessments['segments']])
@endforeach
