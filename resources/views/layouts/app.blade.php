@props(['title' => null])
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ isset($title) ? $title.' | ' : '' }}{{ config('app.name') }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-screen bg-zinc-50 text-zinc-900 antialiased dark:bg-zinc-950 dark:text-zinc-100">
    <header class="border-b border-zinc-200 bg-white dark:border-zinc-800 dark:bg-zinc-900">
        <div class="mx-auto flex max-w-5xl items-center justify-between px-4 py-3">
            <a href="{{ url('/') }}" class="font-semibold tracking-tight">{{ config('app.name') }}</a>
            <nav class="flex items-center gap-4 text-sm">
                @auth
                    @php
                        $links = [
                            'home' => '取り込み',
                            'knowhows.index' => 'ノウハウ',
                            'review' => 'レビュー',
                            'relations' => '関係語彙',
                            'quality' => '品質・鮮度',
                            'learning' => '学習・実績',
                            'ask' => '質問',
                            'okf.import' => 'OKF 取り込み',
                        ];
                        $pendingReviews = app(\App\Services\ContextGraph\ReviewService::class)->pending()->count();
                        $staleKnowhows = app(\App\Services\Okf\KnowledgeQualityService::class)->staleCount();
                    @endphp
                    @foreach ($links as $route => $label)
                        <a href="{{ route($route) }}" wire:navigate
                           @class([
                               'hover:text-zinc-900 dark:hover:text-white',
                               'font-semibold text-zinc-900 dark:text-white' => request()->routeIs($route),
                               'text-zinc-600 dark:text-zinc-300' => ! request()->routeIs($route),
                           ])>
                            {{ $label }}@if ($route === 'review' && $pendingReviews > 0)<span class="ml-1 rounded-full bg-amber-500 px-1.5 text-xs font-semibold text-white">{{ $pendingReviews }}</span>@endif@if ($route === 'quality' && $staleKnowhows > 0)<span class="ml-1 rounded-full bg-rose-600 px-1.5 text-xs font-semibold text-white">{{ $staleKnowhows }}</span>@endif
                        </a>
                    @endforeach
                    <span class="text-zinc-300 dark:text-zinc-700">|</span>
                    <span class="text-zinc-500">{{ auth()->user()->name }}</span>
                    <form method="POST" action="{{ route('logout') }}">
                        @csrf
                        <button type="submit" class="text-zinc-600 hover:text-zinc-900 dark:text-zinc-300 dark:hover:text-white">ログアウト</button>
                    </form>
                @else
                    <a href="{{ route('login') }}" class="text-zinc-600 hover:text-zinc-900 dark:text-zinc-300 dark:hover:text-white">ログイン</a>
                    <a href="{{ route('register') }}" class="text-zinc-600 hover:text-zinc-900 dark:text-zinc-300 dark:hover:text-white">ユーザー登録</a>
                @endauth
            </nav>
        </div>
    </header>

    <main class="mx-auto max-w-5xl px-4 py-10">
        {{ $slot }}
    </main>
</body>
</html>
