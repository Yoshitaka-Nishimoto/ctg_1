@props(['title'])

<div class="mx-auto w-full max-w-md">
    <div class="rounded-xl border border-zinc-200 bg-white p-8 shadow-sm dark:border-zinc-800 dark:bg-zinc-900">
        <h1 class="mb-6 text-xl font-semibold">{{ $title }}</h1>

        @if (session('status'))
            <div class="mb-4 rounded-md bg-emerald-50 px-3 py-2 text-sm text-emerald-800 dark:bg-emerald-950 dark:text-emerald-200">
                {{ session('status') }}
            </div>
        @endif

        {{ $slot }}
    </div>
</div>
