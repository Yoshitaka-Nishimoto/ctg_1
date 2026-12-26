{{-- Cover image of a source; pages and chats without one show their kind (D-0037). --}}
@props(['source'])

@if ($url = $source->thumbnailUrl())
    <img src="{{ $url }}" alt="「{{ $source->label() }}」のサムネイル" width="160" height="90" referrerpolicy="no-referrer"
         {{ $attributes->merge(['class' => 'aspect-video w-full object-cover']) }}>
@else
    <span {{ $attributes->except('loading')->merge(['class' => 'flex aspect-video w-full items-center justify-center text-xs text-zinc-500']) }}>{{ $source->kindLabel() }}</span>
@endif
