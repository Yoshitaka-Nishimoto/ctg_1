@props(['name', 'label', 'type' => 'text', 'value' => null, 'autocomplete' => null, 'autofocus' => false])

<div class="mb-4">
    <label for="{{ $name }}" class="mb-1 block text-sm font-medium text-zinc-700 dark:text-zinc-300">{{ $label }}</label>
    <input
        id="{{ $name }}"
        name="{{ $name }}"
        type="{{ $type }}"
        @if (! is_null($value)) value="{{ $value }}" @endif
        @if ($autocomplete) autocomplete="{{ $autocomplete }}" @endif
        @if ($autofocus) autofocus @endif
        required
        {{ $attributes->class([
            'block w-full rounded-md border bg-white px-3 py-2 text-sm shadow-xs outline-none focus:ring-2 dark:bg-zinc-950',
            'border-red-400 focus:ring-red-200' => $errors->has($name),
            'border-zinc-300 focus:border-zinc-500 focus:ring-zinc-200 dark:border-zinc-700 dark:focus:ring-zinc-700' => ! $errors->has($name),
        ]) }}
    >
    @error($name)
        <p class="mt-1 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
    @enderror
</div>
