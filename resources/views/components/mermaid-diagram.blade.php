@props(['code', 'title' => null])

@if (filled($code))
    <div wire:ignore x-data x-init="window.__ctgRenderMermaid && window.__ctgRenderMermaid()" {{ $attributes->merge(['class' => 'rounded-lg border border-zinc-200 bg-zinc-50/70 p-4 dark:border-zinc-800 dark:bg-zinc-950/60']) }}>
        @if ($title)
            <p class="mb-2 text-xs font-semibold text-zinc-500">{{ $title }}</p>
        @endif
        <div class="js-mermaid overflow-x-auto" data-mermaid="{{ base64_encode($code) }}">
            <pre class="overflow-x-auto text-xs text-zinc-500"><code>{{ $code }}</code></pre>
        </div>
    </div>
@endif
